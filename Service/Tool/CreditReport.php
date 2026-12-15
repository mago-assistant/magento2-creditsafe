<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service\Tool;

use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Orders a company's credit report and hands the model the part a credit decision needs: rating,
 * recommended limit, status, payment behaviour and the latest key figures. The full report runs to
 * hundreds of fields, directors and shareholders among them, which stay out.
 */
class CreditReport implements ToolInterface
{
    /** The statements returned, newest first: enough to show a trend without the full history */
    private const FINANCIAL_YEARS = 2;

    /** Creditsafe's common rating, the same scale in every country */
    private const RISK_BY_RATING = [
        'A' => 'low',
        'B' => 'low',
        'C' => 'medium',
        'D' => 'high',
        'E' => 'not rated',
    ];

    public function __construct(
        private readonly Client $client
    ) {
    }

    public function getName(): string
    {
        return 'creditsafe_get_credit_report';
    }

    public function getDescription(): string
    {
        return 'Order the Creditsafe credit report of one company by its connect_id from '
            . 'creditsafe_search_company: credit rating and risk, recommended credit limit, company status, '
            . 'payment behaviour (days beyond terms) and the latest key financials. A report can use up '
            . 'Creditsafe credits, so only call this for a company the user has confirmed.';
    }

    /**
     * @return array<string, mixed>
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'connect_id' => [
                    'type' => 'string',
                    'description' => 'The connect_id of the company, from creditsafe_search_company',
                ],
            ],
            'required' => ['connect_id'],
        ];
    }

    /**
     * Separate from search: an admin who may look companies up need not be allowed to spend credits.
     *
     * @param array<string, mixed> $input
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'MagoAssistant_Creditsafe::report';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function isReadOnlyAction(array $input): bool
    {
        return true;
    }

    /**
     * Name, address and VAT number are masked for the same reason as in creditsafe_search_company: for
     * a sole trader they identify a person. Directors and shareholders are not returned at all.
     *
     * @return array<string, array<int, string>>
     */
    public function getFieldClassification(string $action = ''): array
    {
        $public = [PiiClass::PUBLIC];

        return [
            'connect_id' => $public,
            'report_date' => $public,
            'name' => [PiiClass::TOKENISE, 'name'],
            'address' => [PiiClass::TOKENISE, 'address'],
            'vat_number' => [PiiClass::TOKENISE, 'vat'],
            'reg_number' => $public,
            'country' => $public,
            'status' => $public,
            'status_description' => $public,
            'is_active' => $public,
            'legal_form' => $public,
            'registration_date' => $public,
            'main_activity' => $public,
            'rating' => $public,
            'rating_description' => $public,
            'risk' => $public,
            'score' => $public,
            'score_min' => $public,
            'score_max' => $public,
            'score_description' => $public,
            'credit_limit' => $public,
            'currency' => $public,
            'previous_rating' => $public,
            'previous_rating_description' => $public,
            'rating_changed_on' => $public,
            'days_beyond_terms' => $public,
            'industry_days_beyond_terms' => $public,
            'payment_trend' => $public,
            'year_end' => $public,
            'revenue' => $public,
            'operating_profit' => $public,
            'profit_after_tax' => $public,
            'total_assets' => $public,
            'total_liabilities' => $public,
            'shareholders_equity' => $public,
            'working_capital' => $public,
            'missing_sections' => $public,
        ];
    }

    public function getInstructions(): string
    {
        return 'Answer in the language the user wrote their questions in. A message that is only a picked option, '
            . 'such as a company name with its status and connect_id, does not change that language: keep the '
            . 'language of the user\'s earlier messages. Write everything in that language: the row and column '
            . 'labels, and the values too, such as the status, the risk in the badge, the payment behaviour and '
            . 'Creditsafe\'s rating description, which you translate. Lay the report out like this. When '
            . 'is_active is false, or the status is bankrupt, dissolved or in liquidation, open with a callout '
            . 'widget, tone danger, that warns about it. Then a record widget titled with the company\'s name '
            . 'token as it came back, its badge the risk as "🟢 <low risk>" with tone ok, "🟠 <medium risk>" with '
            . 'tone warn, "🔴 <high risk>" with tone danger or "<not rated>", the part in angle brackets written '
            . 'in the language of your answer, and rows for the status, the rating letter with score and '
            . 'description, the recommended credit limit with its currency, the payment behaviour when present '
            . '(days beyond terms, with the industry figure when present) and the report date. Then the key '
            . 'figures as a table widget with exactly three columns, the figure, the latest year end and the year '
            . 'before (the dates as column labels), and one row per figure, at most five: revenue, operating '
            . 'profit, profit after tax, shareholders\' equity and working capital, leaving out the ones '
            . 'Creditsafe did not return. End with one short sentence that presents the credit advice as '
            . 'Creditsafe\'s recommendation, not as a decision of your own. For a question about a credit limit, '
            . 'compare the requested amount with Creditsafe\'s recommended limit and, when available, the '
            . 'customer\'s order history from the order tools. When missing_sections is not empty, say which '
            . 'parts were not available.';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function execute(array $params): array
    {
        $connectId = Params::string($params, 'connect_id');
        if ($connectId === '' || preg_match('/^[A-Za-z0-9 _.-]{1,60}$/', $connectId) !== 1) {
            return ['error' => 'creditsafe_get_credit_report needs the connect_id of a company from '
                . 'creditsafe_search_company'];
        }

        try {
            $response = $this->client->get('/companies/' . rawurlencode($connectId), ['language' => 'en']);
        } catch (CreditsafeException $e) {
            return ['error' => $e->getMessage()];
        }

        $report = $response['report'] ?? null;
        if (!is_array($report)) {
            return ['error' => 'Creditsafe returned no report for this company'];
        }

        return [
            'connect_id' => $connectId,
            'report_date' => Values::date($response['dateOfOrder'] ?? ''),
            'company' => $this->company($report),
            'credit_rating' => $this->creditRating($report),
            'payment_behaviour' => $this->paymentBehaviour($report['paymentData'] ?? null),
            'financials' => $this->financials($report['financialStatements'] ?? null),
            'missing_sections' => array_values(array_filter(
                array_map([Values::class, 'text'], (array)($response['failedSections'] ?? []))
            )),
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function company(array $report): array
    {
        $summary = (array)($report['companySummary'] ?? []);
        $basic = (array)($report['companyIdentification']['basicInformation'] ?? []);
        $status = (array)($summary['companyStatus'] ?? $basic['companyStatus'] ?? []);
        // The spec types the status as a string in one place and as an object in another
        $statusValue = is_array($status['status'] ?? null)
            ? ($status['status']['description'] ?? $status['status']['status'] ?? '')
            : ($status['status'] ?? '');
        $isActive = $status['isActive'] ?? null;

        return [
            'name' => Values::text($summary['businessName'] ?? $basic['businessName'] ?? ''),
            'address' => Values::text($basic['contactAddress']['simpleValue'] ?? ''),
            'reg_number' => Values::text(
                $summary['companyRegistrationNumber'] ?? $basic['companyRegistrationNumber'] ?? ''
            ),
            'vat_number' => Values::text($basic['vatRegistrationNumber'] ?? ''),
            'country' => Values::text($summary['country'] ?? $basic['country'] ?? ''),
            'status' => Values::text($statusValue),
            'status_description' => Values::text($status['description'] ?? ''),
            'is_active' => is_bool($isActive) ? $isActive : strcasecmp(Values::text($statusValue), 'active') === 0,
            'legal_form' => Values::text($basic['legalForm']['description'] ?? ''),
            'registration_date' => Values::date($basic['companyRegistrationDate'] ?? ''),
            'main_activity' => Values::text($summary['mainActivity']['description'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function creditRating(array $report): array
    {
        $score = (array)($report['creditScore'] ?? []);
        $current = (array)($score['currentCreditRating'] ?? $report['companySummary']['creditRating'] ?? []);
        $previous = (array)($score['previousCreditRating'] ?? []);
        $rating = strtoupper(Values::text($current['commonValue'] ?? ''));

        return [
            'rating' => $rating,
            'rating_description' => Values::text($current['commonDescription'] ?? ''),
            'risk' => self::RISK_BY_RATING[$rating] ?? 'not rated',
            'score' => Values::text($current['providerValue']['value'] ?? ''),
            'score_min' => Values::text($current['providerValue']['minValue'] ?? ''),
            'score_max' => Values::text($current['providerValue']['maxValue'] ?? ''),
            'score_description' => Values::text($current['providerDescription'] ?? ''),
            'credit_limit' => Values::number($current['creditLimit']['value'] ?? null),
            'currency' => Values::text($current['creditLimit']['currency'] ?? ''),
            'previous_rating' => strtoupper(Values::text($previous['commonValue'] ?? '')),
            'previous_rating_description' => Values::text($previous['commonDescription'] ?? ''),
            'rating_changed_on' => Values::date($score['latestRatingChangeDate'] ?? ''),
        ];
    }

    /**
     * Days beyond terms is a number in most countries, a string in some and an object holding both the
     * company's and the industry's figure in others.
     *
     * @return array<string, mixed>
     */
    private function paymentBehaviour(mixed $paymentData): array
    {
        if (!is_array($paymentData)) {
            return [];
        }

        $dbt = $paymentData['dbt'] ?? null;

        return array_filter([
            'days_beyond_terms' => Values::number(is_array($dbt) ? ($dbt['dbt'] ?? null) : $dbt),
            'industry_days_beyond_terms' => Values::number(
                is_array($dbt) ? ($dbt['industryDBT'] ?? null) : ($paymentData['industryDBT'] ?? null)
            ),
            'payment_trend' => Values::text($paymentData['paymentTrend'] ?? ''),
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function financials(mixed $statements): array
    {
        if (!is_array($statements)) {
            return [];
        }

        $statements = array_filter($statements, 'is_array');
        usort(
            $statements,
            static fn (array $a, array $b) => strcmp(
                Values::date($b['yearEndDate'] ?? ''),
                Values::date($a['yearEndDate'] ?? '')
            )
        );

        return array_map(static fn (array $statement) => [
            'year_end' => Values::date($statement['yearEndDate'] ?? ''),
            'currency' => Values::text($statement['currency'] ?? ''),
            'revenue' => Values::number($statement['profitAndLoss']['revenue'] ?? null),
            'operating_profit' => Values::number($statement['profitAndLoss']['operatingProfit'] ?? null),
            'profit_after_tax' => Values::number($statement['profitAndLoss']['profitAfterTax'] ?? null),
            'total_assets' => Values::number($statement['balanceSheet']['totalAssets'] ?? null),
            'total_liabilities' => Values::number($statement['balanceSheet']['totalLiabilities'] ?? null),
            'shareholders_equity' => Values::number($statement['balanceSheet']['totalShareholdersEquity'] ?? null),
            'working_capital' => Values::number($statement['otherFinancials']['workingCapital'] ?? null),
        ], array_slice($statements, 0, self::FINANCIAL_YEARS));
    }
}
