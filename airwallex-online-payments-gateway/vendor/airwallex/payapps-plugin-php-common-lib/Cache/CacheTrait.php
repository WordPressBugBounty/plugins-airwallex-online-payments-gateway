<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Cache;

use Airwallex\PayappsPlugin\CommonLibrary\Struct\AbstractBase;

trait CacheTrait
{
    public function buildHashedCacheKey(string $prefix, array $parts): string
    {
        return $prefix . '_' . hash('sha256', CacheManager::encodeKeyParts($parts));
    }

    public function cacheRemember(string $key, callable $callback, int $ttl = 3600)
    {
        $cache = CacheManager::getInstance();
        $scopedKey = CacheManager::scopedKey($key);
        $cachedValue = $cache->get($scopedKey);

        if ($cachedValue !== null && $cachedValue !== false && $cachedValue !== '') {
            return $cachedValue;
        }

        $value = $callback();
        $cache->set($scopedKey, $value, $ttl);
        return $value;
    }

    public function cacheRemove(string $key): bool
    {
        return CacheManager::getInstance()->remove(CacheManager::scopedKey($key));
    }

    private function serializeSingleItem($item): array
    {
        return [
            'raw_data' => (is_object($item) && method_exists($item, 'getRawData'))
                ? $item->getRawData()
                : $item,
            'class_type' => (is_object($item) && method_exists($item, 'getClassType'))
                ? $item->getClassType()
                : '',
        ];
    }

    private function deserializeSingleItem(array $item)
    {
        $classType = $item['class_type'] ?? '';
        $rawData = $item['raw_data'] ?? null;

        if ($classType === '') {
            return $rawData;
        }

        if (!is_string($classType) || !class_exists($classType) || !is_subclass_of($classType, AbstractBase::class)) {
            return null;
        }

        $decoded = is_string($rawData) ? json_decode($rawData, true) : $rawData;
        if (!is_array($decoded)) {
            return null;
        }

        return new $classType($decoded);
    }

    public function serialize($value): string
    {
        $data = is_array($value)
            ? array_map([$this, 'serializeSingleItem'], $value)
            : $this->serializeSingleItem($value);

        $encoded = json_encode($data);
        return $encoded === false ? '' : $encoded;
    }

    public function deserialize(string $serializedData)
    {
        if (empty($serializedData)) {
            return null;
        }

        $data = json_decode($serializedData, true);

        if (!is_array($data)) {
            return null;
        }

        if (array_key_exists('raw_data', $data)) {
            return $this->deserializeSingleItem($data);
        }

        $result = [];
        foreach ($data as $key => $item) {
            if (!is_array($item) || !array_key_exists('raw_data', $item)) {
                return null;
            }
            $result[$key] = $this->deserializeSingleItem($item);
        }
        return $result;
    }
}
