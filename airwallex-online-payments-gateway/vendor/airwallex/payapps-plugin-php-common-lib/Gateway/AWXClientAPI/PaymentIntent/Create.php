<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent;

use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\DataSanitizationTrait;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Util\AmountHelper;
use Airwallex\PayappsPlugin\CommonLibrary\Util\StringHelper;
use Airwallex\PayappsPlugin\CommonLibrary\Util\UrlHelper;

class Create extends AbstractApi
{
    use DataSanitizationTrait;

    private $amount;

    private $currency;

    private $order;

    private $deviceData = [];

    /**
     * @inheritDoc
     */
    protected function getUri(): string
    {
        return 'pa/payment_intents/create';
    }

    /**
     * @param array $additionalInfo
     *
     * @return Create
     */
    public function setAdditionalInfo(array $additionalInfo): Create
    {
        return $this->setParam('additional_info', $additionalInfo);
    }

    /**
     * @param float $amount
     *
     * @return Create
     */
    public function setAmount(float $amount): Create
    {
        $this->amount = $amount;
        return $this->setParam('amount', $amount);
    }

    /**
     * @param string $connectedAccountId
     *
     * @return Create
     */
    public function setConnectedAccountId(string $connectedAccountId): Create
    {
        return $this->setParam('connected_account_id', $connectedAccountId);
    }

    /**
     * @param string $currency
     *
     * @return Create
     */
    public function setCurrency(string $currency): Create
    {
        $this->currency = $currency;
        return $this->setParam('currency', $currency);
    }

    /**
     * @param array $customer
     *
     * @return Create
     */
    public function setCustomer(array $customer): Create
    {
        return $this->setParam('customer', $customer);
    }

    /**
     * @param string $customerId
     *
     * @return Create
     */
    public function setCustomerId(string $customerId): Create
    {
        return $this->setParam('customer_id', $customerId);
    }

    /**
     * @param string $descriptor
     *
     * @return Create
     */
    public function setDescriptor(string $descriptor): Create
    {
        return $this->setParam('descriptor', $descriptor);
    }

    /**
     * Explicitly provided device data. Values set here take precedence over the
     * data automatically derived from the current request in initializePostParams().
     *
     * @param array $deviceData
     *
     * @return Create
     */
    public function setDeviceData(array $deviceData): Create
    {
        $this->deviceData = $deviceData;
        return $this;
    }

    /**
     * Build client device information for risk analysis, derived from the current request.
     * Caller-provided values (via setDeviceData) override the derived defaults.
     *
     * @return array
     */
    private function buildDeviceData(): array
    {
        $deviceData = [
            'browser' => [
                'java_enabled'       => false,
                'javascript_enabled' => true,
            ],
        ];

        $userAgent = $this->sanitizeHeaderValue((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 512);
        if ($userAgent !== '') {
            $deviceData['browser']['user_agent'] = $userAgent;
        }

        $acceptHeader = $this->sanitizeHeaderValue((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 512);
        if ($acceptHeader !== '') {
            $deviceData['accept_header'] = $acceptHeader;
        }

        $ipAddress = $this->getClientIpAddress();
        if ($ipAddress !== '') {
            $deviceData['ip_address'] = $ipAddress;
        }

        $language = $this->getClientLanguage();
        if ($language !== '') {
            $deviceData['language'] = $language;
        }

        if (!empty($this->deviceData)) {
            // Merge caller-provided browser data without dropping derived keys.
            if (isset($this->deviceData['browser']) && is_array($this->deviceData['browser'])) {
                $deviceData['browser'] = array_merge($deviceData['browser'], $this->deviceData['browser']);
            }
            $deviceData = array_merge($deviceData, array_diff_key($this->deviceData, ['browser' => null]));
        }

        return $deviceData;
    }

    /**
     * Resolve the public client IP address from the current request.
     * Use REMOTE_ADDR only; host plugins can supply a resolved IP via setDeviceData().
     *
     * @return string
     */
    private function getClientIpAddress(): string
    {
        $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return UrlHelper::isPublicIp($remoteAddr) ? $remoteAddr : '';
    }

    /**
     * Resolve the preferred client language from the Accept-Language header.
     *
     * @return string
     */
    private function getClientLanguage(): string
    {
        $acceptLanguage = trim((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        if ($acceptLanguage === '') {
            return '';
        }

        $preferredLanguage = trim(explode(',', $acceptLanguage)[0]);
        // Drop any quality value, e.g. "en-US;q=0.9".
        $preferredLanguage = trim(explode(';', $preferredLanguage)[0]);

        return $this->sanitizeHeaderValue($preferredLanguage, 32);
    }

    private function sanitizeHeaderValue(string $value, int $maxLength): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = (string) preg_replace('/[^\x20-\x7E]/', '', $value);
        }
        return StringHelper::sanitize((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $value), $maxLength);
    }

    /**
     * @param array $externalRecurringData
     *
     * @return Create
     */
    public function setExternalRecurringData(array $externalRecurringData): Create
    {
        return $this->setParam('external_recurring_data', $externalRecurringData);
    }

    /**
     * @param array $fundsSplitData
     *
     * @return Create
     */
    public function setFundsSplitData(array $fundsSplitData): Create
    {
        return $this->setParam('funds_split_data', $fundsSplitData);
    }

    /**
     * @param string $merchantOrderId
     *
     * @return Create
     */
    public function setMerchantOrderId(string $merchantOrderId): Create
    {
        return $this->setParam('merchant_order_id', $merchantOrderId);
    }

    /**
     * @param string $merchantWebsiteUrl
     *
     * @return Create
     */
    public function setMerchantWebsiteUrl(string $merchantWebsiteUrl): Create
    {
        return $this->setParam('merchant_website_url', $merchantWebsiteUrl);
    }

    /**
     * @param array $order
     *
     * @return Create
     */
    public function setOrder(array $order): Create
    {
        $this->order = $this->sanitizeOrderData($order);
        return $this;
    }

    /**
     * @param array $paymentMethod
     *
     * @return Create
     */
    public function setPaymentMethod(array $paymentMethod): Create
    {
        return $this->setParam('payment_method', $paymentMethod);
    }

    /**
     * @param array $paymentMethodOptions
     *
     * @return Create
     */
    public function setPaymentMethodOptions(array $paymentMethodOptions): Create
    {
        return $this->setParam('payment_method_options', $paymentMethodOptions);
    }

    /**
     * @param string $returnUrl
     *
     * @return Create
     */
    public function setReturnUrl(string $returnUrl): Create
    {
        return $this->setParam('return_url', $returnUrl);
    }

    /**
     * @param array $riskControlOptions
     *
     * @return Create
     */
    public function setRiskControlOptions(array $riskControlOptions): Create
    {
        return $this->setParam('risk_control_options', $riskControlOptions);
    }

    /**
     * @return void
     * @throws \Exception
     */
    protected function initializePostParams()
    {
        $amount = $this->amount;
        // Format amount according to currency decimal places
        if ($this->amount !== null && $this->currency) {
            $amount = AmountHelper::formatAmount($this->amount, (string)$this->currency);
            $this->setParam('amount', $amount);
        }

        if ($this->order !== null) {
            $order = ($amount !== null && $this->currency)
                ? $this->appendOtherFeesIfShortfall($this->order, $amount, (string)$this->currency)
                : $this->order;
            $this->setParam('order', $order);
        }

        $this->setParam('device_data', $this->buildDeviceData());

        parent::initializePostParams();
    }

    /**
     * @param $response
     *
     * @return PaymentIntent
     */
    protected function parseResponse($response): PaymentIntent
    {
        return new PaymentIntent(json_decode((string)$response->getBody(), true));
    }
}