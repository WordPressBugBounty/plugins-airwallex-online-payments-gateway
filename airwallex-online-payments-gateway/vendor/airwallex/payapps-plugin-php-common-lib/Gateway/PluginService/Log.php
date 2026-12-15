<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService;

use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Airwallex\PayappsPlugin\CommonLibrary\Logger\LogSanitizer;
use Airwallex\PayappsPlugin\CommonLibrary\Logger\Redactor;
use Airwallex\PayappsPlugin\CommonLibrary\Util\UrlHelper;
use Throwable;
use Exception;

class Log extends AbstractApi
{
    /**
     * @var int
     */
    const TIMEOUT = 3;
    const ALLOW_PLAIN_OK_RESPONSE = true;

    /**
     * @var string
     */
    const SANDBOX_BASE_URL = 'https://o11y.sandbox.airwallex.com/';

    /**
     * @var string
     */
    const STAGING_BASE_URL = 'https://o11y-staging.airwallex.com/';

    /**
     * @var string
     */
    const PRODUCTION_BASE_URL = 'https://o11y.airwallex.com/';

    /**
     * @var string
     */
    const ON_PROCESS_WEBHOOK_ERROR = 'onProcessWebhookError';

    /**
     * @var string
     */
    const ON_PAYMENT_CREATION_ERROR = 'onPaymentCreationError';

    /**
     * @var string
     */
    const ON_PAYMENT_CONFIRMATION_ERROR = 'onPaymentConfirmationError';

    const ON_PAYMENT_CAPTURE_ERROR = 'onPaymentCaptureError';
    const ON_REFUND_ERROR = 'onRefundError';
    const ON_API_REQUEST_ERROR = 'onApiRequestError';
    const ON_CUSTOMER_ERROR = 'onCustomerError';
    const ON_SAVE_CARD_ERROR = 'onSaveCardError';
    const ON_ADD_TO_CART_ERROR = 'onAddToCartError';
    const ON_CONNECTION_ERROR = 'onConnectionError';

    const ON_CONFIGURATION_WARNING = 'onConfigurationWarning';
    const ON_PAYMENT_STATUS_MISMATCH_WARNING = 'onPaymentStatusMismatchWarning';

    const ON_PLUGIN_ACTIVATED = 'onPluginActivated';
    const ON_PLUGIN_DEACTIVATED = 'onPluginDeactivated';
    const ON_CHECKOUT_FUNNEL = 'onCheckoutFunnel';

    const SEVERITY_ERROR = 'error';
    const SEVERITY_WARN = 'warn';
    const SEVERITY_INFO = 'info';
    const ALLOWED_SEVERITIES = [self::SEVERITY_ERROR, self::SEVERITY_WARN, self::SEVERITY_INFO];

    const MAX_MESSAGE_LENGTH = 1024;
    const MAX_METADATA_ITEMS = 20;
    const MAX_METADATA_VALUE_LENGTH = 256;
    const MAX_PAYLOAD_BYTES = 16384;
    const MAX_TRACE_FRAMES = 15;
    const MAX_IN_PROCESS_DEDUP_KEYS = 200;
    const WARNING_RATE_LIMIT_TTL = 300;
    const ERROR_RATE_LIMIT_TTL = 60;
    const ERROR_RATE_LIMIT_MAX_PER_MINUTE = 30;

    const SYSTEM_METADATA_KEYS = ['php_version', 'platform_version', 'host'];
    const CORE_INFO_JSON_KEYS = [
        'schema_version', 'event_id', 'installation_id', 'occurred_at',
        'funnel', 'event', 'session_id', 'truncated',
    ];

    const ERROR_CODE_UPSTREAM_TIMEOUT = 'upstream_timeout';
    const ERROR_CODE_NETWORK_ERROR = 'network_error';
    const ERROR_CODE_UPSTREAM_5XX = 'upstream_5xx';
    const ERROR_CODE_UPSTREAM_4XX = 'upstream_4xx';
    const ERROR_CODE_INVALID_RESPONSE = 'invalid_response';
    const ERROR_CODE_AUTH_FAILED = 'auth_failed';
    const ERROR_CODE_PERMISSION_DENIED = 'permission_denied';
    const ERROR_CODE_INVALID_CONFIG = 'invalid_config';
    const ERROR_CODE_WEBHOOK_SIGNATURE_INVALID = 'webhook_signature_invalid';
    const ERROR_CODE_AMOUNT_MISMATCH = 'amount_mismatch';
    const ERROR_CODE_CURRENCY_MISMATCH = 'currency_mismatch';
    const ERROR_CODE_ORDER_MISMATCH = 'order_mismatch';
    const ERROR_CODE_ORDER_NOT_FOUND = 'order_not_found';
    const ERROR_CODE_UNEXPECTED_STATUS = 'unexpected_status';
    const ERROR_CODE_INTERNAL_ERROR = 'internal_error';

    const STANDARD_ERROR_CODES = [
        self::ERROR_CODE_UPSTREAM_TIMEOUT, self::ERROR_CODE_NETWORK_ERROR, self::ERROR_CODE_UPSTREAM_5XX,
        self::ERROR_CODE_UPSTREAM_4XX, self::ERROR_CODE_INVALID_RESPONSE, self::ERROR_CODE_AUTH_FAILED,
        self::ERROR_CODE_PERMISSION_DENIED, self::ERROR_CODE_INVALID_CONFIG, self::ERROR_CODE_WEBHOOK_SIGNATURE_INVALID,
        self::ERROR_CODE_AMOUNT_MISMATCH, self::ERROR_CODE_CURRENCY_MISMATCH, self::ERROR_CODE_ORDER_MISMATCH,
        self::ERROR_CODE_ORDER_NOT_FOUND, self::ERROR_CODE_UNEXPECTED_STATUS, self::ERROR_CODE_INTERNAL_ERROR,
    ];

    const REGISTERED_ERROR_EVENTS = [
        self::ON_PAYMENT_CREATION_ERROR, self::ON_PAYMENT_CONFIRMATION_ERROR, self::ON_PAYMENT_CAPTURE_ERROR,
        self::ON_REFUND_ERROR, self::ON_PROCESS_WEBHOOK_ERROR, self::ON_API_REQUEST_ERROR,
        self::ON_CUSTOMER_ERROR, self::ON_SAVE_CARD_ERROR, self::ON_ADD_TO_CART_ERROR, self::ON_CONNECTION_ERROR,
    ];

    const REGISTERED_WARNING_EVENTS = [
        self::ON_CONFIGURATION_WARNING, self::ON_PAYMENT_STATUS_MISMATCH_WARNING,
    ];

    const REGISTERED_INFO_EVENTS = [
        self::ON_PLUGIN_ACTIVATED, self::ON_PLUGIN_DEACTIVATED, self::ON_CHECKOUT_FUNNEL,
    ];

    const EVENT_REGISTRY_BY_SEVERITY = [
        self::SEVERITY_ERROR => ['events' => self::REGISTERED_ERROR_EVENTS, 'fallback' => self::ON_API_REQUEST_ERROR],
        self::SEVERITY_WARN => ['events' => self::REGISTERED_WARNING_EVENTS, 'fallback' => self::ON_CONFIGURATION_WARNING],
        self::SEVERITY_INFO => ['events' => self::REGISTERED_INFO_EVENTS, 'fallback' => ''],
    ];

    /**
     * @var string
     */
    private static $sessionId = null;

    /**
     * @var Log
     */
    private static $instance = null;

    /**
     * @var array
     */
    private static $emittedInProcess = [];

    /**
     * @var string|null
     */
    private $accountIdOverride = null;

    /**
     * @var string|null
     */
    private $envOverride = null;

    /**
     * @var string|null
     */
    private $sourceOverride = null;

    /**
     * @var string|null
     */
    private $pluginTypeOverride = null;

    /**
     * @var string|null
     */
    private $appVersionOverride = null;

    /**
     * @var int|null
     */
    private $timeoutOverride = null;

    /**
     * @return array
     */
    protected function getHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        ];
    }

    /**
     * @inheritDoc
     */
    protected function getUri(): string
    {
        return 'airtracker/logs';
    }

    /**
     * @return string
     */
    protected function getAccountId(): string
    {
        if ($this->accountIdOverride !== null) {
            $accountId = $this->sanitizeAccountId($this->accountIdOverride);
            return $accountId !== '' ? $accountId : 'unknown';
        }
        $configured = Init::getInstance()->get('account_id', '');
        if (is_string($configured)) {
            $accountId = $this->sanitizeAccountId($configured);
            if ($accountId !== '') {
                return $accountId;
            }
        }
        return 'unknown';
    }

    private function sanitizeAccountId(string $value): string
    {
        $value = trim(LogSanitizer::stripControlChars($value, ''));
        return $value === '' ? '' : Redactor::redact($value);
    }

    private static function normalizeCommonDataEnv(string $env): string
    {
        $normalized = self::normalizeEnv($env);
        return $normalized === 'sandbox' ? 'demo' : $normalized;
    }

    private static function isErrorOrWarn(string $severity): bool
    {
        return $severity === self::SEVERITY_ERROR || $severity === self::SEVERITY_WARN;
    }

    /**
     * @return string
     */
    protected function getEffectiveEnv(): string
    {
        if ($this->envOverride !== null && trim($this->envOverride) !== '') {
            return strtolower(trim($this->envOverride));
        }
        return strtolower(trim((string) Init::getInstance()->get('env')));
    }

    /**
     * @return string
     */
    protected function getBaseUrl(): string
    {
        $env = self::normalizeEnv($this->getEffectiveEnv());
        if ($env === 'prod') {
            return static::PRODUCTION_BASE_URL;
        }
        return $env === 'staging' ? static::STAGING_BASE_URL : static::SANDBOX_BASE_URL;
    }

    /**
     * @return string
     */
    protected function getPluginType(): string
    {
        if ($this->pluginTypeOverride !== null && $this->pluginTypeOverride !== '') {
            return $this->pluginTypeOverride;
        }
        $configured = parent::getPluginType();
        if ($configured !== '') {
            return $configured;
        }
        return $this->sourceOverride !== null ? $this->sourceOverride : '';
    }

    /**
     * @return string
     */
    protected function getSource(): string
    {
        if ($this->sourceOverride !== null && $this->sourceOverride !== '') {
            return $this->sourceOverride;
        }
        return parent::getPluginType();
    }

    /**
     * @return int
     */
    protected function getTimeout(): int
    {
        return $this->timeoutOverride !== null ? $this->timeoutOverride : static::TIMEOUT;
    }

    /**
     * @return string
     */
    protected static function getSessionId(): string
    {
        if (!isset(self::$sessionId)) {
            self::$sessionId = uniqid('', true);
        }

        return self::$sessionId;
    }

    /**
     * @return string
     */
    protected function getClientPlatform(): string
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $platforms = [
            'android' => 'Android',
            'linux' => 'Linux',
            'windows' => 'Windows',
            'ios' => ['iPhone', 'iPad'],
            'macos' => ['Macintosh', 'Mac OS X'],
        ];

        foreach ($platforms as $key => $values) {
            foreach ((array)$values as $value) {
                if (!empty($userAgent) && strpos($userAgent, $value) !== false) {
                    return $key;
                }
            }
        }

        return 'other';
    }

    /**
     * @return array
     */
    protected function buildCommonData(): array
    {
        $env = $this->getEffectiveEnv();
        $source = $this->getSource();
        $appVersion = ($this->appVersionOverride !== null && $this->appVersionOverride !== '')
            ? $this->appVersionOverride
            : Init::getInstance()->get('plugin_version');

        return [
            'accountId' => $this->getAccountId(),
            'appName' => 'pa_plugin',
            'source' => $source !== '' ? $source : 'php_common_library',
            'deviceId' => 'unknown',
            'sessionId' => self::getSessionId(),
            'appVersion' => $appVersion,
            'platform' => $this->getClientPlatform(),
            'env' => self::normalizeCommonDataEnv($env),
        ];
    }

    /**
     * @return void
     * @throws Exception
     */
    protected function initializePostParams()
    {
        $this->setParams([
            'commonData' => $this->buildCommonData(),
        ]);
    }

    /**
     * @return Log
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new Log();
        }
        return self::$instance;
    }

    /**
     * Defaults to enabled when `remote_logging_enabled` is unset; honors explicit boolean/flag values.
     *
     * @return bool
     */
    public static function isRemoteLoggingEnabled(): bool
    {
        $value = Init::getInstance()->get('remote_logging_enabled', null);
        if ($value === null) {
            return true;
        }
        return in_array($value, [true, 1, '1', 'yes'], true);
    }

    public static function resetRuntimeState()
    {
        self::$emittedInProcess = [];
    }

    /**
     * @param array $options
     *
     * @return Log
     */
    private static function createConfiguredInstance(array $options): Log
    {
        $instance = new static();
        $stringOverrides = [
            'account_id' => 'accountIdOverride',
            'env' => 'envOverride',
            'source' => 'sourceOverride',
            'plugin_type' => 'pluginTypeOverride',
            'app_version' => 'appVersionOverride',
        ];
        foreach ($stringOverrides as $optionKey => $property) {
            if (array_key_exists($optionKey, $options)) {
                $instance->$property = (string) $options[$optionKey];
            }
        }
        if (isset($options['timeout']) && (int) $options['timeout'] > 0) {
            $instance->timeoutOverride = (int) $options['timeout'];
        }

        return $instance;
    }

    /**
     * @param string $message
     * @param string $eventName
     * @param array $options Optional keys: account_id, env, source, plugin_type, app_version, metadata, timeout, include_trace.
     *
     * @return mixed
     */
    public static function info(string $message, string $eventName = '', array $options = [])
    {
        return static::log(self::SEVERITY_INFO, $eventName, $message, $options);
    }

    /**
     * @param string $message
     * @param string $eventName
     * @param array $options Optional keys: account_id, env, source, plugin_type, app_version, metadata, timeout, include_trace.
     *
     * @return mixed
     */
    public static function warn(string $message, string $eventName = '', array $options = [])
    {
        return static::log(self::SEVERITY_WARN, $eventName, $message, $options);
    }

    /**
     * Compatibility alias for {@see warn()}. Prefer `warn()` for new code.
     *
     * @param string $message
     * @param string $eventName
     * @param array $options
     *
     * @return mixed
     */
    public static function warning(string $message, string $eventName = '', array $options = [])
    {
        return static::warn($message, $eventName, $options);
    }

    /**
     * @param string $input
     *
     * @return string
     */
    public static function maskContact(string $input): string
    {
        return Redactor::redact($input);
    }

    /**
     * @param string $message
     * @param string $eventName
     * @param array $options Optional keys: account_id, env, source, plugin_type, app_version, metadata, timeout, include_trace.
     *
     * @return mixed
     */
    public static function error(string $message, string $eventName = '', array $options = [])
    {
        return static::log(self::SEVERITY_ERROR, $eventName, $message, $options);
    }

    /**
     * @param string $severity
     * @param string $eventName
     * @param string $message
     * @param array $options Optional keys: account_id, env, source, plugin_type, app_version, metadata, timeout, include_trace.
     *
     * @return mixed
     */
    protected static function log(string $severity, string $eventName, string $message, array $options = [])
    {
        try {
            if (!in_array($severity, self::ALLOWED_SEVERITIES, true)) {
                return '';
            }
            $isErrorOrWarn = self::isErrorOrWarn($severity);
            if ($isErrorOrWarn && !static::isRemoteLoggingEnabled()) {
                return '';
            }

            $normalizedEventName = self::normalizeEventName($severity, $eventName);
            if ($normalizedEventName === '') {
                return '';
            }

            $instance = empty($options) ? self::getInstance() : static::createConfiguredInstance($options);
            $commonData = $instance->buildCommonData();
            $sanitizedMessage = self::prepareMessage($severity, $normalizedEventName, $message);
            $overrideMetadata = (isset($options['metadata']) && is_array($options['metadata'])) ? $options['metadata'] : [];
            $metadata = self::prepareMetadata($instance->getMetadata(), $overrideMetadata);

            $fingerprint = '';
            if ($isErrorOrWarn) {
                $fingerprint = self::buildFingerprint(
                    $severity,
                    $normalizedEventName,
                    $sanitizedMessage,
                    $metadata,
                    (string) $commonData['accountId'],
                    (string) $commonData['env']
                );
                if (isset(self::$emittedInProcess[$fingerprint])) {
                    return '';
                }
            }

            $entry = [
                'severity' => $severity,
                'eventName' => $normalizedEventName,
                'message' => $sanitizedMessage,
                'metadata' => $metadata,
            ];
            if (!empty($options['include_trace'])) {
                $entry['trace'] = self::sanitizeTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
            }

            $entry = self::enforcePayloadLimit($commonData, $entry);
            if ($entry === null) {
                return '';
            }
            if ($isErrorOrWarn) {
                if (self::isRateLimited($severity, $fingerprint)) {
                    return '';
                }
                self::markEmittedInProcess($fingerprint);
            }
            $instance->setParams(['commonData' => $commonData, 'data' => [$entry]]);

            return $instance->send();
        } catch (Throwable $e) {
            // Payload preparation must also be best effort.
            return '';
        }
    }

    private static function normalizeEventName(string $severity, string $eventName): string
    {
        if (!isset(self::EVENT_REGISTRY_BY_SEVERITY[$severity])) {
            return '';
        }
        $eventName = trim($eventName);
        $registry = self::EVENT_REGISTRY_BY_SEVERITY[$severity];
        return in_array($eventName, $registry['events'], true) ? $eventName : $registry['fallback'];
    }

    private static function isStructuredInfoEvent(string $severity, string $eventName): bool
    {
        return $severity === self::SEVERITY_INFO && in_array($eventName, self::REGISTERED_INFO_EVENTS, true);
    }

    private static function prepareMessage(string $severity, string $eventName, string $message): string
    {
        if (self::isStructuredInfoEvent($severity, $eventName)) {
            $decoded = json_decode($message, true);
            if (is_array($decoded)) {
                return (string) self::boundStructuredInfoJson($decoded);
            }
        }
        return LogSanitizer::message($message, self::MAX_MESSAGE_LENGTH);
    }

    /**
     * Keep structured info telemetry as valid JSON within the caller's fit constraint by
     * bounding individual fields and dropping keys before re-encoding. Returns null if
     * even the minimal '{"truncated":true}' object cannot fit.
     */
    private static function boundStructuredInfoJson(array $payload, $fits = null)
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $fits = $fits ?: static function (string $encoded): bool {
            return strlen($encoded) <= self::MAX_MESSAGE_LENGTH;
        };
        $sanitized = self::sanitizeJsonValues(Redactor::redact($payload));
        $encoded = json_encode($sanitized, $flags);
        if ($encoded !== false && $fits($encoded)) {
            return $encoded;
        }

        $sanitized = self::sanitizeJsonValues($sanitized, 128);
        $sanitized['truncated'] = true;
        $encoded = json_encode($sanitized, $flags);
        if ($encoded !== false && $fits($encoded)) {
            return $encoded;
        }

        foreach (array_reverse(array_diff(array_keys($sanitized), self::CORE_INFO_JSON_KEYS)) as $key) {
            unset($sanitized[$key]);
            $encoded = json_encode($sanitized, $flags);
            if ($encoded !== false && $fits($encoded)) {
                return $encoded;
            }
        }

        $sanitized = self::sanitizeJsonValues($sanitized, 32);
        $encoded = json_encode($sanitized, $flags);
        if ($encoded !== false && $fits($encoded)) {
            return $encoded;
        }

        foreach (array_reverse(array_diff(array_keys($sanitized), ['truncated'])) as $key) {
            unset($sanitized[$key]);
            $encoded = json_encode($sanitized, $flags);
            if ($encoded !== false && $fits($encoded)) {
                return $encoded;
            }
        }

        return $fits('{"truncated":true}') ? '{"truncated":true}' : null;
    }

    private static function sanitizeJsonValues($value, int $maxStringLength = 0)
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = self::sanitizeJsonValues($v, $maxStringLength);
            }
            return $result;
        }
        if (is_string($value)) {
            $cleaned = LogSanitizer::stripControlChars($value);
            return $maxStringLength > 0 ? LogSanitizer::limit($cleaned, $maxStringLength) : $cleaned;
        }
        return $value;
    }

    private static function prepareMetadata(array $defaultMetadata, array $overrideMetadata): array
    {
        $system = [];
        foreach (self::SYSTEM_METADATA_KEYS as $key) {
            $override = array_key_exists($key, $overrideMetadata) ? $overrideMetadata[$key] : null;
            $raw = is_scalar($override) ? $override : ($defaultMetadata[$key] ?? null);
            if ($raw === null || !is_scalar($raw)) {
                $system[$key] = '';
                continue;
            }
            if ($key === 'host') {
                $system[$key] = self::sanitizeHostValue((string) $raw);
            } else {
                $cleaned = LogSanitizer::stripControlChars((string) Redactor::redact((string) $raw));
                $system[$key] = LogSanitizer::limit($cleaned, self::MAX_METADATA_VALUE_LENGTH);
            }
        }

        $custom = [];
        foreach ([$defaultMetadata, $overrideMetadata] as $source) {
            foreach ($source as $key => $value) {
                if (is_string($key) && !in_array($key, self::SYSTEM_METADATA_KEYS, true)) {
                    $custom[$key] = $value;
                }
            }
        }

        $sanitizedCustom = LogSanitizer::context($custom, [], self::MAX_METADATA_ITEMS, self::MAX_METADATA_VALUE_LENGTH);
        return array_merge($system, is_array($sanitizedCustom) ? $sanitizedCustom : []);
    }

    private static function sanitizeHostValue(string $rawHost): string
    {
        $candidate = trim($rawHost);
        if ($candidate === '') {
            return '';
        }
        if (strpos($candidate, '://') !== false) {
            $parts = parse_url($candidate);
            if (!is_array($parts) || empty($parts['host'])) {
                return '';
            }
            $candidate = $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        }
        return UrlHelper::sanitizeHost($candidate);
    }

    private static function buildFingerprint(
        string $severity,
        string $eventName,
        string $message,
        array $metadata,
        string $accountId = 'unknown',
        string $env = 'demo'
    ): string {
        $errorCode = isset($metadata['error_code']) && is_scalar($metadata['error_code'])
            ? (string) $metadata['error_code']
            : '';
        return hash('sha256', implode('|', [$env, $accountId, $severity, $eventName, $errorCode, hash('sha256', $message)]));
    }

    private static function markEmittedInProcess(string $fingerprint)
    {
        if (count(self::$emittedInProcess) >= self::MAX_IN_PROCESS_DEDUP_KEYS) {
            array_shift(self::$emittedInProcess);
        }
        self::$emittedInProcess[$fingerprint] = true;
    }

    /**
     * Best-effort cross-request rate limiting via CacheManager (non-atomic by design
     * due to CacheInterface's get/set contract across host platforms).
     */
    private static function isRateLimited(string $severity, string $fingerprint): bool
    {
        try {
            $cache = CacheManager::getInstance();
            if ($severity === self::SEVERITY_WARN) {
                $key = CacheManager::scopedKey('log_warn_' . substr($fingerprint, 0, 20));
                if ($cache->get($key)) {
                    return true;
                }
                $cache->set($key, 1, self::WARNING_RATE_LIMIT_TTL);
                return false;
            }
            if ($severity === self::SEVERITY_ERROR) {
                $bucket = (int) floor(time() / self::ERROR_RATE_LIMIT_TTL);
                $key = CacheManager::scopedKey('log_err_cnt_' . $bucket);
                $count = (int) $cache->get($key);
                if ($count >= self::ERROR_RATE_LIMIT_MAX_PER_MINUTE) {
                    return true;
                }
                $cache->set($key, $count + 1, self::ERROR_RATE_LIMIT_TTL + 5);
                return false;
            }
        } catch (Throwable $e) {
            // Uninitialized or failing cache must never break logging.
        }
        return false;
    }

    private static function payloadFits(array $commonData, array $entry): bool
    {
        $encoded = json_encode(['commonData' => $commonData, 'data' => [$entry]]);
        return $encoded !== false && strlen($encoded) <= self::MAX_PAYLOAD_BYTES;
    }

    private static function enforcePayloadLimit(array $commonData, array $entry)
    {
        if (self::payloadFits($commonData, $entry)) {
            return $entry;
        }

        if (isset($entry['trace'])) {
            unset($entry['trace']);
            if (self::payloadFits($commonData, $entry)) {
                return $entry;
            }
        }

        if (isset($entry['metadata']) && is_array($entry['metadata'])) {
            $protectedKeys = array_merge(self::SYSTEM_METADATA_KEYS, ['error_code']);
            $dropOrder = array_merge(
                array_reverse(array_diff(array_keys($entry['metadata']), $protectedKeys)),
                array_reverse($protectedKeys)
            );
            foreach ($dropOrder as $key) {
                if (!array_key_exists($key, $entry['metadata'])) {
                    continue;
                }
                unset($entry['metadata'][$key]);
                if (self::payloadFits($commonData, $entry)) {
                    return $entry;
                }
            }
        }

        if (isset($entry['message']) && is_string($entry['message'])) {
            if (self::isStructuredInfoEvent((string) ($entry['severity'] ?? ''), (string) ($entry['eventName'] ?? ''))) {
                $decoded = json_decode($entry['message'], true);
                if (is_array($decoded)) {
                    $bounded = self::boundStructuredInfoJson($decoded, static function (string $encoded) use ($commonData, $entry): bool {
                        return strlen($encoded) <= self::MAX_MESSAGE_LENGTH
                            && self::payloadFits($commonData, array_merge($entry, ['message' => $encoded]));
                    });
                    return $bounded === null ? null : array_merge($entry, ['message' => $bounded]);
                }
            }

            $emptyPayload = json_encode(['commonData' => $commonData, 'data' => [array_merge($entry, ['message' => ''])]]);
            $overhead = $emptyPayload === false ? self::MAX_PAYLOAD_BYTES : strlen($emptyPayload);
            $budget = max(0, self::MAX_PAYLOAD_BYTES - $overhead - 32);
            for ($attempt = 0; $attempt < 8; $attempt++) {
                $entry['message'] = $budget > 0 ? LogSanitizer::limit($entry['message'], $budget) : '';
                if (self::payloadFits($commonData, $entry)) {
                    break;
                }
                $budget = (int) floor($budget / 2);
            }
        }

        return self::payloadFits($commonData, $entry) ? $entry : null;
    }

    /**
     * Strip absolute filesystem paths and bound trace frames before remote logging.
     *
     * @param array $frames
     * @return array
     */
    private static function sanitizeTrace(array $frames): array
    {
        $sanitized = [];
        foreach (array_slice($frames, 0, self::MAX_TRACE_FRAMES) as $frame) {
            $entry = [];
            if (isset($frame['file']) && is_string($frame['file'])) {
                $entry['file'] = basename($frame['file']);
            }
            if (isset($frame['line'])) {
                $entry['line'] = (int) $frame['line'];
            }
            if (isset($frame['class']) && is_string($frame['class'])) {
                $entry['class'] = $frame['class'];
            }
            if (isset($frame['function']) && is_string($frame['function'])) {
                $entry['function'] = $frame['function'];
            }
            $sanitized[] = $entry;
        }
        return $sanitized;
    }

    /**
     * @param $response
     */
    protected function parseResponse($response)
    {
        return $response;
    }

    /**
     * @return mixed
     */
    public function send()
    {
        try {
            // airtracker/logs does not use API access-token authentication, so skip
            // AbstractApi::send()'s 401 token-eviction retry loop.
            return $this->doSend();
        } catch (Throwable $e) {
        }
        return '';
    }
}
