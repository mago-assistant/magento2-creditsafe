<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * The Creditsafe account the add-on talks to. Read at default scope: the assistant runs in the admin,
 * where there is no website to choose credentials for.
 */
class Config
{
    public const ENVIRONMENT_SANDBOX = 'sandbox';
    public const ENVIRONMENT_LIVE = 'live';

    private const XML_PATH_ENABLED = 'mago/creditsafe/enabled';
    private const XML_PATH_ENVIRONMENT = 'mago/creditsafe/environment';
    private const XML_PATH_USERNAME = 'mago/creditsafe/username';
    private const XML_PATH_PASSWORD = 'mago/creditsafe/password';

    private const BASE_URLS = [
        self::ENVIRONMENT_SANDBOX => 'https://connect.sandbox.creditsafe.com/v1',
        self::ENVIRONMENT_LIVE => 'https://connect.creditsafe.com/v1',
    ];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Off by default: ordering a report can use up credits, so the tools only appear once switched on.
     */
    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    public function isConfigured(): bool
    {
        return $this->getUsername() !== '' && $this->getPassword() !== '';
    }

    public function getUsername(): string
    {
        return trim((string)$this->scopeConfig->getValue(self::XML_PATH_USERNAME));
    }

    /**
     * Already decrypted: the backend_model on the field in config.xml makes the config loader do that.
     */
    public function getPassword(): string
    {
        return (string)$this->scopeConfig->getValue(self::XML_PATH_PASSWORD);
    }

    /**
     * An unknown stored value falls back to the sandbox, which can never use up live credits.
     */
    public function getBaseUrl(): string
    {
        return $this->getBaseUrlFor((string)$this->scopeConfig->getValue(self::XML_PATH_ENVIRONMENT));
    }

    public function getBaseUrlFor(string $environment): string
    {
        return self::BASE_URLS[$environment] ?? self::BASE_URLS[self::ENVIRONMENT_SANDBOX];
    }
}
