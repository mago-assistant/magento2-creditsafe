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
 * Which search fields Creditsafe accepts for a country. Each country allows a few fixed combinations,
 * and a search mixing two of them is refused, so the model can look them up after such a refusal.
 */
class SearchCriteria implements AvailabilityAwareToolInterface
{
    /** The search fields creditsafe_search_company offers, by Creditsafe's own name */
    private const TOOL_FIELDS = ['regNo' => 'reg_number', 'vatNo' => 'vat_number', 'name' => 'name',
        'postCode' => 'postcode'];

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
        return 'creditsafe_search_criteria';
    }

    public function getDescription(): string
    {
        return 'List which combinations of search fields Creditsafe accepts for companies in one country. '
            . 'Only needed when creditsafe_search_company was refused for its search fields.';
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
                    'description' => 'ISO 3166 alpha-2 country code, e.g. "NL"',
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
     * @return array<string, array<int, string>>
     */
    public function getFieldClassification(string $action = ''): array
    {
        return [
            'country' => [PiiClass::PUBLIC],
            'required' => [PiiClass::PUBLIC],
            'optional' => [PiiClass::PUBLIC],
        ];
    }

    public function getInstructions(): string
    {
        return 'Each entry under combinations is one set of fields that may be searched together. Retry '
            . 'creditsafe_search_company with the fields of one combination only.';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function execute(array $params): array
    {
        $country = Params::country($params);
        if ($country === '') {
            return ['error' => 'creditsafe_search_criteria needs a two-letter country code, e.g. NL'];
        }

        try {
            $response = $this->client->get('/companies/searchcriteria', ['countries' => $country]);
        } catch (CreditsafeException $e) {
            return ['error' => $e->getMessage()];
        }

        $combinations = [];
        foreach ((array)($response['criteriaSets'] ?? []) as $set) {
            $combination = $this->combination(is_array($set) ? $set : []);
            if ($combination['required'] !== [] || $combination['optional'] !== []) {
                $combinations[] = $combination;
            }
        }

        return ['country' => $country, 'combinations' => $combinations];
    }

    /**
     * One criteria set, reduced to the fields this add-on can send, under the names its search tool uses
     *
     * @param array<array-key, mixed> $set
     * @return array{required: string[], optional: string[]}
     */
    private function combination(array $set): array
    {
        $combination = ['required' => [], 'optional' => []];
        foreach (self::TOOL_FIELDS as $field => $toolField) {
            $rules = $set[$field] ?? $set['address'][$field] ?? null;
            if (!is_array($rules)) {
                continue;
            }

            $combination[($rules['required'] ?? false) === true ? 'required' : 'optional'][] = $toolField;
        }

        return $combination;
    }
}
