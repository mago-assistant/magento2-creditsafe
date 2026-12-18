<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Service\Tool;

use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use MagoAssistant\Creditsafe\Service\Tool\CreditReport;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use Magento\Framework\Locale\ResolverInterface;
use PHPUnit\Framework\TestCase;

class CreditReportTest extends TestCase
{
    /**
     * Shaped after the example in Creditsafe's Credit and Risk OpenAPI spec, cut down
     *
     * @return array<string, mixed>
     */
    private static function response(): array
    {
        return [
            'correlationId' => 'abc',
            'failedSections' => ['groupStructure'],
            'companyId' => 'NL-X-123456780000',
            'dateOfOrder' => '2026-11-27T10:15:00.000Z',
            'language' => 'en',
            'report' => [
                'companySummary' => [
                    'businessName' => 'Acme B.V.',
                    'country' => 'NL',
                    'companyRegistrationNumber' => '12345678',
                    'mainActivity' => ['code' => '4690', 'description' => 'Non-specialised wholesale trade'],
                    'companyStatus' => ['status' => 'Active', 'description' => 'Active', 'isActive' => true],
                ],
                'companyIdentification' => [
                    'basicInformation' => [
                        'vatRegistrationNumber' => 'NL123456789B01',
                        'companyRegistrationDate' => '2004-03-01T00:00:00Z',
                        'legalForm' => ['description' => 'Private limited company'],
                        'contactAddress' => ['simpleValue' => 'Main Street 1, 1234 AB Amsterdam'],
                    ],
                ],
                'creditScore' => [
                    'currentCreditRating' => [
                        'commonValue' => 'B',
                        'commonDescription' => 'Low Risk',
                        'creditLimit' => ['currency' => 'EUR', 'value' => '25000'],
                        'providerValue' => ['maxValue' => '100', 'minValue' => '1', 'value' => '71'],
                        'providerDescription' => 'Low risk',
                    ],
                    'previousCreditRating' => ['commonValue' => 'C', 'commonDescription' => 'Moderate Risk'],
                    'latestRatingChangeDate' => '2026-06-01T00:00:00Z',
                ],
                'directors' => [
                    'currentDirectors' => [['name' => 'J. Jansen', 'dateOfBirth' => '1970-01-01']],
                ],
                'paymentData' => ['dbt' => ['dbt' => 4, 'industryDBT' => 9], 'paymentTrend' => 'Stable'],
                'financialStatements' => [
                    [
                        'yearEndDate' => '2024-12-31T00:00:00Z',
                        'currency' => 'EUR',
                        'profitAndLoss' => ['revenue' => 1000000],
                    ],
                    [
                        'yearEndDate' => '2025-12-31T00:00:00Z',
                        'currency' => 'EUR',
                        'profitAndLoss' => [
                            'revenue' => 1200000.5,
                            'operatingProfit' => 90000,
                            'profitAfterTax' => 60000,
                        ],
                        'balanceSheet' => [
                            'totalAssets' => 800000,
                            'totalLiabilities' => 500000,
                            'totalShareholdersEquity' => 300000,
                        ],
                        'otherFinancials' => ['workingCapital' => 120000],
                    ],
                    ['yearEndDate' => '2023-12-31T00:00:00Z', 'currency' => 'EUR'],
                ],
            ],
        ];
    }

    public function testItReturnsWhatACreditDecisionNeeds(): void
    {
        $result = $this->tool(self::response())->execute(['connect_id' => 'NL-X-123456780000']);

        self::assertSame('Nov 27, 2026', $result['report_date']);
        self::assertSame('Acme B.V.', $result['company']['name']);
        self::assertArrayNotHasKey('is_active', $result['company']);
        self::assertSame('Mar 1, 2004', $result['company']['registration_date']);
        self::assertSame([
            'rating' => 'B',
            'rating_description' => 'Low Risk',
            'risk' => 'low',
            'score' => '71',
            'score_min' => '1',
            'score_max' => '100',
            'score_description' => 'Low risk',
            'credit_limit' => '€25,000',
            'previous_rating' => 'C',
            'previous_rating_description' => 'Moderate Risk',
            'rating_changed_on' => 'Jun 1, 2026',
        ], $result['credit_rating']);
        self::assertSame(
            ['days_beyond_terms' => 4, 'industry_days_beyond_terms' => 9, 'payment_trend' => 'Stable'],
            $result['payment_behaviour']
        );
        self::assertSame(['Dec 31, 2025', 'Dec 31, 2024'], array_column($result['financials'], 'year_end'));
        self::assertSame('€1,200,000', $result['financials'][0]['revenue']);
        self::assertSame(['groupStructure'], $result['missing_sections']);
    }

    public function testDirectorsStayOut(): void
    {
        $result = $this->tool(self::response())->execute(['connect_id' => 'NL-X-123456780000']);

        self::assertStringNotContainsString('Jansen', (string)json_encode($result));
    }

    public function testEveryReturnedFieldIsClassified(): void
    {
        $tool = $this->tool(self::response());
        $filter = new PrivacyFilter(
            $this->createStub(ConversationVault::class),
            $this->createStub(PiiHeuristic::class)
        );

        self::assertSame([], $filter->findUndeclaredPaths(
            $tool->getFieldClassification(),
            $tool->execute(['connect_id' => 'NL-X-123456780000'])
        ));
    }

    public function testOnlyTheRiskBandReachesTheModelUnmasked(): void
    {
        $public = array_keys(array_filter(
            $this->tool(self::response())->getFieldClassification(),
            static fn (array $rule) => $rule[0] !== PiiClass::TOKENISE
        ));

        self::assertSame(['risk', 'type', 'lang'], $public);
    }

    public function testTheWidgetIsReadyToCopy(): void
    {
        $widget = $this->tool(self::response())->execute(['connect_id' => 'NL-X-123456780000'])['widget'];

        self::assertSame('creditsafeReport', $widget['type']);
        self::assertSame('low', $widget['risk']);
        self::assertSame('Acme B.V.', $widget['name']);
        self::assertSame('€25,000', $widget['credit_limit']);
        self::assertSame(4, $widget['days_beyond_terms']);
        self::assertSame(['Dec 31, 2025', 'Dec 31, 2024'], array_column($widget['years'], 'year_end'));
        self::assertSame('€1,200,000', $widget['years'][0]['revenue']);
    }

    public function testTheWidgetLeavesOutWhatCreditsafeDoesNotHave(): void
    {
        $response = self::response();
        unset($response['report']['paymentData'], $response['report']['financialStatements']);

        $widget = $this->tool($response)->execute(['connect_id' => 'NL-X-1'])['widget'];

        self::assertArrayNotHasKey('days_beyond_terms', $widget);
        self::assertSame([], $widget['years']);
    }

    public function testAnInactiveCompanyIsMarkedSo(): void
    {
        $response = self::response();
        $response['report']['companySummary']['companyStatus'] = ['status' => ['description' => 'Bankrupt']];

        $result = $this->tool($response)->execute(['connect_id' => 'NL-X-1']);

        self::assertSame('Bankrupt', $result['company']['status']);
        self::assertSame('inactive', $result['credit_rating']['risk']);
        self::assertSame('inactive', $result['widget']['risk']);
    }

    public function testACompanyWithoutAStatusIsNotCalledInactive(): void
    {
        $response = self::response();
        unset($response['report']['companySummary']['companyStatus']);
        unset($response['report']['companyIdentification']['basicInformation']['companyStatus']);

        $result = $this->tool($response)->execute(['connect_id' => 'NL-X-1']);

        self::assertSame('', $result['company']['status']);
        self::assertNotSame('inactive', $result['widget']['risk']);
    }

    public function testOrderingAReportAsksForConfirmationBecauseItSpendsCredits(): void
    {
        $tool = new CreditReport($this->createStub(Client::class), $this->config(), $this->locale());

        self::assertFalse($tool->isReadOnly());
        self::assertFalse($tool->isReadOnlyAction(['connect_id' => 'NL-X-1']));
    }

    public function testADaysBeyondTermsNumberIsReadToo(): void
    {
        $response = self::response();
        $response['report']['paymentData'] = ['dbt' => '12'];

        self::assertSame(
            ['days_beyond_terms' => 12],
            $this->tool($response)->execute(['connect_id' => 'NL-X-1'])['payment_behaviour']
        );
    }

    public function testTheConnectIdIsEncodedInThePath(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('get')
            ->with('/companies/US-X-US%201234', ['language' => 'en'])
            ->willReturn(self::response());

        (new CreditReport($client, $this->config(), $this->locale()))->execute(['connect_id' => 'US-X-US 1234']);
    }

    public function testAnUnusableConnectIdIsRefusedWithoutARequest(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('get');

        $tool = new CreditReport($client, $this->config(), $this->locale());

        foreach (['../authenticate', '..', 'NL..1', '.NL-X-1', 'NL-X-1-', str_repeat('A', 61)] as $connectId) {
            self::assertArrayHasKey('error', $tool->execute(['connect_id' => $connectId]), $connectId);
        }
        self::assertArrayHasKey('error', $tool->execute([]));
    }

    public function testATokenWithoutItsStartIsExplainedWithoutARequest(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('get');

        $tool = new CreditReport($client, $this->config(), $this->locale());
        $error = $tool->execute(['connect_id' => 'creditsafeid_1'])['error'];

        self::assertStringContainsString('mago:// directly in front of creditsafeid_1', $error);
    }

    public function testAnApiFailureIsReturnedAsAnError(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('get')
            ->willThrowException(new CreditsafeException('Creditsafe has no such company or report'));

        self::assertSame(
            ['error' => 'Creditsafe has no such company or report'],
            (new CreditReport($client, $this->config(), $this->locale()))->execute(['connect_id' => 'NL-X-1'])
        );
    }

    private function locale(): ResolverInterface
    {
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('en_US');

        return $locale;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function tool(array $response): CreditReport
    {
        $client = $this->createStub(Client::class);
        $client->method('get')->willReturn($response);

        return new CreditReport($client, $this->config(), $this->locale());
    }

    private function config(): Config
    {
        return $this->createStub(Config::class);
    }
}
