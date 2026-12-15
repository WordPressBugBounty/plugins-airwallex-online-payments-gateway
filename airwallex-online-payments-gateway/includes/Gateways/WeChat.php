<?php

namespace Airwallex\Gateways;

use Airwallex\Account\ClientFactory;
use Airwallex\Client\CardClient;
use Airwallex\Services\CheckoutFunnelLog;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\Services\OrderService;
use Exception;
use WC_Payment_Gateway;
use Airwallex\Services\Util;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WeChat extends WC_Payment_Gateway {

	use AirwallexGatewayTrait;
	use AirwallexSettingsTrait;

	const ROUTE_SLUG = 'airwallex_wechat';
	const GATEWAY_ID = 'airwallex_wechat';
	const PAYMENT_METHOD_TYPE_NAME = 'wechatpay';

	public $method_title       = 'Airwallex - WeChat Pay';
	public $method_description = '';
	public $title              = 'Airwallex - WeChat Pay';
	public $description        = '';
	public $icon               = '';
	public $id                 = self::GATEWAY_ID;
	public $plugin_id;
	public $supports = array(
		'products',
		'refunds',
	);
	public $logService;
	public static ?self $instance = null;
	private static bool $hooksRegistered = false;

	public function __construct() {
		$this->paymentMethodType = 'wechatpay';
		$this->plugin_id = AIRWALLEX_PLUGIN_NAME;
		$this->init_settings();
		$this->description = (string) $this->get_option( 'description' );
		if ( Util::getClientId() && Util::getApiKey() ) {
			$this->method_description = __( 'Accept only WeChat Pay payments with your Airwallex account.', 'airwallex-online-payments-gateway' );
			$this->form_fields        = $this->get_form_fields();
		}
		$this->title      = (string) $this->get_option( 'title' );
		$this->logService = LogService::getInstance();
		$this->tabTitle   = 'WeChat Pay';
		$this->registerHooks();
	}

	public function registerHooks() {
		if ( self::$hooksRegistered ) {
			return;
		}
		self::$hooksRegistered = true;
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 13 );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'enqueueAdminScripts' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function enqueueScripts() {
		wp_enqueue_script('airwallex-redirect-js');
	}

	public function enqueueAdminScripts() {
	}

	public function get_form_fields(): array {
		return (array) apply_filters( // phpcs:ignore
			'wc_airwallex_settings', // phpcs:ignore
			array(
				'enabled'     => array(
					'title'       => __( 'Enable/Disable', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Enable Airwallex WeChat Pay', 'airwallex-online-payments-gateway' ),
					'type'        => 'check_is_enabled',
					'description' => '',
					'default'     => 'no',
				),
				'title'       => array(
					'title'       => __( 'Title', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the title which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => __( 'WeChat Pay', 'airwallex-online-payments-gateway' ),
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => __( 'Description', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'This controls the description which the user sees during checkout.', 'airwallex-online-payments-gateway' ),
					'default'     => '',
					'desc_tip'    => true,
				),
			)
		);
	}

	public function getWechatRedirectData() {
		check_ajax_referer('wc-airwallex-get-wechat-redirect-data', 'security');

		try {
			$order = $this->getOrderFromRequest('WeChat::getWechatRedirectData');
			$orderId = $order->get_id();
			$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = $paymentIntent->getClientSecret();

			$airwallexElementConfiguration = [
				'intent' => [
					'id' => $paymentIntentId,
					'client_secret' => $paymentIntentClientSecret
				],
			];
			$airwallexRedirectElScriptData = [
				'elementType' => 'wechat',
				'elementOptions' => $airwallexElementConfiguration,
				'containerId' => 'airwallex-wechat',
				'orderId' => $orderId,
				'paymentIntentId' => $paymentIntentId,
				'sessionId' => CheckoutFunnelLog::sessionIdFromOrder( $order ),
			];

			wp_send_json([
				'success' => true,
				'data' => $airwallexRedirectElScriptData,
			]);
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to get WeChat redirect data.', LogService::exceptionMetadata( $e ), LogService::WECHAT_ELEMENT_TYPE, RemoteLog::ON_PAYMENT_CREATION_ERROR );
			wp_send_json([
				'success' => false,
				'message' => __( 'We were unable to load the payment form. Please return to checkout and try again.', 'airwallex-online-payments-gateway' ),
			]);
		}
	}

	public function process_payment( $order_id ): array {
		try {
			$order = wc_get_order( $order_id );
			if ( empty( $order ) ) {
				$this->logService->debug( __METHOD__ . ' - can not find order', array( 'orderId' => $order_id ) );
				throw new Exception( 'Order not found: ' . $order_id );
			}

			$this->recordAirwallexGatewayOnOrder( $order );

			$this->logService->debug( __METHOD__ . ' - before create intent', array( 'orderId' => $order_id ) );
			$paymentIntent             = ClientFactory::forCheckout( $order )->createPaymentIntent( $order->get_total(), $order->get_id(), $this->is_submit_order_details(), null, static::PAYMENT_METHOD_TYPE_NAME );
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
				LogService::WECHAT_ELEMENT_TYPE
			);

			if ( function_exists( 'WC' ) && WC() && WC()->session ) {
				WC()->session->set( 'airwallex_order', $order_id );
				WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );
			}
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();

			$redirectUrl = $this->get_payment_url( 'airwallex_payment_method_wechat' );
			$redirectUrl .= ( strpos( $redirectUrl, '?' ) === false ) ? '?' : '&';
			$redirectUrl .= 'order_id=' . $order_id . '&order_ref=' . rawurlencode( (string) $order->get_order_key() );
			return [
				'result'   => 'success',
				'redirect' => $redirectUrl,
			];
		} catch ( Exception $e ) {
			$this->logService->error(
				'WeChat payment intent creation failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				LogService::WECHAT_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			throw new Exception( esc_html__( 'Airwallex payment error', 'airwallex-online-payments-gateway' ) );
		}
	}

	public function output( $attrs ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Shortcode landing page reached via redirect; order_id is only checked for presence and validated through getOrderFromRequest() below.
		if ( is_admin() || empty( WC()->session ) || empty($_GET['order_id']) ) {
			$this->logService->debug( 'Update wechat payment shortcode.', array(), LogService::WECHAT_ELEMENT_TYPE );
			return;
		}

		$shortcodeAtts = shortcode_atts(
			array(
				'style' => '',
				'class' => '',
			),
			$attrs,
			'airwallex_payment_method_wechat'
		);

		try {
			$order = $this->getOrderFromRequest('WeChat::output');
			$orderId = $order->get_id();

			$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = $paymentIntent->getClientSecret();
			$confirmationUrl           = $this->get_payment_confirmation_url($orderId, $paymentIntentId);
			$isSandbox                 = $this->is_sandbox();

			$this->logService->debug(
				__METHOD__ . ' - Redirect to the wechat payment page',
				array(
					'orderId'       => $orderId,
					'paymentIntent' => $paymentIntentId,
				),
				LogService::WECHAT_ELEMENT_TYPE
			);

			$this->enqueueScripts();
			
			ob_start();
			include AIRWALLEX_PLUGIN_PATH . '/html/wechat-shortcode.php';
			return ob_get_clean();
		} catch ( Exception $e ) {
			$this->logService->error(
				'WeChat payment page redirect failed.',
				LogService::exceptionMetadata( $e ),
				LogService::WECHAT_ELEMENT_TYPE,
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
		];

		return $data;
	}
}
