<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Logger;

class LogSanitizer
{
    const SUMMARY_KEYS = [
        'code',
        'error_code',
        'request_id',
        'correlation_id',
        'payment_intent_id',
        'order_id',
        'status',
    ];

    const DEFAULT_ALLOWED_CONTEXT_KEYS = [
        'order', 'orderid', 'paymentintent', 'paymentintentid', 'intentid',
        'transactionid', 'refundid', 'requestid', 'correlationid', 'eventid', 'eventtype',
        'status', 'intentstatus', 'orderstatus', 'returnresult', 'awxreturnresult',
        'code', 'errorcode', 'httpstatus', 'durationms', 'duration', 'exception', 'message', 'msg', 'reason', 'method',
        'paymentmethod', 'paymentmethodtype', 'currency', 'paymentcurrency',
        'targetcurrency', 'amount', 'paymentamount', 'referrer',
    ];

    /**
     * Sanitize and bound a diagnostic log message, stripping embedded API
     * payloads, credentials, personal data, URLs, and control characters.
     *
     * @param mixed $message
     * @param int   $maxLength
     * @return string
     */
    public static function message($message, int $maxLength = 1024): string
    {
        if (!is_scalar($message) && null !== $message) {
            return '[payload omitted]';
        }

        $message = self::stripJsonPayload((string) $message);
        $normalized = Redactor::normalizeTextEscapes($message);
        if (null === $normalized) {
            return self::limit('[redacted]', $maxLength);
        }

        $sanitized = $normalized !== $message ? self::stripJsonPayload($normalized) : $normalized;
        $sanitized = (string) preg_replace('~https?://[^\s<>"\x27]+~i', '[url omitted]', $sanitized);
        $sanitized = Redactor::text($sanitized, false);
        // The shared redactor discards everything after a credential label.
        $sanitized = (string) preg_replace(
            '/(?<![a-z0-9_])' . Redactor::CREDENTIAL_KEY_PATTERN . '["\x27]?\s*[:=]\s*\[redacted\]/i',
            '[credentials omitted]',
            $sanitized
        );
        $sanitized = (string) preg_replace(
            '/(?<![a-z0-9_])(?:'
            . Redactor::PAYMENT_SENSITIVE_KEY_PATTERN
            . '|(?:[a-z0-9]+[-_]){0,5}(?:first[-_ ]?name|last[-_ ]?name|full[-_ ]?name|address(?:[-_ ]?[12])?|email|phone(?:[-_ ]?number)?|mobile|ip[-_ ]?address|order[-_ ]?ref)'
            . '|(?:billing|shipping|customer|holder|card[-_ ]?holder)[-_ ]?name)["\x27]?\s*[:=]\s*.*/is',
            '[personal data omitted]',
            $sanitized
        );
        // Preserve original escapes only when nothing sensitive matched in the decoded text.
        $message = ($normalized !== $message && $sanitized === $normalized) ? $message : $sanitized;
        $message = self::stripControlChars($message);

        return self::limit($message, $maxLength);
    }

    /**
     * Replace ASCII control characters (including CR/LF) to prevent log injection.
     *
     * @param string $value
     * @param string $replacement
     * @return string
     */
    public static function stripControlChars(string $value, string $replacement = ' '): string
    {
        return (string) preg_replace('/[\r\n\x00-\x1f\x7f]+/', $replacement, $value);
    }

    private static function stripJsonPayload(string $message): string
    {
        // Exception text can contain complete or truncated API JSON payloads.
        // Only match JSON objects or JSON arrays so log tags like "[Webhook]" stay intact.
        return (string) preg_replace_callback(
            '/(?:\{|\[\s*(?:[\{"\[]|\]|$|(?:true|false|null|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)\s*(?:[,\]])|-?\d{6,})).*/s',
            static function ($match) {
                $payload = json_decode($match[0], true);
                $summary = [];
                foreach (self::SUMMARY_KEYS as $key) {
                    $value = is_array($payload) ? ($payload[$key] ?? null) : null;
                    if (is_int($value) || (is_string($value) && 1 === preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $value))) {
                        $summary[$key] = $value;
                    }
                }
                return $summary ? (string) json_encode($summary) : '[payload omitted]';
            },
            $message
        );
    }

    /**
     * Filter, sanitize, and bound structured log context to whitelisted scalar fields.
     *
     * @param mixed $data
     * @param array $extraAllowedKeys Optional extra normalized alphanumeric keys to allow.
     * @param int   $maxItems
     * @param int   $maxValueLength
     * @return array|string|null
     */
    public static function context($data, array $extraAllowedKeys = [], int $maxItems = 20, int $maxValueLength = 256)
    {
        if (null === $data) {
            return null;
        }
        if (is_string($data)) {
            return self::message($data);
        }
        if (!is_array($data)) {
            return '[payload omitted]';
        }
        if ($maxItems <= 0) {
            return [];
        }

        $allowed = self::DEFAULT_ALLOWED_CONTEXT_KEYS;
        foreach ($extraAllowedKeys as $extraKey) {
            if (is_string($extraKey) && strlen($extraKey) <= 64) {
                $normalizedExtra = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $extraKey));
                if ('' !== $normalizedExtra) {
                    $allowed[] = $normalizedExtra;
                }
            }
        }

        $result = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || 1 !== preg_match('/^[a-zA-Z0-9_.\- ]{1,64}$/D', $key)) {
                continue;
            }
            $normalized = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
            if ('' === $normalized || !in_array($normalized, $allowed, true) || !is_scalar($value)) {
                continue;
            }
            $value = Redactor::redact([$key => $value])[$key];
            $result[$key] = is_string($value) ? self::message($value, $maxValueLength) : $value;
            if (count($result) >= $maxItems) {
                break;
            }
        }

        return $result;
    }

    /**
     * Truncate a string without splitting multi-byte UTF-8 sequences.
     *
     * @param string $value
     * @param int    $length
     * @return string
     */
    public static function limit(string $value, int $length): string
    {
        $length = max(0, $length);
        if (strlen($value) <= $length) {
            return $value;
        }
        $value = substr($value, 0, $length);
        while ('' !== $value && 1 !== preg_match('//u', $value)) {
            $value = substr($value, 0, -1);
        }
        return $value . ' [truncated]';
    }
}
