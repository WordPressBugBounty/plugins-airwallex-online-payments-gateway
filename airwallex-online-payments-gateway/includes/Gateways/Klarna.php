<?php

namespace Airwallex\Gateways;

use Airwallex\Services\Util;
use Exception;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\PaymentMethodType\Klarna as KlarnaConfiguration;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;

defined( 'ABSPATH' ) || exit();

class Klarna extends AirwallexGatewayLocalPaymentMethod {
    use AirwallexGatewayTrait;

    const GATEWAY_ID = 'klarna';
    const ROUTE_SLUG = 'airwallex_klarna';
    const PAYMENT_METHOD_TYPE_NAME = 'klarna';

    public function __construct() {
        $this->id = 'airwallex_' . self::GATEWAY_ID;
        $this->paymentMethodType = self::GATEWAY_ID;
        $this->paymentMethodName = 'Klarna';
        $this->method_title = __( 'Airwallex - Klarna', 'airwallex-online-payments-gateway' );
        $this->method_description = __( 'Accept Klarna payments with your Airwallex account', 'airwallex-online-payments-gateway' );
        $this->supports    = ['products', 'refunds'];
        $this->tabTitle = __('Klarna', 'airwallex-online-payments-gateway');

        parent::__construct();
    }

    public function get_form_fields(): array {
		return (array) apply_filters( // phpcs:ignore
			'wc_airwallex_settings', // phpcs:ignore
			[
				'enabled'     => array(
					'title'       => __( 'Enable/Disable', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Enable Airwallex Klarna', 'airwallex-online-payments-gateway' ),
					'type'        => 'check_is_enabled',
					'description' => '',
					'default'     => 'no',
				),
				'title'       => array(
					'title'       => __( 'Title', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the title which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => __( 'Klarna', 'airwallex-online-payments-gateway' ),
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => __( 'Description', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the description which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => __( 'Pay later, or installments with Klarna', 'airwallex-online-payments-gateway' ),
					'desc_tip'    => true,
				),
            ]
		);
	}

    public function getLPMMethodScriptData($data): array {
        $data[$this->id] = [
            'supportedCountryCurrency' => KlarnaConfiguration::SUPPORTED_COUNTRY_TO_CURRENCY,
        ];
        $data['paymentMethods'][] = $this->id;
        $data['paymentMethodNames']['Klarna'] = __("Klarna", 'airwallex-online-payments-gateway');

        return $data;
    }

    public function getPaymentMethod($order, $paymentIntentId): array {
        $billing = $this->getBillingDetail($order);
        $countryCode = isset($billing['address']['country_code']) ? $billing['address']['country_code'] : '';

        return [
            'type' => 'klarna',
            'klarna' => [
                'billing' => $billing,
                'country_code' => $countryCode,
                'flow' => 'webqr',
                'intent_id' => $paymentIntentId,
                'language' => $this->getLanguage($countryCode),
                'shopper_email' => isset($billing['email']) ? $billing['email'] : '',
                'shopper_name' => $order->get_formatted_billing_full_name(),
                'shopper_phone' => isset($billing['phone_number']) ? $billing['phone_number'] : '',
            ],
        ];
    }

    public function getPaymentMethodOptions(): array {
        return [
            'klarna' => [
                'auto_capture' => true,
            ]
        ];
    }

    public function getLanguage($countryCode): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; sanitized via wc_clean()+wp_unslash().
        $language = isset($_POST['airwallex_browser_language']) && is_string($_POST['airwallex_browser_language']) ? wc_clean(wp_unslash($_POST['airwallex_browser_language'])) : '';
        $countryCode = strtoupper((string) $countryCode);
        if (isset(KlarnaConfiguration::COUNTRY_LANGUAGE[$countryCode]) && in_array($language, KlarnaConfiguration::COUNTRY_LANGUAGE[$countryCode], true)) {
            return (string) $language;
        }

        return 'en';
    }

    public function getPaymentMethodDocURL(): string {
        return 'https://help.airwallex.com/hc/en-gb/articles/9514119772047-What-countries-can-I-use-Klarna-in';
    }

    public function payment_fields() {
        echo wp_kses_post( '<p style="display: flex; align-items: center;"><span>' . $this->description . '</span><span class="wc-airwallex-loader"></span></p>' );

        $this->renderCountryIneligibleHtml();
        $this->renderCurrencyIneligibleCWOnHtml();
        $this->renderCurrencyIneligibleCWOffHtml();
    }

    public function renderCountryIneligibleHtml() {
        $airwallexAlertAdditionalClass = 'wc-airwallex-lpm-country-ineligible';
        $airwallexAlertType            = 'critical';
        $airwallexAlertText            = sprintf(
            /* translators: Placeholder 1: Payment method name. Placeholder 2: Open link tag. Placeholder 3: Close link tag. */
            __('%1$s is not available in your billing country. Please change your billing address to a %2$s compatible country %3$s or choose a different payment method.', 'airwallex-online-payments-gateway'),
            $this->paymentMethodName,
            '<a target=_blank href="' . $this->getPaymentMethodDocUrl() . '">',
            '</a>'
        );

        include AIRWALLEX_PLUGIN_PATH . 'templates/airwallex-alert-box.php';
    }

    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( empty( $order ) ) {
            LogService::getInstance()->error(
                'Order not found during Klarna checkout.',
                array(
                    'order_id'   => $order_id,
                    'error_code' => RemoteLog::ERROR_CODE_ORDER_NOT_FOUND,
                ),
                'klarna',
                RemoteLog::ON_PAYMENT_CREATION_ERROR
            );
            /* translators: %s: order ID that could not be found. */
            throw new Exception( esc_html( sprintf( __( 'Order not found: %s', 'airwallex-online-payments-gateway' ), $order_id ) ) );
        }
        if ( empty(KlarnaConfiguration::SUPPORTED_COUNTRY_TO_CURRENCY[(string) $order->get_billing_country()]) ) {
            throw new Exception( esc_html__('Klarna is not available in your billing country. Please use a different payment method.', 'airwallex-online-payments-gateway') );
        }
        return parent::process_payment( $order_id );
    }
}
