<?php

namespace Airwallex\Gateways;

use Airwallex\Account\ClientFactory;
use Airwallex\Account\RoutingRules;
use Airwallex\Client\CardClient;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentMethodType;
use Airwallex\Services\CheckoutFunnelLog;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;
use Exception;
use WC_Payment_Gateway;
use Airwallex\Services\OrderService;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;
use WC_AJAX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Main extends WC_Payment_Gateway {

	use AirwallexGatewayTrait;
	use AirwallexSettingsTrait;

	const STATUS_CONNECTED      = 'connected';
	const STATUS__NOT_CONNECTED = 'not connected';
	const STATUS_ERROR          = 'error';
	const ROUTE_SLUG            = 'airwallex_main';
	const GATEWAY_ID = 'airwallex_main';

	public $method_title       = 'Airwallex - All Payment Methods';
	public $method_description = 'Accepts all available payment methods with your Airwallex account, including cards, Apple Pay, Google Pay, and other local payment methods. ';
	public $title              = 'Airwallex - All Payment Methods';
	public $description        = '';
	public $icon               = '';
	public $id                 = self::GATEWAY_ID;
	public $plugin_id;
	public $max_number_of_logos = 5;
	public $supports            = array(
		'products',
		'refunds',
		'subscriptions',
		'subscription_cancellation',
		'subscription_suspension',
		'subscription_reactivation',
		'subscription_amount_changes',
		'subscription_date_changes',
		'multiple_subscriptions',
	);
	public static $status       = null;
	public $logService;
	public static $instance;
	private static bool $hooksRegistered = false;

	public function __construct() {
		$this->max_number_of_logos = apply_filters( 'airwallex_max_number_of_logos', $this->max_number_of_logos ); // phpcs:ignore
		$this->plugin_id           = AIRWALLEX_PLUGIN_NAME;
		$this->init_settings();
		$this->description = '<div id="awx-apm-logos-in-content"></div>' . (string) $this->get_option( 'description' );
		if ( Util::getClientId() && Util::getApiKey() ) {
			$this->form_fields = $this->get_form_fields();
		}
		$this->title      = (string) $this->get_option( 'title' );
		$this->logService = LogService::getInstance();
		$this->tabTitle   = 'All Payment Methods';
		$this->registerHooks();
	}

	public function registerHooks() {
		if ( self::$hooksRegistered ) {
			return;
		}
		self::$hooksRegistered = true;
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 15 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueueScriptsForApm' ) );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'enqueueAdminScripts' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		if ( class_exists( 'WC_Subscriptions_Order' ) ) {
			add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'do_subscription_payment' ), 10, 2 );
			add_filter( 'woocommerce_my_subscriptions_payment_method', array( $this, 'subscription_payment_information' ), 10, 2 );
		}
	}

	public function enqueueScripts() {
		wp_enqueue_script('airwallex-redirect-js');
	}

	public function enqueueScriptsForApm() {
		if (! $this->isCheckoutContextPage()) {
			return;
		}

		wp_enqueue_script('airwallex-apm-js');
	}

	public function enqueueAdminScripts() {
		$this->enqueueAdminSettingsScripts();
		wp_add_inline_script(
			'airwallex-admin-settings',
			'var awxAdminApmSettings = ' . wp_json_encode($this->getSettingsScriptData()),
			'before'
		);
	}

	public function getSettingsScriptData(): array {
		return [
			'nonce' => [
				'getApmData' => wp_create_nonce('wc-airwallex-get-apm-data'),
			],
			'ajaxUrl' => [
				'getApmData' => WC_AJAX::get_endpoint('airwallex_get_apm_data'),
			],
		];
	}

	public function getApmRedirectData() {
		check_ajax_referer('wc-airwallex-get-apm-redirect-data', 'security');

		try {
			$order = $this->getOrderFromRequest('Main::getApmRedirectData');
			$orderId = $order->get_id();
			$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = $paymentIntent->getClientSecret();
			$airwallexCustomerId = $paymentIntent->getCustomerId();
			$isSubscription = OrderService::getInstance()->containsSubscription( $order->get_id() );

			$airwallexMethods		 = $this->get_option( 'methods' );
			$airwallexMerchantCountry = strtoupper( substr( (string) $paymentIntentId, 4, 2 ) );
			if ( $order->has_billing_address() ) {
				$airwallexBillingAddress	 = array(
						'city'		 => $order->get_billing_city(),
						'country_code' => $order->get_billing_country(),
						'postcode'	 => $order->get_billing_postcode(),
						'state'		=> $order->get_billing_state() ? $order->get_billing_state() : $order->get_shipping_state(),
						'street'	   => trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()),
				);
				$airwallexBilling['billing'] = array(
						'first_name'   => $order->get_billing_first_name(),
						'last_name'	=> $order->get_billing_last_name(),
						'email'		=> $order->get_billing_email(),
						'phone_number' => $order->get_billing_phone(),
				);
				if ( ! empty( $airwallexBillingAddress['city'] ) && ! empty( $airwallexBillingAddress['country_code'] ) && ! empty( $airwallexBillingAddress['street'] ) ) {
					$airwallexBilling['billing']['address'] = $airwallexBillingAddress;
				}
			}

			$airwallexElementConfiguration = [
				'intent_id' => $paymentIntentId,
				'client_secret' => $paymentIntentClientSecret,
				'currency' => $order->get_currency(),
				'country_code' => $order->get_billing_country(),
				'autoCapture' => true,
				'applePayRequestOptions' => array(
					'countryCode' => $airwallexMerchantCountry,
				),
				'googlePayRequestOptions' => array(
					'countryCode' => $airwallexMerchantCountry,
				),
				'style' => array(
					'variant' => 'bootstrap',
					'popupWidth' => 400,
					'popupHeight' => 549,
					'base' => array(
						'color' => 'black',
					),
				),
				'shopper_name' => $order->get_formatted_billing_full_name(),
				'shopper_phone' => $order->get_billing_phone(),
				'shopper_email' => $order->get_billing_email(),
			]
			+ ($airwallexCustomerId ? array(
				'customer_id' => $airwallexCustomerId
			) : array())
			+ ($isSubscription ? array(
				'payment_consent' => [
					'merchant_trigger_reason' => 'scheduled',
					'next_triggered_by' => 'merchant',
				]
			) : array())
			+ (!empty($airwallexMethods) && is_array($airwallexMethods) ? array(
				'methods' => $airwallexMethods,
			) : array())
			+ (isset($airwallexBilling) ? $airwallexBilling : array());

			$routing = RoutingRules::load();
			if ( $routing->isEnabled() && RoutingRules::BASIS_CURRENCY === $routing->getBasis() ) {
				$airwallexElementConfiguration['disableAutoCurrencyConversion'] = true;
			}


			$airwallexRedirectElScriptData = [
					'elementType' => 'dropIn',
					'elementOptions' => $airwallexElementConfiguration,
					'containerId' => 'airwallex-drop-in',
					'orderId' => $orderId,
					'paymentIntentId' => $paymentIntentId,
					'sessionId' => CheckoutFunnelLog::sessionIdFromOrder( $order ),
			];
			wp_send_json([
					'success' => true,
					'data' => $airwallexRedirectElScriptData,
			]);
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to get APM redirect data.', LogService::exceptionMetadata( $e ), LogService::DROP_IN_ELEMENT_TYPE, RemoteLog::ON_PAYMENT_CREATION_ERROR );
			wp_send_json([
				'success' => false,
				'message' => __( 'We were unable to load the payment form. Please return to checkout and try again.', 'airwallex-online-payments-gateway' ),
			]);
		}
	}

	public function get_icon(): string {
		return (string) apply_filters( 'woocommerce_gateway_icon', '<div id="awx-apm-logos-classic"></div>', $this->id );
	}

	public function getApmData() {
		check_ajax_referer('wc-airwallex-get-apm-data', 'security');
		$this->bindPreviewAccount();

		$data = [
			'active_logos' => $this->getActivePaymentLogosArray(),
			'active_names' => $this->get_option('methods', []),
			'max_number_of_logos' => $this->max_number_of_logos,
		];

		// The full catalogue and the setup tip are only rendered by the admin
		// settings screen. Checkout visitors reach this endpoint while logged
		// out, so they only receive the active set they actually display.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$data['all_logos'] = $this->getPaymentLogos();
			$data['all_names'] = $this->getPaymentMethods();
			$data['active_tip'] = __("There are additional steps to set up this payment method. Please refer to the installation guide for more details.", "airwallex-online-payments-gateway");
		}

		wp_send_json([
			'success' => true,
			'data' => $data,
		]);
	}

	public function getActivePaymentLogosArray(): array {
		$returnArray = array();
		$logos       = $this->getPaymentLogos();
		if ( $logos ) {
			$chosenLogos = (array) $this->get_option( 'icons' );
			foreach ( $logos as $logoKey => $logoValue ) {
				if ( in_array( $logoKey, $chosenLogos, true ) ) {
					$returnArray[$logoKey] = $logoValue;
				}
			}
		}
		return $returnArray;
	}

	public function getPaymentMethods(): array {
		$methods = [];
		$paymentMethodTypes = $this->getActivePaymentMethodTypeItems();
		/** @var PaymentMethodType $paymentMethodType */
		foreach ( $paymentMethodTypes as $paymentMethodType ) {
			if ( empty( $paymentMethodType->getName() ) || empty( $paymentMethodType->getDisplayName() ) ) {
				continue;
			}
			$methods[ $paymentMethodType->getName() ] = $paymentMethodType->getDisplayName();
		}
		return $methods;
	}

	public function get_form_fields(): array {
		return (array) apply_filters( // phpcs:ignore
			'wc_airwallex_settings', // phpcs:ignore
			array(
				'enabled'     => array(
					'title'       => __( 'Enable/Disable', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Enable Airwallex Payments', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'no',
				),
				'title'       => array(
					'title'       => __( 'Title', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'What title to display for this payment method', 'airwallex-online-payments-gateway' ),
					'default'     => __( 'Pay with cards and more', 'airwallex-online-payments-gateway' ),
					'desc_tip'    => true,
				),
				'description' => array(
					'title'       => __( 'Description', 'airwallex-online-payments-gateway' ),
					'type'        => 'text',
					'description' => __( 'What subtext to display for this payment method. Can be left blank.', 'airwallex-online-payments-gateway' ),
					'default'     => '',
					'desc_tip'    => true,
				),
				'icons'       => array(
					'title'    => __( 'Icons to display', 'airwallex-online-payments-gateway' ),
					'label'    => '',
					'type'     => 'logos',
					'desc_tip' => __( 'Choose which payment method logos to display before your payer proceeds to checkout.', 'airwallex-online-payments-gateway' ),
					'options'  => '',
					'default'  => '',
				),
				'methods'     => array(
					'title'       => __( 'Payment methods', 'airwallex-online-payments-gateway' ),
					'label'       => '',
					'type'        => 'methods',
					'description' => sprintf(
						/* translators: Placeholder 1: Airwallex payment acceptance document url.  */
						__(
							'Shoppers with different shipping address countries may see different payment methods in their list. (<a href="%s" target="_blank">See details</a>)',
							'airwallex-online-payments-gateway'
						),
						'https://www.airwallex.com/docs/online-payments__overview'
					),
					'options'     => '',
					'default'     => '',
				),
				'template'    => array(
					'title'    => __( 'Payment page template', 'airwallex-online-payments-gateway' ),
					'label'    => '',
					'type'     => 'radio',
					'desc_tip' => __( 'Select the way you want to arrange the order details and the payment method list', 'airwallex-online-payments-gateway' ),
					'options'  => array(
						'2col-1' => '',
						'2col-2' => '',
						'2row'   => '',
					),
					'default'  => '2col-1',
				),
				'order_details' => array(
					'title'    => __( 'Show order details', 'airwallex-online-payments-gateway' ),
					'label'    => __( 'Enable this to display order details on checkout', 'airwallex-online-payments-gateway' ),
					'type'     => 'checkbox',
					'default'  => 'no',
				),
			)
		);
	}

	public function isShowOrderDetails(): bool {
		return in_array( $this->get_option( 'order_details' ), array( true, 'yes' ), true );
	}

	public function process_payment( $order_id ): array {
		try {
			$order = wc_get_order( $order_id );
			if ( empty( $order ) ) {
				$this->logService->debug( __METHOD__ . ' - can not find order', array( 'orderId' => $order_id ) );
				throw new Exception( 'Order not found: ' . $order_id );
			}

			$this->recordAirwallexGatewayOnOrder( $order );

			// Activate the routed account before looking up the customer, so the
			// customer id belongs to the same account as the Payment Intent.
			$client = ClientFactory::forCheckout( $order );

			$airwallexCustomerId = null;
			$orderService        = new OrderService();
			$isSubscription      = $orderService->containsSubscription( $order->get_id() );
			$currentUserId       = get_current_user_id();
			if ( $currentUserId > 0 && (int) $order->get_customer_id( '' ) === $currentUserId ) {
				$airwallexCustomerId = $orderService->getAirwallexCustomerIdForOrder( $currentUserId, $order );
			}

			$this->logService->debug( __METHOD__ . ' - before create intent', array( 'orderId' => $order_id ) );
			$paymentIntent             = $client->createPaymentIntent( $order->get_total(), $order->get_id(), $this->is_submit_order_details(), $airwallexCustomerId, 'apm' );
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
				)
			);

			if ( function_exists( 'WC' ) && WC() && WC()->session ) {
				WC()->session->set( 'airwallex_order', $order_id );
				WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );
			}
			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();

			$redirectUrl = $this->get_payment_url( 'airwallex_payment_method_all' );
			$redirectUrl .= ( strpos( $redirectUrl, '?' ) === false ) ? '?' : '&';
			$redirectUrl .= 'order_id=' . $order_id . '&order_ref=' . rawurlencode( (string) $order->get_order_key() );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called from WooCommerce process_payment(), which is gated by WC's checkout nonce; only checked for presence.
			if ( isset( $_POST['woocommerce_pay'] ) ) {
				$redirectUrl .= '&order_pay=1';
			}
			return [
				'result'   => 'success',
				'redirect' => $redirectUrl,
			];
		} catch ( Exception $e ) {
			$this->logService->error(
				'Drop-in payment intent creation failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				LogService::DROP_IN_ELEMENT_TYPE,
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			throw new Exception( esc_html__( 'Airwallex payment error', 'airwallex-online-payments-gateway' ) );
		}
	}

	public function subscription_payment_information( $paymentMethodName, $subscription ) {
		$customerId = (int) $subscription->get_customer_id( '' );
		if ( $subscription->get_payment_method() !== $this->id || ! $customerId ) {
			return $paymentMethodName;
		}
		//add additional payment details
		return $paymentMethodName;
	}

	public function generate_radio_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$defaults  = array(
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'type'              => 'text',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => array(),
			'options'           => array(),
		);

		$data = wp_parse_args( $data, $defaults );

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>">
					<?php echo wp_kses_post( $data['title'] ); ?>
					<?php echo wp_kses_post( $this->get_tooltip_html( $data ) ); ?>
				</label>
			</th>
			<td class="forminp">
				<fieldset>
					<div style="display: flex;">
						<?php foreach ( (array) $data['options'] as $option_key => $option_value ) : ?>
							<div style="width:120px; margin-right:10px; text-align:center;">
								<label>
									<div>
										<img style="max-width:100%;" src="<?php echo esc_url( PluginHelper::getPluginUrl( 'assets/images/layout/' . $option_key . '.png' ) ); ?>"/>
									</div>
									<input
											type="radio"
											name="<?php echo esc_attr( $field_key ); ?>"
											value="<?php echo esc_attr( $option_key ); ?>"
										<?php checked( (string) $option_key, esc_attr( $this->get_option( $key ) ) ); ?>
									/>
								</label>
							</div>
						<?php endforeach; ?>
					</div>
					<?php
						echo wp_kses_post( $this->get_description_html( $data ) );
					?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	public function validate_logos_field( $key, $value ) {
		return is_array( $value ) ? array_map( 'wc_clean', array_map( 'stripslashes', $value ) ) : '';
	}

	public function generate_logos_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$defaults  = array(
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'type'              => 'text',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => array(),
			'options'           => array(),
		);

		$data  = wp_parse_args( $data, $defaults );
		$value = (array) $this->get_option( $key, array() );
		ob_start();
		include AIRWALLEX_PLUGIN_PATH . 'html/admin/apm-logos.php';
		return ob_get_clean();
	}

	public function validate_methods_field( $key, $value ) {
		return is_array( $value ) ? array_map( 'wc_clean', array_map( 'stripslashes', $value ) ) : '';
	}

	public function generate_methods_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$defaults  = array(
			'title'             => '',
			'disabled'          => false,
			'class'             => '',
			'css'               => '',
			'placeholder'       => '',
			'type'              => 'text',
			'desc_tip'          => false,
			'description'       => '',
			'custom_attributes' => array(),
			'options'           => array(),
		);

		$data  = wp_parse_args( $data, $defaults );
		$value = (array) $this->get_option( $key, array() );
		ob_start();
		include AIRWALLEX_PLUGIN_PATH . 'html/admin/apm-names.php';
		return ob_get_clean();
	}

	public function output( $attrs ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Shortcode landing page reached via redirect; order_id is only checked for presence and validated through getOrderFromRequest() below.
		if ( is_admin() || empty( WC()->session ) || empty($_GET['order_id']) ) {
			$this->logService->debug( 'Update all payment methods shortcode.', array(), LogService::DROP_IN_ELEMENT_TYPE );
			return;
		}

		$shortcodeAtts = shortcode_atts(
			array(
				'style' => '',
				'class' => '',
			),
			$attrs,
			'airwallex_payment_method_all'
		);

		try {
			$order = $this->getOrderFromRequest('Main::output');
			$orderId = $order->get_id();

			$paymentIntentId = $order->get_meta(OrderService::META_KEY_INTENT_ID);
			ClientFactory::forOrder( $order );
			/** @var StructPaymentIntent $paymentIntent */
			$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
			$paymentIntentClientSecret = $paymentIntent->getClientSecret();
			$airwallexCustomerId       = $paymentIntent->getCustomerId();
			$confirmationUrl           = $this->get_payment_confirmation_url($orderId, $paymentIntentId);
			$isSandbox                 = $this->is_sandbox();
			$orderService = new OrderService();
			$isSubscription = $orderService->containsSubscription( $orderId );
			$isShowOrderDetails = $this->isShowOrderDetails();

			$this->logService->debug(
				__METHOD__ . ' - Redirect to the dropIn payment page',
				array(
					'orderId'       => $orderId,
					'paymentIntent' => $paymentIntentId,
				),
				LogService::CARD_ELEMENT_TYPE
			);

			$this->enqueueScripts();

			ob_start();
			include_once AIRWALLEX_PLUGIN_PATH . '/html/drop-in-payment-shortcode.php';
			return ob_get_clean();
		} catch ( Exception $e ) {
			$this->logService->error(
				'Drop-in payment page redirect failed.',
				LogService::exceptionMetadata( $e ),
				LogService::DROP_IN_ELEMENT_TYPE,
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
