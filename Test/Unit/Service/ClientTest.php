<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Test\Unit\Service;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Creditsafe\Model\Config;
use MagoAssistant\Creditsafe\Service\Client;
use MagoAssistant\Creditsafe\Service\CreditsafeException;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    /** @var array<string, string> */
    private array $cache = [];

    /** @var array<int, array{0: string, 1: string, 2: int, 3: string}> method, url, status, body */
    private array $calls = [];

    /** @var array<int, array{0: int, 1: string}> */
    private array $responses = [];

    private bool $configured = true;

    public function testItLogsInOnceAndReusesTheCachedToken(): void
    {
        $this->responses = [[200, '{"token":"jwt-1"}'], [200, '{"totalSize":0}'], [200, '{"totalSize":1}']];
        $client = $this->client();

        self::assertSame(['totalSize' => 0], $client->get('/companies', ['countries' => 'NL', 'regNo' => '123']));
        self::assertSame(['totalSize' => 1], $client->get('/companies', ['countries' => 'NL', 'regNo' => '456']));

        self::assertSame(['POST', 'GET', 'GET'], array_column($this->calls, 0));
        self::assertStringEndsWith('/authenticate', $this->calls[0][1]);
        self::assertSame(
            'https://connect.sandbox.creditsafe.com/v1/companies?countries=NL&regNo=456',
            $this->calls[2][1]
        );
        self::assertContains('enc(jwt-1)', $this->cache, 'the token is cached encrypted');
    }

    public function testItLogsInAgainOnceWhenTheTokenIsRejected(): void
    {
        $this->responses = [[200, '{"token":"old"}'], [401, '{"error":"Invalid token."}'],
            [200, '{"token":"new"}'], [200, '{"ok":true}']];

        self::assertSame(['ok' => true], $this->client()->get('/companies/NL-X-1'));
        self::assertSame(['POST', 'GET', 'POST', 'GET'], array_column($this->calls, 0));
    }

    public function testARejectedLoginIsRememberedSoTheAccountIsNotLockedOut(): void
    {
        $this->responses = [[401, '{"message":"Invalid credentials"}']];
        $client = $this->client();

        foreach ([1, 2] as $attempt) {
            try {
                $client->get('/companies');
                self::fail('expected a rejected login');
            } catch (CreditsafeException $e) {
                self::assertStringContainsString('rejected the username or password', $e->getMessage());
            }
        }

        self::assertCount(1, $this->calls, 'the second call does not try to log in again');
    }

    public function testATooManyRequestsAnswerIsRetried(): void
    {
        $this->responses = [[200, '{"token":"jwt"}'], [429, ''], [429, ''], [200, '{"ok":true}']];

        self::assertSame(['ok' => true], $this->client()->get('/companies'));
        self::assertCount(4, $this->calls);
    }

    public function testItGivesUpAfterTheRetries(): void
    {
        $this->responses = [[200, '{"token":"jwt"}'], [429, ''], [429, ''], [429, '']];

        $this->expectExceptionMessage('limiting the number of requests');
        $this->client()->get('/companies');
    }

    public function testAnErrorCarriesCreditsafesCodeButNeverItsText(): void
    {
        $this->responses = [[200, '{"token":"jwt"}'],
            [404, '{"messages":[{"type":"Error","code":"ReportUnavailableOnline","text":"Acme B.V. 12345678"}]}']];

        try {
            $this->client()->get('/companies/NL-X-1');
            self::fail('expected an error');
        } catch (CreditsafeException $e) {
            self::assertSame(404, $e->getCode());
            self::assertStringContainsString('(ReportUnavailableOnline)', $e->getMessage());
            self::assertStringNotContainsString('Acme', $e->getMessage());
        }
    }

    public function testNoAccountMeansNoRequest(): void
    {
        $this->configured = false;

        try {
            $this->client()->get('/companies');
            self::fail('expected an error');
        } catch (CreditsafeException $e) {
            self::assertStringContainsString('not configured', $e->getMessage());
        }

        self::assertSame([], $this->calls);
    }

    public function testAnUnreachableApiIsAnErrorWithoutTheUrl(): void
    {
        $this->responses = [[0, 'throw']];

        $this->expectExceptionMessage('Could not reach Creditsafe');
        $this->client()->get('/companies', ['name' => 'Acme']);
    }

    public function testCheckAccountTellsWhetherTheAccountMayOrderReports(): void
    {
        $this->responses = [
            [200, '{"token":"jwt"}'],
            [200, '{"countryAccess":{"creditsafeConnectOnlineReports":[{"countryCode":"NL","paid":150}]}}'],
            [200, '{"token":"jwt"}'],
            [200, '{"countryAccess":{"creditsafeConnectMonitoring":[{"name":"Domestic Monitoring"}]}}'],
        ];
        $client = $this->client();

        self::assertTrue($client->checkAccount('live', 'form-user', 'form-secret'));
        self::assertFalse($client->checkAccount('live', 'form-user', 'form-secret'));

        self::assertSame('https://connect.creditsafe.com/v1/authenticate', $this->calls[0][1]);
        self::assertSame('https://connect.creditsafe.com/v1/access', $this->calls[1][1]);
        self::assertSame([], $this->cache, 'a test with unsaved values leaves no token behind');
    }

    public function testCheckAccountReportsARejectedLoginWithoutLockingTheSavedAccount(): void
    {
        $this->responses = [[401, '{"message":"Invalid credentials"}']];

        try {
            $this->client()->checkAccount('sandbox', 'form-user', 'wrong');
            self::fail('A rejected login must throw');
        } catch (CreditsafeException $e) {
            self::assertSame('Creditsafe rejected the username or password', $e->getMessage());
        }

        self::assertSame([], $this->cache, 'the saved account is not marked as rejected');
    }

    private function client(): Client
    {
        $config = $this->createStub(Config::class);
        $config->method('isConfigured')->willReturnCallback(fn () => $this->configured);
        $config->method('getUsername')->willReturn('user');
        $config->method('getPassword')->willReturn('secret');
        $config->method('getBaseUrl')->willReturn('https://connect.sandbox.creditsafe.com/v1');
        $config->method('getBaseUrlFor')->willReturnCallback(fn (string $environment) => $environment === 'live'
            ? 'https://connect.creditsafe.com/v1'
            : 'https://connect.sandbox.creditsafe.com/v1');

        $curlFactory = $this->createStub(CurlFactory::class);
        $curlFactory->method('create')->willReturnCallback(fn () => $this->curl());

        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $key) => $this->cache[$key] ?? false);
        $cache->method('save')->willReturnCallback(function (string $value, string $key) {
            $this->cache[$key] = $value;

            return true;
        });
        $cache->method('remove')->willReturnCallback(function (string $key) {
            unset($this->cache[$key]);

            return true;
        });

        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(fn (string $value) => 'enc(' . $value . ')');
        $encryptor->method('decrypt')->willReturnCallback(
            fn (string $value) => (string)preg_replace('/^enc\((.*)\)$/', '$1', $value)
        );

        return new Client($config, $curlFactory, $cache, $encryptor, new Json(), 0);
    }

    private function curl(): Curl
    {
        $curl = $this->createStub(Curl::class);
        $state = ['status' => 0, 'body' => ''];
        $answer = function (string $method, string $url) use (&$state) {
            [$status, $body] = array_shift($this->responses) ?? [500, ''];
            if ($body === 'throw') {
                throw new \Exception('Could not resolve host for ' . $url);
            }
            $this->calls[] = [$method, $url, $status, $body];
            $state = ['status' => $status, 'body' => $body];
        };
        $curl->method('post')->willReturnCallback(fn (string $url) => $answer('POST', $url));
        $curl->method('get')->willReturnCallback(fn (string $url) => $answer('GET', $url));
        $curl->method('getStatus')->willReturnCallback(function () use (&$state) {
            return $state['status'];
        });
        $curl->method('getBody')->willReturnCallback(function () use (&$state) {
            return $state['body'];
        });

        return $curl;
    }
}
