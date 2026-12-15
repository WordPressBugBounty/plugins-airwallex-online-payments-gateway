<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Cache;

use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init;
use RuntimeException;

class CacheManager
{
    /**
     * @var CacheInterface|null
     */
    private static $cache = null;

    private function __construct()
    {
    }

    /**
     * @param CacheInterface $cache
     */
    public static function setInstance(CacheInterface $cache)
    {
        self::$cache = $cache;
    }

    /**
     * @return CacheInterface
     *
     * @throws RuntimeException
     */
    public static function getInstance()
    {
        if (self::$cache === null) {
            throw new RuntimeException('Cache not initialized');
        }
        return self::$cache;
    }

    public static function scopedKey(string $key): string
    {
        $init = Init::getInstance();
        return self::scopedKeyFor(
            $key,
            (string) $init->get('env', ''),
            (string) $init->get('client_id', ''),
            (string) $init->get('api_key', '')
        );
    }

    public static function scopedKeyFor(string $key, string $env, string $clientId, string $apiKey): string
    {
        $scopePrefix = substr(hash('sha256', self::encodeKeyParts([$env, $clientId, $apiKey])), 0, 16);
        $safeKey = strlen($key) > 32 ? 'h_' . substr(hash('sha256', $key), 0, 32) : $key;
        return $scopePrefix . '_' . $safeKey;
    }

    public static function encodeKeyParts(array $parts): string
    {
        $encoded = json_encode($parts);
        if ($encoded !== false) {
            return $encoded;
        }
        return implode('|', array_map(function ($part) {
            $str = is_bool($part) ? ($part ? 'true' : 'false') : (string) $part;
            return strlen($str) . ':' . $str;
        }, $parts));
    }
}
