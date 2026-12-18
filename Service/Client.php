<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Creditsafe\Model\Config;

/**
 * Talks to the Creditsafe Connect API. Every failure leaves as a CreditsafeException whose message
 * the model may read.
 *
 * Authentication is the delicate part. A token lasts an hour, and /authenticate allows only five
 * invalid attempts per two minutes before it locks the account out for a while. So the token is
 * cached (encrypted) and reused until shortly before it expires, and a rejected login is remembered
 * for two minutes, so a chat that keeps asking does not use up the remaining attempts. Whatever
 * the password, a username gets only a few rejected logins in that window, so trying passwords with
 * the Test connection button cannot lock the account either.
 */
class Client
{
    private const TIMEOUT_SECONDS = 20;

    /** A token is valid for an hour; it is renewed five minutes early so it never expires mid-call */
    private const TOKEN_CACHE_LIFETIME = 3300;

    /** As long as Creditsafe's own window for invalid login attempts */
    private const AUTH_FAILURE_CACHE_LIFETIME = 120;

    /** Rejected logins per username in that window: below Creditsafe's five, so the account stays usable */
    private const MAX_REJECTED_LOGINS = 3;

    private const CACHE_PREFIX = 'mago_creditsafe_';

    /** Creditsafe sends no Retry-After, so a 429 is retried after 1 and then 2 times this delay */
    private const MAX_RETRIES = 2;

    public function __construct(
        private readonly Config $config,
        private readonly CurlFactory $curlFactory,
        private readonly CacheInterface $cache,
        private readonly EncryptorInterface $encryptor,
        private readonly Json $json,
        private readonly int $retryDelayMs = 1000
    ) {
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     * @throws CreditsafeException
     */
    public function get(string $path, array $query = []): array
    {
        if (!$this->config->isConfigured()) {
            throw new CreditsafeException(
                'Creditsafe is not configured: an administrator has to enter the username and password under '
                . 'Stores > Configuration > Mago Assistant > Creditsafe'
            );
        }

        $url = $this->config->getBaseUrl() . $path . ($query === [] ? '' : '?' . http_build_query($query));

        [$status, $body] = $this->send($url, $this->token());
        if ($status === 401) {
            // The cached token expired early or was revoked: log in once more, never in a loop
            $this->cache->remove($this->savedAccountKey('token'));
            [$status, $body] = $this->send($url, $this->token());
        }

        if ($status !== 200) {
            throw $this->failure($status, $body);
        }

        return $this->decode($body);
    }

    /**
     * @throws CreditsafeException
     */
    private function token(): string
    {
        $cached = $this->cache->load($this->savedAccountKey('token'));
        if (is_string($cached) && $cached !== '') {
            $token = $this->encryptor->decrypt($cached);
            if ($token !== '') {
                return $token;
            }
        }

        if ($this->cache->load($this->savedAccountKey('auth_failed'))) {
            throw $this->rejectedLogin();
        }

        $token = $this->login(
            $this->config->getBaseUrl(),
            $this->config->getUsername(),
            $this->config->getPassword()
        );
        if ($token === null) {
            $this->cache->save('1', $this->savedAccountKey('auth_failed'), [], self::AUTH_FAILURE_CACHE_LIFETIME);
            throw $this->rejectedLogin();
        }

        $this->cache->save(
            $this->encryptor->encrypt($token),
            $this->savedAccountKey('token'),
            [],
            self::TOKEN_CACHE_LIFETIME
        );

        return $token;
    }

    /**
     * Logs in with an account that may not be saved yet, for the Test connection button, and tells
     * whether that account may order credit reports. Nothing is cached: the next chat logs in with
     * the saved settings as usual.
     *
     * @throws CreditsafeException
     */
    public function checkAccount(string $environment, string $username, string $password): bool
    {
        $baseUrl = $this->config->getBaseUrlFor($environment);
        $token = $this->login($baseUrl, $username, $password);
        if ($token === null) {
            throw new CreditsafeException('Creditsafe rejected the username or password');
        }

        [$status, $body] = $this->send($baseUrl . '/access', $token);
        if ($status !== 200) {
            throw $this->failure($status, $body);
        }

        // An account can have monitoring only: then searching works, but every report is refused
        return !empty($this->decode($body)['countryAccess']['creditsafeConnectOnlineReports']);
    }

    /**
     * @return string|null The token, or null when Creditsafe rejected the username or password
     * @throws CreditsafeException
     */
    private function login(string $baseUrl, string $username, string $password): ?string
    {
        $rejectedKey = $this->cacheKey('rejected_logins', $baseUrl, $username);
        $rejected = (int)$this->cache->load($rejectedKey);
        if ($rejected >= self::MAX_REJECTED_LOGINS) {
            throw new CreditsafeException(
                'Creditsafe rejected this username too often. Wait two minutes before trying again, '
                . 'so Creditsafe does not lock the account'
            );
        }

        // The password never follows a redirect: it goes to the login URL itself or nowhere
        [$status, $body] = $this->request(function (Curl $curl) use ($baseUrl, $username, $password) {
            $curl->addHeader('Content-Type', 'application/json');
            $curl->post($baseUrl . '/authenticate', (string)$this->json->serialize([
                'username' => $username,
                'password' => $password,
            ]));
        }, false);

        if ($status === 400 || $status === 401) {
            $this->cache->save((string)($rejected + 1), $rejectedKey, [], self::AUTH_FAILURE_CACHE_LIFETIME);

            return null;
        }

        if ($status !== 200) {
            throw $this->failure($status, $body);
        }

        $token = $this->decode($body)['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new CreditsafeException('Creditsafe returned something unreadable when logging in');
        }

        return $token;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function send(string $url, string $token): array
    {
        return $this->request(function (Curl $curl) use ($url, $token) {
            $curl->addHeader('Authorization', 'Bearer ' . $token);
            $curl->addHeader('Accept', 'application/json');
            $curl->get($url);
        });
    }

    /**
     * One call over HTTPS only, retried on a 429 with an increasing delay.
     *
     * @param callable(Curl): void $call
     * @return array{0: int, 1: string}
     * @throws CreditsafeException
     */
    private function request(callable $call, bool $followRedirects = true): array
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                // A fresh client per call: a shared one carries headers from whoever used it before
                $curl = $this->curlFactory->create();
                $curl->setTimeout(self::TIMEOUT_SECONDS);
                $curl->setOptions([
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    // A report over 10 MB answers with a redirect to a download link
                    CURLOPT_FOLLOWLOCATION => $followRedirects,
                    CURLOPT_MAXREDIRS => 3,
                ]);
                $call($curl);
                $status = $curl->getStatus();
                $body = $curl->getBody();
            } catch (\Throwable) {
                // The transport's own text stays out: it can contain the full URL with the search terms
                throw new CreditsafeException('Could not reach Creditsafe');
            }

            if ($status !== 429 || $attempt >= self::MAX_RETRIES) {
                return [$status, $body];
            }

            usleep($this->retryDelayMs * 1000 * (2 ** $attempt));
        }
    }

    private function failure(int $status, string $body): CreditsafeException
    {
        $message = match (true) {
            $status === 400 => 'Creditsafe refused the request' . $this->codeSuffix($body)
                . '. The search fields may not be allowed for this country: check them with creditsafe_search_criteria',
            $status === 401 => 'Creditsafe did not accept the login token',
            $status === 403 => 'The Creditsafe account has no access to this country or report, or no credits left'
                . $this->codeSuffix($body),
            $status === 404 => 'Creditsafe has no such company or report' . $this->codeSuffix($body),
            $status === 429 => 'Creditsafe is limiting the number of requests: try again in a few minutes',
            $status >= 500 => 'Creditsafe is not available right now (HTTP ' . $status . ')',
            default => 'Creditsafe answered with HTTP ' . $status,
        };

        return new CreditsafeException($message, $status);
    }

    private function rejectedLogin(): CreditsafeException
    {
        return new CreditsafeException(
            'Creditsafe rejected the username or password. An administrator has to check them under '
            . 'Stores > Configuration > Mago Assistant > Creditsafe'
        );
    }

    /**
     * Only a code such as ReportUnavailableOnline crosses to the model, never Creditsafe's own text.
     */
    private function codeSuffix(string $body): string
    {
        try {
            $decoded = $this->json->unserialize($body);
        } catch (\InvalidArgumentException) {
            return '';
        }

        $code = is_array($decoded) ? ($decoded['messages'][0]['code'] ?? null) : null;

        return is_string($code) && preg_match('/^[A-Za-z]{1,40}$/', $code) === 1 ? ' (' . $code . ')' : '';
    }

    /**
     * @return array<string, mixed>
     * @throws CreditsafeException
     */
    private function decode(string $body): array
    {
        try {
            $decoded = $this->json->unserialize($body);
        } catch (\InvalidArgumentException) {
            $decoded = null;
        }

        if (!is_array($decoded)) {
            throw new CreditsafeException('Creditsafe returned something unreadable');
        }

        return $decoded;
    }

    /**
     * Tied to the environment and the saved credentials, so a changed password or a switch to live
     * never reuses the old token or the old rejection.
     */
    private function savedAccountKey(string $name): string
    {
        return $this->cacheKey(
            $name,
            $this->config->getBaseUrl(),
            $this->config->getUsername(),
            $this->config->getPassword()
        );
    }

    /**
     * Hashed with the store's encryption key: the cache holds no plain hash of the password that
     * could be checked against a list of common passwords.
     */
    private function cacheKey(string $name, string ...$parts): string
    {
        return self::CACHE_PREFIX . $name . '_' . $this->encryptor->hash(implode("\0", $parts));
    }
}
