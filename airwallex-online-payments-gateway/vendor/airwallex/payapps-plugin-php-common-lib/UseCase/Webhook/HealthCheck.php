<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\UseCase\Webhook;

use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\RequestException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\UnauthorizedException;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Webhook\Retrieve;
use Airwallex\PayappsPlugin\CommonLibrary\Logger\FileLogger;
use Throwable;

class HealthCheck
{
    const STATUS_CONFIGURED = 'configured';
    const STATUS_UNCONFIGURED = 'unconfigured';
    const STATUS_FORBIDDEN = 'forbidden';
    const STATUS_UNKNOWN = 'unknown';
    const STATUS_CACHE_KEY_PREFIX = 'webhook_status_';
    const STATUS_CACHE_TTL = 1800;
    const TRANSIENT_CACHE_TTL = 120;

    /**
     * @var Provisioner
     */
    private $provisioner;

    /**
     * @param Provisioner|null $provisioner
     */
    public function __construct($provisioner = null)
    {
        $this->provisioner = $provisioner instanceof Provisioner ? $provisioner : new Provisioner();
    }

    public static function normalizeEnvironment(string $env): string
    {
        return AbstractApi::normalizeEnv($env);
    }

    public static function registrationKey(string $env, string $accountId, string $url): string
    {
        return 'airwallex_webhook_' . hash('sha256', CacheManager::encodeKeyParts([self::normalizeEnvironment($env), $accountId, $url]));
    }

    public static function dismissFingerprint(
        string $env,
        string $accountId,
        string $clientId,
        string $apiKey,
        string $webhookSecret
    ): string {
        return hash(
            'sha256',
            CacheManager::encodeKeyParts([self::normalizeEnvironment($env), $accountId, $clientId, $apiKey, trim($webhookSecret)])
        );
    }

    public function statusCacheKey(string $env, string $url, string $secret): string
    {
        $normalized = $this->provisioner->normalizeUrl($url);
        $urlScope = $normalized !== '' ? $normalized : trim($url);
        return self::STATUS_CACHE_KEY_PREFIX . hash('sha256', CacheManager::encodeKeyParts([self::normalizeEnvironment($env), $urlScope, trim($secret)]));
    }

    public function markConfigured(string $env, string $url, string $secret)
    {
        $effectiveSecret = trim($secret);
        if ($effectiveSecret === '') {
            return;
        }
        CacheManager::getInstance()->set(
            CacheManager::scopedKey($this->statusCacheKey($env, $url, $effectiveSecret)),
            self::STATUS_CONFIGURED,
            self::STATUS_CACHE_TTL
        );
    }

    public function markForbidden(string $env, string $url, string $secret = '')
    {
        CacheManager::getInstance()->set(
            CacheManager::scopedKey($this->statusCacheKey($env, $url, trim($secret))),
            self::STATUS_FORBIDDEN,
            self::STATUS_CACHE_TTL
        );
    }

    public function clearStatusCache(string $env, string $url, string $secret = '')
    {
        CacheManager::getInstance()->remove(
            CacheManager::scopedKey($this->statusCacheKey($env, $url, trim($secret)))
        );
    }

    public function hasCachedFailure(string $env, string $url, string $secret): bool
    {
        $effectiveSecret = trim($secret);
        if ($effectiveSecret === '') {
            return false;
        }
        return CacheManager::getInstance()->get(CacheManager::scopedKey($this->statusCacheKey($env, $url, $effectiveSecret))) === self::STATUS_UNCONFIGURED;
    }

    /**
     * Check webhook health with CacheManager caching.
     *
     * @param string $env
     * @param string $url
     * @param string $localSecret
     * @param bool $skipRemoteWhenSecretPresent True for OAuth / connection-flow accounts whose secret is provisioned out-of-band.
     * @return string One of STATUS_CONFIGURED, STATUS_UNCONFIGURED, STATUS_FORBIDDEN, STATUS_UNKNOWN.
     */
    public function getStatus(
        string $env,
        string $url,
        string $localSecret,
        bool $skipRemoteWhenSecretPresent = false
    ): string {
        $trimmedSecret = trim($localSecret);
        if ($trimmedSecret === '') {
            if (!$skipRemoteWhenSecretPresent) {
                $cached = CacheManager::getInstance()->get(CacheManager::scopedKey($this->statusCacheKey($env, $url, '')));
                if ($cached === self::STATUS_FORBIDDEN) {
                    return self::STATUS_FORBIDDEN;
                }
            }
            return self::STATUS_UNCONFIGURED;
        }
        if ($skipRemoteWhenSecretPresent) {
            return self::STATUS_CONFIGURED;
        }
        $targetUrl = $this->provisioner->normalizeUrl($url);
        if ($targetUrl === '') {
            return self::STATUS_UNCONFIGURED;
        }

        $cache = CacheManager::getInstance();
        $cacheKey = CacheManager::scopedKey($this->statusCacheKey($env, $url, $trimmedSecret));
        $cached = $cache->get($cacheKey);
        if (in_array($cached, [self::STATUS_CONFIGURED, self::STATUS_UNCONFIGURED, self::STATUS_FORBIDDEN, self::STATUS_UNKNOWN], true)) {
            return $cached;
        }

        $status = $this->verify($targetUrl, $trimmedSecret);
        $ttl = $status === self::STATUS_UNKNOWN ? self::TRANSIENT_CACHE_TTL : self::STATUS_CACHE_TTL;
        $cache->set($cacheKey, $status, $ttl);

        return $status;
    }

    /**
     * Perform an uncached remote verification against Airwallex's webhook list/retrieve APIs.
     *
     * @param string $url
     * @param string $localSecret
     * @return string One of STATUS_CONFIGURED, STATUS_UNCONFIGURED, STATUS_FORBIDDEN, STATUS_UNKNOWN.
     */
    public function verify(string $url, string $localSecret): string
    {
        $trimmedSecret = trim($localSecret);
        $targetUrl = $this->provisioner->normalizeUrl($url);
        if ($trimmedSecret === '' || $targetUrl === '') {
            return self::STATUS_UNCONFIGURED;
        }

        $transientError = false;
        try {
            foreach ($this->provisioner->listByUrl($targetUrl) as $item) {
                if (!$this->provisioner->isCompatible($item, $targetUrl)) {
                    continue;
                }
                $remoteSecret = trim($item->getSecret());
                if ($remoteSecret === '') {
                    try {
                        $retrieved = (new Retrieve())->setWebhookId($item->getId())->send();
                    } catch (Throwable $e) {
                        if (Provisioner::isPermissionException($e)) {
                            throw $e;
                        }
                        if (self::isTransientException($e)) {
                            $transientError = true;
                        }
                        continue;
                    }
                    if (!$this->provisioner->isCompatible($retrieved, $targetUrl)) {
                        continue;
                    }
                    $remoteSecret = trim($retrieved->getSecret());
                }
                if ($remoteSecret !== '' && hash_equals($trimmedSecret, $remoteSecret)) {
                    return self::STATUS_CONFIGURED;
                }
            }
            return $transientError ? self::STATUS_UNKNOWN : self::STATUS_UNCONFIGURED;
        } catch (Throwable $e) {
            if (Provisioner::isPermissionException($e)) {
                FileLogger::warning('Could not verify remote webhook configuration: API key lacks webhook permissions.');
                return self::STATUS_FORBIDDEN;
            }
            FileLogger::warning('Could not verify remote webhook configuration.');
            return self::isTransientException($e) ? self::STATUS_UNKNOWN : self::STATUS_UNCONFIGURED;
        }
    }

    private static function isTransientException(Throwable $e): bool
    {
        if (Provisioner::isPermissionException($e) || $e instanceof UnauthorizedException) {
            return false;
        }
        if ($e instanceof RequestException) {
            return in_array((int) $e->getCode(), [408, 429], true);
        }
        return !in_array($e->getMessage(), ['Incomplete webhook list.', 'Invalid webhook list response.'], true);
    }
}
