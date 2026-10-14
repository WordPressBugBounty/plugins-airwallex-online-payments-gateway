<?php

namespace Airwallex\Gateways;

use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Customer\GenerateClientSecret;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentConsent\Disable as DisablePaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentMethodType as StructPaymentMethodType;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\PaymentConsent\All as AllPaymentConsents;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\Services\Util;
use Error;
use Exception;
use WC_AJAX;
use WC_HTTPS;
use WC_Order;
use WC_Payment_Gateway;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;
use WC_Subscriptions_Cart;
use WCS_Payment_Tokens;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Capture as CapturePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentConsent\Retrieve as RetrievePaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentConsent as StructPaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Card extends WC_Payment_Gateway {

	use AirwallexGatewayTrait;
	use AirwallexSettingsTrait;

	const ROUTE_SLUG              = 'airwallex_card';
	const ROUTE_SLUG_WECHAT       = 'airwallex_wechat';
	const GATEWAY_ID              = 'airwallex_card';
	const DESCRIPTION_PLACEHOLDER = '<!-- -->';
	const TOKEN_META_KEY_CONSENT_DETAIL = 'awx_payment_consent_detail';
	const CARD_REFERRER_DATA_TYPE = 'woo_commerce_credit_card';
	const PAYMENT_METHOD_TYPE_NAME = 'card';

	protected static $instance = null;

	public $method_title = 'Airwallex - Cards';
	public $method_description;
	public $title       = 'Airwallex - Cards';
	public $description = '';
	public $icon        = AIRWALLEX_PLUGIN_URL . '/assets/images/airwallex_cc_icon.svg';
	public $id          = self::GATEWAY_ID;
	public $plugin_id;
	public $supports = array(
		'products',
		'refunds',

		'subscriptions',
		'subscription_cancellation',
		'subscription_suspension',
		'subscription_reactivation',
		'subscription_amount_changes',
		'subscription_date_changes',
		'multiple_subscriptions',
		'subscription_payment_method_change_admin',
		'subscription_payment_method_change',
		'subscription_payment_method_change_customer',
	);
	public $logService;

	public function __construct() {
		$this->plugin_id = AIRWALLEX_PLUGIN_NAME;
		$this->init_settings();
		$this->description = $this->get_option( 'description' ) ? $this->get_option( 'description' ) : ( $this->get_option( 'checkout_form_type' ) === 'inline' ? self::DESCRIPTION_PLACEHOLDER : '' );
		if ( Util::getClientId() && Util::getApiKey() ) {
			$this->method_description = __( 'Accept only credit and debit card payments with your Airwallex account.', 'airwallex-online-payments-gateway' );
			$this->form_fields        = $this->get_form_fields();
		}

		$this->title      = $this->get_option( 'title' ) ?: 'Card';
		$this->tabTitle   = 'Cards';
		$this->logService = LogService::getInstance();

		$this->registerHooks();

		if ($this->is_save_card_enabled()) {
			$this->supports[] = 'tokenization';
			$this->supports[] = 'add_payment_method';
		}
	}

	public function add_supported_gateways( $gateways ) {
		return array_merge(
			$gateways,
			[ self::GATEWAY_ID => FunnelKitUpsell::class ]
		);
	}

	public function enable_subscription_upsell_support( $gateways ) {
		if ( is_array( $gateways ) ) {
			$gateways[] = self::GATEWAY_ID;
		}

		return $gateways;
	}

	public function subscription_payment_information( $paymentMethodName, $subscription ) {
		$customerId = $subscription->get_customer_id();
		if ( $subscription->get_payment_method() !== $this->id || ! $customerId ) {
			return $paymentMethodName;
		}
		//add additional payment details
		return $paymentMethodName;
	}

	public function has_fields()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var on the change-payment-method page; only checked for presence.
		if ( is_account_page() || !empty($_REQUEST['change_payment_method'] ) ) {
			return true;
		}
		return parent::has_fields();
	}

	public function getCardData() {
		check_ajax_referer('wc-airwallex-get-card-data', 'security');
		$logos = $this->getPaymentLogos();
		$cardLogos = [];
		foreach ($logos as $key => $logo) {
			if (substr($key, 0, 5) === "card_") {
				$cardLogos[$key] = $logo;
			}
		}
		wp_send_json([
			'success' => true,
			'data' => [
				'logos' => $cardLogos ?: ['card' => $this->icon],
			],
		]);
	}
	
	public function getCardRedirectData() {
		check_ajax_referer('wc-airwallex-get-card-redirect-data', 'security');

		$autoCapture = $this->is_capture_immediately();
		$order = $this->getOrderFromRequest('Main::getApmRedirectData');
		$orderId = $order->get_id();
		$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
		/** @var StructPaymentIntent $paymentIntent */
		$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
		$paymentIntentClientSecret = $paymentIntent->getClientSecret();
		$airwallexCustomerId = $paymentIntent->getCustomerId();
		$isSubscription = OrderService::getInstance()->containsSubscription( $order->get_id() );

		$airwallexElementConfiguration = [
			'intent' => [
				'id' => $paymentIntentId,
				'client_secret' => $paymentIntentClientSecret
			],
			'style' => [
				'popupWidth' => 400,
				'popupHeight' => 549,
			],
			'autoCapture' => $autoCapture,
        ] + ( $isSubscription ? [
			'payment_consent' => [
				'merchant_trigger_reason' => 'scheduled',
				'next_triggered_by' => 'merchant',
			],
			'currency'             => $order->get_currency(),
		] : [] ) + ( $airwallexCustomerId ? [ 'customer_id' => $airwallexCustomerId ] : [] );
		$airwallexRedirectElScriptData = [
			'elementType' => 'fullFeaturedCard',
			'elementOptions' => $airwallexElementConfiguration,
			'containerId' => 'airwallex-full-featured-card',
			'orderId' => $orderId,
			'paymentIntentId' => $paymentIntentId,
		];

		wp_send_json([
			'success' => true,
			'data' => $airwallexRedirectElScriptData,
		]);
	}

	public function getPaymentConsentIdsInDB($wpUserId) {
		$consentIdsInDB = [];
		$page = 1;
		$maxPages = 100;
		while ($page <= $maxPages) {
			$paymentConsentsInDB = WC_Payment_Tokens::get_tokens([
				'user_id'    => $wpUserId,
				'gateway_id' => Card::GATEWAY_ID,
				'limit'      => 1000,
				'page'       => $page,
			]);

			if (count($paymentConsentsInDB) === 0) {
				break;
			}
			$page++;

			foreach($paymentConsentsInDB as $paymentConsentInDB) {
				$consentIdsInDB[$paymentConsentInDB->get_token()] = true;
			}
		}
		return $consentIdsInDB;
	}

	public function syncSaveCards($airwallexCustomerId, $wpUserId) {
		$verifiedPaymentConsentsInCloud = (new AllPaymentConsents())->setNextTriggeredBy('')->setCustomerId($airwallexCustomerId)->get();
		$consentIdsInDB = $this->getPaymentConsentIdsInDB($wpUserId);

		foreach($verifiedPaymentConsentsInCloud as $verifiedPaymentConsentInCloud) {
			$paymentMethodTypeInCloud = $verifiedPaymentConsentInCloud->getPaymentMethod()['type'] ?? '';
			if ($paymentMethodTypeInCloud !== 'card') {
				continue;
			}
			if (empty($consentIdsInDB[$verifiedPaymentConsentInCloud->getId()])) {
				$token = new WC_Payment_Token_CC();
				$token->set_gateway_id(Card::GATEWAY_ID);
				$token->set_token($verifiedPaymentConsentInCloud->getId());
				$token->set_user_id($wpUserId);
				$token->set_card_type($this->formatCardType($verifiedPaymentConsentInCloud->getCardBrand()));
				$token->set_last4($verifiedPaymentConsentInCloud->getCardLast4());
				$token->set_expiry_month($verifiedPaymentConsentInCloud->getCardExpiryMonth());
				$token->set_expiry_year($verifiedPaymentConsentInCloud->getCardExpiryYear());
				$token->save();
				self::saveAwxPaymentConsentDetail($verifiedPaymentConsentInCloud, $token->get_id());
			}
		}
	}

	public static function saveAwxPaymentConsentDetail($paymentConsent, $tokenId) {
		/** @var StructPaymentConsent $paymentConsent */
		$awxPaymentConsentDetail = [
			'fingerprint' => $paymentConsent->getPaymentMethod()['card']['fingerprint'] ?? '',
			'payment_method_id' => $paymentConsent->getPaymentMethod()['id'] ?? '',
			'payment_consent_id' => $paymentConsent->getId(),
			'number_type' => $paymentConsent->getPaymentMethod()['card']['number_type'] ?? '',
			OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID => $paymentConsent->getCustomerId(),
			'next_triggered_by' => $paymentConsent->getNextTriggeredBy(),
		];
		update_metadata('payment_token', $tokenId, self::TOKEN_META_KEY_CONSENT_DETAIL, $awxPaymentConsentDetail);
	}

	public function add_payment_method() {
		try {
			if ( ! is_user_logged_in() ) {
				throw new Exception( __( 'User must be logged in.', 'airwallex-online-payments-gateway' ) );
			}

			$airwallexCustomerId = (new OrderService())->getAirwallexCustomerId( get_current_user_id() );
			$this->syncSaveCards($airwallexCustomerId, get_current_user_id());

			return array(
				'result'   => 'success',
				'redirect' => wc_get_account_endpoint_url( 'payment-methods' ),
			);
		} catch ( Exception $e ) {
			$this->logService->error( __METHOD__, $e->getMessage() );
			wc_add_notice( sprintf(
				/* translators: Placeholder 1: Exception message. */
				__( 'Error saving payment method. Reason: %s', 'airwallex-online-payments-gateway' ),
				$e->getMessage() ), 'error' );

			return ['result' => 'error'];
		}
	}

	public function registerHooks() {
		static $isCardHooksRegistered = false;
		if ($isCardHooksRegistered) return;
		$isCardHooksRegistered = true;
		add_filter( 'woocommerce_get_customer_payment_tokens', [ Card::class, 'filterTokens' ], 8, 3 );
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 11 );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'enqueueAdminScripts' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueueScriptsForEmbeddedCard' ) );
		add_action( 'woocommerce_payment_token_deleted', array( $this, 'deletePaymentMethod' ), 10, 2 );
		add_action( 'wp', array( $this, 'deletePaymentMethodAction' ), 1 );

		add_filter( 'wfocu_wc_get_supported_gateways', [ $this, 'add_supported_gateways' ], 10, 1 );
		if ( class_exists( 'WC_Subscriptions_Order' ) ) {
			add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'do_subscription_payment' ), 10, 2 );
			add_filter( 'woocommerce_my_subscriptions_payment_method', array( $this, 'subscription_payment_information' ), 10, 2 );
			add_filter( 'woocommerce_subscription_payment_meta', [ $this, 'add_subscription_payment_meta' ], 10, 2 );
			add_action( 'woocommerce_subscription_validate_payment_meta', [ $this, 'validate_subscription_payment_meta' ], 10, 2 );
			add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $this->id, array( $this, 'update_failing_payment_method' ), 10, 2 );
			add_filter( 'wfocu_subscriptions_get_supported_gateways', [ $this, 'enable_subscription_upsell_support' ] );
		}
	}

	public static function filterTokens($tokens, $user_id, $gateway_id) {
		if ( empty( $tokens ) ) {
			return [];
		}
		try {
			$airwallexCustomerIdFromDB = OrderService::getInstance()->getAirwallexCustomerId(get_current_user_id());
			foreach ( $tokens as $index => $token ) {
				if ( $token->get_gateway_id() !== Card::GATEWAY_ID ) {
					continue;
				}
				$awxPaymentConsentDetail = get_metadata( 'payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true );
				if (!empty($awxPaymentConsentDetail) && !empty($awxPaymentConsentDetail[OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID])) {
					if ($airwallexCustomerIdFromDB !== $awxPaymentConsentDetail[OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID]) {
						$token->delete();
						unset( $tokens[ $index ] );
					}
				} else {
					try {
						/** @var StructPaymentConsent $paymentConsent */
						$paymentConsent = (new RetrievePaymentConsent())->setPaymentConsentId($token->get_token())->send();
						
						$airwallexCustomerId = $paymentConsent->getCustomerId();

						if ($airwallexCustomerIdFromDB !== $airwallexCustomerId) {
							$token->delete();
							unset( $tokens[ $index ] );
						} else {
							self::saveAwxPaymentConsentDetail($paymentConsent, $token->get_id());
						}
					} catch ( Exception $e ) {
						LogService::getInstance()->error( 'filter tokens error: ' . $e->getMessage() );
					} catch ( Error $e) {
						LogService::getInstance()->error( 'filter tokens error: ' . $e->getMessage() );
					}
				}
			}
		} catch (Exception $e) {
			LogService::getInstance()->error( $e->getMessage() , __METHOD__);
		}

		return $tokens;
	}

	public function deletePaymentMethodAction() {
		global $wp;

		if ( isset( $wp->query_vars['delete-payment-method'] ) ) {
			wc_nocache_headers();

			$token_id = absint( $wp->query_vars['delete-payment-method'] );
			$token    = WC_Payment_Tokens::get( $token_id );

			if ( is_null( $token ) || get_current_user_id() !== $token->get_user_id() || ! isset( $_REQUEST['_wpnonce'] ) || false === wp_verify_nonce( wp_unslash( $_REQUEST['_wpnonce'] ), 'delete-payment-method-' . $token_id ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				wc_add_notice( __( 'Invalid payment method.', 'airwallex-online-payments-gateway' ), 'error' );
				wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
				exit();
			} else {
				if ($token->get_gateway_id() === Card::GATEWAY_ID && class_exists('WCS_Payment_Tokens')) {
					$subscriptions = WCS_Payment_Tokens::get_subscriptions_from_token( $token );

					if ( !empty( $subscriptions ) ) {
						wc_add_notice( __( 'That payment method cannot be deleted because it is linked to an automatic subscription.', 'airwallex-online-payments-gateway' ), 'error' );
						wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
						exit();
					}
				}
			}
		}
	}

	public function deletePaymentMethod($tokenId, $token) {
		if ($token->get_gateway_id() !== Card::GATEWAY_ID) {
			return;
		}

		try {
			(new DisablePaymentConsent())->setPaymentConsentId($token->get_token())->send();
		} catch ( Exception $e ) {
			LogService::getInstance()->error( $e->getMessage() , __METHOD__);
		}
	}

	public function getCustomerClientSecret() {
		check_ajax_referer( 'wc-airwallex-get-customer-client-secret', 'security' );

		$id = get_current_user_id();
		if (empty($id)) {
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __('User not logged in.', 'airwallex-online-payments-gateway'),
				],
			]);
			return;
		}
		$orderService = new OrderService();
		$customerId = $orderService->getAirwallexCustomerId($id);
		$secretObj = (new GenerateClientSecret())
			->setCustomerId($customerId)
			->send();

		wp_send_json([
			'success' => true,
			'customer_id' => $customerId,
			'client_secret' => $secretObj->getClientSecret(),
		]);
	}

	public function enqueueScriptsForEmbeddedCard() {
		if ( ! $this->isCheckoutContextPage() ) {
			return;
		}

		wp_enqueue_script( 'airwallex-card-js' );
		wp_enqueue_style( 'airwallex-css' );

		$currency = get_woocommerce_currency();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var on the order-pay endpoint; value is compared against a known literal.
		if ( isset( $_GET['pay_for_order'] ) && 'true' === $_GET['pay_for_order'] ) {
			global $wp;
			$order_id = (int) $wp->query_vars['order-pay'];
			if ($order = wc_get_order( $order_id ) ) {
				$currency = $order->get_currency();
			}
		}

		$cardScriptData = [
 			'autoCapture' => $this->is_capture_immediately() ? 'true' : 'false',
			'getCustomerClientSecretAjaxUrl' => WC_AJAX::get_endpoint('airwallex_get_customer_client_secret'),
			'getCustomerClientSecretNonce' => wp_create_nonce( 'wc-airwallex-get-customer-client-secret' ),
			'getCheckoutAjaxUrl' => WC_AJAX::get_endpoint( 'checkout' ),
			'getTokensAjaxUrl' => WC_AJAX::get_endpoint('airwallex_get_tokens'),
			'getTokensNonce' => wp_create_nonce( 'wc-airwallex-get-tokens' ),
			'isLoggedIn' => is_user_logged_in(),
			'isAccountPage' => is_account_page(),
			/* translators: %s: detailed error message returned from the payment provider. */
			'errorMessage' => __( 'An error has occurred. Please check your payment details (%s)', 'airwallex-online-payments-gateway' ),
			'incompleteMessage' => __( 'Your credit card details are incomplete', 'airwallex-online-payments-gateway' ),
			'resourceAlreadyExistsMessage' => __( 'This payment method has already been saved. Please use a different payment method.', 'airwallex-online-payments-gateway' ),
			'CVC' => __( 'CVC', 'airwallex-online-payments-gateway' ),
			'CVCIsNotCompletedMessage' => __( 'CVC is not completed.', 'airwallex-online-payments-gateway' ),
			'isSkipCVCEnabled' => $this->is_skip_cvc_enabled(),
			'isSaveCardEnabled' => $this->is_save_card_enabled(),
			'containsSubscription' => $this->containsSubscription(),
			'currency' => $currency,
			'isOrderStatusFailedAfterDecline' => get_option( 'airwallex_temporary_order_status_after_decline' ) === 'failed',
		];
		wp_add_inline_script( 'airwallex-card-js', 'var awxEmbeddedCardData=' . wp_json_encode($cardScriptData), 'before' );
	}

	public function enqueueScriptForRedirectCard() {
		wp_enqueue_script( 'airwallex-redirect-js' );
	}

	public function enqueueAdminScripts() {
	}

	public function containsSubscription() {
		if (class_exists('WC_Subscriptions_Cart')) {
			return WC_Subscriptions_Cart::cart_contains_subscription();
		}
		return false;
	}

	public function get_icon() {
		return apply_filters( 'woocommerce_gateway_icon', '<div id="awx-card-logos-classic"></div>', $this->id );
	}

	public function containsAutoshipSubscription() {
		return function_exists('autoship_cart_has_valid_autoship_items') && autoship_cart_has_valid_autoship_items();
	}

	/**
	 * Check if FunnelKit plugin is active
	 *
	 * @return bool
	 */
	public function is_funnelkit_active() {
		return class_exists('WFOCU_Gateway');
	}

	public function payment_fields() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var on the change-payment-method page; only checked for presence.
		if ( $this->get_option( 'checkout_form_type' ) !== 'inline' && ! is_account_page() && empty($_REQUEST['change_payment_method'])) {
			parent::payment_fields();
			return;
		}
		$siteName = esc_html( get_bloginfo( 'name' ) );
		$cardInformationMessage = esc_html__( 'Card information', 'airwallex-online-payments-gateway' );
		$savePaymentMessage = esc_html__( 'Save payment information to my account for future purchases', 'airwallex-online-payments-gateway' );
		$useNewCardMessage = esc_html__( 'Use new credit card', 'airwallex-online-payments-gateway' );

		$allowChargeForFutureMessage = sprintf(
			/* translators: Placeholder 1: Opening div tag. Placeholder 2: Close div tag. */
			__(
				'%1$sBy providing your card information, you allow %2$s to charge your card for future payments in accordance with their terms.%3$s',
				'airwallex-online-payments-gateway'
			),
			'<div class="airwallex-save-tip">',
			$siteName,
			'</div>'
		);

		$isLoggedIn = is_user_logged_in();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var; only checked for presence.
		$isChangePaymentMethod = is_checkout_pay_page() && isset( $_REQUEST['change_payment_method'] );
		$containsSubscription = $this->containsSubscription() || $isChangePaymentMethod;
		$isSaveCardEnabled = $this->is_save_card_enabled();
		$saveCardsHtml = $isLoggedIn && $isSaveCardEnabled && ! is_account_page() ? '<div class="save-cards"></div>' : '';
		// Class-based hiding (see explanation near the main wp_kses call below):
		// WP < 5.3's safecss_filter_attr() would strip a `display: none` inline
		// style, leaving this row visible until JS shows it.
		$newCardRadioHtml = $isLoggedIn && $isSaveCardEnabled ? sprintf(
			/* translators: Placeholder 1: Use new card message. */
			'<div class="new-card line awx-hidden">
				<input type="radio" name="new-card" id="airwallex-new-card">
				<label for="airwallex-new-card">%s</label>
			</div>',
			$useNewCardMessage
		) : '';

		$isAllowToSave = $isLoggedIn && $isSaveCardEnabled && ! $containsSubscription;

		if ($this->containsAutoshipSubscription()) {
			$isAllowToSave = true;
		}

		$checkedAttr = $this->is_funnelkit_active() ? ' checked' : '';
		$saveCheckboxHtml = ($isAllowToSave && ! is_account_page()) ? sprintf(
			/* translators: Placeholder 1: Save payment message. */
			'<div class="line save">
				<input type="checkbox" id="airwallex-save"%s>
				<label for="airwallex-save">%s</label>
			</div>',
			$checkedAttr,
			$savePaymentMessage
		) : '';

		$spinnerHtml = $isLoggedIn && $isSaveCardEnabled && ! is_account_page() ? '<div class="wc-awx-checkbox-spinner" style="display: block;"></div>' : '';
		$showAirwallexContainer = $isLoggedIn && $isSaveCardEnabled && ! is_account_page() ? 'none' : 'block';
		echo wp_kses_post( '<p>' . $this->description . '</p>' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var; only checked for presence.
		$managePaymentMethod = ( is_account_page() || ! empty($_REQUEST['change_payment_method']) ) ? 'manage-payment-method' : '';

		$allowedHtml = array(
			'div'   => array( 'class' => true, 'id' => true, 'style' => true ),
			'input' => array( 'type' => true, 'name' => true, 'id' => true, 'value' => true, 'checked' => true ),
			'label' => array( 'for' => true ),
		);
		// Use class-based hiding (not inline style="display: none") because
		// WordPress < 5.3's safecss_filter_attr() drops the `display` property,
		// which would strip our inline style and leave the alert/new-card row
		// visible on initial render.
		$containerHiddenClass = ( 'none' === $showAirwallexContainer ) ? ' awx-hidden' : '';
		echo wp_kses(
			sprintf(
				/* translators: Placeholder 1: Change payment method class name. Placeholder 2: Initial hidden class for the container. Placeholder 3: Save card html. Placeholder 4: New card radio html. Placeholder 5: Card information message. Placeholder 6: Save card checkbox html. */
				'<div class="airwallex-container %1$s%2$s">
					%3$s
					%4$s
					<div class="awx-new-card-title">%5$s</div>
					<div id="airwallex-card"></div>
					%6$s
					<div class="awx-alert awx-hidden"><div class="body"></div></div>
				</div>',
				esc_attr( $managePaymentMethod ),
				esc_attr( $containerHiddenClass ),
				$saveCardsHtml,
				$newCardRadioHtml,
				esc_html( $cardInformationMessage ),
				$saveCheckboxHtml
			),
			$allowedHtml
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var; only checked for presence.
		if ( is_account_page() || ! empty($_REQUEST['change_payment_method']) ) {
			echo wp_kses_post( $allowChargeForFutureMessage );
		}
		echo wp_kses_post( $spinnerHtml );
	}

	public function get_form_fields() {
		$isEmbeddedFieldsAllowed = ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '5.2.0', '>=' ) );
		return apply_filters( // phpcs:ignore
			'wc_airwallex_settings', // phpcs:ignore
			array(
				'enabled'                      => array(
					'title'       => __( 'Enable/Disable', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Enable Airwallex Card Payments', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'no',
				),
				'title'                        => array(
					'title'       => __( 'Title', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the title which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => __( 'Card', 'airwallex-online-payments-gateway' ),
				),
				'description'                  => array(
					'title'       => __( 'Description', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the description which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => '',
				),
				'checkout_form_type'           => array(
					'title'       => __( 'Checkout form', 'airwallex-online-payments-gateway' ),
					'type'        => 'select',
					'description' => ( ! $isEmbeddedFieldsAllowed ? ' ' . __( 'Please upgrade WooCommerce to 5.2.0+ to use embedded credit card input fields', 'airwallex-online-payments-gateway' ) : '' ),
					'default'     => $isEmbeddedFieldsAllowed ? 'inline' : 'redirect',
					'options'     =>
						( $isEmbeddedFieldsAllowed ? array( 'inline' => __( 'Embedded', 'airwallex-online-payments-gateway' ) ) : array() )
						+ array( 'redirect' => __( 'On separate page', 'airwallex-online-payments-gateway' ) ),
				),
				'capture_immediately'          => array(
					'title'       => __( 'Capture immediately', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Yes', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => __( 'Choose this option if you do not want to rely on status changes for capturing the payment', 'airwallex-online-payments-gateway' ),
					'default'     => 'yes',
				),
				'capture_trigger_order_status' => array(
					'title'       => __( 'Capture status', 'airwallex-online-payments-gateway' ),
					'label'       => '',
					'type'        => 'select',
					'description' => __( 'When this status is assigned to an order, the funds will be captured', 'airwallex-online-payments-gateway' ),
					'options'     => array_merge( array( '' => '' ), wc_get_order_statuses() ),
					'default'     => '',
				),
				'save_card_enabled'            => array(
					'title'       => __( 'Enable saved cards', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Yes', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => __('This will allow users to save their card information for future purchases.', 'airwallex-online-payments-gateway'),
					'default'     => 'no',
				),
				'skip_cvc_enabled'            => array(
					'title'       => __( 'Skip CVV', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Yes', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => __('This will allow users to use their saved cards without re-entering their CVV. Some cards may still require users to enter their CVV.', 'airwallex-online-payments-gateway'),
					'default'     => 'no',
				),
			)
		);
	}

	public function change_subscription_payment_method( $order ) {
		$currentUserId = get_current_user_id();
		$userId = $order->get_user_id();
		if ($currentUserId !== $userId) {
			$message = sprintf(
				/* translators: Placeholder 1: Order user ID. Placeholder 2: Current user ID. */
				'User ID mismatch when changing payment method: Order User ID (%d) vs Current User ID (%d)',
				$userId,
				$currentUserId
			);

			$this->logService->debug($message, array('orderId' => $order->get_id()));
			throw new Exception( esc_html__( 'You are not allowed to change payment method for this order.', 'airwallex-online-payments-gateway' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Called from process_payment(), which is gated by WooCommerce's own checkout nonce.
		$submittedCustomerId = isset( $_REQUEST['awx_customer_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['awx_customer_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Called from process_payment(), which is gated by WooCommerce's own checkout nonce.
		$consentId = isset( $_REQUEST['awx_consent_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['awx_consent_id'] ) ) : '';
		if ( '' === $submittedCustomerId ) {
			throw new Exception( esc_html__( 'Customer ID is required.', 'airwallex-online-payments-gateway' ) );
		}
		if ( '' === $consentId ) {
			throw new Exception( esc_html__( 'Consent ID is required.', 'airwallex-online-payments-gateway' ) );
		}

		/** @var StructPaymentConsent $paymentConsent */
		$paymentConsent = $this->retrievePaymentConsent( $consentId );
		if ( StructPaymentConsent::STATUS_VERIFIED !== $paymentConsent->getStatus() ) {
			throw new Exception( esc_html__( 'Invalid Airwallex Payment Consent.', 'airwallex-online-payments-gateway' ) );
		}
		$consentCustomerId = (string) $paymentConsent->getCustomerId();
		$currentCustomerId = (string) $this->getAirwallexCustomerIdForUser( $currentUserId );
		if ( '' === $consentCustomerId || $consentCustomerId !== $currentCustomerId || $submittedCustomerId !== $currentCustomerId ) {
			$this->logService->debug( 'Payment consent does not belong to the current user.', array( 'orderId' => $order->get_id() ) );
			throw new Exception( esc_html__( "This payment consent doesn't belong to the current user.", 'airwallex-online-payments-gateway' ) );
		}

		$order->update_meta_data( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, $paymentConsent->getId() );
		$order->update_meta_data( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, $consentCustomerId );
		$order->save();
		return array( 'result' => 'success', 'redirect' => $order->get_view_order_url());
	}

	/**
	 * @param string $consentId
	 * @return StructPaymentConsent
	 */
	protected function retrievePaymentConsent( $consentId ) {
		return ( new RetrievePaymentConsent() )->setPaymentConsentId( $consentId )->send();
	}

	/**
	 * @param int $userId
	 * @return string
	 */
	protected function getAirwallexCustomerIdForUser( $userId ) {
		return ( new OrderService() )->getAirwallexCustomerId( $userId );
	}

	public function process_payment( $order_id ) {
		try {
			$order   = wc_get_order( $order_id );
			if ( empty( $order ) ) {
				$this->logService->debug( __METHOD__ . ' - can not find order', array( 'orderId' => $order_id ) );
				throw new Exception( 'Airwallex payment error: can not find order', 'airwallex-online-payments-gateway' );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Called from WooCommerce process_payment(), which is gated by WC's own checkout nonce; value is compared against a known literal.
			if (isset($_REQUEST['is_change_payment_method']) && $_REQUEST['is_change_payment_method'] === 'true' && function_exists('wcs_is_subscription') && wcs_is_subscription($order)) {
				return $this->change_subscription_payment_method( $order );
			}

			$this->recordAirwallexGatewayOnOrder( $order );

			$orderService        = new OrderService();
			$airwallexCustomerId = null;
			$containsSubscription = $orderService->containsSubscription( $order->get_id() );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; the value is cast to int via WC_Payment_Tokens::get() lookup below.
			$tokenIdFromRequest = isset( $_POST['token'] ) ? absint( wp_unslash( $_POST['token'] ) ) : 0;
			$paymentMethodId = '';
			if ($tokenIdFromRequest) {
				$token = WC_Payment_Tokens::get( $tokenIdFromRequest );
				if ($token->get_user_id() !== get_current_user_id()) {
					throw new Exception( __( "This token doesn't belong to the current user.", 'airwallex-online-payments-gateway' ) );
				}
				$paymentConsentDetail = get_metadata('payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true);
				if (empty($paymentConsentDetail)) {
					/** @var StructPaymentConsent $paymentConsent */
					$paymentConsent = (new RetrievePaymentConsent())->setPaymentConsentId($token->get_token() )->send();
					self::saveAwxPaymentConsentDetail($paymentConsent, $token->get_id());
					$paymentMethodId = $paymentConsent->getPaymentMethod()['id'];
					$airwallexCustomerId = $paymentConsent->getCustomerId();
				} else {
					$paymentMethodId = $paymentConsentDetail['payment_method_id'] ?? '';
					$airwallexCustomerId = $paymentConsentDetail[OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID] ?? '';
				}
			} else if ( $containsSubscription || is_user_logged_in() || $this->containsAutoshipSubscription() ) {
				$airwallexCustomerId = $orderService->getAirwallexCustomerId( get_current_user_id() );
			}
			$this->logService->debug( __METHOD__ . ' - before create intent', array( 'orderId' => $order_id ) );
			$paymentIntent = CardClient::getInstance()->createPaymentIntent( $order->get_total(), $order->get_id(), $this->is_submit_order_details(), $airwallexCustomerId, self::PAYMENT_METHOD_TYPE_NAME );
			/** @var StructPaymentIntent $paymentIntent */
			if ( $paymentIntent->isAuthorized() || $paymentIntent->isCaptured() ) {
				return [
					'result' => 'success',
					'redirect' => $order->get_checkout_order_received_url(),
				];
			}
			$this->logService->debug(
				__METHOD__ . ' - payment intent created ',
				array(
					'paymentIntent' => $paymentIntent->getId(),
				),
				LogService::CARD_ELEMENT_TYPE
			);

			WC()->session->set( 'airwallex_order', $order_id );
			WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();


			$result = ['result' => 'success'];
			if ( 'redirect' === $this->get_option( 'checkout_form_type' ) && ! $tokenIdFromRequest ) {
				$redirectUrl = $this->get_payment_url( 'airwallex_payment_method_card' );
				$redirectUrl .= ( strpos( $redirectUrl, '?' ) === false ) ? '?' : '&';
				$redirectUrl .= 'order_id=' . $order_id . '&order_ref=' . rawurlencode( $order->get_order_key() );
				$result['redirect'] = $redirectUrl;
			} else {
				$result += [
					'paymentIntent' => $paymentIntent->getId(),
					'orderId'       => $order_id,
					'orderKey'      => $order->get_order_key(),
					'createConsent' => ! empty( $airwallexCustomerId ) && $containsSubscription,
					'customerId'    => ! empty( $airwallexCustomerId ) ? $airwallexCustomerId : '',
					'currency'      => $order->get_currency( '' ),
					'clientSecret'  => $paymentIntent->getClientSecret(),
				];
				if ($tokenIdFromRequest) {
					$result['paymentMethodId'] = $paymentMethodId;
					$result['customerId'] = $airwallexCustomerId;
					$result['tokenId'] = $tokenIdFromRequest;
				}
			}

			return $result;
		} catch ( Exception $e ) {
			$this->logService->error( __METHOD__ . ' - card payment create intent failed.', $e->getMessage(), LogService::CARD_ELEMENT_TYPE );
			throw new Exception( esc_html__( 'Airwallex payment error', 'airwallex-online-payments-gateway' ) );
		}
	}

	/**
	 * Capture payment
	 *
	 * @param WC_Order $order
	 * @param float $amount
	 * @throws Exception
	 */
	public function capture( WC_Order $order, $amount = null ) {
		$paymentIntentId = $order->get_transaction_id();
		if ( empty( $paymentIntentId ) ) {
			throw new Exception( 'No Airwallex payment intent found for this order: ' . esc_html( $order->get_id() ) );
		}
		try {
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			if ( empty( $amount ) ) {
				$amount = $paymentIntent->getAmount();
			}
			/** @var StructPaymentIntent $paymentIntentAfterCapture */
			$paymentIntentAfterCapture = (new CapturePaymentIntent())->setPaymentIntentId($paymentIntentId)->setAmount($amount)->send();
			if ( $paymentIntentAfterCapture->isCaptured() ) {
				$this->logService->debug( 'capture successful: ' . $paymentIntentId );
				$order->add_order_note( 'Airwallex payment capture success' );
			} else {
				$this->logService->error( 'capture failed: ' . $paymentIntentId );
				$order->add_order_note( 'Airwallex payment failed capture' );
			}
		} catch ( Exception $e ) {
			$this->logService->error( 'capture failed', $e->getMessage() );
			$order->add_order_note( 'Airwallex payment failed capture: ' . $e->getMessage() );
			throw new Exception( esc_html( 'Airwallex capture error: ' . $e->getMessage() ) );
		}
	}

	public function is_captured( $order ) {
		$paymentIntentId = $order->get_transaction_id();
		/** @var StructPaymentIntent $paymentIntent */
		$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
		return $paymentIntent->isCaptured();
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_capture_immediately() {
		return in_array( $this->get_option( 'capture_immediately' ), array( true, 'yes' ), true );
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_save_card_enabled() {
		return in_array( $this->get_option( 'save_card_enabled' ), array( true, 'yes' ), true );
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_skip_cvc_enabled() {
		return in_array( $this->get_option( 'skip_cvc_enabled' ), array( true, 'yes' ), true );
	}

	public function output( $attrs ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Shortcode landing page reached via redirect; order_id is only checked for presence and validated through getOrderFromRequest() below.
		if ( is_admin() || empty( WC()->session ) || empty($_GET['order_id']) ) {
			$this->logService->debug( 'Update card payment shortcode.', array(), LogService::CARD_ELEMENT_TYPE );
			return;
		}

		$shortcodeAtts = shortcode_atts(
			array(
				'style' => '',
				'class' => '',
			),
			$attrs,
			'airwallex_payment_method_card'
		);

		try {
			$order = $this->getOrderFromRequest('Card::output');
			$orderId = $order->get_id();
			$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = $paymentIntent->getClientSecret();
			$airwallexCustomerId       = $paymentIntent->getCustomerId();
			$confirmationUrl           = $this->get_payment_confirmation_url($orderId, $paymentIntentId);
			$isSandbox                 = $this->is_sandbox();
			$autoCapture = $this->is_capture_immediately();
			$orderService = new OrderService();
			$isSubscription = $orderService->containsSubscription( $orderId );

			$this->logService->debug(
				__METHOD__ . ' - Redirect to the card payment page',
				array(
					'orderId'       => $orderId,
					'paymentIntent' => $paymentIntentId,
				),
				LogService::CARD_ELEMENT_TYPE
			);

			$this->enqueueScriptForRedirectCard();

			ob_start();
			include AIRWALLEX_PLUGIN_PATH . '/html/card-payment-shortcode.php';
			return ob_get_clean();
		} catch ( Exception $e ) {
			$this->logService->error( __METHOD__ . ' - Card payment action failed', $e->getMessage(), LogService::CARD_ELEMENT_TYPE );
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	public static function getMetaData() {
		$settings = self::getSettings();

		$data = [
			'enabled' => isset($settings['enabled']) ? $settings['enabled'] : 'no',
			'checkout_form_type' => isset($settings['checkout_form_type']) ? $settings['checkout_form_type'] : '',
		];

		return $data;
	}

	public static function getDescriptorSetting() {
		$settings = self::getSettings();

		/* translators: Placeholder 1: Order number. */
		return $settings['payment_descriptor'] ?? __( 'Your order %order%', 'airwallex-online-payments-gateway' );
	}

	public function getTokens() {
		check_ajax_referer( 'wc-airwallex-get-tokens', 'security' );

		$id = get_current_user_id();
		if (empty($id)) {
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __('User not logged in.', 'airwallex-online-payments-gateway'),
				],
			]);
			return;
		}

		try {
			$customerId = OrderService::getInstance()->getAirwallexCustomerId($id);
			wp_send_json([
				'success' => true,
				'tokens' => $this->savedTokens(),
				'customer_id' => $customerId,
			]);
		} catch (Exception $e) {
			LogService::getInstance()->error( 'getAirwallexCustomerId error: ' . $e->getMessage() , __METHOD__);
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __( "We couldn't load your saved payment methods. Please try again.", 'airwallex-online-payments-gateway' ),
				],
			]);
		}
	}

	public function savedTokens()
	{
		$tokens = WC_Payment_Tokens::get_customer_tokens(get_current_user_id());

		$result = [];
		/** @var WC_Payment_Token_CC $token */
		foreach ($tokens as $token) {
			if ($token->get_gateway_id() === Card::GATEWAY_ID) {
				$paymentConsentDetail = get_metadata('payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true);
				$numberType = get_metadata('payment_token', $token->get_id(), 'number_type', true);
				if (empty($numberType)) {
					$numberType = $paymentConsentDetail['number_type'] ?? '';
				}
				$result[$token->get_id()] = [
					'id' => $token->get_id(),
					'last4' => $token->get_last4(),
					'type' => $token->get_card_type(),
					'formatted_type' => $this->formatCardType($token->get_card_type()),
					'expiry_month' => $token->get_expiry_month(),
					'expiry_year' => $token->get_expiry_year(),
					'number_type' => $numberType,
					'is_hide_cvc_element' => $this->is_skip_cvc_enabled() && in_array($numberType, ['EXTERNAL_NETWORK_TOKEN', 'AIRWALLEX_NETWORK_TOKEN'], true),
				];
			}
		}
		return $result;
	}

	public function formatCardType( $brand ) {
		$brands = array(
			'visa'       => 'Visa',
			'mastercard' => 'MasterCard',
			'diners'     => 'Diners Club',
			'discover'   => 'Discover',
			'jcb'        => 'JCB',
			'maestro'    => 'Maestro',
			'elo'        => 'Elo',
			'hypercard'  => 'HyperCard',
			'aura'       => 'Aura',
			'bcmc'       => 'BCMC',
			'union pay'   => 'Unionpay',
			'american express' => 'American Express',
		);

		return isset( $brands[ $brand ] ) ? $brands[ $brand ] : ucfirst( $brand );
	}
}
