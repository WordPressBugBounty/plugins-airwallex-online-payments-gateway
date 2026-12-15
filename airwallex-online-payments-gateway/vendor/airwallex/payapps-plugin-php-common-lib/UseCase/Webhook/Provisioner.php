<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\UseCase\Webhook;

use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Webhook as WebhookConfig;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\PermissionException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\RequestException;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\UnauthorizedException;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Webhook\Create;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Webhook\Delete;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Webhook\GetList;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Webhook\Retrieve;
use Airwallex\PayappsPlugin\CommonLibrary\Logger\FileLogger;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Webhook;
use Airwallex\PayappsPlugin\CommonLibrary\Util\UrlHelper;
use Exception;
use InvalidArgumentException;
use Throwable;

class Provisioner
{
    public function provision(string $url, string $preferredWebhookId = ''): Webhook
    {
        try {
            $url = $this->normalizeUrl($url);
            if ($url === '') {
                throw new Exception('Valid HTTPS URL is required.');
            }
            if ($preferredWebhookId !== '') {
                try {
                    $preferred = $this->retrieveCompatible($preferredWebhookId, $url);
                    if ($preferred !== null) {
                        return $preferred;
                    }
                } catch (InvalidArgumentException $e) {
                } catch (RequestException $e) {
                    if (self::isPermissionException($e)) {
                        throw $e;
                    }
                }
            }
            $existing = $this->findCompatibleWebhook($url, $preferredWebhookId);
            if ($existing !== null) {
                return $existing;
            }
            $webhook = (new Create())
                ->setUrl($url)
                ->setVersion(AbstractApi::X_API_VERSION)
                ->setEvents(WebhookConfig::PAYMENT_AND_REFUND_EVENTS)
                ->send();
            $createdId = $webhook->getId();
            try {
                if ($webhook->getSecret() === '' && $createdId !== '') {
                    $webhook = (new Retrieve())->setWebhookId($createdId)->send();
                    if ($webhook->getId() !== $createdId) {
                        throw new Exception('Unexpected webhook ID.');
                    }
                }
                if (!$this->isCompatible($webhook, $url) || $webhook->getSecret() === '') {
                    throw new Exception('Incomplete webhook configuration.');
                }
            } catch (Throwable $createValidationError) {
                if ($createdId !== '') {
                    try {
                        (new Delete())->setWebhookId($createdId)->send();
                    } catch (Throwable $cleanupError) {
                    }
                }
                throw $createValidationError;
            }
            return $webhook;
        } catch (Throwable $e) {
            if (self::isPermissionException($e)) {
                FileLogger::error('Webhook provisioning failed: insufficient permissions.');
                throw new PermissionException('Could not provision the webhook because the API key lacks required webhook permissions.', 403);
            }
            FileLogger::error('Webhook provisioning failed.');
            throw new Exception('Could not provision the webhook. Check API credentials, webhook permissions and required event subscriptions.');
        }
    }

    /**
     * List all webhooks registered for the given normalized URL across paginated results.
     *
     * @param string $url
     * @return Webhook[]
     * @throws Exception
     */
    public function listByUrl(string $url): array
    {
        $targetUrl = $this->normalizeUrl($url);
        if ($targetUrl === '') {
            return [];
        }
        $matches = [];
        $page = '';
        $seen = [];
        do {
            if (isset($seen[$page]) || count($seen) >= 100) {
                throw new Exception('Incomplete webhook list.');
            }
            $seen[$page] = true;
            $request = (new GetList())->setStrict(true)->setPageSize(100);
            if ($page !== '') {
                $request->setPage($page);
            }
            $list = $request->send();
            foreach ($list->getItems() as $item) {
                if ($item->getId() !== '' && $this->normalizeUrl($item->getUrl()) === $targetUrl) {
                    $matches[] = $item;
                }
            }
            $page = $list->getPageAfter();
        } while ($page !== '');

        return $matches;
    }

    /**
     * @return Webhook|null
     */
    public function findCompatibleWebhook(string $url, string $skipWebhookId = '')
    {
        $targetUrl = $this->normalizeUrl($url);
        if ($targetUrl === '') {
            return null;
        }
        $page = '';
        $seen = [];
        do {
            if (isset($seen[$page]) || count($seen) >= 100) {
                throw new Exception('Incomplete webhook list.');
            }
            $seen[$page] = true;
            $request = (new GetList())->setStrict(true)->setPageSize(100);
            if ($page !== '') {
                $request->setPage($page);
            }
            $list = $request->send();
            foreach ($list->getItems() as $item) {
                if ($item->getId() === $skipWebhookId || !$this->isCompatible($item, $targetUrl)) {
                    continue;
                }
                $webhook = $this->retrieveCompatible($item->getId(), $targetUrl);
                if ($webhook !== null) {
                    return $webhook;
                }
            }
            $page = $list->getPageAfter();
        } while ($page !== '');

        return null;
    }

    /**
     * @return Webhook|null
     */
    public function retrieveCompatible(string $webhookId, string $url)
    {
        $targetUrl = $this->normalizeUrl($url);
        if ($targetUrl === '') {
            return null;
        }
        try {
            $webhook = (new Retrieve())->setWebhookId($webhookId)->send();
        } catch (RequestException $e) {
            if ($this->isNotFound($e)) {
                return null;
            }
            throw $e;
        }
        if ($webhook->getId() !== $webhookId) {
            throw new Exception('Unexpected webhook ID.');
        }
        if ($this->isCompatible($webhook, $targetUrl) && $webhook->getSecret() !== '') {
            return $webhook;
        }
        return null;
    }

    public function isCompatible(Webhook $webhook, string $url): bool
    {
        $targetUrl = $this->normalizeUrl($url);
        return $targetUrl !== ''
            && $webhook->getId() !== ''
            && $this->normalizeUrl($webhook->getUrl()) === $targetUrl
            && self::hasRequiredEvents($webhook);
    }

    public static function hasRequiredEvents(Webhook $webhook): bool
    {
        return !array_diff(WebhookConfig::REQUIRED_EVENTS, $webhook->getEvents());
    }

    public function normalizeUrl(string $url): string
    {
        $parts = !preg_match('/[\s\x00-\x1F\x7F]/', $url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || $host === ''
            || array_intersect_key($parts, ['user' => 1, 'pass' => 1, 'fragment' => 1])
            || !$this->isAllowedWebhookHost($host)
        ) {
            return '';
        }
        $port = isset($parts['port']) && (int) $parts['port'] !== 443 ? ':' . (int) $parts['port'] : '';
        return 'https://' . $host . $port . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private function isAllowedWebhookHost(string $host): bool
    {
        if ($host[0] === '[' || substr($host, -1) === ']') {
            $ip = substr($host, 1, -1);
            return $host[0] === '[' && substr($host, -1) === ']'
                && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && UrlHelper::isPublicIp($ip);
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? UrlHelper::isPublicIp($host) : UrlHelper::isPublicHostname($host);
    }

    public function isNotFound(Throwable $e): bool
    {
        return $e instanceof RequestException && (
            (int) $e->getCode() === 404
            || in_array(((array) json_decode($e->getMessage(), true))['code'] ?? '', [AbstractApi::ERROR_RESOURCE_NOT_FOUND, AbstractApi::ERROR_NOT_FOUND], true)
        );
    }

    public static function isPermissionException(Throwable $e): bool
    {
        if ($e instanceof PermissionException || (int) $e->getCode() === 403) {
            return true;
        }
        return ($e instanceof RequestException || $e instanceof UnauthorizedException)
            && self::hasForbiddenBody($e->getMessage());
    }

    public static function hasForbiddenBody(string $body): bool
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return false;
        }
        $code = isset($decoded['code']) ? strtolower((string) $decoded['code']) : '';
        $message = isset($decoded['message']) ? strtolower((string) $decoded['message']) : '';
        return strpos($code, 'forbidden') !== false
            || strpos($code, 'access_denied') !== false
            || strpos($code, 'permission') !== false
            || strpos($message, 'permission') !== false
            || strpos($message, 'forbidden') !== false
            || strpos($message, 'access denied') !== false;
    }

    public function remove(string $webhookId)
    {
        try {
            if ($webhookId === '' || !(new Delete())->setWebhookId($webhookId)->send()->isDeleted()) {
                throw new Exception('Webhook was not deleted.');
            }
        } catch (Throwable $e) {
            if (!$this->isNotFound($e)) {
                FileLogger::error('Webhook removal failed.');
                throw new Exception('Could not remove the webhook. Check API credentials and webhook permissions.');
            }
        }
    }
}
