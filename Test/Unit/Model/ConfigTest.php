<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use MagoAssistant\Creditsafe\Model\Config;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    /**
     * The config loader decrypts the password because config.xml declares the Encrypted backend model;
     * decrypting it a second time turns it into binary garbage that cannot be sent as JSON.
     */
    public function testPasswordIsReturnedAsLoaded(): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['mago/creditsafe/username', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, ' user '],
            ['mago/creditsafe/password', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, 'plain-secret'],
        ]);

        $config = new Config($scopeConfig);

        $this->assertSame('user', $config->getUsername());
        $this->assertSame('plain-secret', $config->getPassword());
        $this->assertTrue($config->isConfigured());
    }

    public function testEnabledFollowsTheFlag(): void
    {
        foreach ([true, false] as $flag) {
            $scopeConfig = $this->createStub(ScopeConfigInterface::class);
            $scopeConfig->method('isSetFlag')->willReturnMap([
                ['mago/creditsafe/enabled', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, $flag],
            ]);

            self::assertSame($flag, (new Config($scopeConfig))->isEnabled());
        }
    }
}
