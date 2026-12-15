<?php

namespace Airwallex\Gateways;

use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Customer\GenerateClientSecret;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentConsent\Disable as DisablePaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentMethodType as StructPaymentMethodType;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\PaymentConsent\All as AllPaymentConsents;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\Services\CheckoutFunnelLog;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use Airwallex\Account\AccountRepository;
use Airwallex\Account\AccountRouter;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Error;
use Exception;
use WC_AJAX;
use WC_HTTPS;
use WC_Order;
use WC_Payment_Gateway;
use WC_Payment_Token;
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

	protected static ?self $instance = null;
	private static bool $hooksRegistered = false;

	public $method_title = 'Airwallex - Cards';
	public $method_description;
	public $title       = 'Airwallex - Cards';
	public $description = '';
	public $icon        = '';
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

	private array $revokedConsentTokenIds = array();

	public function __construct() {
		$this->plugin_id = AIRWALLEX_PLUGIN_NAME;
		$this->icon      = PluginHelper::getPluginUrl( 'assets/images/airwallex_cc_icon.svg' );
		$this->init_settings();
		$description       = (string) $this->get_option( 'description' );
		$this->description = '' !== $description ? $description : ( 'inline' === (string) $this->get_option( 'checkout_form_type' ) ? self::DESCRIPTION_PLACEHOLDER : '' );
		if ( Util::getClientId() && Util::getApiKey() ) {
			$this->method_description = __( 'Accept only credit and debit card payments with your Airwallex account.', 'airwallex-online-payments-gateway' );
			$this->form_fields        = $this->get_form_fields();
		}

		$title            = (string) $this->get_option( 'title' );
		$this->title      = '' !== $title ? $title : 'Card';
		$this->tabTitle   = 'Cards';
		$this->logService = LogService::getInstance();

		$this->registerHooks();

		if ($this->is_save_card_enabled()) {
			$this->supports[] = 'tokenization';
			$this->supports[] = 'add_payment_method';
		}
	}

	public function add_supported_gateways( $gateways ): array {
		return array_merge(
			is_array( $gateways ) ? $gateways : array(),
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
		$customerId = (int) $subscription->get_customer_id( '' );
		if ( $subscription->get_payment_method() !== $this->id || ! $customerId ) {
			return $paymentMethodName;
		}
		//add additional payment details
		return $paymentMethodName;
	}

	public function has_fields(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var on the change-payment-method page; only checked for presence.
		if ( is_account_page() || !empty($_REQUEST['change_payment_method'] ) ) {
			return true;
		}
		return (bool) parent::has_fields();
	}

	public function getCardData(): void {
		check_ajax_referer('wc-airwallex-get-card-data', 'security');
		$this->bindPreviewAccount();
		$logos = $this->getPaymentLogos();
		$cardLogos = [];
		foreach ($logos as $key => $logo) {
			if (substr((string) $key, 0, 5) === 'card_') {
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
	
	public function getCardRedirectData(): void {
		check_ajax_referer('wc-airwallex-get-card-redirect-data', 'security');

		try {
			$autoCapture = $this->is_capture_immediately();
			$order = $this->getOrderFromRequest('Card::getCardRedirectData');
			$orderId = (int) $order->get_id();
			$paymentIntentId = (string) $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = (string) $paymentIntent->getClientSecret();
			$airwallexCustomerId = (string) $paymentIntent->getCustomerId();
			$isSubscription = OrderService::getInstance()->containsSubscription( $orderId );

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
				'currency'             => (string) $order->get_currency(),
			] : [] ) + ( '' !== $airwallexCustomerId ? [ 'customer_id' => $airwallexCustomerId ] : [] );
			$airwallexRedirectElScriptData = [
				'elementType' => 'fullFeaturedCard',
				'elementOptions' => $airwallexElementConfiguration,
				'containerId' => 'airwallex-full-featured-card',
				'orderId' => $orderId,
				'paymentIntentId' => $paymentIntentId,
				'sessionId' => CheckoutFunnelLog::sessionIdFromOrder( $order ),
			];

			wp_send_json([
				'success' => true,
				'data' => $airwallexRedirectElScriptData,
			]);
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to get card redirect data.', LogService::exceptionMetadata( $e ), LogService::CARD_ELEMENT_TYPE, RemoteLog::ON_PAYMENT_CREATION_ERROR );
			wp_send_json([
				'success' => false,
				'message' => __( 'We were unable to load the payment form. Please return to checkout and try again.', 'airwallex-online-payments-gateway' ),
			]);
		}
	}

	public function getPaymentConsentIdsInDB($wpUserId): array {
		$wpUserId = (int) $wpUserId;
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

			if (!is_array($paymentConsentsInDB) || count($paymentConsentsInDB) === 0) {
				break;
			}
			$page++;

			foreach($paymentConsentsInDB as $paymentConsentInDB) {
				$consentIdsInDB[(string) $paymentConsentInDB->get_token()] = true;
			}
		}
		return $consentIdsInDB;
	}

	public function syncSaveCards($airwallexCustomerId, $wpUserId): void {
		$airwallexCustomerId = (string) $airwallexCustomerId;
		$wpUserId = (int) $wpUserId;
		if ( '' === $airwallexCustomerId || $wpUserId <= 0 ) {
			return;
		}
		$verifiedPaymentConsentsInCloud = (new AllPaymentConsents())->setNextTriggeredBy('')->setCustomerId($airwallexCustomerId)->get();
		if ( ! is_iterable( $verifiedPaymentConsentsInCloud ) ) {
			return;
		}
		$consentIdsInDB = $this->getPaymentConsentIdsInDB($wpUserId);

		foreach($verifiedPaymentConsentsInCloud as $verifiedPaymentConsentInCloud) {
			$paymentMethod = $verifiedPaymentConsentInCloud->getPaymentMethod();
			$paymentMethodTypeInCloud = is_array($paymentMethod) && isset($paymentMethod['type']) ? (string) $paymentMethod['type'] : '';
			if ($paymentMethodTypeInCloud !== 'card') {
				continue;
			}
			$consentId = (string) $verifiedPaymentConsentInCloud->getId();
			if ('' !== $consentId && empty($consentIdsInDB[$consentId])) {
				$token = new WC_Payment_Token_CC();
				$token->set_gateway_id(Card::GATEWAY_ID);
				$token->set_token($consentId);
				$token->set_user_id($wpUserId);
				$token->set_card_type($this->formatCardType((string) $verifiedPaymentConsentInCloud->getCardBrand()));
				$token->set_last4((string) $verifiedPaymentConsentInCloud->getCardLast4());
				$token->set_expiry_month((string) $verifiedPaymentConsentInCloud->getCardExpiryMonth());
				$token->set_expiry_year((string) $verifiedPaymentConsentInCloud->getCardExpiryYear());
				$token->save();
				self::saveAwxPaymentConsentDetail($verifiedPaymentConsentInCloud, (int) $token->get_id());
			}
		}
	}

	/**
	 * @param StructPaymentConsent $paymentConsent
	 * @param int                  $tokenId
	 * @param string|null          $accountId Account that issued the consent. Pass
	 *                                        it whenever the consent was fetched
	 *                                        under a specific account; omitting it
	 *                                        tags the token with whichever account
	 *                                        is globally active right now.
	 */
	public static function saveAwxPaymentConsentDetail($paymentConsent, $tokenId, $accountId = null): void {
		/** @var StructPaymentConsent $paymentConsent */
		$paymentMethod = $paymentConsent->getPaymentMethod();
		$cardMethod    = is_array( $paymentMethod ) && isset( $paymentMethod['card'] ) && is_array( $paymentMethod['card'] ) ? $paymentMethod['card'] : array();
		$awxPaymentConsentDetail = [
			'fingerprint' => isset( $cardMethod['fingerprint'] ) ? (string) $cardMethod['fingerprint'] : '',
			'payment_method_id' => is_array( $paymentMethod ) && isset( $paymentMethod['id'] ) ? (string) $paymentMethod['id'] : '',
			'payment_consent_id' => (string) $paymentConsent->getId(),
			'number_type' => isset( $cardMethod['number_type'] ) ? (string) $cardMethod['number_type'] : '',
			OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID => (string) $paymentConsent->getCustomerId(),
			'next_triggered_by' => (string) $paymentConsent->getNextTriggeredBy(),
			ConnectedAccount::TOKEN_META_ACCOUNT_ID => null !== $accountId && '' !== $accountId
				? (string) $accountId
				: self::currentOwningAccountId(),
		];
		update_metadata('payment_token', (int) $tokenId, self::TOKEN_META_KEY_CONSENT_DETAIL, $awxPaymentConsentDetail);
	}

	protected static function currentOwningAccountId(): string {
		$current = ClientFactory::current();
		if ( $current instanceof ConnectedAccount && '' !== $current->getAccountId() ) {
			return $current->getAccountId();
		}
		return (string) Util::getAccountId();
	}
	protected function assertTokenBelongsToAccount( $paymentConsentDetail, $routedAccount ) {
		if ( ! $routedAccount instanceof ConnectedAccount || '' === $routedAccount->getAccountId() ) {
			return;
		}
		$tokenAccountId = '';
		if ( is_array( $paymentConsentDetail ) && ! empty( $paymentConsentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ] ) ) {
			$tokenAccountId = (string) $paymentConsentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ];
		}
		if ( '' === $tokenAccountId ) {
			$tokenAccountId = ( new AccountRepository() )->getDefaultAccountId();
		}
		if ( '' === $tokenAccountId ) {
			return;
		}
		if ( $tokenAccountId !== $routedAccount->getAccountId() ) {
			throw new Exception(
				esc_html__(
					'Please choose another payment method or enter a new card.',
					'airwallex-online-payments-gateway'
				)
			);
		}
	}

	public function add_payment_method(): array {
		if ( ! is_user_logged_in() ) {
			wc_add_notice( __( 'User must be logged in.', 'airwallex-online-payments-gateway' ), 'error' );
			return ['result' => 'error'];
		}

		try {
			// There is no order here, so bind the same account the card form was
			// rendered against before creating the customer and pulling consents.
			$account             = $this->bindPreviewAccount();
			$airwallexCustomerId = ( new OrderService() )->getAirwallexCustomerId( get_current_user_id(), $account );
			$this->syncSaveCards((string) $airwallexCustomerId, get_current_user_id());

			return array(
				'result'   => 'success',
				'redirect' => wc_get_account_endpoint_url( 'payment-methods' ),
			);
		} catch ( Exception $e ) {
			$this->logService->error( 'Failed to save payment method.', LogService::exceptionMetadata( $e ), LogService::CARD_ELEMENT_TYPE, RemoteLog::ON_SAVE_CARD_ERROR );
			wc_add_notice( __( 'Unable to save payment method. Please try again.', 'airwallex-online-payments-gateway' ), 'error' );

			return ['result' => 'error'];
		}
	}

	public function registerHooks(): void {
		if ( self::$hooksRegistered ) {
			return;
		}
		self::$hooksRegistered = true;
		add_filter( 'woocommerce_get_customer_payment_tokens', array( Card::class, 'filterTokens' ), 8, 3 );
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
			add_action( 'woocommerce_subscription_validate_payment_meta', [ $this, 'validate_subscription_payment_meta' ], 10, 3 );
			add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $this->id, array( $this, 'update_failing_payment_method' ), 10, 2 );
			add_filter( 'wfocu_subscriptions_get_supported_gateways', [ $this, 'enable_subscription_upsell_support' ] );
		}
	}

	/**
	 * Hide saved cards that belong to another Airwallex account from WooCommerce's
	 * own token list. The cards stay stored, and no Airwallex request is made.
	 *
	 * @param WC_Payment_Token[] $tokens
	 * @param int                $user_id
	 * @param string             $gateway_id
	 * @return WC_Payment_Token[]
	 */
	public static function filterTokens( $tokens, $user_id, $gateway_id ) {
		if ( ! is_array( $tokens ) || empty( $tokens ) || empty( $user_id ) || ( function_exists( 'is_admin' ) && is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) ) {
			return $tokens;
		}
		if ( is_string( $gateway_id ) && '' !== $gateway_id && Card::GATEWAY_ID !== $gateway_id ) {
			return $tokens;
		}
		$visibleAccountId = self::visibleSavedCardAccountId();
		if ( '' === $visibleAccountId ) {
			return $tokens;
		}
		$defaultAccountId = ( new AccountRepository() )->getDefaultAccountId();
		foreach ( $tokens as $index => $token ) {
			if ( ! is_object( $token ) || ! is_callable( array( $token, 'get_gateway_id' ) ) || Card::GATEWAY_ID !== $token->get_gateway_id() ) {
				continue;
			}
			$detail    = get_metadata( 'payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true );
			$accountId = '';
			if ( is_array( $detail ) && ! empty( $detail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ] ) ) {
				$accountId = (string) $detail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ];
			}
			if ( '' === $accountId ) {
				$accountId = $defaultAccountId;
			}
			if ( $accountId !== $visibleAccountId ) {
				unset( $tokens[ $index ] );
			}
		}
		return $tokens;
	}

	/**
	 * Account whose saved cards belong on this screen. Checkout follows the same
	 * routing as the card form. The account page lists every saved card so the
	 * shopper can manage them. Anywhere else the full list is left for savedTokens().
	 *
	 * @return string
	 */
	private static function visibleSavedCardAccountId(): string {
		// getTokens() already filters by the countries posted with that request.
		// Leave its list intact so a session-based account cannot remove them first.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing flag, not form data.
		if ( isset( $_REQUEST['wc-ajax'] ) && is_string( $_REQUEST['wc-ajax'] ) && 'airwallex_get_tokens' === sanitize_key( wp_unslash( $_REQUEST['wc-ajax'] ) ) ) {
			return '';
		}
		$onCheckout = PluginHelper::isCheckoutPage()
			|| ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() );
		$onPayPage  = function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page();
		// The Checkout block paints every saved card once. The browser then shows
		// only the account for the current country or currency. Removing the other
		// accounts here leaves no card to reveal when that value changes.
		if ( $onCheckout && ! $onPayPage && self::checkoutPageUsesBlocks() ) {
			return '';
		}
		if ( $onCheckout ) {
			$customer = function_exists( 'WC' ) && WC() ? WC()->customer : null;
			$billing  = is_object( $customer ) && is_callable( array( $customer, 'get_billing_country' ) ) ? (string) $customer->get_billing_country() : '';
			$shipping = is_object( $customer ) && is_callable( array( $customer, 'get_shipping_country' ) ) ? (string) $customer->get_shipping_country() : '';
			$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
			$accountId = ( new AccountRouter() )->accountIdForSavedCards( $billing, $shipping, $currency );
			return is_string( $accountId ) ? $accountId : '';
		}
		return '';
	}

	/**
	 * Whether the store's checkout page is the Checkout block. Classic checkout
	 * still filters saved cards on the server because it redraws the list.
	 *
	 * @return bool
	 */
	private static function checkoutPageUsesBlocks(): bool {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils' ) ) {
			return false;
		}
		return (bool) \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
	}

	public function deletePaymentMethodAction(): void {
		global $wp;

		if ( isset( $wp->query_vars['delete-payment-method'] ) ) {
			wc_nocache_headers();

			$token_id = absint( $wp->query_vars['delete-payment-method'] );
			$token    = WC_Payment_Tokens::get( $token_id );

			$currentUserId = get_current_user_id();
			if ( ! is_object( $token ) || $currentUserId <= 0 || $currentUserId !== (int) $token->get_user_id( '' ) || ! isset( $_REQUEST['_wpnonce'] ) || ! is_string( $_REQUEST['_wpnonce'] ) || false === wp_verify_nonce( wp_unslash( $_REQUEST['_wpnonce'] ), 'delete-payment-method-' . $token_id ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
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
				if ( Card::GATEWAY_ID === $token->get_gateway_id() && ! $this->disableRemoteConsent( $token ) ) {
					wc_add_notice( __( 'The saved card could not be removed. Please try again.', 'airwallex-online-payments-gateway' ), 'error' );
					wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
					exit();
				}
			}
		}
	}

	public function deletePaymentMethod($tokenId, $token): void {
		if ( ! is_object( $token ) || ! is_callable( array( $token, 'get_gateway_id' ) ) || $token->get_gateway_id() !== Card::GATEWAY_ID ) {
			return;
		}

		$this->disableRemoteConsent( $token );
	}

	/**
	 * Revoke the Airwallex consent on the account that owns this saved card.
	 * WooCommerce deletes the local token after this account-page check, so a
	 * failed revoke must stop that deletion.
	 *
	 * @param WC_Payment_Token $token
	 * @return bool
	 */
	private function disableRemoteConsent( $token ): bool {
		$tokenId = (int) $token->get_id();
		if ( isset( $this->revokedConsentTokenIds[ $tokenId ] ) ) {
			return true;
		}
		$consentId = (string) $token->get_token();
		if ( '' === $consentId ) {
			return false;
		}
		$account = $this->accountForSavedToken( $token );
		if ( $account instanceof ConnectedAccount && '' !== $account->getAccountId() ) {
			ClientFactory::forAccount( $account );
		}
		try {
			( new DisablePaymentConsent() )->setPaymentConsentId( $consentId )->send();
			$this->revokedConsentTokenIds[ $tokenId ] = true;
			return true;
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Failed to disable saved payment consent.',
				LogService::exceptionMetadata( $e ),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_SAVE_CARD_ERROR
			);
			return false;
		}
	}

	/**
	 * @param WC_Payment_Token $token
	 * @return ConnectedAccount|null
	 */
	private function accountForSavedToken( $token ): ?ConnectedAccount {
		$detail = $token->get_meta( self::TOKEN_META_KEY_CONSENT_DETAIL );
		if ( ! is_array( $detail ) ) {
			$detail = get_metadata( 'payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true );
		}
		return self::accountForTokenMeta( $detail );
	}

	/**
	 * Account that issued a saved card, read from its consent meta. Tokens
	 * saved before account tagging carry no account id and belong to the
	 * default account.
	 *
	 * @param mixed                  $consentDetail
	 * @param AccountRepository|null $repository
	 * @return ConnectedAccount|null
	 */
	protected static function accountForTokenMeta( $consentDetail, ?AccountRepository $repository = null ): ?ConnectedAccount {
		$repository = $repository instanceof AccountRepository ? $repository : new AccountRepository();

		$accountId = '';
		if ( is_array( $consentDetail ) && ! empty( $consentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ] ) ) {
			$accountId = (string) $consentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ];
		}
		if ( '' === $accountId ) {
			$accountId = $repository->getDefaultAccountId();
		}
		if ( '' === $accountId ) {
			return null;
		}
		return $repository->getByAccountId( $accountId );
	}

	public function getCustomerClientSecret(): void {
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
		$account = $this->activateSubscriptionAccountForCustomerSecret( $id );
		if ( false === $account ) {
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __('You are not allowed to change payment method for this order.', 'airwallex-online-payments-gateway'),
				],
			]);
			return;
		}
		try {
			$orderService = new OrderService();
			$customerId = $orderService->getAirwallexCustomerId( $id, $account );
			$secretObj = (new GenerateClientSecret())
				->setCustomerId($customerId)
				->send();

			wp_send_json([
				'success' => true,
				'customer_id' => $customerId,
				'client_secret' => $secretObj->getClientSecret(),
			]);
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to get customer client secret.', LogService::exceptionMetadata( $e ), LogService::CARD_ELEMENT_TYPE, RemoteLog::ON_CUSTOMER_ERROR );
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __( 'Unable to initialize payment method. Please try again.', 'airwallex-online-payments-gateway' ),
				],
			]);
		}
	}

	/**
	 * Changing a subscription payment method creates the customer and consent
	 * on the account that subscription already routes to. Returns that account
	 * (or null when there is no order to route by, in which case the storefront
	 * account is bound instead), or false when the order is not the caller's.
	 *
	 * @param int $userId
	 * @return ConnectedAccount|null|false
	 */
	private function activateSubscriptionAccountForCustomerSecret( $userId ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is checked by the caller.
		$orderId = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0;
		if ( $orderId < 1 ) {
			// Adding a card outside a subscription: no order to route by, so use
			// the same account the storefront is displaying.
			return $this->bindPreviewAccount();
		}
		$order = wc_get_order( $orderId );
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_customer_id' ) ) || (int) $order->get_customer_id( '' ) !== (int) $userId ) {
			return false;
		}
		return $this->useAccountForSubscriptionOrder( $order );
	}

	/**
	 * Card replacement stays on the account that already belongs to this
	 * subscription. That is the stored account, or the same routing rule that
	 * selected it at checkout. Renewals charge that account.
	 *
	 * @param WC_Order $order
	 */
	private function useAccountForSubscriptionOrder( $order ): ?ConnectedAccount {
		$account = $this->accountForSubscriptionOrder( $order );
		if ( ! $account instanceof ConnectedAccount || '' === $account->getAccountId() ) {
			return null;
		}
		ClientFactory::forAccount( $account );
		$this->rememberSubscriptionAccount( $order, $account->getAccountId() );
		return $account;
	}

	/**
	 * @param WC_Order $order
	 * @return ConnectedAccount|null
	 */
	private function accountForSubscriptionOrder( $order ): ?ConnectedAccount {
		$stored = $this->storedSubscriptionAccount( $order );
		if ( $stored instanceof ConnectedAccount ) {
			return $stored;
		}
		return ( new AccountRouter() )->assignToOrder( $order );
	}

	/**
	 * @param WC_Order $order
	 * @return ConnectedAccount|null
	 */
	private function storedSubscriptionAccount( $order ): ?ConnectedAccount {
		$repository = new AccountRepository();
		foreach ( $this->subscriptionAccountOrders( $order ) as $candidate ) {
			$storedId = (string) $candidate->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
			if ( '' === $storedId ) {
				continue;
			}
			$account = $repository->getByAccountId( $storedId );
			if ( $account instanceof ConnectedAccount && '' !== $account->getAccountId() ) {
				return $account;
			}
		}
		return null;
	}

	/**
	 * @param WC_Order $order
	 * @return WC_Order[]
	 */
	private function subscriptionAccountOrders( $order ): array {
		$orders = array( $order );
		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) && is_callable( array( $order, 'get_parent_id' ) ) ) {
			$parent = wc_get_order( $order->get_parent_id() );
			if ( $parent ) {
				$orders[] = $parent;
			}
		}
		return $orders;
	}

	/**
	 * @param WC_Order $order
	 * @param string   $accountId
	 */
	private function rememberSubscriptionAccount( $order, string $accountId ): void {
		foreach ( $this->subscriptionAccountOrders( $order ) as $candidate ) {
			if ( '' !== (string) $candidate->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID ) ) {
				continue;
			}
			$candidate->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $accountId );
			$candidate->save();
		}
	}

	public function enqueueScriptsForEmbeddedCard(): void {
		if ( ! $this->isCheckoutContextPage() ) {
			return;
		}

		wp_enqueue_script( 'airwallex-card-js' );
		wp_enqueue_style( 'airwallex-css' );

		$currency = (string) get_woocommerce_currency();
		$changePaymentMethodOrderId = 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce Subscriptions sets this to the subscription id on the change-payment-method page.
		if ( ! empty( $_GET['change_payment_method'] ) && is_string( $_GET['change_payment_method'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same query var as above; only the integer id is kept.
			$changePaymentMethodOrderId = absint( wp_unslash( $_GET['change_payment_method'] ) );
		}
		$orderPayOrder = \Airwallex\Main::getInstance()->authorizedOrderPayOrder();
		if ( $orderPayOrder ) {
			$order = $orderPayOrder['order'];
			if ( is_callable( array( $order, 'get_currency' ) ) ) {
				$currency = (string) $order->get_currency();
			}
			if ( $changePaymentMethodOrderId < 1 ) {
				$changePaymentMethodOrderId = $orderPayOrder['order_id'];
			}
		}

		$cardScriptData = [
			'autoCapture' => $this->is_capture_immediately(),
			'getCustomerClientSecretAjaxUrl' => WC_AJAX::get_endpoint('airwallex_get_customer_client_secret'),
			'getCustomerClientSecretNonce' => wp_create_nonce( 'wc-airwallex-get-customer-client-secret' ),
			'changePaymentMethodOrderId' => $changePaymentMethodOrderId,
			'getCheckoutAjaxUrl' => WC_AJAX::get_endpoint( 'checkout' ),
			'getTokensAjaxUrl' => WC_AJAX::get_endpoint('airwallex_get_tokens'),
			'getTokensNonce' => wp_create_nonce( 'wc-airwallex-get-tokens' ),
			'isLoggedIn' => is_user_logged_in(),
			'isAccountPage' => is_account_page(),
			/* translators: %s: detailed error message returned from the payment provider. */
			'errorMessage' => __( 'An error has occurred. Please check your payment details (%s)', 'airwallex-online-payments-gateway' ),
			'consentErrorMessage' => __( 'Unable to initialize payment method. Please try again.', 'airwallex-online-payments-gateway' ),
			'incompleteMessage' => __( 'Your credit card details are incomplete', 'airwallex-online-payments-gateway' ),
			'resourceAlreadyExistsMessage' => __( 'This payment method has already been saved. Please use a different payment method.', 'airwallex-online-payments-gateway' ),
			'CVC' => __( 'CVC', 'airwallex-online-payments-gateway' ),
			'CVCIsNotCompletedMessage' => __( 'CVC is not completed.', 'airwallex-online-payments-gateway' ),
			'isSkipCVCEnabled' => $this->is_skip_cvc_enabled(),
			'isSaveCardEnabled' => $this->is_save_card_enabled(),
			'containsSubscription' => $this->containsSubscription(),
			'currency' => $currency,
			'isOrderStatusFailedAfterDecline' => get_option( 'airwallex_temporary_order_status_after_decline' ) === 'failed',
			'routing' => ( new AccountRouter() )->savedCardRoutingPayload(),
		];
		wp_add_inline_script( 'airwallex-card-js', 'var awxEmbeddedCardData=' . wp_json_encode($cardScriptData), 'before' );
	}

	public function enqueueScriptForRedirectCard(): void {
		wp_enqueue_script( 'airwallex-redirect-js' );
	}

	public function enqueueAdminScripts(): void {
	}

	public function containsSubscription(): bool {
		if (class_exists('WC_Subscriptions_Cart')) {
			return (bool) WC_Subscriptions_Cart::cart_contains_subscription();
		}
		return false;
	}

	public function get_icon(): string {
		return (string) apply_filters( 'woocommerce_gateway_icon', '<div id="awx-card-logos-classic"></div>', $this->id );
	}

	public function containsAutoshipSubscription(): bool {
		return function_exists('autoship_cart_has_valid_autoship_items') && autoship_cart_has_valid_autoship_items();
	}

	/**
	 * Check if FunnelKit plugin is active
	 *
	 * @return bool
	 */
	public function is_funnelkit_active(): bool {
		return class_exists('WFOCU_Gateway');
	}

	public function payment_fields(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var on the change-payment-method page; only checked for presence.
		if ( (string) $this->get_option( 'checkout_form_type' ) !== 'inline' && ! is_account_page() && empty($_REQUEST['change_payment_method'])) {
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

		// Autoship Cloud renders the checkout form before the guest's WP user is
		// created on submit, and its force-save-cards.js auto-checks #airwallex-save.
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
		echo wp_kses_post( '<p>' . (string) $this->description . '</p>' );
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

	public function get_form_fields(): array {
		$isEmbeddedFieldsAllowed = ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '5.2.0', '>=' ) );
		return (array) apply_filters( // phpcs:ignore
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

	public function change_subscription_payment_method( $order ): array {
		$currentUserId = get_current_user_id();
		$userId = (int) $order->get_customer_id( '' );
		if ( $currentUserId <= 0 || $currentUserId !== $userId ) {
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
		$submittedCustomerId = isset( $_REQUEST['awx_customer_id'] ) && is_string( $_REQUEST['awx_customer_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['awx_customer_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Called from process_payment(), which is gated by WooCommerce's own checkout nonce.
		$consentId = isset( $_REQUEST['awx_consent_id'] ) && is_string( $_REQUEST['awx_consent_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['awx_consent_id'] ) ) : '';
		if ( '' === $submittedCustomerId ) {
			throw new Exception( esc_html__( 'Customer ID is required.', 'airwallex-online-payments-gateway' ) );
		}
		if ( '' === $consentId ) {
			throw new Exception( esc_html__( 'Consent ID is required.', 'airwallex-online-payments-gateway' ) );
		}

		// Validate the new consent on the same account the renewal will charge.
		$account = $this->useAccountForSubscriptionOrder( $order );

		/** @var StructPaymentConsent $paymentConsent */
		$paymentConsent = $this->retrievePaymentConsent( $consentId );
		if ( StructPaymentConsent::STATUS_VERIFIED !== $paymentConsent->getStatus() ) {
			throw new Exception( esc_html__( 'Invalid Airwallex Payment Consent.', 'airwallex-online-payments-gateway' ) );
		}
		$consentCustomerId = (string) $paymentConsent->getCustomerId();
		$currentCustomerId = $this->getAirwallexCustomerIdForUser( $currentUserId, $account );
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
		return ( new RetrievePaymentConsent() )->setPaymentConsentId( (string) $consentId )->send();
	}

	/**
	 * @param int                   $userId
	 * @param ConnectedAccount|null $account
	 * @return string
	 */
	protected function getAirwallexCustomerIdForUser( $userId, ?ConnectedAccount $account = null ): string {
		return (string) ( new OrderService() )->getAirwallexCustomerId( $userId, $account );
	}

	public function process_payment( $order_id ): array {
		try {
			$order   = wc_get_order( $order_id );
			if ( empty( $order ) ) {
				$this->logService->debug( __METHOD__ . ' - can not find order', array( 'orderId' => $order_id ) );
				throw new Exception( esc_html__( 'Airwallex payment error: can not find order', 'airwallex-online-payments-gateway' ) );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Called from WooCommerce process_payment(), which is gated by WC's own checkout nonce; value is compared against a known literal.
			if (isset($_REQUEST['is_change_payment_method']) && $_REQUEST['is_change_payment_method'] === 'true' && function_exists('wcs_is_subscription') && wcs_is_subscription($order)) {
				return $this->change_subscription_payment_method( $order );
			}

			$this->recordAirwallexGatewayOnOrder( $order );

			// Route the order to a connected account up front so a saved card
			// (payment consent) can be validated against the destination account
			// before it is used (RFC §5.9). assignToOrder() is idempotent.
			$routedAccount = ( new AccountRouter() )->assignToOrder( $order );
			// Activate the routed account now so any payment-consent retrieval and
			// token tagging below happen under the correct account (the intent is
			// created under the same account via ClientFactory::forCheckout()).
			if ( $routedAccount instanceof ConnectedAccount ) {
				ClientFactory::forAccount( $routedAccount );
			}

			$orderService         = new OrderService();
			$airwallexCustomerId  = null;
			$containsSubscription = $orderService->containsSubscription( $order->get_id() );
			$currentUserId        = get_current_user_id();
			$orderUserMatches     = (int) $order->get_customer_id( '' ) === $currentUserId;

			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WooCommerce process_payment() which is gated by WC's checkout nonce; the value is cast to int via WC_Payment_Tokens::get() lookup below.
			$tokenIdFromRequest = isset( $_POST['token'] ) ? absint( wp_unslash( $_POST['token'] ) ) : 0;
			$paymentMethodId = '';
			if ($tokenIdFromRequest) {
				$token = WC_Payment_Tokens::get( $tokenIdFromRequest );
				if ( ! $token instanceof WC_Payment_Token ) {
					throw new Exception( __( 'Invalid saved payment method.', 'airwallex-online-payments-gateway' ) );
				}
				if ( $currentUserId <= 0 || ! $orderUserMatches || (int) $token->get_user_id( '' ) !== $currentUserId ) {
					throw new Exception( __( "This token doesn't belong to the current user.", 'airwallex-online-payments-gateway' ) );
				}
				$paymentConsentDetail = get_metadata('payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true);
				$this->assertTokenBelongsToAccount( $paymentConsentDetail, $routedAccount );
				if ( ! is_array( $paymentConsentDetail ) || empty( $paymentConsentDetail ) ) {
					/** @var StructPaymentConsent $paymentConsent */
					$paymentConsent = (new RetrievePaymentConsent())->setPaymentConsentId($token->get_token() )->send();
					self::saveAwxPaymentConsentDetail(
						$paymentConsent,
						$token->get_id(),
						$routedAccount instanceof ConnectedAccount ? $routedAccount->getAccountId() : null
					);
					$paymentMethod = $paymentConsent->getPaymentMethod();
					$paymentMethodId = is_array( $paymentMethod ) && isset( $paymentMethod['id'] ) ? (string) $paymentMethod['id'] : '';
					$airwallexCustomerId = (string) $paymentConsent->getCustomerId();
				} else {
					$paymentMethodId = isset( $paymentConsentDetail['payment_method_id'] ) ? (string) $paymentConsentDetail['payment_method_id'] : '';
					$airwallexCustomerId = isset( $paymentConsentDetail[OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID] ) ? (string) $paymentConsentDetail[OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID] : '';
				}
			} else if ( $currentUserId > 0 && $orderUserMatches && ( $containsSubscription || is_user_logged_in() || $this->containsAutoshipSubscription() ) ) {
				// Both WooCommerce Subscriptions and Autoship Cloud disable guest
				// checkout and require account creation, which WC_Checkout::process_customer()
				// (and Store API process_customer()) runs before process_payment(),
				// calling wc_set_customer_auth_cookie() -> wp_set_current_user().
				// Thus $currentUserId is already > 0 and matches the order owner here.
				// The intent below is created on $routedAccount, so the customer
				// has to come from that account too.
				$airwallexCustomerId = $orderService->getAirwallexCustomerId( $currentUserId, $routedAccount );
			}
			$this->logService->debug( __METHOD__ . ' - before create intent', array( 'orderId' => $order_id ) );
			$paymentIntent = ClientFactory::forCheckout( $order )->createPaymentIntent( $order->get_total(), $order->get_id(), $this->is_submit_order_details(), $airwallexCustomerId, self::PAYMENT_METHOD_TYPE_NAME );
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

			if ( function_exists( 'WC' ) && WC() && WC()->session ) {
				WC()->session->set( 'airwallex_order', $order_id );
				WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );
			}
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();


			$result = ['result' => 'success'];
			if ( 'redirect' === $this->get_option( 'checkout_form_type' ) && ! $tokenIdFromRequest ) {
				$redirectUrl = $this->get_payment_url( 'airwallex_payment_method_card' );
				$redirectUrl .= ( strpos( $redirectUrl, '?' ) === false ) ? '?' : '&';
				$redirectUrl .= 'order_id=' . $order_id . '&order_ref=' . rawurlencode( (string) $order->get_order_key() );
				$result['redirect'] = $redirectUrl;
			} else {
				$result += [
					'paymentIntent' => $paymentIntent->getId(),
					'orderId'       => $order_id,
					'orderKey'      => (string) $order->get_order_key(),
					'createConsent' => ! empty( $airwallexCustomerId ) && $containsSubscription,
					'customerId'    => ! empty( $airwallexCustomerId ) ? $airwallexCustomerId : '',
					'currency'      => (string) $order->get_currency( '' ),
					'clientSecret'  => (string) $paymentIntent->getClientSecret(),
				];
				if ($tokenIdFromRequest) {
					$result['paymentMethodId'] = $paymentMethodId;
					$result['customerId'] = $airwallexCustomerId;
					$result['tokenId'] = $tokenIdFromRequest;
				}
			}

			return $result;
		} catch ( Exception $e ) {
			$this->logService->error(
				'Card payment intent creation failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			$savedCardMismatch = __( 'Please choose another payment method or enter a new card.', 'airwallex-online-payments-gateway' );
			if ( $e->getMessage() === esc_html( $savedCardMismatch ) ) {
				throw new Exception( esc_html( $savedCardMismatch ) );
			}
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
	public function capture( WC_Order $order, $amount = null ): void {
		$paymentIntentId = (string) $order->get_transaction_id();
		if ( '' === $paymentIntentId ) {
			throw new Exception( 'No Airwallex payment intent found for this order: ' . esc_html( (string) $order->get_id() ) );
		}
		// Account stored on the order. An order with no marker uses the current default.
		ClientFactory::forOrder( $order );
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
				$this->logService->error(
					'Card payment capture did not complete.',
					array(
						'payment_intent_id' => $paymentIntentId,
						'order_id'          => $order->get_id(),
						'status'            => $paymentIntentAfterCapture->getStatus(),
						'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
					),
					LogService::CARD_ELEMENT_TYPE,
					RemoteLog::ON_PAYMENT_CAPTURE_ERROR
				);
				$order->add_order_note( 'Airwallex payment failed capture' );
			}
		} catch ( Exception $e ) {
			$this->logService->error(
				'Card payment capture failed.',
				LogService::exceptionMetadata(
					$e,
					array(
						'payment_intent_id' => $paymentIntentId,
						'order_id'          => $order->get_id(),
					)
				),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CAPTURE_ERROR
			);
			$order->add_order_note( 'Airwallex payment failed capture: ' . $e->getMessage() );
			throw new Exception( esc_html( 'Airwallex capture error: ' . $e->getMessage() ) );
		}
	}

	public function is_captured( $order ): bool {
		$paymentIntentId = (string) $order->get_transaction_id();
		if ( '' === $paymentIntentId ) {
			$paymentIntentId = (string) $order->get_meta( OrderService::META_KEY_INTENT_ID );
		}
		if ( '' === $paymentIntentId ) {
			return false;
		}
		ClientFactory::forOrder( $order );
		/** @var StructPaymentIntent $paymentIntent */
		$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
		return (bool) $paymentIntent->isCaptured();
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_capture_immediately(): bool {
		return in_array( $this->get_option( 'capture_immediately' ), array( true, 'yes' ), true );
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_save_card_enabled(): bool {
		return in_array( $this->get_option( 'save_card_enabled' ), array( true, 'yes' ), true );
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_skip_cvc_enabled(): bool {
		return in_array( $this->get_option( 'skip_cvc_enabled' ), array( true, 'yes' ), true );
	}

	public function output( $attrs ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Shortcode landing page reached via redirect; order_id is only checked for presence and validated through getOrderFromRequest() below.
		if ( is_admin() || ! function_exists( 'WC' ) || ! WC() || empty( WC()->session ) || empty($_GET['order_id']) ) {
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
			$orderId = (int) $order->get_id();
			$paymentIntentId = (string) $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = (string) $paymentIntent->getClientSecret();
			$airwallexCustomerId       = (string) $paymentIntent->getCustomerId();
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
			$this->logService->error(
				'Card payment page render failed.',
				LogService::exceptionMetadata( $e ),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	public static function getMetaData(): array {
		$settings = self::getSettings();
		$settings = is_array( $settings ) ? $settings : array();

		$data = [
			'enabled' => isset($settings['enabled']) ? (string) $settings['enabled'] : 'no',
			'checkout_form_type' => isset($settings['checkout_form_type']) ? (string) $settings['checkout_form_type'] : '',
		];

		return $data;
	}

	public static function getDescriptorSetting(): string {
		$settings = self::getSettings();
		$settings = is_array( $settings ) ? $settings : array();

		/* translators: Placeholder 1: Order number. */
		return isset( $settings['payment_descriptor'] ) ? (string) $settings['payment_descriptor'] : __( 'Your order %order%', 'airwallex-online-payments-gateway' );
	}

	public function getTokens(): void {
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
			$billingCountry = isset( $_REQUEST['billing_country'] ) && is_string( $_REQUEST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['billing_country'] ) ) : '';
			$shippingCountry = isset( $_REQUEST['shipping_country'] ) && is_string( $_REQUEST['shipping_country'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['shipping_country'] ) ) : '';
			$currency = isset( $_REQUEST['currency'] ) && is_string( $_REQUEST['currency'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['currency'] ) ) : '';
			// Route first: the customer id returned here must belong to the same
			// account as the tokens listed below, or the front end pairs a
			// customer from one account with cards from another.
			$accountId = ( new AccountRouter() )->accountIdForSavedCards( $billingCountry, $shippingCountry, $currency );
			$customerId = OrderService::getInstance()->getAirwallexCustomerIdForAccountId( $id, (string) $accountId );
			wp_send_json([
				'success' => true,
				'tokens' => $this->savedTokens( $accountId ),
				'customer_id' => $customerId,
			]);
		} catch (Exception $e) {
			LogService::getInstance()->error(
				'Failed to resolve Airwallex customer ID for saved cards.',
				LogService::exceptionMetadata( $e ),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_CUSTOMER_ERROR
			);
			wp_send_json([
				'success' => false,
				'error' => [
					'message' => __( "We couldn't load your saved payment methods. Please try again.", 'airwallex-online-payments-gateway' ),
				],
			]);
		}
	}

	public function savedTokens( $onlyAccountId = null ): array {
		$tokens = WC_Payment_Tokens::get_customer_tokens(get_current_user_id());
		$filterAccountId = is_string( $onlyAccountId ) ? $onlyAccountId : '';
		$defaultAccountId = ( new AccountRepository() )->getDefaultAccountId();

		$result = [];
		/** @var WC_Payment_Token_CC $token */
		foreach ($tokens as $token) {
			if ($token->get_gateway_id() === Card::GATEWAY_ID) {
				$paymentConsentDetail = get_metadata('payment_token', $token->get_id(), self::TOKEN_META_KEY_CONSENT_DETAIL, true);
				$numberType = (string) get_metadata('payment_token', $token->get_id(), 'number_type', true);
				if ('' === $numberType && is_array($paymentConsentDetail) && isset($paymentConsentDetail['number_type'])) {
					$numberType = (string) $paymentConsentDetail['number_type'];
				}
				$accountId = '';
				if ( is_array( $paymentConsentDetail ) && ! empty( $paymentConsentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ] ) ) {
					$accountId = (string) $paymentConsentDetail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ];
				}
				if ( '' === $accountId ) {
					$accountId = $defaultAccountId;
				}
				if ( '' !== $filterAccountId && $accountId !== $filterAccountId ) {
					continue;
				}
				$cardType = (string) $token->get_card_type();
				$result[$token->get_id()] = [
					'id' => $token->get_id(),
					'last4' => (string) $token->get_last4(),
					'type' => $cardType,
					'formatted_type' => $this->formatCardType($cardType),
					'expiry_month' => (string) $token->get_expiry_month(),
					'expiry_year' => (string) $token->get_expiry_year(),
					'number_type' => $numberType,
					'is_hide_cvc_element' => $this->is_skip_cvc_enabled() && in_array($numberType, ['EXTERNAL_NETWORK_TOKEN', 'AIRWALLEX_NETWORK_TOKEN'], true),
				];
			}
		}
		return $result;
	}

	public function formatCardType( $brand ): string {
		$brand  = (string) $brand;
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
