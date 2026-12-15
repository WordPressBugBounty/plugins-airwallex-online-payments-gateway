<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Util;

class StringHelper
{
    /**
     * Sanitize string field with optional length limit
     *
     * @param mixed $value
     * @param int|null $maxLength
     * @param bool $useMultibyte
     * @return string
     */
    public static function sanitize($value, $maxLength = null, $useMultibyte = true)
    {
        $str = trim((string)$value);

        if ($maxLength !== null) {
            if (!$useMultibyte) {
                return substr($str, 0, $maxLength);
            }
            return function_exists('mb_substr')
                ? mb_substr($str, 0, $maxLength, 'UTF-8')
                : self::truncateUtf8Fallback($str, (int)$maxLength);
        }

        return $str;
    }

    private static function truncateUtf8Fallback(string $str, int $maxLength): string
    {
        if ($maxLength <= 0 || $str === '') {
            return '';
        }
        if (preg_match('//u', $str) !== 1) {
            return substr($str, 0, $maxLength);
        }
        $chars = preg_split('//u', $str, $maxLength + 1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? implode('', array_slice($chars, 0, $maxLength)) : substr($str, 0, $maxLength);
    }
}
