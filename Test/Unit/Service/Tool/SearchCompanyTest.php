<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Service\Tool;

use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use MagoAssistant\Creditsafe\Service\Tool\SearchCompany;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchCompanyTest extends TestCase
{
    private const RESPONSE = [
        'correlationId' => 'abc',
        'totalSize' => 3,
        'companies' => [
            [
                'id' => 'NL-X-123456780000',
                'country' => 'NL',
                'regNo' => '12345678',
                'safeNo' => 'NL00000001',
                'name' => 'Acme  B.V.',
                'vatNo' => ['NL123456789B01'],
                'address' => ['simpleValue' => 'Main Street 1, 1234 AB Amsterdam', 'city' => 'Amsterdam'],
                'status' => 'Active',
                'statusDescription' => 'Active',
                'type' => 'Ltd',
                'officeType' => 'HeadOffice',
                'dateOfLatestAccounts' => '2025-12-31T00:00:00Z',
                'phoneNumbers' => ['0201234567'],
            ],
        ],
    ];

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, string>}>
     */
    public static function criteriaProvider(): array
    {
        return [
            'the registration number wins' => [
                ['reg_number' => '12345678', 'vat_number' => 'NL1', 'name' => 'Acme'],
                ['regNo' => '12345678'],
            ],
            'then the VAT number, tidied' => [
                ['vat_number' => 'nl 1234.567 89b01', 'name' => 'Acme'],
                ['vatNo' => 'NL123456789B01'],
            ],
            'then the name with the postcode' => [
                ['reg_number' => '', 'name' => 'Acme', 'postcode' => '1234 AB'],
                ['name' => 'Acme', 'postCode' => '1234 AB'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $expected
     */
    #[DataProvider('criteriaProvider')]
    public function testItSendsTheFieldsOfOneCriteriaSetOnly(array $params, array $expected): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('get')
            ->with('/companies', ['countries' => 'NL', ...$expected, 'page' => 1, 'pageSize' => 10])
            ->willReturn(['totalSize' => 0, 'companies' => []]);

        (new SearchCompany($client, $this->config()))->execute(['country' => 'nl', ...$params]);
    }

    public function testItReturnsTheMatchesCompactly(): void
    {
        $result = $this->tool(self::RESPONSE)->execute(['country' => 'NL', 'reg_number' => '12345678']);

        self::assertSame(3, $result['total']);
        self::assertSame('1 of 3', $result['shown']);
        self::assertSame([
            'connect_id' => 'NL-X-123456780000',
            'name' => 'Acme B.V.',
            'address' => 'Main Street 1, 1234 AB Amsterdam',
            'reg_number' => '12345678',
            'vat_number' => 'NL123456789B01',
            'status' => 'Active',
            'status_description' => 'Active',
            'type' => 'Ltd',
            'office_type' => 'HeadOffice',
            'date_of_latest_accounts' => '2025-12-31',
        ], $result['companies'][0]);
    }

    public function testEveryReturnedFieldIsClassified(): void
    {
        $tool = $this->tool(self::RESPONSE);
        $filter = new PrivacyFilter(
            $this->createStub(ConversationVault::class),
            $this->createStub(PiiHeuristic::class)
        );

        self::assertSame([], $filter->findUndeclaredPaths(
            $tool->getFieldClassification(),
            $tool->execute(['country' => 'NL', 'name' => 'Acme'])
        ));
    }

    public function testOnlyTheCountryAndTheNumberOfMatchesReachTheModelUnmasked(): void
    {
        $public = array_keys(array_filter(
            (new SearchCompany($this->createStub(Client::class), $this->config()))->getFieldClassification(),
            static fn (array $rule) => $rule[0] !== PiiClass::TOKENISE
        ));

        self::assertSame(['country', 'total', 'shown'], $public);
    }

    public function testThePageSizeIsFixedWhateverTheModelAsks(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('get')
            ->with('/companies', self::callback(fn (array $query) => $query['pageSize'] === 10))
            ->willReturn([]);
        $tool = new SearchCompany($client, $this->config());

        self::assertArrayNotHasKey('limit', $tool->getParameterSchema()['properties']);
        $tool->execute(['country' => 'NL', 'name' => 'Acme', 'limit' => 1]);
    }

    public function testMissingArgumentsAreAnErrorWithoutARequest(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('get');
        $tool = new SearchCompany($client, $this->config());

        self::assertArrayHasKey('error', $tool->execute(['name' => 'Acme']));
        self::assertArrayHasKey('error', $tool->execute(['country' => 'Netherlands', 'name' => 'Acme']));
        self::assertArrayHasKey('error', $tool->execute(['country' => 'NL', 'postcode' => '1234 AB']));
    }

    public function testAnApiFailureIsReturnedAsAnError(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('get')->willThrowException(new CreditsafeException('Could not reach Creditsafe'));

        self::assertSame(
            ['error' => 'Could not reach Creditsafe'],
            (new SearchCompany($client, $this->config()))->execute(['country' => 'NL', 'name' => 'Acme'])
        );
    }

    /**
     * @param array<string, mixed> $response
     */
    private function tool(array $response): SearchCompany
    {
        $client = $this->createStub(Client::class);
        $client->method('get')->willReturn($response);

        return new SearchCompany($client, $this->config());
    }

    private function config(): Config
    {
        return $this->createStub(Config::class);
    }
}
