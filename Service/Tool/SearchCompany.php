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
     * A company name and address are public record for a limited company, but for a sole trader they
     * are a person's name and home address, and the VAT number identifies that person too. Creditsafe
     * returns both kinds, so these are masked: the panel shows the administrator the real values.
     *
     * @return array<string, array<int, string>>
     */
    public function getFieldClassification(string $action = ''): array
    {
        return [
            'country' => [PiiClass::PUBLIC],
            'total' => [PiiClass::PUBLIC],
            'connect_id' => [PiiClass::PUBLIC],
            'name' => [PiiClass::TOKENISE, 'name'],
            'address' => [PiiClass::TOKENISE, 'address'],
            'reg_number' => [PiiClass::PUBLIC],
            'vat_number' => [PiiClass::TOKENISE, 'vat'],
            'status' => [PiiClass::PUBLIC],
            'status_description' => [PiiClass::PUBLIC],
            'type' => [PiiClass::PUBLIC],
            'office_type' => [PiiClass::PUBLIC],
            'date_of_latest_accounts' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Show the matches with name, registration number, address, status and connect_id, and let the '
            . 'user confirm which company is meant. Name, address and VAT number come back as tokens like '
            . 'mago://name_1: the panel shows the admin the real value, so write each match\'s own token as it '
            . 'came back, also in a list item\'s title. Never replace it with the search term or another '
            . 'match\'s name: several matches can share part of a name, and the admin must see which is which. '
            . 'Only order a credit report after that confirmation. Always write the connect_id in your reply, '
            . 'also for a single match; in a list put it in each item\'s meta, for example "Reg. '
            . 'no 342888930000 · Active · NL-X-342888930000". After the user confirms you no longer see this '
            . 'tool result, and the registration number is not a connect_id. End by asking which company the '
            . 'user means, for example "Which of these companies do you want the credit report for?". Never '
            . 'ask the user to type a registration number or connect_id: pointing at a company in the list, by '
            . 'name or position, is enough. A report can use up Creditsafe credits. '
            . 'When total is larger than the number of companies shown, say so and suggest a more specific '
            . 'search. When nothing is found, say that Creditsafe found no match, not that the company does not '
            . 'exist. Mention a status other than active.';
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
