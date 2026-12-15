<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service\Tool;

use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use Magento\Framework\Locale\ResolverInterface;

/**
 * Orders a company's credit report and hands the model the part a credit decision needs: rating,
 * recommended limit, status, payment behaviour and the latest key figures. The full report runs to
 * hundreds of fields, directors and shareholders among them, which stay out.
 */
class CreditReport implements AvailabilityAwareToolInterface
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
        private readonly Client $client,
        private readonly Config $config,
        private readonly ResolverInterface $localeResolver
    ) {
    }

    /**
     * Switched off under Stores > Configuration > Mago Assistant > Creditsafe: the tool disappears
     */
    public function isAvailable(): bool
    {
        return $this->config->isEnabled();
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
     * Every value Creditsafe returns is masked, not only what identifies a person: the report itself is
     * Creditsafe's data and stays between Creditsafe, the store and the administrator. The model lays
     * the report out with tokens and the panel shows the real values. Only the risk band crosses, so
     * the badge can get its colour and an inactive company its warning. Directors and shareholders
     * are not returned at all.
     *
     * @return array<string, array<int, string>>
     */
    public function getFieldClassification(string $action = ''): array
    {
        $tokenTypes = [
            'connect_id' => 'connectid',
            'report_date' => 'date',
            'name' => 'name',
            'address' => 'address',
            'vat_number' => 'vat',
            'reg_number' => 'regnumber',
            'country' => 'country',
            'status' => 'status',
            'status_description' => 'status',
            'legal_form' => 'legalform',
            'registration_date' => 'date',
            'main_activity' => 'activity',
            'rating' => 'rating',
            'rating_description' => 'rating',
            'score' => 'score',
            'score_min' => 'score',
            'score_max' => 'score',
            'score_description' => 'score',
            'credit_limit' => 'amount',
            'previous_rating' => 'rating',
            'previous_rating_description' => 'rating',
            'rating_changed_on' => 'date',
            'days_beyond_terms' => 'days',
            'industry_days_beyond_terms' => 'days',
            'payment_trend' => 'trend',
            'year_end' => 'date',
            'revenue' => 'amount',
            'operating_profit' => 'amount',
            'profit_after_tax' => 'amount',
            'total_assets' => 'amount',
            'total_liabilities' => 'amount',
            'shareholders_equity' => 'amount',
            'working_capital' => 'amount',
            'missing_sections' => 'section',
        ];

        return ['risk' => [PiiClass::PUBLIC]]
            + array_map(static fn (string $type) => [PiiClass::TOKENISE, $type], $tokenTypes);
    }

    public function getInstructions(): string
    {
        return 'Answer in the language the user wrote their questions in. A message that is only a picked option, '
            . 'such as a company with its status and connect_id, does not change that language: keep the language '
            . 'of the user\'s earlier messages. Every value in this report reaches you as a token '
            . '(mago://type_N), except risk; the panel shows the administrator the real value. Put each token in '
            . 'your answer exactly as it came back, and never guess, round, translate or calculate with what it '
            . 'stands for. Write your own words and the labels in the user\'s language. Lay the report out like '
            . 'this. When risk is inactive, open with a callout widget, tone danger, that warns that Creditsafe '
            . 'reports the company as no longer active, with its status token. Then a record widget titled with '
            . 'the company\'s name token, its badge the risk as "🟢 <low risk>" with tone ok, "🟠 <medium risk>" '
            . 'with tone warn, "🔴 <high risk>" with tone danger, "🔴 <not active>" with tone danger or "<not '
            . 'rated>" without a tone, the part in angle brackets written in the language of your answer, and '
            . 'rows for the status, the rating with the score and the rating description, the recommended credit '
            . 'limit, the payment behaviour when present (days beyond terms, with the industry figure when '
            . 'present) and the report date. Then the key figures as a table widget with exactly three columns, '
            . 'the figure, the latest year end and the year before (their tokens as column labels), and one row '
            . 'per figure, at most five: revenue, operating profit, profit after tax, shareholders\' equity and '
            . 'working capital, leaving out the ones that are empty. End with one short sentence that presents '
            . 'the credit limit as Creditsafe\'s recommendation, not as a decision of your own. For a question '
            . 'about a credit limit, you cannot compare amounts you only see as tokens: show Creditsafe\'s '
            . 'recommended limit next to the requested amount and, when available, the customer\'s order history '
            . 'from the order tools, and leave the judgement to the user. When missing_sections is not empty, say '
            . 'which parts were not available.';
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

        $company = $this->company($report);
        $creditRating = $this->creditRating($report);
        // The model sees the risk band only, so an inactive company has to show there to be warned about
        if (!$company['is_active']) {
            $creditRating['risk'] = 'inactive';
        }
        unset($company['is_active']);

        return [
            'connect_id' => $connectId,
            'report_date' => $this->date(Values::date($response['dateOfOrder'] ?? '')),
            'company' => $company,
            'credit_rating' => $creditRating,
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
            'registration_date' => $this->date(Values::date($basic['companyRegistrationDate'] ?? '')),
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
            'credit_limit' => $this->amount(
                Values::number($current['creditLimit']['value'] ?? null),
                Values::text($current['creditLimit']['currency'] ?? '')
            ),
            'previous_rating' => strtoupper(Values::text($previous['commonValue'] ?? '')),
            'previous_rating_description' => Values::text($previous['commonDescription'] ?? ''),
            'rating_changed_on' => $this->date(Values::date($score['latestRatingChangeDate'] ?? '')),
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

        return array_map(function (array $statement): array {
            $currency = Values::text($statement['currency'] ?? '');
            $amount = fn (mixed $value) => $this->amount(Values::number($value), $currency);

            return [
                'year_end' => $this->date(Values::date($statement['yearEndDate'] ?? '')),
                'revenue' => $amount($statement['profitAndLoss']['revenue'] ?? null),
                'operating_profit' => $amount($statement['profitAndLoss']['operatingProfit'] ?? null),
                'profit_after_tax' => $amount($statement['profitAndLoss']['profitAfterTax'] ?? null),
                'total_assets' => $amount($statement['balanceSheet']['totalAssets'] ?? null),
                'total_liabilities' => $amount($statement['balanceSheet']['totalLiabilities'] ?? null),
                'shareholders_equity' => $amount($statement['balanceSheet']['totalShareholdersEquity'] ?? null),
                'working_capital' => $amount($statement['otherFinancials']['workingCapital'] ?? null),
            ];
        }, array_slice($statements, 0, self::FINANCIAL_YEARS));
    }

    /**
     * An amount as the administrator reads it, e.g. "€ 25.000" for nl_NL: the model only sees a token,
     * so it can no longer format the number itself.
     */
    private function amount(int|float|null $value, string $currency): string
    {
        if ($value === null) {
            return '';
        }

        $locale = $this->localeResolver->getLocale();
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return (string)(new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->format($value);
        }

        $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 0);

        return (string)$formatter->formatCurrency($value, $currency);
    }

    /**
     * An ISO date as the administrator reads it, e.g. "31 dec 2025" for nl_NL
     */
    private function date(string $isoDate): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, new \DateTimeZone('UTC'));
        if ($date === false) {
            return $isoDate;
        }

        $formatter = new \IntlDateFormatter(
            $this->localeResolver->getLocale(),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::NONE,
            'UTC'
        );

        return (string)$formatter->format($date) ?: $isoDate;
    }
}
