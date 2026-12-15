<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Service\Tool;

use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\Tool\CreditReport;
use MagoAssistant\Creditsafe\Service\Tool\SearchCompany;
use MagoAssistant\Creditsafe\Service\Tool\SearchCriteria;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use Magento\Framework\Locale\ResolverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AvailabilityTest extends TestCase
{
    /**
     * @param class-string<AvailabilityAwareToolInterface> $tool
     */
    #[DataProvider('tools')]
    public function testToolFollowsTheEnabledSetting(string $tool): void
    {
        foreach ([true, false] as $enabled) {
            $config = $this->createStub(Config::class);
            $config->method('isEnabled')->willReturn($enabled);

            // The report also takes the locale; the other tools ignore the extra argument
            $instance = new $tool(
                $this->createStub(Client::class),
                $config,
                $this->createStub(ResolverInterface::class)
            );

            self::assertSame($enabled, $instance->isAvailable());
        }
    }

    /**
     * @return array<string, array{0: class-string<AvailabilityAwareToolInterface>}>
     */
    public static function tools(): array
    {
        return [
            'search' => [SearchCompany::class],
            'criteria' => [SearchCriteria::class],
            'report' => [CreditReport::class],
        ];
    }
}
