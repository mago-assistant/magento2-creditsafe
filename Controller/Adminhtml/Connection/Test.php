<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;

/**
 * The Test connection button: logs in with the values in the form, which need not be saved yet.
 */
class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Creditsafe::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly Client $client,
        private readonly Config $config
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $request = $this->getRequest();
        $username = trim((string)$request->getParam('username'));
        $password = (string)$request->getParam('password');
        // An obscure field that was not touched still holds its mask: test the saved password then
        if (preg_match('/^\*+$/', $password) === 1) {
            $password = $this->config->getPassword();
        }

        if ($username === '' || $password === '') {
            return $this->answer(false, (string)__('Enter a username and password first.'));
        }

        try {
            $reports = $this->client->checkAccount((string)$request->getParam('environment'), $username, $password);
        } catch (CreditsafeException $e) {
            return $this->answer(false, $e->getMessage());
        }

        return $this->answer(true, (string)($reports
            ? __('Connected. This account can order credit reports.')
            : __('Connected, but this account cannot order credit reports: ask Creditsafe to add online reports.')));
    }

    private function answer(bool $success, string $message): Json
    {
        return $this->jsonFactory->create()->setData(['success' => $success, 'message' => $message]);
    }
}
