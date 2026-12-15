<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI;

use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheTrait;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\UnauthorizedException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\RequestException;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Response;
use Airwallex\PayappsPlugin\CommonLibrary\Util\UrlHelper;
use Error;
use Exception;

abstract class AbstractApi
{
    use CacheTrait;

    const ERROR_VALIDATION_ERROR = 'validation_error';
    const ERROR_UNAUTHORIZED = 'unauthorized';
    const ERROR_NOT_FOUND = 'not_found';
    const ERROR_RESOURCE_NOT_FOUND = 'resource_not_found';
    const ERROR_INTERNAL_ERROR = 'internal_error';
    const ACCESS_TOKEN_CACHE_KEY = 'awx_access_token';

    /**
     * @var int
     */
    const TIMEOUT = 30;
    const ALLOW_PLAIN_OK_RESPONSE = false;

    /**
     * @var string
     */
    const SANDBOX_BASE_URL = 'https://api.sandbox.airwallex.com/api/v1/';

    /**
     * @var string
     */
    const PRODUCTION_BASE_URL = 'https://api.airwallex.com/api/v1/';

    /**
     * @var string
     */
    const STAGING_BASE_URL = 'https://api-staging.airwallex.com/api/v1/';

    /**
     * @var string
     */
    const X_API_VERSION = '2026-08-21';

    /**
     * @var array
     */
    private $params = [];

    /**
     * @var string
     */
    private $referrerDataType = '';

    /**
     * @var array
     */
    private $metadata = [];

    /**
     * @return mixed
     *
     * @throws RequestException
     * @throws Exception
     */
    public function send()
    {
        // A new operation gets a fresh ID; internal retries stay within doSend().
        unset($this->params['request_id']);
        try {
            return $this->doSend();
        } catch (UnauthorizedException $e) {
            $this->cacheRemove(self::ACCESS_TOKEN_CACHE_KEY);
            return $this->doSend();
        }
    }

    /**
     * @throws RequestException
     * @throws Exception
     */
    public function doSend()
    {
        try {
            if ($this->getPluginType() === 'woo_commerce') {
                return $this->wpHttpSend();
            }
            return $this->guzzleHttpSend();
        } catch (Error $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * @return string
     */
    protected function getPluginType(): string
    {
        return (string) Init::getInstance()->get('plugin_type');
    }

    /**
     * @return int
     */
    protected function getTimeout(): int
    {
        return static::TIMEOUT;
    }

    /**
     * @throws RequestException
     * @throws Exception
     */
    public function checkResponse(string $body, int $statusCode)
    {
        if ($statusCode >= 400 && $statusCode < 500) {
            if ($statusCode === 401) {
                throw new UnauthorizedException($body, $statusCode);
            }
            throw new RequestException($body, $statusCode);
        }
        // A server error may contain valid JSON, so reject it before success parsing.
        if ($statusCode >= 500) {
            throw new \Exception('Server error: HTTP ' . $statusCode, $statusCode);
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new Exception('Unexpected response: HTTP ' . $statusCode, $statusCode);
        }
        if (static::ALLOW_PLAIN_OK_RESPONSE && $body === 'ok') {
            return;
        }
        $responseData = json_decode($body, true);
        if (!is_array($responseData)) {
            throw new Exception('Malformed JSON in response');
        }
    }

    /**
     * @throws Exception
     */
    public function wpHttpSend()
    {
        $url = $this->getBaseUrl() . $this->getUri();
        $headers = array_merge($this->getHeaders(), [
            'Content-Type' => 'application/json',
            'x-api-version' => self::X_API_VERSION
        ]);

        $method = strtoupper($this->getMethod());
        if ($method === 'GET') {
            $query = http_build_query($this->params);
            $data = wp_remote_get($query !== '' ? $url . '?' . $query : $url, [
                'timeout' => $this->getTimeout(),
                'headers' => $headers,
            ]);
        } else {
            $this->initializePostParams();
            $encodedBody = json_encode($this->params);
            if ($encodedBody === false) {
                throw new Exception('Failed to encode request payload');
            }
            $data = wp_remote_post($url, [
                'method' => $method,
                'timeout' => $this->getTimeout(),
                'redirection' => 5,
                'headers' => $headers,
                'body' => $encodedBody,
                'cookies' => array(),
            ]);
        }
        $response = new Response();
        if (is_wp_error($data)) {
            throw new Exception($data->get_error_message());
        }
        $statusCode = (int) wp_remote_retrieve_response_code($data);
        $body = (string) ($data['body'] ?? '');
        $this->checkResponse($body, $statusCode);
        $response->setBody($body);
        return $this->parseResponse($response);
    }

    /**
     * @return mixed
     * @throws RequestException
     * @throws Exception
     */
    public function guzzleHttpSend()
    {
        $isLegacyGuzzle = !method_exists(\GuzzleHttp\Client::class, 'request');

        $clientConfig = [
            $isLegacyGuzzle ? 'base_url' : 'base_uri' => $this->getBaseUrl(),
            'timeout' => $this->getTimeout(),
        ];

        if ($isLegacyGuzzle) {
            $clientConfig['defaults'] = ['timeout' => $this->getTimeout()];
        }

        $client = $this->createHttpClient($clientConfig);

        $options = [
            'headers' => array_merge($this->getHeaders(), [
                'Content-Type' => 'application/json',
                'x-api-version' => self::X_API_VERSION
            ]),
        ];

        if (!$isLegacyGuzzle) {
            $options['http_errors'] = false;
        } else {
            $options['exceptions'] = false;
        }

        $method = strtoupper($this->getMethod());

        if ($method === 'POST') {
            $this->initializePostParams();
            $options['json'] = $this->params;
        } elseif ($method === 'GET') {
            $options['query'] = $this->params;
        }

        if ($isLegacyGuzzle) {
            $request  = $client->createRequest($method, $this->getUri(), $options);
            $response = $client->send($request);
        } else {
            $response = $client->request($method, $this->getUri(), $options);
        }

        $this->checkResponse((string)$response->getBody(), $response->getStatusCode());
        
        return $this->parseResponse($response);
    }

    /**
     * @param array $config
     *
     * @return \GuzzleHttp\Client
     */
    protected function createHttpClient(array $config): \GuzzleHttp\Client
    {
        return new \GuzzleHttp\Client($config);
    }

    /**
     * @return void
     * @throws Exception
     */
    protected function initializePostParams()
    {
        // A 401 retry calls this again. Keep the first request_id so Airwallex
        // treats the retry as the same refund or payment intent.
        $this->ensureRequestId();
        $this->params['referrer_data'] = $this->getReferrerData();
        $this->params['metadata'] = $this->getMetadata();
    }

    /**
     * @return void
     * @throws Exception
     */
    protected function ensureRequestId()
    {
        if (empty($this->params['request_id'])) {
            $this->params['request_id'] = $this->generateRequestId();
        }
    }

    /**
     * @return string
     * @throws Exception
     */
    protected function generateRequestId(): string
    {
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    }

    /**
     * @param array $params
     * @return self
     */
    protected function setParams(array $params): self
    {
        $this->params = array_merge($this->params, $params);
        return $this;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return self
     */
    protected function setParam(string $name, $value): self
    {
        $this->params[$name] = $value;
        return $this;
    }

    /**
     * @param string $name
     * @return self
     */
    protected function unsetParam(string $name): self
    {
        unset($this->params[$name]);
        return $this;
    }

    /**
     * @return array
     */
    protected function getMetadata(): array
    {
        return $this->metadata + [
            'php_version' => phpversion(),
            'platform_version' => Init::getInstance()->get('platform_version'),
            'host' => $this->getMetadataHost(),
        ];
    }

    protected function getMetadataHost(): string
    {
        $configured = Init::getInstance()->get('host');
        if (is_string($configured) && trim($configured) !== '') {
            $candidate = trim($configured);
            $parts = strpos($candidate, '://') !== false ? parse_url($candidate) : null;
            if (is_array($parts) && !empty($parts['host'])) {
                $candidate = $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
            }
            $sanitized = UrlHelper::sanitizeHost($candidate);
            if ($sanitized !== '') {
                return $sanitized;
            }
        }
        return UrlHelper::sanitizeHost($_SERVER['HTTP_HOST'] ?? '');
    }

    /**
     * @param array $data
     * @return self
     */
    public function setMetadata(array $data): self
    {
        $this->metadata = $data;
        return $this;
    }

    public static function normalizeEnv(string $env): string
    {
        $env = strtolower(trim($env));
        if ($env === 'prod' || $env === 'production') {
            return 'prod';
        }
        return $env === 'staging' ? 'staging' : 'sandbox';
    }

    /**
     * @return string
     */
    protected function getBaseUrl(): string
    {
        $env = self::normalizeEnv((string) Init::getInstance()->get('env'));
        if ($env === 'prod') {
            return static::PRODUCTION_BASE_URL;
        }
        return $env === 'staging' ? static::STAGING_BASE_URL : static::SANDBOX_BASE_URL;
    }

    /**
     * @return string
     */
    protected function getMethod(): string
    {
        return 'POST';
    }

    /**
     * @return array
     */
    private function getReferrerData(): array
    {
        return [
            'type' => $this->referrerDataType ?: Init::getInstance()->get('plugin_type'),
            'version' => Init::getInstance()->get('plugin_version'),
        ];
    }

    /**
     * @param string $type
     * @return self
     */
    public function setReferrerDataType(string $type): self
    {
        $this->referrerDataType = $type;
        return $this;
    }

    /**
     * @return string
     */
    abstract protected function getUri(): string;

    /**
     * @return mixed
     */
    abstract protected function parseResponse($response);

    /**
     * @return array
     * @throws Exception
     */
    protected function getHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->getToken(),
        ];
    }

    /**
     * @return string
     * @throws RequestException
     * @throws Exception
     */
    protected function getToken(): string
    {
        return $this->cacheRemember(self::ACCESS_TOKEN_CACHE_KEY, function () {
            $accessToken = (new Authentication())->send();
            return $accessToken->getToken();
        }, 60 * 25);
    }
}
