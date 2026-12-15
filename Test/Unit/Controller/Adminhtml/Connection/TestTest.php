<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Controller\Adminhtml\Connection;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use MagoAssistant\Creditsafe\Controller\Adminhtml\Connection\Test;
use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use PHPUnit\Framework\TestCase;

class TestTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $answer = [];

    public function testAnUntouchedPasswordFieldTestsTheSavedPassword(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('checkAccount')
            ->with('live', 'user', 'saved-secret')
            ->willReturn(true);

        $this->controller(['environment' => 'live', 'username' => ' user ', 'password' => '******'], $client)
            ->execute();

        self::assertTrue($this->answer['success']);
    }

    public function testATypedPasswordIsTestedAsTyped(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('checkAccount')
            ->with('sandbox', 'user', 'new-secret')
            ->willReturn(false);

        $this->controller(['environment' => 'sandbox', 'username' => 'user', 'password' => 'new-secret'], $client)
            ->execute();

        self::assertTrue($this->answer['success']);
        self::assertStringContainsString('cannot order credit reports', (string)$this->answer['message']);
    }

    public function testAFailureIsShownWithoutCallingCreditsafeWhenTheUsernameIsMissing(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('checkAccount');

        $this->controller(['environment' => 'sandbox', 'username' => '', 'password' => 'x'], $client)->execute();

        self::assertFalse($this->answer['success']);
    }

    public function testACreditsafeErrorIsShown(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('checkAccount')
            ->willThrowException(new CreditsafeException('Creditsafe rejected the username or password'));

        $this->controller(['environment' => 'sandbox', 'username' => 'user', 'password' => 'x'], $client)->execute();

        self::assertSame(
            ['success' => false, 'message' => 'Creditsafe rejected the username or password'],
            $this->answer
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function controller(array $params, Client $client): Test
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(fn (string $key) => $params[$key] ?? null);

        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);

        $json = $this->createStub(Json::class);
        $json->method('setData')->willReturnCallback(function (array $data) use ($json) {
            $this->answer = $data;

            return $json;
        });
        $jsonFactory = $this->createStub(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        $config = $this->createStub(Config::class);
        $config->method('getPassword')->willReturn('saved-secret');

        return new Test($context, $jsonFactory, $client, $config);
    }
}
