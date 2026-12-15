<?php

namespace Airwallex\Controllers;

use Airwallex\Account\ClientFactory;
use Airwallex\Client\AdminClient;
use Airwallex\Gateways\Card;
use Airwallex\Gateways\Main;
use Airwallex\Gateways\WeChat;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\Services\WebhookProvisioningService;
use Airwallex\Services\WebhookService;
use Airwallex\Gateways\AirwallexGatewayTrait;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\UnauthorizedException;
use Airwallex\Gateways\Settings\APISettings;
use Airwallex\Services\Util;
use Exception;
use Error;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\PaymentMethodType\GetList as GetPaymentMethodTypeList;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentMethodType as StructPaymentMethodType;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Terminal\GetList as GetTerminalList;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Terminal as StructTerminal;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;

class AirwallexController {

	use AirwallexGatewayTrait;

	protected ?LogService $logService = null;

	public function __construct() {
		$this->logService = LogService::getInstance();
	}

	private function getPaymentDetailForRedirect($gateway) {
		$order = $this->getOrderFromRequest('getPaymentDetailForRedirect');

		$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
		ClientFactory::forOrder( $order );
		/** @var StructPaymentIntent $paymentIntent */
		$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
		$clientSecret = $paymentIntent->getClientSecret();
		$customerId = $paymentIntent->getCustomerId();
		$confirmationUrl = $gateway->get_payment_confirmation_url($order->get_id(), $paymentIntentId);
		$isSandbox       = $gateway->is_sandbox();

		return [$order, $paymentIntentId, $clientSecret, $customerId, $confirmationUrl, $isSandbox];
	}

	public function cardPayment() {
		try {
			$gateway = Card::getInstance();
			list( $order, $paymentIntentId, $paymentIntentClientSecret, $airwallexCustomerId, $confirmationUrl, $isSandbox ) = $this->getPaymentDetailForRedirect($gateway);
			$orderService = new OrderService();
			$isSubscription = $orderService->containsSubscription( $order->get_id() );
			$autoCapture = $gateway->is_capture_immediately();
			$this->logService->debug(
				__METHOD__ . ' - Card payment redirect',
				array(
					'orderId'       => $order->get_id(),
					'paymentIntent' => $paymentIntentId,
				),
				LogService::CARD_ELEMENT_TYPE
			);

			include AIRWALLEX_PLUGIN_PATH . '/html/card-payment.php';
			die;
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Card payment controller action failed.',
				LogService::exceptionMetadata( $e ),
				LogService::CARD_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	public function dropInPayment() {
		try {
			$gateway = Main::getInstance();
			list( $order, $paymentIntentId, $paymentIntentClientSecret, $airwallexCustomerId, $confirmationUrl, $isSandbox ) = $this->getPaymentDetailForRedirect($gateway);
			$isShowOrderDetails = $gateway->isShowOrderDetails();
			$orderService = new OrderService();
			$isSubscription = $orderService->containsSubscription( $order->get_id() );
			$this->logService->debug(
				__METHOD__ . ' - Drop in payment redirect',
				array(
					'orderId'       => $order->get_id(),
					'paymentIntent' => $paymentIntentId,
				),
				LogService::DROP_IN_ELEMENT_TYPE
			);

			include AIRWALLEX_PLUGIN_PATH . '/html/drop-in-payment.php';
			die;
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Drop-in payment controller action failed.',
				LogService::exceptionMetadata( $e ),
				LogService::DROP_IN_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	public function weChatPayment() {
		try {
			$gateway = WeChat::getInstance();
			list( $order, $paymentIntentId, $paymentIntentClientSecret, $airwallexCustomerId, $confirmationUrl, $isSandbox ) = $this->getPaymentDetailForRedirect($gateway);
			$orderId = $order->get_id();
			$this->logService->debug(
				__METHOD__ . 'WeChat payment redirect',
				array(
					'orderId'       => $order->get_id(),
					'paymentIntent' => $paymentIntentId,
				),
				LogService::WECHAT_ELEMENT_TYPE
			);

			include AIRWALLEX_PLUGIN_PATH . '/html/wechat.php';
			die;
		} catch ( Exception $e ) {
			$this->logService->error(
				'WeChat payment controller action failed.',
				LogService::exceptionMetadata( $e ),
				LogService::WECHAT_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	public function processOrderPay() {
		try {
			if ( isset( $_POST['woocommerce_pay'], $_GET['order_ref'] ) ) {
				$nonce_value = wc_get_var( $_REQUEST['woocommerce-pay-nonce'], wc_get_var( $_REQUEST['_wpnonce'], '' ) ); // @codingStandardsIgnoreLine.
	
				if ( ! wp_verify_nonce( $nonce_value, 'woocommerce-pay' ) ) {
					throw new Exception( __( 'Invalid request.', 'airwallex-online-payments-gateway' ) );
				}
			} else {
				throw new Exception( __( 'Invalid request.', 'airwallex-online-payments-gateway' ) );
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
			$order_key = isset($_GET['order_ref']) && is_string($_GET['order_ref']) ? wc_clean( wp_unslash( $_GET['order_ref'] ) ) : '';
			$order_key = is_string( $order_key ) ? $order_key : '';
			$order_id  = isset($_GET['order_id']) ? absint( $_GET['order_id'] ) : 0;
			$order     = wc_get_order( $order_id );
			if ( ! Util::canPayOrder( $order, $order_key ) ) {
				throw new Exception( __( 'You are not authorized to update this order.', 'airwallex-online-payments-gateway' ) );
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
			$payment_method_id = isset( $_POST['payment_method'] ) && is_string( $_POST['payment_method'] ) ? wc_clean( wp_unslash( $_POST['payment_method'] ) ) : false;
			if ( ! is_string( $payment_method_id ) || 0 !== strpos( $payment_method_id, 'airwallex_' ) ) {
				throw new Exception( __( 'Invalid payment method.', 'airwallex-online-payments-gateway' ) );
			}
			$available_gateways = WC()->payment_gateways->get_available_payment_gateways();
			$payment_method     = isset( $available_gateways[ $payment_method_id ] ) ? $available_gateways[ $payment_method_id ] : false;
			if ( ! $payment_method ) {
				throw new Exception( __( 'Invalid payment method.', 'airwallex-online-payments-gateway' ) );
			}

			$error_count_before = function_exists( 'wc_notice_count' ) ? wc_notice_count( 'error' ) : 0;

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce hook.
			do_action( 'woocommerce_before_pay_action', $order );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter.
			$terms_required = ! empty( $_POST['terms-field'] ) || ( apply_filters( 'woocommerce_checkout_show_terms', true ) && function_exists( 'wc_terms_and_conditions_checkbox_enabled' ) && wc_terms_and_conditions_checkbox_enabled() );
			if ( $terms_required && empty( $_POST['terms'] ) ) {
				wp_send_json( array( 'result' => 'fail', 'error' => __( 'Please read and accept the terms and conditions to proceed with your order.', 'airwallex-online-payments-gateway' ) ) );
			}

			if ( false === $payment_method->validate_fields() || ( function_exists( 'wc_notice_count' ) && wc_notice_count( 'error' ) > $error_count_before ) ) {
				$notices       = function_exists( 'wc_get_notices' ) ? wc_get_notices( 'error' ) : array();
				$last_notice   = end( $notices );
				$error_message = is_array( $last_notice ) && ! empty( $last_notice['notice'] )
					? wp_strip_all_tags( $last_notice['notice'] )
					: __( 'We were unable to process your payment. Please try again.', 'airwallex-online-payments-gateway' );
				if ( function_exists( 'wc_clear_notices' ) ) {
					wc_clear_notices();
				}
				wp_send_json( array( 'result' => 'fail', 'error' => $error_message ) );
			}

			$order->set_payment_method( $payment_method );
			$order->save();

			$result = $payment_method->process_payment($order->get_id());

			wp_send_json($result);
		} catch ( Exception $e ) {
			$extra = array();
			if ( isset( $order_id ) && $order_id > 0 ) {
				$extra['order_id'] = $order_id;
			}
			$this->logService->error(
				'Order pay checkout action failed.',
				LogService::exceptionMetadata( $e, $extra ),
				isset( $payment_method_id ) && is_string( $payment_method_id ) ? $payment_method_id : '',
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			$errorMessage = __( 'We were unable to process your payment. Please try again.', 'airwallex-online-payments-gateway' );
			wc_add_notice( $errorMessage, 'error' );
			wp_send_json([
				'result' => 'fail',
				'error' => $errorMessage,
			]);
		}
	}

	private function getOrderAndPaymentIntentForConfirmation() {
		$order = $this->getOrderFromRequest('getOrderAndPaymentIntentForConfirmation');
		$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);

		if (empty($paymentIntentId)) {
			$errorMessage = 'Order confirmation error: Unable to retrieve a valid intent ID.';
			$diagnosticParams = [
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Diagnostic logging of the redirect-back query string; not used for any state change.
				'order_id'          => isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : null,
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Diagnostic logging of the redirect-back query string; not used for any state change.
				'awx_return_result' => isset( $_GET['awx_return_result'] ) ? sanitize_text_field( wp_unslash( $_GET['awx_return_result'] ) ) : null,
				'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
			];
			LogService::remoteError( $errorMessage, RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR, $diagnosticParams);
			throw new Exception( esc_html__( 'Order confirmation error: Unable to retrieve a valid intent ID.', 'airwallex-online-payments-gateway' ) );
		}

		return array(
			'order_id'          => $order->get_id(),
			'payment_intent_id' => $paymentIntentId,
		);
	}

	public function getCardAVSResult( $paymentIntent ) {
		return OrderService::getInstance()->getCardAVSResult( $paymentIntent );
	}

	/**
	 * Retrieves the 3DS authentication data of the payment.
	 *
	 * @return string The formatted HTML string containing the 3DS authentication data.
	 */
	public function getThreeDSAuthenticationData( $paymentIntent ) {
		return OrderService::getInstance()->getThreeDSAuthenticationData( $paymentIntent );
	}

	public function paymentConfirmation() {
		try {
			$orderInformation = $this->getOrderAndPaymentIntentForConfirmation();
			$orderId          = $orderInformation['order_id'];
			$paymentIntentId  = $orderInformation['payment_intent_id'];
			$orderService     = new OrderService();
			$order            = wc_get_order( $orderId );
			if ( $order ) {
				ClientFactory::forOrder( $order );
			}

			$this->logService->debug(
				'paymentConfirmation() init',
				array(
					'paymentIntent' => $paymentIntentId,
					'orderId'       => $orderId,
				)
			);

			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$this->logService->debug(
				'paymentConfirmation() payment intent: ' . $paymentIntentId
			);

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect-back handler reached via shopper browser after payment provider redirect; cannot carry a WordPress nonce.
			if ( ! empty( $_GET['awx_return_result'] ) ) {
				$this->handleRedirectWithReturnResult( $paymentIntent );
			}

			if ( ! $order ) {
				$order = wc_get_order( $orderId );
			}

			try {
				$orderService->setPaymentSuccess($order, $paymentIntent, __METHOD__);
			} catch (Exception $e) {
				$this->logService->error(
					'Failed to update order status during payment confirmation.',
					LogService::exceptionMetadata(
						$e,
						array(
							'order_id'          => $order ? $order->get_id() : $orderId,
							'payment_intent_id' => $paymentIntentId,
						)
					),
					'',
					RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
				);
				wc_add_notice( __( 'Your payment was received, but we had a problem updating your order. Please contact us before paying again.', 'airwallex-online-payments-gateway' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				die;
			}

			if ( $paymentIntent->getStatus() === StructPaymentIntent::STATUS_REQUIRES_CUSTOMER_ACTION ) {
				$this->logService->debug( 'paymentConfirmation() pending status: ' . $paymentIntentId );
				$orderService->setPendingStatus( $order, $paymentIntent );
			} else if (!$paymentIntent->isAuthorized() && !$paymentIntent->isCaptured()) {
				$this->logService->warning(
					'Payment confirmation received unexpected payment intent status.',
					array(
						'payment_intent_id' => $paymentIntentId,
						'order_id'          => $order->get_id(),
						'status'            => $paymentIntent->getStatus(),
						'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
					),
					'',
					RemoteLog::ON_PAYMENT_STATUS_MISMATCH_WARNING
				);
				OrderService::getInstance()->setTemporaryOrderStateAfterDecline( $order );
				wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				die;
			}

			if ( $this->sessionOwnsOrder( $order ) && isset( WC()->cart ) ) {
				WC()->cart->empty_cart();
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirect-back handler reached via shopper browser after payment provider redirect; cannot carry a WordPress nonce.
			if ( (! empty($_GET['is_airwallex_save_checked']) && in_array($_GET['is_airwallex_save_checked'], ['true', '1'], true))
				|| $orderService->containsSubscription( $order->get_id() )) {
				try {
					$currentUserId = get_current_user_id();
					if ( $currentUserId > 0 && (int) $order->get_customer_id( '' ) === $currentUserId && $paymentIntent->getPaymentMethodType() === 'card' ) {
						// The cards synced below were saved on the order's account.
						$airwallexCustomerId = (new OrderService())->getAirwallexCustomerIdForOrder( $currentUserId, $order );
						Card::getInstance()->syncSaveCards( $airwallexCustomerId, $currentUserId );
					}
				} catch ( Exception | Error $e ) {
					$this->logService->error(
						'Failed to sync saved cards.',
						LogService::exceptionMetadata( $e, array( 'order_id' => $order->get_id(), 'payment_method' => 'card' ) ),
						'',
						RemoteLog::ON_SAVE_CARD_ERROR
					);
				}
			}

			if ( class_exists('\WFOCU_Public') && method_exists('\WFOCU_Public', 'get_instance') ) {
				$wfocu_public = \WFOCU_Public::get_instance();

				if ( method_exists($wfocu_public, 'maybe_setup_upsell') ) {
					$wfocu_public->maybe_setup_upsell($order->get_id());
				}
			}

			wp_safe_redirect( $order->get_checkout_order_received_url() );
			die;
		} catch ( Exception $e ) {
			$this->logService->error(
				'Payment confirmation controller action failed.',
				LogService::exceptionMetadata( $e ),
				'',
				RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
			);
			wc_add_notice( __( 'Airwallex payment error', 'airwallex-online-payments-gateway' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			die;
		}
	}

	/**
	 * Handle the redirect if awx_return_result is available in the redirect url.
	 * 
	 * Some payment method supports different return url for success/back/cancel payment.
	 * If the payment is not successful, we should redirect the shopper back to the checkout page.
	 * 
	 * @param StructPaymentIntent $paymentIntent
	 */
	private function handleRedirectWithReturnResult( $paymentIntent ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Redirect-back handler reached via shopper browser; wc_clean() sanitizes the value, but the sniff doesn't recognize it.
		$awxReturnResult = isset($_GET['awx_return_result']) ? wc_clean( wp_unslash( $_GET['awx_return_result'] ) ) : '';
		switch ($awxReturnResult) {
			case 'success':
				break;
			case 'failure':
			case 'cancel':
			case 'back':
				if ( $paymentIntent->isCaptured() || $paymentIntent->isAuthorized() ) {
					$this->logService->warning(
						'Return result does not match payment intent status.',
						array(
							'payment_intent_id' => $paymentIntent->getId(),
							'intentStatus'      => $paymentIntent->getStatus(),
							'returnResult'      => $awxReturnResult,
							'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
						),
						'',
						RemoteLog::ON_PAYMENT_STATUS_MISMATCH_WARNING
					);
				} else {
					if ('failure' === $awxReturnResult) {
						wc_add_notice( __( 'Payment failed to be authenticated, the payment provider declined this transaction.', 'airwallex-online-payments-gateway' ), 'error' );
					}
					$this->logService->debug( __METHOD__ . ' Payment Incomplete: The transaction was not finalized by the user. Return result ' . $awxReturnResult );
					wp_safe_redirect( wc_get_checkout_url() );
					die;
				}
				break;
			default:
				break;
		}
	}

	public function webhook() {
		$body = file_get_contents( 'php://input' );
		$webhookService = new WebhookService();
		try {
			$webhookService->process( $this->getRequestHeaders(), $body );
			wp_send_json( array( 'success' => 1 ), 200 );
			die;
		} catch ( Exception $exception ) {
			$this->logService->error(
				'Webhook processing failed.',
				LogService::exceptionMetadata( $exception ),
				'',
				RemoteLog::ON_PROCESS_WEBHOOK_ERROR
			);
			wp_send_json( array( 'success' => 0 ), 401 );
			die;
		}
	}

	private function getRequestHeaders(): array {
		$headers = array();
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $k => $v ) {
				$headers[ strtolower( (string) $k ) ] = $v;
			}
			return $headers;
		}

		foreach ( $_SERVER as $name => $value ) {
			$name = (string) $name;
			if ( substr( $name, 0, 5 ) === 'HTTP_' ) {
				$headers[ str_replace( ' ', '-', strtolower( str_replace( '_', ' ', substr( $name, 5 ) ) ) ) ] = $value;
			}
		}
		return $headers;
	}

	public function connectionTest(): void {
		check_ajax_referer('wc-airwallex-admin-settings-connection-test', 'security');
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json( array(
				'success' => false,
				'message' => __( 'You do not have permission to perform this action.', 'airwallex-online-payments-gateway' ),
			) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
		$env  = isset($_POST['env']) && is_string($_POST['env']) ? wc_clean(wp_unslash($_POST['env'])) : '';

		try {
			if ( ! is_string( $env ) || ! Util::isValidEnvironment( $env ) ) {
				throw new Exception( 'Invalid environment.' );
			}
			$apiClient = AdminClient::getInstance();
			if (isset($_POST['connect_with_api_key'])) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
				$clientId = isset($_POST['client_id']) && is_string($_POST['client_id']) ? trim((string) wc_clean(wp_unslash($_POST['client_id']))) : '';
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
				$apiKey = isset($_POST['api_key']) && is_string($_POST['api_key']) ? trim((string) wc_clean(wp_unslash($_POST['api_key']))) : '';
				if ( APISettings::isMaskedSecret( $apiKey ) ) {
					$apiKey = Util::getApiKey( $env );
				}
			} else {
				$clientId = Util::getClientId( $env );
				$apiKey   = Util::getApiKey( $env );
			}

			if ( $apiClient->testAuth( Util::normalizeApiEnvironment( $env ), $clientId, $apiKey ) ) {
				wp_send_json([
					'success' => true,
					'message' => __('Connection test to Airwallex was successful.', 'airwallex-online-payments-gateway'),
				]);
			} else {
				wp_send_json([
					'success' => false,
					'message' => __('Invalid client id or api key, please check your entries.', 'airwallex-online-payments-gateway'),
				]);
			}
		} catch (Exception $e) {
			LogService::getInstance()->error(
				'Connection test failed.',
				LogService::exceptionMetadata( $e ),
				'',
				RemoteLog::ON_CONNECTION_ERROR
			);
			wp_send_json([
				'success' => false,
				'message' => isset( $_POST['connect_with_api_key'] )
					? __( 'Could not authenticate. Check your Client ID and API key, then retry.', 'airwallex-online-payments-gateway' )
					: __( 'Something went wrong.', 'airwallex-online-payments-gateway' ),
			]);
		}
	}

	public function connectionClick() {
		check_ajax_referer('wc-airwallex-admin-settings-connection-click', 'security');
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json( array(
				'success' => false,
				'message' => __( 'You do not have permission to perform this action.', 'airwallex-online-payments-gateway' ),
			) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
		$env  = isset($_POST['env']) && is_string($_POST['env']) ? wc_clean(wp_unslash($_POST['env'])) : '';

		if (!Util::isValidEnvironment( $env )) {
			wp_send_json([
				'success' => false,
				'message' => __('Invalid request.', 'airwallex-online-payments-gateway'),
			]);
			die;
		}

		update_option('airwallex_connection_clicked_' . $env, 'yes');

		wp_send_json([
			'success' => true,
		]);
	}

	public function dismissWebhookNotice(): void {
		check_ajax_referer( WebhookProvisioningService::NONCE_DISMISS_NOTICE, 'security' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json(
				array(
					'success' => false,
					'message' => __( 'You do not have permission to perform this action.', 'airwallex-online-payments-gateway' ),
				),
				403
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by check_ajax_referer() above.
		$env = isset( $_POST['env'] ) && is_string( $_POST['env'] ) ? sanitize_text_field( wp_unslash( $_POST['env'] ) ) : '';
		if ( '' !== $env && ! Util::isValidEnvironment( $env ) ) {
			wp_send_json(
				array(
					'success' => false,
				),
				400
			);
		}

		$dismissed = WebhookProvisioningService::dismissNotice( $env );

		wp_send_json(
			array(
				'success' => $dismissed,
			)
		);
	}

	public function isPOSEnabled() {
		try {
			(new GetTerminalList())->setPageSize(5)->setStatus(StructTerminal::STATUS_ACTIVE)->send();
		} catch (UnauthorizedException $e) {
			$this->sendPaymentMethodTypeEnabledResponse(false);
			return;
		}
		$this->sendPaymentMethodTypeEnabledResponse(true);
	}

	public function sendPaymentMethodTypeEnabledResponse($isEnabled) {
		wp_send_json([
			'success' => true,
			'is_enabled' => $isEnabled,
		]);
	}

	public function isPaymentMethodEnabled() {
		check_ajax_referer('wc-airwallex-admin-settings-is-payment-method-enabled', 'security');
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json([
				'success' => false,
				'message' => __( 'You do not have permission to perform this action.', 'airwallex-online-payments-gateway' ),
			]);
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
		$paymentMethodTypeFromRequest  = isset($_GET['payment_method_type']) && is_string($_GET['payment_method_type']) ? wc_clean(wp_unslash($_GET['payment_method_type'])) : '';

		try {
			if ($paymentMethodTypeFromRequest === 'pos') {
				$this->isPOSEnabled();
				return;
			}
			$paymentMethodTypes = (new GetPaymentMethodTypeList())
				->setActive(true)
				->setTransactionMode(StructPaymentMethodType::PAYMENT_METHOD_TYPE_ONE_OFF)
				->getPaymentMethodTypes();
			/** @var StructPaymentMethodType $paymentMethodType */
			foreach ($paymentMethodTypes as $paymentMethodType) {
				if ($paymentMethodType->getName() === $paymentMethodTypeFromRequest) {
					$this->sendPaymentMethodTypeEnabledResponse(true);
					return;
				}
			}
			$this->sendPaymentMethodTypeEnabledResponse(false);
		} catch (Exception $e) {
			LogService::getInstance()->error( 'Failed to check payment method availability.', LogService::exceptionMetadata( $e ), $paymentMethodTypeFromRequest );
			wp_send_json([
				'success' => false,
			]);
		}
	}
}
