<?php

namespace Airwallex\Gateways;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\AccountRouter;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Main;
use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\RequestException;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentConsent\Retrieve as RetrievePaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentConsent as StructPaymentConsent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use Exception;
use Airwallex\Services\CacheService;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\PaymentMethodType\GetList as GetPaymentMethodTypesList;
use WC_HTTPS;
use WC_Order;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Confirm as ConfirmPaymentIntentRequest;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Refund\Create as CreateRefund;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Refund as StructRefund;

trait AirwallexGatewayTrait {
	public static function getInstance() {
		if ( empty( static::$instance ) ) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	public $iconOrder = array(
		'card_visa'       => 1,
		'card_mastercard' => 2,
		'card_amex'       => 3,
		'card_jcb'        => 4,
	);

	public $paymentMethodType;

	public static function paymentMethodTypeNames() {
		return [
			'wechatpay' => __('WeChat Pay', 'airwallex-online-payments-gateway'),
			'klarna' => __('Klarna', 'airwallex-online-payments-gateway'),
			'afterpay' => __('Afterpay', 'airwallex-online-payments-gateway'),
			'pos' => __('POS', 'airwallex-online-payments-gateway'),
			'card' => __('Card', 'airwallex-online-payments-gateway'),
		];
	}

	public function get_settings_url() {
		return get_admin_url( null, 'admin.php?page=wc-settings&tab=checkout&section=airwallex_general' );
	}
	
	public function get_onboarding_url() {
		return get_admin_url( null, 'admin.php?page=wc-settings&tab=checkout&section=airwallex_general' );
	}

	/**
	 * Record which Airwallex gateway initiated payment on this order.
	 * The WooCommerce payment method is applied on payment success, not here, so a
	 * subsequent failed attempt via another gateway cannot permanently overwrite it.
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	protected function recordAirwallexGatewayOnOrder( $order ) {
		if ( empty( $order ) || empty( $this->id ) ) {
			return;
		}

		$order->update_meta_data( OrderService::META_KEY_AIRWALLEX_GATEWAY_ID, $this->id );
		$order->save();
	}

	public function getPaymentLogos() {
		$logos = [];
		try {
			$activePaymentMethodTypeItems = $this->getActivePaymentMethodTypeItems();
			foreach ($activePaymentMethodTypeItems as $paymentMethodType) {
				if ( 'card' === $paymentMethodType->getName() ) {
					$prefix     = $paymentMethodType->getName() . '_';
					$subMethods = $paymentMethodType->getCardSchemes();
				} else {
					$prefix     = '';
					$subMethods = $paymentMethodType->getResources();
				}
				if ( isset( $subMethods['logos']['svg'] ) ) {
					$logos[ $prefix . $paymentMethodType->getName() ] = $subMethods['logos']['svg'];
				} else {
					foreach ( $subMethods as $subMethod ) {
						if ( isset( $subMethod['resources']['logos']['svg'] ) ) {
							$logos[ $prefix . $subMethod['name'] ] = $subMethod['resources']['logos']['svg'];
						}
					}
				}
			}
			$logos = $this->sort_icons( $logos );

			return $logos;
		} catch ( Exception $e ) {
			$this->logService->error( 'Failed to get payment logos.', LogService::exceptionMetadata( $e ) );
		}
		return $logos;
	}
	
	public function sort_icons( $iconArray ) {
		uksort(
			$iconArray,
			function ( $a, $b ) {
				$orderA = isset( $this->iconOrder[ $a ] ) ? $this->iconOrder[ $a ] : 999;
				$orderB = isset( $this->iconOrder[ $b ] ) ? $this->iconOrder[ $b ] : 999;
				return $orderA - $orderB;
			}
		);
		return $iconArray;
	}

	public function is_submit_order_details(): bool {
		return in_array( get_option( 'airwallex_submit_order_details' ), array( 'yes', 1, true, '1' ), true );
	}

	public function temporary_order_status_after_decline(): string {
		$temporaryOrderStatus = get_option( 'airwallex_temporary_order_status_after_decline' );
		return is_string( $temporaryOrderStatus ) && '' !== $temporaryOrderStatus ? $temporaryOrderStatus : 'pending';
	}

	public function is_sandbox(): bool {
		return in_array( get_option( 'airwallex_enable_sandbox' ), array( true, 'yes' ), true );
	}

	public function isRemoteLoggingEnabled(): bool {
		return LogService::isRemoteLogActive();
	}

	public function getPaymentFormTemplate(): string {
		return (string) get_option( 'airwallex_payment_page_template', '' );
	}

	public function get_payment_url( $type ) {
		$template = get_option( 'airwallex_payment_page_template' );
		if ( 'wordpress_page' === $template ) {
			return $this->getPaymentPageUrl( $type );
		}

		return WC()->api_request_url( static::ROUTE_SLUG );
	}

	public function needs_setup(): bool {
		return true;
	}

	public function get_payment_confirmation_url($orderId = '', $intentId = '') {
		$url = WC()->api_request_url( Main::ROUTE_SLUG_CONFIRMATION );
		if ( empty( $orderId ) ) {
			return $url;
		}
		$url .= strpos($url, '?') !== false ? '&' : '?';
		$url .= 'order_id=' . rawurlencode( (string) $orderId ) . '&intent_id=' . rawurlencode( (string) $intentId );
		$order = wc_get_order( $orderId );
		if ( $order ) {
			$url .= '&order_ref=' . rawurlencode( $order->get_order_key() );
		}
		return $url;
	}

	public function init_settings() {
		parent::init_settings();
		$this->enabled = ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'] ? 'yes' : 'no';
	}

	public function getPaymentPageUrl( $type, $fallback = '' ) {
		$pageId    = get_option( $type . '_page_id' );
		$permalink = ! empty( $pageId ) ? get_permalink( $pageId ) : '';

		if ( empty( $permalink ) ) {
			$permalink = empty( $fallback ) ? get_home_url() : $fallback;
		}

		return $permalink;
	}

	public static function getSettings(): array {
		$settings = get_option( AIRWALLEX_PLUGIN_NAME . self::GATEWAY_ID . '_settings', [] );
		return is_array( $settings ) ? $settings : [];
	}

	public function do_subscription_payment( $amount, $order ) {
		try {
			$subscriptionId  = $order->get_meta( '_subscription_renewal' );
			$subscription    = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscriptionId ) : null;
			if ( ! is_object( $subscription ) ) {
				throw new Exception( 'Subscription not found for renewal order: ' . $order->get_id() );
			}
			$originalOrderId = is_callable( array( $subscription, 'get_parent' ) ) ? $subscription->get_parent() : 0;
			$originalOrder   = $originalOrderId ? wc_get_order( $originalOrderId ) : null;
			if ( '' === (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID ) ) {
				$subscriptionAccountId = (string) $subscription->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
				$parentAccountId       = is_object( $originalOrder ) ? (string) $originalOrder->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID ) : '';
				$accountId             = '' !== $subscriptionAccountId ? $subscriptionAccountId : $parentAccountId;
				if ( '' !== $accountId ) {
					$order->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $accountId );
					$order->save();
				}
			}
			$airwallexCustomerId        = $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID ) ?: ( is_object( $originalOrder ) ? $originalOrder->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID ) : '' );
			$airwallexPaymentConsentId  = $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID ) ?: ( is_object( $originalOrder ) ? $originalOrder->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID ) : '' );
			$airwallexPaymentMethodType = $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_PAYMENT_METHOD_TYPE ) ?: ( is_object( $originalOrder ) ? $originalOrder->get_meta( OrderService::META_KEY_AIRWALLEX_PAYMENT_METHOD_TYPE ) : '' );
			$paymentIntent              = ClientFactory::forOrder( $order )->createPaymentIntent( $amount, $order->get_id(), false, $airwallexCustomerId, $airwallexPaymentMethodType );
			$order->update_meta_data( OrderService::META_KEY_ORDER_ORIGINAL_CURRENCY, $order->get_currency() );
			$order->update_meta_data( OrderService::META_KEY_ORDER_ORIGINAL_AMOUNT, $amount );
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			if ( '' === (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID ) ) {
				$chargedAccount = ClientFactory::current();
				if ( $chargedAccount instanceof ConnectedAccount && '' !== $chargedAccount->getAccountId() ) {
					$order->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $chargedAccount->getAccountId() );
				}
			}
			$order->save();
			/** @var StructPaymentIntent $paymentIntent */
			if ( $paymentIntent->isAuthorized() || $paymentIntent->isCaptured() ) {
				OrderService::getInstance()->setPaymentSuccess( $order, $paymentIntent, __METHOD__ );
				return;
			}
			/** @var StructPaymentIntent $paymentIntentAfterCapture */
			$paymentIntentAfterCapture = ( new ConfirmPaymentIntentRequest() )
				->setPaymentIntentId( $paymentIntent->getId() )
				->setPaymentConsentId( $airwallexPaymentConsentId )
				->send();

			if ( $paymentIntentAfterCapture->isAuthorized() || $paymentIntentAfterCapture->isCaptured() ) {
				OrderService::getInstance()->setPaymentSuccess( $order, $paymentIntentAfterCapture, __METHOD__ );
				return;
			}

			LogService::getInstance()->error(
				'Subscription payment capture failed.',
				array(
					'payment_intent_id' => $paymentIntent->getId(),
					'order_id'          => $order->get_id(),
					'status'            => $paymentIntentAfterCapture->getStatus(),
					'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
				),
				'',
				RemoteLog::ON_PAYMENT_CAPTURE_ERROR
			);
			$order->add_order_note( 'Airwallex payment failed capture' );
			throw new Exception( 'Airwallex payment failed capture: ' . $paymentIntent->getId() );
		} catch ( Exception $e ) {
			$this->markSubscriptionPaymentFailed( $order, $e->getMessage() );
			LogService::getInstance()->error(
				'Subscription payment confirmation failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order->get_id() ) ),
				'',
				RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
			);
		}
	}

	/**
	 * Record a renewal payment failure on this renewal order.
	 *
	 * Subscriptions 7.9+ handles failing the order, updating the subscription, and
	 * applying any configured payment retry rule (which may move the order back to
	 * pending). Do not overwrite the order status back to failed afterward.
	 * Older releases only expose payment_failed(), which marks the latest related
	 * order instead, so fall back to failing only this renewal order.
	 *
	 * @param WC_Order $order  Renewal order.
	 * @param string   $reason Failure reason.
	 * @return void
	 */
	private function markSubscriptionPaymentFailed( $order, $reason = '' ) {
		$subscriptionId = is_object( $order ) && is_callable( array( $order, 'get_meta' ) )
			? $order->get_meta( '_subscription_renewal' )
			: 0;
		$subscription   = ( $subscriptionId && function_exists( 'wcs_get_subscription' ) )
			? wcs_get_subscription( $subscriptionId )
			: null;

		if ( is_object( $subscription ) && is_callable( array( $subscription, 'payment_failed_for_related_order' ) ) ) {
			if ( '' !== (string) $reason && is_object( $order ) && is_callable( array( $order, 'add_order_note' ) ) ) {
				$order->add_order_note( $reason );
			}
			$subscription->payment_failed_for_related_order( 'on-hold', $order );
			return;
		}

		if ( is_object( $order ) && is_callable( array( $order, 'update_status' ) ) ) {
			$alreadyFailed = is_callable( array( $order, 'has_status' ) ) && $order->has_status( 'failed' );
			if ( ! $alreadyFailed ) {
				$order->update_status( 'failed', $reason );
			}
		}
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$orderService = OrderService::getInstance();
		if ( ! $orderService->acquireOrderRefundLock( $order_id ) ) {
			return new \WP_Error( 'error', __( 'Unable to lock the order for refund.', 'airwallex-online-payments-gateway' ) );
		}

		try {
			return $this->processRefundWithOrderLock( $order_id, $amount, $reason );
		} catch ( RequestException $e ) {
			$error = json_decode( $e->getMessage(), true );
			LogService::getInstance()->error(
				'Order refund request failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				'',
				RemoteLog::ON_REFUND_ERROR
			);
			if ( is_array( $error ) && isset( $error['message'] ) ) {
				return new \WP_Error( 'error', 'Refund failed: ' . $error['message'] );
			}
			return new \WP_Error( 'error', 'Refund failed: ' . $e->getMessage() );
		} catch ( \Exception $e ) {
			LogService::getInstance()->error(
				'Order refund failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				'',
				RemoteLog::ON_REFUND_ERROR
			);
			return new \WP_Error( 'error', 'Refund failed: ' . $e->getMessage() );
		} finally {
			$orderService->releaseOrderRefundLock( $order_id );
		}
	}

	private function processRefundWithOrderLock( $order_id, $amount, $reason ) {
		$orderService = OrderService::getInstance();
		$order        = $orderService->reloadOrder( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'error', __( 'Order not found.', 'airwallex-online-payments-gateway' ) );
		}

		$paymentIntentId = $order->get_transaction_id();
		if ( empty( $paymentIntentId ) ) {
			$paymentIntentId = $order->get_meta( OrderService::META_KEY_INTENT_ID );
		}
		if ( empty( $paymentIntentId ) ) {
			return new \WP_Error( 'error', __( 'Airwallex payment intent was not found for this order.', 'airwallex-online-payments-gateway' ) );
		}

		// Account stored on the order. An order with no marker uses the current default.
		ClientFactory::forOrder( $order );

		$requestId = $orderService->getRefundRequestId( $order, $amount, $reason );

		$refund = ( new CreateRefund() )
			->setPaymentIntentId( $paymentIntentId )
			->setAmount( $amount )
			->setCurrency( $order->get_currency() )
			->setReason( $reason )
			->setRequestId( $requestId )
			->send();

		$metaKey = OrderService::META_REFUND_ID . $refund->getId();
		if ( $order->meta_exists( $metaKey ) ) {
			throw new Exception( esc_html( 'refund ' . $refund->getId() . ' already exists.' ), 1 );
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: Airwallex refund ID. */
				__( 'Airwallex refund initiated: %s', 'airwallex-online-payments-gateway' ),
				$refund->getId()
			)
		);
		$order->add_meta_data(
			$metaKey,
			array(
				'status'     => StructRefund::STATUS_RECEIVED,
				'amount'     => $amount,
				'reason'     => (string) $reason,
				'request_id' => $requestId,
				'created_at' => time(),
			)
		);
		$order->save();
		LogService::getInstance()->debug( __METHOD__ . " - Order: {$order_id}, refund initiated, {$refund->getId()}" );

		return true;
	}

	public function getOrderFromRequest($referrer = '') {
		$orderId = 0;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect-back and payment page handler. order_id is cast to (int); access is authorized by the order key or the checkout session below, not by a nonce.
		if (!empty($_GET['order_id'])) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect-back and payment page handler. order_id is cast to (int); access is authorized by the order key or the checkout session below, not by a nonce.
			$orderId = (int) $_GET['order_id'];
		}

		if ( empty( $orderId ) && function_exists( 'WC' ) && WC() && WC()->session ) {
			$orderId = (int) WC()->session->get( 'airwallex_order', 0 );
		}

		if ( empty( $orderId ) && function_exists( 'WC' ) && WC() && WC()->session ) {
			$orderId = (int) WC()->session->get( 'order_awaiting_payment', 0 );
		}

		if (empty($orderId)) {
			$errorMessage = 'Unable to retrieve a valid order ID.';
			$diagnosticParams = [
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Diagnostic logging of the redirect-back query string; cast to int and not used for any state change.
				'order_id'   => isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : null,
				'error_code' => RemoteLog::ERROR_CODE_ORDER_NOT_FOUND,
			];
			LogService::remoteError( $errorMessage, RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR, $diagnosticParams);
			throw new Exception( esc_html__( 'Unable to retrieve a valid order ID.', 'airwallex-online-payments-gateway' ) );
		}

		$order = wc_get_order( $orderId );
		if ( empty($order) ) {
			$errorMessage = 'Unable to retrieve a valid order.';
			$diagnosticParams = [
				'order_id'   => $orderId,
				'error_code' => RemoteLog::ERROR_CODE_ORDER_NOT_FOUND,
			];
			LogService::remoteError( $errorMessage, RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR, $diagnosticParams);
			throw new Exception( esc_html__( 'Unable to retrieve a valid order.', 'airwallex-online-payments-gateway' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Order key is the authorization secret for this order; wc_clean() sanitizes the value.
		$orderKey = isset( $_GET['order_ref'] ) && is_string( $_GET['order_ref'] ) ? wc_clean( wp_unslash( $_GET['order_ref'] ) ) : '';
		if ( ! is_string( $orderKey ) ) {
			$orderKey = '';
		}
		$storedOrderKey = (string) $order->get_order_key();
		$keyMatches     = ( '' !== $orderKey && hash_equals( $storedOrderKey, $orderKey ) );
		if ( ! $keyMatches && ! $this->sessionOwnsOrder( $order ) ) {
			throw new Exception( esc_html__( 'You are not authorized to view this order.', 'airwallex-online-payments-gateway' ) );
		}

		return $order;
	}

	protected function sessionOwnsOrder( $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}

		$orderId = (int) $order->get_id();
		if ( $orderId <= 0 ) {
			return false;
		}

		$sessionOrderIds = array(
			(int) WC()->session->get( 'airwallex_order', 0 ),
			(int) WC()->session->get( 'order_awaiting_payment', 0 ),
		);

		return in_array( $orderId, $sessionOrderIds, true );
	}

	public function add_subscription_payment_meta( $paymentMeta, $subscription ) {
		$subscription->read_meta_data( true );
		$paymentMeta[ $this->id ] = [
			'post_meta' => [
				OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID => [
					'value' => $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, true ),
					'label' => 'Airwallex Customer ID',
				],
				OrderService::META_KEY_AIRWALLEX_CONSENT_ID   => [
					'value' => $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, true ),
					'label' => 'Airwallex Payment Consent ID',
				],
			],
		];

		return $paymentMeta;
	}

	/**
	 * Check the payment meta an admin saved against the consent it names.
	 *
	 * @param string            $paymentMethodId
	 * @param array             $paymentMethodData
	 * @param \WC_Subscription  $subscription      Absent on Subscriptions versions
	 *                                             that fire the hook with two arguments.
	 */
	public function validate_subscription_payment_meta( $paymentMethodId, $paymentMethodData, $subscription = null ) {
		if ( $paymentMethodId === $this->id ) {
			if ( empty( $paymentMethodData['post_meta'][OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID]['value'] ) ) {
				throw new Exception( esc_html__('"Airwallex Customer ID" is required.', 'airwallex-online-payments-gateway') );
			}
			if ( empty( $paymentMethodData['post_meta'][OrderService::META_KEY_AIRWALLEX_CONSENT_ID]['value'] ) ) {
				throw new Exception( esc_html__('"Airwallex Payment Consent ID" is required.', 'airwallex-online-payments-gateway') );
			}
			$consentId = $paymentMethodData['post_meta'][OrderService::META_KEY_AIRWALLEX_CONSENT_ID]['value'];
			$retrieve  = function () use ( $consentId ) {
				return (new RetrievePaymentConsent())->setPaymentConsentId($consentId)->send();
			};
			// The consent lives on the subscription's account. Reading it under
			// whichever account happens to be current rejects valid details
			// whenever the subscription is not on the default account.
			$account = $this->subscriptionAccount( $subscription );
			try {
				/** @var StructPaymentConsent $paymentConsent */
				$paymentConsent = $account instanceof ConnectedAccount
					? ClientFactory::withAccount( $account, $retrieve )
					: $retrieve();
			} catch ( Exception $e ) {
				LogService::getInstance()->error( 'Failed to retrieve payment consent.', LogService::exceptionMetadata( $e ), '', RemoteLog::ON_SAVE_CARD_ERROR );
				throw new Exception( esc_html__( 'Invalid Airwallex Payment Consent.', 'airwallex-online-payments-gateway' ) );
			}
			if ( empty($paymentConsent->getStatus()) || $paymentConsent->getStatus() !== StructPaymentConsent::STATUS_VERIFIED ) {
				throw new Exception( esc_html__("Invalid Airwallex Payment Consent.", 'airwallex-online-payments-gateway') );
			}
			if ( $paymentConsent->getCustomerId() !== $paymentMethodData['post_meta'][OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID]['value'] ) {
				throw new Exception( esc_html__('The provided "Airwallex Customer ID" does not match the associated "Airwallex Payment Consent ID".', 'airwallex-online-payments-gateway') );
			}
		}
	}

	/**
	 * Resolve the connected account a subscription is billed on, falling back to
	 * the parent order's marker and then to the default account.
	 *
	 * @param \WC_Subscription|null $subscription
	 * @param AccountRepository|null $repository
	 * @return ConnectedAccount|null
	 */
	protected function subscriptionAccount( $subscription, ?AccountRepository $repository = null ): ?ConnectedAccount {
		$repository = $repository instanceof AccountRepository ? $repository : new AccountRepository();

		$accountId = '';
		if ( is_object( $subscription ) && is_callable( array( $subscription, 'get_meta' ) ) ) {
			$accountId = (string) $subscription->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID, true );
			if ( '' === $accountId && is_callable( array( $subscription, 'get_parent' ) ) ) {
				$parent = $subscription->get_parent();
				if ( is_object( $parent ) && is_callable( array( $parent, 'get_meta' ) ) ) {
					$accountId = (string) $parent->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID, true );
				}
			}
		}
		if ( '' === $accountId ) {
			$accountId = (string) $repository->getDefaultAccountId();
		}
		if ( '' === $accountId ) {
			return null;
		}
		return $repository->getByAccountId( $accountId );
	}

	/**
	 * @param \WC_Subscription $subscription
	 * @param \WC_Order        $order
	 */
	public function update_failing_payment_method( $subscription, $order ) {
		$subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, $order->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, true ) );
		$subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, $order->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, true ) );
		$accountId = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID, true );
		if ( '' !== $accountId ) {
			$subscription->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $accountId );
		}
		$subscription->save();
	}

	/**
	 * Activate the account the storefront should display, and return it so
	 * callers can pass it on instead of reading it back implicitly.
	 *
	 * @return ConnectedAccount|null
	 */
	public function bindPreviewAccount(): ?ConnectedAccount {
		$account = ( new AccountRouter() )->resolveForPreview();
		if ( $account instanceof ConnectedAccount && '' !== $account->getAccountId() ) {
			ClientFactory::forAccount( $account );
			return $account;
		}
		return null;
	}

	protected function previewMerchantInfo(): array {
		$account = ( new AccountRouter() )->resolveForPreview();
		if ( ! $account instanceof ConnectedAccount || '' === $account->getAccountId() ) {
			return Util::getMerchantInfoFromJwtToken() ?: array();
		}
		try {
			$token     = ClientFactory::forAccount( $account )->getToken();
			$accountId = Util::accountIdFromJwt( is_string( $token ) ? $token : '' );
			return '' !== $accountId ? array( 'accountId' => $accountId ) : array();
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to load preview merchant info.', LogService::exceptionMetadata( $e ) );
			return array();
		}
	}

	public function getActivePaymentMethodTypeItems(): array {
		$cacheName = 'awxActivePaymentMethodTypes';
		$current   = ClientFactory::current();
		$cacheService = $current instanceof ConnectedAccount
			? ClientFactory::cacheServiceFor( $current )
			: CacheService::getInstance();
		$paymentMethodTypes = $cacheService->get( $cacheName );

		if ( is_null( $paymentMethodTypes ) ) {
			$paymentMethodTypes = [];
			try {
				$paymentMethodTypes = (new GetPaymentMethodTypesList())->setCacheTime(300)->setActive(true)->setIncludeResources(true)->get();
			} catch ( Exception $e ) {
				LogService::getInstance()->error( 'Failed to get active payment method types.', LogService::exceptionMetadata( $e ) );
			}
			$cacheService->set( $cacheName, $paymentMethodTypes, MINUTE_IN_SECONDS );
		}

		return is_array( $paymentMethodTypes ) ? $paymentMethodTypes : [];
	}

	public function getActivePaymentMethodTypeNames(): array {
		$activePaymentMethodTypeNames = [];
		try {
			$activePaymentMethodTypeItems = $this->getActivePaymentMethodTypeItems();
			foreach ($activePaymentMethodTypeItems as $activeItem) {
				$activePaymentMethodTypeNames[] = $activeItem->getName();
			}
		} catch( Exception $e) {
			LogService::getInstance()->error( 'Failed to get active payment method type names.', LogService::exceptionMetadata( $e ) );
		}
		return $activePaymentMethodTypeNames;
	}

	public function getActivePaymentMethodTypeResources(): array {
		$activePaymentMethodTypeResources = [];
		try {
			$activePaymentMethodTypeItems = $this->getActivePaymentMethodTypeItems();
			foreach ($activePaymentMethodTypeItems as $activeItem) {
				$activePaymentMethodTypeResources[$activeItem->getName()][$activeItem->getTransactionMode()] = $activeItem->getResources();
			}
		} catch( Exception $e) {
			LogService::getInstance()->error( 'Failed to get active payment method type resources.', LogService::exceptionMetadata( $e ) );
		}
		return $activePaymentMethodTypeResources;
	}

	public function get_icon(): string {
		$icon = $this->getIcon();

		if ( $icon['url'] ) {
			$icon = '<img src="' . esc_url( WC_HTTPS::force_https_url( $icon['url'] ) ) . '" class="airwallex-card-icon" alt="' . esc_attr( $this->get_title() ) . '" />';

			return (string) apply_filters( 'woocommerce_gateway_icon', $icon, $this->id ); // phpcs:ignore
		} else {
			return (string) parent::get_icon();
		}
	}

	public function getIcon(): array {
		$paymentMethodTypes = $this->getActivePaymentMethodTypeResources();
		$iconUrl = '';
		if ( ! empty( $paymentMethodTypes[$this->paymentMethodType]['oneoff']['logos']['svg'] ) ) {
			$iconUrl = (string) $paymentMethodTypes[$this->paymentMethodType]['oneoff']['logos']['svg'];
		} else if ( ! empty( $paymentMethodTypes[$this->paymentMethodType]['recurring']['logos']['svg'] ) ) {
			$iconUrl = (string) $paymentMethodTypes[$this->paymentMethodType]['recurring']['logos']['svg'];
		}
		return [
			'url' => $iconUrl,
			'alt' => (string) $this->title,
		];
	}

	public function paymentMethodNotEnabledMessage( string $paymentMethodName ): string {
		$activatePaymentMethodUrl = Util::getDomainUrl() . '/app/acquiring/payment-methods/other-pms';
		return sprintf(
			/* translators: Placeholder 1: Payment method type. Placeholder 2: Opening a tag. Placeholder 3: Close a tag. Placeholder 4: Payment method type */
			__('You have not activated %1$s as a payment method. Please go to %2$s Airwallex %3$s to activate %4$s before trying again.', 'airwallex-online-payments-gateway'),
			$paymentMethodName,
			'<a target="_blank" href="'. $activatePaymentMethodUrl .'">',
			'</a>',
			$paymentMethodName
		);
	}

	public function generate_check_is_enabled_html($key, $data) {
		$fieldKey = $this->get_field_key( $key );
		$value = $this->get_option( $key );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr($fieldKey); ?>">
                    <?php echo wp_kses_post($data['title']); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
                    <div class="is-awx-payment-method-enabled">
                        <div>
                            <input
                                    type="checkbox"
                                    id="<?php echo esc_attr($fieldKey); ?>"
                                    name="<?php echo esc_attr($fieldKey); ?>"
                                    value="yes"
                                    <?php checked( in_array( $value, array( 'yes', true, 1, 'true', '1' ), true ) ); ?>
                            />
                            <input type="hidden" name="awx_payment_method_type" value="<?php echo esc_attr(self::PAYMENT_METHOD_TYPE_NAME); ?>" />
                            <label for="<?php echo esc_attr($fieldKey); ?>">
                                <?php echo wp_kses_post($data['label']); ?>
                            </label>
                            <span class="wc-awx-checkbox-spinner" style="position: absolute;"></span>
                        </div>
                        <div class="wc-awx-checkbox-error-message awx-payment-method-not-enabled">
                            <img src='<?php echo esc_attr( PluginHelper::getPluginUrl( 'assets/images/warning.svg' ) ); ?>'>
                            <?php echo wp_kses_post($this->paymentMethodNotEnabledMessage(self::paymentMethodTypeNames()[self::PAYMENT_METHOD_TYPE_NAME] ?? '')); ?>
                        </div>
                        <div class="wc-awx-checkbox-error-message awx-request-failed">
                            <?php echo esc_html__('Failed to check payment method status. Please try again.', 'airwallex-online-payments-gateway'); ?>
                        </div>
                    </div>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

    public function isCartOrProductPage(): bool
    {
        return is_product() || is_cart() || wc_post_content_has_shortcode('product_page');
    }

    public function isCheckoutContextPage(): bool
    {
        if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce-controlled query var; only checked for presence.
        return PluginHelper::isCheckoutPage() || is_account_page() || ! empty( $_REQUEST['change_payment_method'] );
    }
}
