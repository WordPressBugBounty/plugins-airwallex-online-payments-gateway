<?php

namespace Airwallex\Gateways;

use Airwallex\Services\LogService;

use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\CacheService;
use Airwallex\Services\CheckoutFunnelEvent;
use Airwallex\Services\CheckoutFunnelLog;
use Airwallex\Services\OrderService;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use WC_AJAX;
use Exception;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\CurrencySwitcher;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\Config\CurrencySwitcherAvailableCurrencies;
use Error;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Confirm as ConfirmPaymentIntentRequest;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;

defined( 'ABSPATH' ) || exit;

abstract class AirwallexGatewayLocalPaymentMethod extends AbstractAirwallexGateway {

    private static array $registeredLpmHookClasses = array();
    private static bool $sharedHooksRegistered = false;

    public function registerHooks(): void {
        parent::registerHooks();
        // remove_filter( 'wc_airwallex_settings_nav_tabs', [ $this, 'adminNavTab' ] );
        // add_filter( 'wc_airwallex_local_gateways_tab', [ $this, 'adminNavTab' ] );
        if ( empty( self::$registeredLpmHookClasses[ static::class ] ) ) {
            self::$registeredLpmHookClasses[ static::class ] = true;
            add_filter( 'airwallex-lpm-script-data', [ $this, 'getLPMMethodScriptData' ] );
        }
        if ( ! self::$sharedHooksRegistered ) {
            self::$sharedHooksRegistered = true;
            add_action('wp_footer', [$this, 'renderQuoteExpireHtml']);
            add_action('wp_enqueue_scripts', [$this, 'enqueueScripts']);
        }
    }

    public function enqueueScripts() {
        if (!PluginHelper::isCheckoutPage()) {
            return;
        }

        wp_enqueue_style('airwallex-css' );
		wp_enqueue_script('airwallex-lpm-js');
		wp_add_inline_script('airwallex-lpm-js', 'var awxEmbeddedLPMData = ' . wp_json_encode($this->getLPMScriptData()), 'before');
	}

    public function enqueueAdminScripts() {
	}

    public function outputSettingsNav() {
		parent::outputSettingsNav();
		// include AIRWALLEX_PLUGIN_PATH . 'includes/Gateways/Settings/views/settings-local-payment-methods-nav.php';
	}

    public function getLPMScriptData(): array {
        $data = [];
        try {
            $data = [
                'env' => Util::getEnvironment(),
                'ajaxUrl' => WC_AJAX::get_endpoint('%%endpoint%%'),
                'availableCurrencies' => $this->getAvailableCurrencies(),
                'originalCurrency' => get_woocommerce_currency(),
                'nonce' => [
                    'createQuoteCurrencySwitcher' => wp_create_nonce('wc-airwallex-lpm-create-quote-currency-switcher'),
                    'getStoreCurrency' => wp_create_nonce('wc-airwallex-lpm-get-store-currency'),
                ],
                'textTemplate' => [
                    'currencyIneligibleCWOn' => __('$$payment_method_name$$ is not available in $$original_currency$$ for your billing country. We have converted your total to $$converted_currency$$ for you to complete your payment.', 'airwallex-online-payments-gateway'),
                    'currencyIneligibleCWOff' => __('$$payment_method_name$$ is not available in $$original_currency$$ for your billing country. Please use a different payment method to complete your purchase.', 'airwallex-online-payments-gateway'),
                    'conversionRate' => __('1 $$original_currency$$ = $$conversion_rate$$ $$converted_currency$$', 'airwallex-online-payments-gateway'),
                    'convertedAmount' => __('$$converted_amount$$ $$converted_currency$$', 'airwallex-online-payments-gateway'),
                ],
                'alterBoxIcons' => [
                    'criticalIcon' => PluginHelper::getPluginUrl( 'assets/images/critical_filled.svg' ),
                    'warningIcon' => PluginHelper::getPluginUrl( 'assets/images/warning_filled.svg' ),
                    'infoIcon' => PluginHelper::getPluginUrl( 'assets/images/info_filled.svg' ),
                    'selectArrowIcon' => PluginHelper::getPluginUrl( 'assets/images/select_arrow.svg' ),
                ],
                'paymentMethods' => [],
            ];
            $data = apply_filters('airwallex-lpm-script-data', $data);
        } catch (Exception $e) {
            $this->logService->error( 'Failed to load local payment method script data.', LogService::exceptionMetadata( $e ), $this->paymentMethodName );
        }

		return $data; 
	}

	abstract public function getLPMMethodScriptData( $data );

	public function getAvailableCurrencies(): array {
		$cacheName    = 'airwallex_available_currencies';
		$current      = ClientFactory::current();
		$cacheService = $current instanceof ConnectedAccount
			? ClientFactory::cacheServiceFor( $current )
			: CacheService::getInstance();
		$currencies   = $cacheService->get( $cacheName );
		if (is_null($currencies)) {
			$currencies = [];
			try {
				$currencies = (new CurrencySwitcherAvailableCurrencies())->get();
			} catch (Exception $e) {
				LogService::remoteError(
					'Failed to retrieve available currencies.',
					RemoteLog::ON_API_REQUEST_ERROR,
					LogService::exceptionMetadata( $e, array( 'payment_method' => LogService::normalizePaymentMethod( $this->paymentMethodType ) ) )
				);
			} catch (Error $e) {
				LogService::remoteError(
					'Failed to retrieve available currencies.',
					RemoteLog::ON_API_REQUEST_ERROR,
					LogService::exceptionMetadata( $e, array( 'payment_method' => LogService::normalizePaymentMethod( $this->paymentMethodType ) ) )
				);
			}
			$cacheService->set( $cacheName, $currencies, empty($currencies) ? MINUTE_IN_SECONDS : MINUTE_IN_SECONDS * 20 );
		}

		return is_array( $currencies ) ? $currencies : [];
	}

	/**
	 * Render the alter box for ineligible currency with currency switching turned on
	 */
	public function renderCurrencyIneligibleCWOnHtml() {
		$airwallexAlertAdditionalClass = 'wc-airwallex-lpm-currency-ineligible-switcher-on';
		$airwallexAlertType            = '';
		$airwallexAlertText            = '';

		include AIRWALLEX_PLUGIN_PATH . 'templates/airwallex-alert-box.php';
	}

	/**
	 * Render the alter box for ineligible currency with currency switching turned off
	 */
	public function renderCurrencyIneligibleCWOffHtml() {
		$airwallexAlertAdditionalClass = 'wc-airwallex-lpm-currency-ineligible-switcher-off';
		$airwallexAlertType            = 'critical';
		$airwallexAlertText            = '';

		include AIRWALLEX_PLUGIN_PATH . 'templates/airwallex-alert-box.php';
	}

    public function renderQuoteExpireHtml() {
        include_once AIRWALLEX_PLUGIN_PATH . 'templates/airwallex-currency-switching-quote-expire.php';
    }

    public function process_payment( $order_id ): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; value is compared against a known literal.
        if ( !empty( $_POST['is_payment_aborted']) && $_POST['is_payment_aborted'] === 'true' ) {
            throw new Exception( esc_html__( 'Payment aborted.', 'airwallex-online-payments-gateway' ));
        }
        $result = [];
        try {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; payload is JSON, decoded after wc_clean()+wp_unslash().
            $deviceData = isset($_POST['airwallex_device_data']) && is_string($_POST['airwallex_device_data']) ? json_decode(wc_clean(wp_unslash($_POST['airwallex_device_data'])), true) : [];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; sanitized via wc_clean()+wp_unslash().
            $targetCurrency = isset($_POST['airwallex_target_currency']) && is_string($_POST['airwallex_target_currency']) ? wc_clean(wp_unslash($_POST['airwallex_target_currency'])) : get_woocommerce_currency();

            $order = wc_get_order( $order_id );
            if ( empty( $order ) ) {
				$this->logService->debug(__METHOD__ . ' can not find order', [ 'orderId' => $order_id ] );
				throw new Exception( 'Order not found: ' . $order_id );
			}

            $this->recordAirwallexGatewayOnOrder( $order );

            // Activate the routed account before looking up the customer, so the
            // customer id belongs to the same account as the Payment Intent.
            $client = ClientFactory::forCheckout( $order );
            $availableCurrency = $this->getAvailableCurrencies();

            $airwallexCustomerId = null;
			$currentUserId       = get_current_user_id();
			if ( $currentUserId > 0 && (int) $order->get_customer_id( '' ) === $currentUserId ) {
				$airwallexCustomerId = $this->orderService->getAirwallexCustomerIdForOrder( $currentUserId, $order );
			}

            $this->logService->debug(__METHOD__ . ' create payment intent', [ 'orderId' => $order_id ] );

            $paymentIntent   = $client->createPaymentIntent( $order->get_total(), $order->get_id(), true, $airwallexCustomerId, static::PAYMENT_METHOD_TYPE_NAME );
            /** @var StructPaymentIntent $paymentIntent */
            if ( $paymentIntent->isAuthorized() || $paymentIntent->isCaptured() ) {
                return [
                    'result' => 'success',
                    'redirect' => $order->get_checkout_order_received_url(),
                ];
            }
            $this->logService->debug(__METHOD__ . ' payment intent created: ' . $paymentIntent->getId() );

            if ( function_exists( 'WC' ) && WC() && WC()->session ) {
                WC()->session->set( 'airwallex_order', $order_id );
                WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );
            }
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();

            try {
                $confirmIntentRequest = (new ConfirmPaymentIntentRequest())
                    ->setPaymentIntentId($paymentIntent->getId())
                    ->setPaymentMethod($this->getPaymentMethod($order, $paymentIntent->getId()))
                    ->setPaymentMethodOptions($this->getPaymentMethodOptions());
                if (!empty($deviceData)) {
                    $confirmIntentRequest = $confirmIntentRequest->setDeviceData($deviceData);
                }
                if ($targetCurrency !== $paymentIntent->getBaseCurrency() && false !== array_search($targetCurrency, $availableCurrency)) {
                    $this->logService->debug(__METHOD__ . ' - Create quote for ' . $targetCurrency );
                    $quote = (new CurrencySwitcher())
                        ->setPaymentCurrency($paymentIntent->getBaseCurrency())
                        ->setPaymentAmount($paymentIntent->getBaseAmount())
                        ->setTargetCurrency($targetCurrency)
                        ->get();
                    $order->update_meta_data( OrderService::META_KEY_AIRWALLEX_PAYMENT_CLIENT_RATE, $quote->getClientRate() );
                    $order->save();
                    $confirmIntentRequest = $confirmIntentRequest->setCurrencySwitcher($targetCurrency, $quote->getId());
                }
                /** @var StructPaymentIntent $confirmedIntent */
                $confirmedIntent = $confirmIntentRequest->send();
            } catch (Exception $e) {
                OrderService::getInstance()->setTemporaryOrderStateAfterDecline($order);
                throw $e;
            }
            $this->logService->debug(__METHOD__ . ' payment intent confirmed', [ 'payment intent' => $paymentIntent->getId() ] );

            $sessionId = CheckoutFunnelLog::sessionIdFromOrder( $order );
            CheckoutFunnelLog::log(
                CheckoutFunnelEvent::buildConfirmMessage(
                    $sessionId,
                    (string) $paymentIntent->getId(),
                    static::PAYMENT_METHOD_TYPE_NAME
                )
            );

            $nextAction = $confirmedIntent->getNextAction();
            if (isset($nextAction['type']) && 'redirect' === $nextAction['type']) {
                $result = [
                    'result' => 'success',
                    'redirect' => $nextAction['url'],
                ];
            } else {
                throw new Exception('Not redirect payment method.');
            }
        } catch (Exception $e) {
            $this->logService->error(
                'Local payment method checkout failed.',
                LogService::exceptionMetadata(
                    $e,
                    array(
                        'order_id'       => $order_id,
                        'payment_method' => LogService::normalizePaymentMethod( $this->paymentMethodType ),
                    )
                ),
                '',
                RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
            );
            $errorMessage = __( "We couldn't start your payment. Please try again or choose another payment method.", 'airwallex-online-payments-gateway' );
            $result = [
                'result' => 'failed',
                'message' => $errorMessage,
            ];
            wc_add_notice( $errorMessage, 'error' );
        }

        return $result;
	}

    public function getBillingDetail($order): array {
        $billing = [];
        if ( $order->has_billing_address() ) {
            $address     = [
                'city'         => $order->get_billing_city(),
                'country_code' => $order->get_billing_country(),
                'postcode'     => $order->get_billing_postcode(),
                'state'        => $order->get_billing_state() ? $order->get_billing_state() : $order->get_shipping_state(),
                'street'       => trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()),
            ];
            $billing = [
                'first_name'   => $order->get_billing_first_name(),
                'last_name'    => $order->get_billing_last_name(),
                'email'        => $order->get_billing_email(),
                'phone_number' => $order->get_billing_phone(),
            ];
            if ( ! empty( $address['city'] ) && ! empty( $address['country_code'] ) && ! empty( $address['street'] ) ) {
                $billing['address'] = $address;
            }
        }

        return $billing;
    }

    abstract public function getPaymentMethod($order, $paymentIntentId);

    abstract public function getPaymentMethodOptions();
}
