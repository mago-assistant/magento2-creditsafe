<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Service\Tool;

use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\Tool\SearchCriteria;
use PHPUnit\Framework\TestCase;

class SearchCriteriaTest extends TestCase
{
    public function testItListsTheCombinationsUnderTheSearchToolsFieldNames(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('get')
            ->with('/companies/searchcriteria', ['countries' => 'NL'])
            ->willReturn([
                'countries' => ['NL'],
                'criteriaSets' => [
                    ['regNo' => ['required' => true, 'minLength' => 8]],
                    ['name' => ['required' => true], 'address' => ['postCode' => ['required' => false]]],
                    ['phoneNo' => ['required' => true]],
                ],
            ]);

        self::assertSame([
            'country' => 'NL',
            'combinations' => [
                ['required' => ['reg_number'], 'optional' => []],
                ['required' => ['name'], 'optional' => ['postcode']],
            ],
        ], (new SearchCriteria($client, $this->createStub(Config::class)))->execute(['country' => 'nl']));
    }
}
