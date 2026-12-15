<?php

namespace Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI;

use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Util\AmountHelper;
use Airwallex\PayappsPlugin\CommonLibrary\Util\StringHelper;

trait DataSanitizationTrait
{
    /**
     * Sanitize address data
     *
     * @param array $address
     * @return array
     */
    protected function sanitizeAddressData(array $address)
    {
        $sanitized = [];

        if (isset($address['country_code'])) {
            $sanitized['country_code'] = strtoupper(StringHelper::sanitize($address['country_code'], 2, false));
        }

        if (isset($address['state'])) {
            $sanitized['state'] = StringHelper::sanitize($address['state'], 100);
        }

        if (isset($address['city'])) {
            $sanitized['city'] = StringHelper::sanitize($address['city'], 100);
        }

        if (isset($address['street'])) {
            $sanitized['street'] = StringHelper::sanitize($address['street'], 1000);
        }

        if (isset($address['postcode'])) {
            $sanitized['postcode'] = StringHelper::sanitize($address['postcode'], 10, false);
        }

        return $sanitized;
    }

    /**
     * Sanitize order data to ensure it meets API requirements
     *
     * @param array $order
     * @return array
     */
    protected function sanitizeOrderData(array $order): array
    {
        if (isset($order['products']) && is_array($order['products'])) {
            $order['products'] = array_map(function ($product) {
                return $this->sanitizeProductData($product);
            }, array_values($order['products']));
        }

        if (isset($order['shipping']) && is_array($order['shipping'])) {
            $order['shipping'] = $this->sanitizeShippingData($order['shipping']);
        }

        return $order;
    }

    /**
     * Sanitize product data
     *
     * @param array $product
     * @return array
     */
    protected function sanitizeProductData(array $product): array
    {
        $sanitized = [];

        if (isset($product['code'])) {
            $sanitized['code'] = StringHelper::sanitize($product['code'], 128);
        }

        if (isset($product['name'])) {
            $sanitized['name'] = StringHelper::sanitize($product['name'], 255);
        }

        if (isset($product['desc'])) {
            $sanitized['desc'] = StringHelper::sanitize($product['desc'], 500);
        }

        if (isset($product['sku'])) {
            $sanitized['sku'] = StringHelper::sanitize($product['sku'], 128);
        }

        if (isset($product['url'])) {
            $sanitized['url'] = StringHelper::sanitize($product['url'], 2048);
        }

        if (isset($product['unit_price'])) {
            $sanitized['unit_price'] = $product['unit_price'];
        }

        if (isset($product['quantity'])) {
            $sanitized['quantity'] = (int)$product['quantity'];
        }

        return $sanitized;
    }

    /**
     * Sanitize shipping data
     *
     * @param array $shipping
     * @return array
     */
    protected function sanitizeShippingData(array $shipping): array
    {
        $sanitized = [];

        if (isset($shipping['first_name'])) {
            $sanitized['first_name'] = StringHelper::sanitize($shipping['first_name'], 128);
        }

        if (isset($shipping['last_name'])) {
            $sanitized['last_name'] = StringHelper::sanitize($shipping['last_name'], 128);
        }

        if (isset($shipping['phone_number'])) {
            $sanitized['phone_number'] = StringHelper::sanitize($shipping['phone_number'], 50, false);
        }

        if (isset($shipping['shipping_method'])) {
            $sanitized['shipping_method'] = StringHelper::sanitize($shipping['shipping_method'], 128);
        }

        if (isset($shipping['fee_amount'])) {
            $sanitized['fee_amount'] = $shipping['fee_amount'];
        }

        if (isset($shipping['address']) && is_array($shipping['address'])) {
            $sanitized['address'] = $this->sanitizeAddressData($shipping['address']);
        }

        return $sanitized;
    }

    protected function appendOtherFeesIfShortfall(array $order, float $amount, string $currency): array
    {
        $orderItemTotal = 0;

        if (!empty($order['products'])) {
            foreach ($order['products'] as $product) {
                $unitPrice = $product['unit_price'] ?? 0;
                $quantity = $product['quantity'] ?? 1;
                $orderItemTotal += $unitPrice * $quantity;
            }
        }

        if (isset($order['shipping']) && isset($order['shipping']['fee_amount'])) {
            $orderItemTotal += $order['shipping']['fee_amount'] ?? 0;
        }

        // Amounts have at most four decimal places; ignore floating-point residue.
        $shortfall = round($amount - $orderItemTotal, 4);
        if ($shortfall > 0) {
            $diff = AmountHelper::formatAmount($shortfall, $currency);
            if ($diff < $shortfall) {
                $decimalPlaces = PaymentIntent::CURRENCY_TO_DECIMAL[strtoupper($currency)] ?? 2;
                $diff = AmountHelper::formatAmount($diff + pow(10, -$decimalPlaces), $currency);
            }
            $order['products'][] = [
                'name'       => 'Other Fees',
                'desc'       => '',
                'quantity'   => 1,
                'sku'        => '',
                'unit_price' => $diff,
            ];
        }

        return $order;
    }
}
