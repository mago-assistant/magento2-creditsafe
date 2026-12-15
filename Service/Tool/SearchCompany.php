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

/**
 * Finds companies in Creditsafe, so the right one can be confirmed before a report is ordered.
 */
class SearchCompany implements AvailabilityAwareToolInterface
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 25;

    public function __construct(
        private readonly Client $client,
        private readonly Config $config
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
        return 'creditsafe_search_company';
    }

    /**
     * Searching costs no credits, ordering a report can, which is why this tool always comes first.
     */
    public function getDescription(): string
    {
        return 'Search Creditsafe for a company in one country by registration number (e.g. a Dutch KvK '
            . 'number), VAT number or name. Returns each match\'s connect_id, name, address, registration '
            . 'number and status. Use this before creditsafe_get_credit_report, which needs the connect_id. '
            . 'For an existing customer, first read the company name and VAT number with the customer or '
            . 'order tools. Pass the registration number when known, otherwise the VAT number, otherwise '
            . 'the name, with the postcode to narrow it down.';
    }

    /**
     * @return array<string, mixed>
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'country' => [
                    'type' => 'string',
                    'description' => 'ISO 3166 alpha-2 country code of the company, e.g. "NL"',
                ],
                'reg_number' => [
                    'type' => 'string',
                    'description' => 'Company registration number, e.g. the KvK number in the Netherlands',
                ],
                'vat_number' => [
                    'type' => 'string',
                    'description' => 'VAT number, e.g. "NL123456789B01"',
                ],
                'name' => [
                    'type' => 'string',
                    'description' => 'Company name',
                ],
                'postcode' => [
                    'type' => 'string',
                    'description' => 'Postcode, only together with name',
                ],
                'limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum number of matches, 1 to ' . self::MAX_LIMIT
                        . ' (default ' . self::DEFAULT_LIMIT . ')',
                ],
            ],
            'required' => ['country'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'MagoAssistant_Creditsafe::search';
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
     * Every value Creditsafe returns is masked, not only the name, address and VAT number that can
     * identify a sole trader: the results are Creditsafe's data and stay between Creditsafe, the store
     * and the administrator. The panel shows the real values. Only the number of matches crosses, so
     * the model can suggest a narrower search, next to the country the search asked for.
     *
     * @return array<string, array<int, string>>
     */
    public function getFieldClassification(string $action = ''): array
    {
        $tokenTypes = [
            'connect_id' => 'connectid',
            'name' => 'name',
            'address' => 'address',
            'reg_number' => 'regnumber',
            'vat_number' => 'vat',
            'status' => 'status',
            'status_description' => 'status',
            'type' => 'companytype',
            'office_type' => 'officetype',
            'date_of_latest_accounts' => 'date',
        ];

        return ['country' => [PiiClass::PUBLIC], 'total' => [PiiClass::PUBLIC]]
            + array_map(static fn (string $type) => [PiiClass::TOKENISE, $type], $tokenTypes);
    }

    public function getInstructions(): string
    {
        return 'Let the user pick the company before you order a credit report: a report can use up Creditsafe '
            . 'credits. Write in the language of the user\'s question. Every value of a match reaches you as a '
            . 'token (mago://type_N); the panel shows the administrator the real value, so put each token in your '
            . 'answer exactly as it came back and never guess what it stands for. With more than one match, ask '
            . 'which of these companies they want the credit report for, followed by a choices widget with one '
            . 'option per match, instead of a list. Make each label a short request for that company\'s credit '
            . 'report, shaped like "<credit report for> mago://name_1 (mago://status_1) · mago://connectid_1" '
            . 'with that match\'s own tokens, the part in angle brackets written in the language of your answer '
            . 'and starting with a capital letter. Let "other" refine the search. A click sends the label as the '
            . 'user\'s next message: that is how the connect_id reaches you, since by then you no longer see this '
            . 'tool result, and its wording keeps the conversation in the user\'s language. Never swap the tokens '
            . 'of two matches. With one match, show its name, registration number, address, status and '
            . 'connect_id, and ask whether to order its report. The registration number is not a connect_id, and '
            . 'never ask the user to type either. When total is larger than the number of companies shown, say so '
            . 'and suggest a more specific search. When nothing is found, say that Creditsafe found no match, not '
            . 'that the company does not exist.';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function execute(array $params): array
    {
        $country = Params::country($params);
        if ($country === '') {
            return ['error' => 'creditsafe_search_company needs a two-letter country code, e.g. NL'];
        }

        $query = $this->criteria($params);
        if ($query === []) {
            return ['error' => 'creditsafe_search_company needs a reg_number, vat_number or name'];
        }

        $limit = (int)($params['limit'] ?? self::DEFAULT_LIMIT);
        $limit = $limit < 1 ? self::DEFAULT_LIMIT : min($limit, self::MAX_LIMIT);

        try {
            $response = $this->client->get(
                '/companies',
                ['countries' => $country, ...$query, 'page' => 1, 'pageSize' => $limit]
            );
        } catch (CreditsafeException $e) {
            return ['error' => $e->getMessage()];
        }

        $companies = [];
        foreach ((array)($response['companies'] ?? []) as $company) {
            if (is_array($company) && is_string($company['id'] ?? null)) {
                $companies[] = $this->company($company);
            }
        }

        return [
            'country' => $country,
            'total' => (int)($response['totalSize'] ?? count($companies)),
            'companies' => $companies,
        ];
    }

    /**
     * The fields of one criteria set only: Creditsafe refuses a search that mixes two, and the model
     * tends to fill in every field it knows. The registration number identifies a company on its own,
     * so it wins, then the VAT number, then the name with the postcode.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function criteria(array $params): array
    {
        $regNumber = Params::string($params, 'reg_number');
        if ($regNumber !== '') {
            return ['regNo' => $regNumber];
        }

        $vatNumber = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', Params::string($params, 'vat_number')));
        if ($vatNumber !== '') {
            return ['vatNo' => $vatNumber];
        }

        $name = Params::string($params, 'name');
        if ($name === '') {
            return [];
        }

        $postcode = Params::string($params, 'postcode');

        return $postcode === '' ? ['name' => $name] : ['name' => $name, 'postCode' => $postcode];
    }

    /**
     * @param array<string, mixed> $company
     * @return array<string, mixed>
     */
    private function company(array $company): array
    {
        $vatNumber = $company['vatNo'] ?? '';

        return [
            'connect_id' => $company['id'],
            'name' => Values::text($company['name'] ?? ''),
            'address' => Values::text($company['address']['simpleValue'] ?? ''),
            'reg_number' => Values::text($company['regNo'] ?? ''),
            // A few countries return a list of VAT numbers
            'vat_number' => Values::text(is_array($vatNumber) ? ($vatNumber[0] ?? '') : $vatNumber),
            'status' => Values::text($company['status'] ?? ''),
            'status_description' => Values::text($company['statusDescription'] ?? ''),
            'type' => Values::text($company['type'] ?? ''),
            'office_type' => Values::text($company['officeType'] ?? ''),
            'date_of_latest_accounts' => Values::date($company['dateOfLatestAccounts'] ?? null),
        ];
    }
}
