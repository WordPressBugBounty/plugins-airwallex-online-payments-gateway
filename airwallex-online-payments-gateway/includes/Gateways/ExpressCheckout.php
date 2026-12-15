<?php

namespace Airwallex\Gateways;

use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Client\CardClient;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\Services\OrderService;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use Exception;
use WC_Payment_Gateway;
use WC_AJAX;
use WC_Subscriptions_Product;
use Airwallex\Controllers\ControllerFactory;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\PaymentMethodType\GetList as GetPaymentMethodTypesList;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentMethodType as StructPaymentMethodType;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;

if (!defined('ABSPATH')) {
	exit;
}

class ExpressCheckout extends WC_Payment_Gateway {

	use AirwallexGatewayTrait;
	use AirwallexSettingsTrait;

	const GATEWAY_ID               = 'airwallex_express_checkout';
	const APPLE_PAY                = 'apple_pay';
	const GOOGLE_PAY               = 'google_pay';
	const BUTTON_SIZE_MAP          = [
		'default' => '46px',
		'small' => '40px',
		'large' => '56px',
	];
	
	const REGISTER_DOMAIN_URL = '/app/acquiring/settings/apple-pay/add-domain';

	protected $cardGateway;
	protected $gatewaySettingsController;
	protected $orderController;
	protected $paymentConsentController;
	protected $paymentSessionController;
	protected $orderService;
	protected $cacheService;
	protected $cardClient;
	public ?LogService $logService = null;
	public static ?self $instance = null;
	private static bool $hooksRegistered = false;

	public function __construct() {
		$this->plugin_id          = AIRWALLEX_PLUGIN_NAME;
		$this->id                 = self::GATEWAY_ID;
		$this->method_title       = __('Airwallex - Express Checkout', 'airwallex-online-payments-gateway');
		$this->method_description = __(
			'Apple Pay and Google Pay express checkout.',
			'airwallex-online-payments-gateway'
		);
		$this->supports           = array(
			'products',
			'refunds',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
		);
		$this->tabTitle           = __('Express Checkout', 'airwallex-online-payments-gateway');

		$this->title                     = $this->method_title;
		$this->description               = __('Express Checkout', 'airwallex-online-payments-gateway');
		$this->has_fields                = false;
		$this->cardGateway               = GatewayFactory::create(Card::class);
		$this->gatewaySettingsController = ControllerFactory::createGatewaySettingsController();
		$this->orderController           = ControllerFactory::createOrderController();
		$this->paymentConsentController  = ControllerFactory::createPaymentConsentController();
		$this->paymentSessionController  = ControllerFactory::createPaymentSessionController();
		$this->cacheService              = CacheManager::getInstance();
		$this->orderService              = OrderService::getInstance();
		$this->cardClient                = CardClient::getInstance();
		$this->logService                = LogService::getInstance();

		$this->init_settings();
		$this->init_form_fields();

		$this->registerHooks();
	}

	public function registerHooks() {
		if ( self::$hooksRegistered ) {
			return;
		}
		self::$hooksRegistered = true;
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 12 );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'enqueueAdminScripts' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options' ));
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'addOrderMeta' ], 10, 2 );
		add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $this->id, array( $this, 'update_failing_payment_method' ), 10, 2 );
		add_action( 'woocommerce_subscription_validate_payment_meta', [ $this, 'validate_subscription_payment_meta' ], 10, 3 );

		add_filter( 'woocommerce_subscription_payment_meta', [ $this, 'add_subscription_payment_meta' ], 10, 2 );
		add_filter('woocommerce_registration_error_email_exists', [$this, 'registrationEmailExistsError'], 10, 2);

		if ( class_exists( 'WC_Subscriptions_Order' ) ) {
			add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'do_subscription_payment' ), 10, 2 );
			add_filter( 'woocommerce_my_subscriptions_payment_method', array( $this, 'subscription_payment_information' ), 10, 2 );
		}
	}

	public function init_form_fields() {
		$isCardGatewayEnabled = $this->isCardGatewayEnabled();

		$formFields = array_merge(
			$isCardGatewayEnabled ? [] : [
				'card_not_enable_alert' => [
					'type' => 'alert',
					'html' => sprintf(
						/* translators: Placeholder 1: Opening link tag. Placeholder 2: Close link tag. */
						__('To use Express Checkout, you must first enable %1$sAirwallex Card Payments%2$s', 'airwallex-online-payments-gateway'),
						'<a href="' . admin_url('admin.php?page=wc-settings&tab=checkout&section=airwallex_card') . '">',
						'</a>'
					),
				]
			],
			[
				'enabled'     => [
					'title'       => __( 'Enable/Disable', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Enable Airwallex Express Checkout', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'no',
					'disabled'    => !$isCardGatewayEnabled,
				],
				'is_skip_billing_for_virtual'     => [
					'title'       => __( 'Skip Billing Address for Virtual Items', 'airwallex-online-payments-gateway' ),
					'label'       => __( 'Billing address will not be collected if every product in the order is virtual', 'airwallex-online-payments-gateway' ),
					'type'        => 'checkbox',
					'description' => '',
					'default'     => 'yes',
				],
				'payment_methods' => [
					'title'       => __( 'Express Checkout', 'airwallex-online-payments-gateway' ),
					'type' => 'payment_methods',
					'class' => 'wc-awx-express-checkout-payment-methods',
					'options' => [
						self::APPLE_PAY => __('Apple Pay', 'airwallex-online-payments-gateway'),
						self::GOOGLE_PAY => __('Google Pay', 'airwallex-online-payments-gateway'),
					],
					'default' => [],
					'disabled'    => !$isCardGatewayEnabled,
				],
				'show_button_on' => [
					'title'       => __( 'Show Button On', 'airwallex-online-payments-gateway' ),
					'type' => 'multiselect',
					'class' => 'wc-enhanced-select',
					'options' => [
						'checkout' => __('Checkout', 'airwallex-online-payments-gateway'),
						'product_detail' => __('Product Page', 'airwallex-online-payments-gateway'),
						'cart' => __('Cart', 'airwallex-online-payments-gateway'),
						'mini_cart' => __('Mini Cart', 'airwallex-online-payments-gateway'),
					],
					'default' => ['checkout', 'cart'],
					'disabled'    => !$isCardGatewayEnabled,
				],
				'call_to_action' => [
					'title'       => __( 'Call To Action', 'airwallex-online-payments-gateway' ),
					'type' => 'select',
					'class' => 'wc-enhanced-select',
					'options' => [
						'plain' => __('Only Icon', 'airwallex-online-payments-gateway'),
						'buy' => __('Buy', 'airwallex-online-payments-gateway'),
						'donate' => __('Donate', 'airwallex-online-payments-gateway'),
						'book' => __('Book', 'airwallex-online-payments-gateway'),
					],
					'description' => __('Select a button label that fits best with the flow of purchase or payment experience on your store.', 'airwallex-online-payments-gateway'),
					'default' => 'buy',
					'disabled'    => !$isCardGatewayEnabled,
				],
				'appearance_size' => [
					'title'       => __( 'Button Size', 'airwallex-online-payments-gateway' ),
					'type' => 'select',
					'class' => 'wc-enhanced-select',
					'options' => [
						'default' => __('Default (46px)', 'airwallex-online-payments-gateway'),
						'small' => __('Small (40px)', 'airwallex-online-payments-gateway'),
						'large' => __('Large (56px)', 'airwallex-online-payments-gateway'),
					],
					'default' => 'default',
					'disabled'    => !$isCardGatewayEnabled,
				],
				'appearance_theme' => [
					'title'       => __( 'Button Theme', 'airwallex-online-payments-gateway' ),
					'type' => 'select',
					'class' => 'wc-enhanced-select',
					'options' => [
						'black' => __('Dark', 'airwallex-online-payments-gateway'),
						'white' => __('Light', 'airwallex-online-payments-gateway'),
					],
					'description' => __('Color of the Express Checkout Button.', 'airwallex-online-payments-gateway'),
					'default' => 'black',
					'disabled'    => !$isCardGatewayEnabled,
				],
				'awx_ec_button_preview' => [
					'type' => 'button_preview',
				],
		]);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wc_airwallex_settings is a public filter hook kept stable for BC; renaming would break downstream consumers.
		$this->form_fields = apply_filters('wc_airwallex_settings', $formFields);
	}

	public function generate_apple_pay_instruction_html($key, $data) {
		$fieldKey           = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'label'       => '',
				'title'       => '',
				'class'       => '',
				'style'       => '',
				'description' => '',
				'disabled'    => false,
			)
		);

		ob_start();

		include AIRWALLEX_PLUGIN_PATH . 'includes/Gateways/Settings/views/apple-pay-instruction.php';

		return ob_get_clean();
	}

	public function generate_payment_methods_html($key, $data) {
		$fieldKey = $this->get_field_key( $key );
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

		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr($fieldKey); ?>">
					<?php echo wp_kses_post($data['title']); ?>
					<?php echo wp_kses_post($this->get_tooltip_html($data)); ?>
				</label>
			</th>
			<td class="forminp">
				<?php
				echo wp_kses_post($this->get_description_html($data));
				?>
				<fieldset>
					<div>
						<?php
						foreach ((array) $data['options'] as $optionKey => $optionValue) {
						?>
							<div style="display: flex; align-items: center;">
								<label>
									<input
										type="checkbox"
										name="<?php echo esc_attr($fieldKey); ?>[]"
										value="<?php echo esc_attr($optionKey); ?>"
										class="wc-awx-express-checkout-payment-method"
										<?php checked(in_array((string) $optionKey, $value, true), true); ?> />
									<?php
									echo esc_html($optionValue);
									?>
								</label>
								<span class="wc-awx-checkbox-spinner"></span>
								<img class="wc-awx-checkbox-error-icon" src="<?php echo esc_url( PluginHelper::getPluginUrl( 'assets/images/critical_filled.svg' ) ); ?>"></img>
							</div>
							<div class="wc-awx-checkbox-error-message <?php echo esc_attr("wc-awx-ec-payment-method-{$optionKey}-not-enabled"); ?>">
								<?php echo wp_kses_post($this->paymentMethodNotEnabledMessage($optionValue)); ?>
							</div>
							<div class="wc-awx-checkbox-error-message <?php echo esc_attr("wc-awx-ec-{$optionKey}-add-domain-file-failed") ?>">
								<?php echo wp_kses_post($this->failedToAddDomainFileMessage()); ?>
							</div>
							<div class="wc-awx-checkbox-error-message <?php echo esc_attr("wc-awx-ec-{$optionKey}-domain-registration-failed") ?>">
								<?php echo wp_kses_post($this->failedToRegisterDomainMessage()); ?>
							</div>
						<?php
						}
						?>
					</div>

				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	private function failedToAddDomainFileMessage() {
		return sprintf(
			/* translators: Placeholder 1: Domain file download link. Placeholder 2: Close link tag. 3: Registration file host domain */
			__('We could not add the domain file to your server. Please %1$s download the file %2$s and host it on your site at the following path: %3$s', 'airwallex-online-payments-gateway'),
			'<a href="' . esc_url( PluginHelper::getPluginUrl( 'apple-developer-merchantid-domain-association' ) ) . '" download>',
			'</a>',
			'<span class="wc-awx-ec-domain-file-host-path">$domain_name$/.well-known/apple-developer-merchantid-domain-association</span>'
		);
	}

	private function failedToRegisterDomainMessage() {
		$domainRegistrationUrl = Util::getDomainUrl() . self::REGISTER_DOMAIN_URL;
		return sprintf(
			/* translators: Placeholder 1: Apple domain registration url. */
			__('We could not register your domain. Please go to %1$s to specify the domain names that you\'ll register with Apple before trying again.', 'airwallex-online-payments-gateway'),
			'<a target="_blank" href="'. $domainRegistrationUrl .'">Airwallex</a>'
		);
	}

	public function generate_alert_html($key, $value) {
		ob_start();
		?>
			<div class="awx-settings-alert-box">
				<div><?php echo wp_kses_post($value['html']); ?></div>
			</div>
		<?php

		return ob_get_clean();
	}

	public function generate_button_preview_html($key, $data) {

		ob_start();

		include __DIR__ . '/Settings/views/express-checkout-button-preview.php';

		return ob_get_clean();
	}

	public function getShowButtonOn() {
		return (array) $this->get_option('show_button_on');
	}

	public function getButtonType() {
		return $this->get_option('call_to_action');
	}

	public function getButtonSize() {
		$size = $this->get_option('appearance_size', 'default');
		return is_string($size) && isset(self::BUTTON_SIZE_MAP[$size]) ? $size : 'default';
	}

	public function getButtonTheme() {
		return $this->get_option('appearance_theme');
	}

	public function validate_payment_methods_field($key, $value) {
		return is_array($value) ? array_map('wc_clean', array_map('stripslashes', $value)) : '';
	}

	public function enqueueAdminScripts() {
		$this->enqueueAdminSettingsScripts();
		wp_add_inline_script(
			'airwallex-admin-settings',
			'var awxAdminSettings = "";',
			'before'
		);
		wp_add_inline_script(
			'airwallex-admin-settings',
			'var awxAdminECSettings = ' . wp_json_encode($this->getExpressCheckoutSettingsScriptData()),
			'before'
		);
	}

	public function getExpressCheckoutSettingsScriptData() {
		try {
			$data = [
				'env' => Util::getEnvironment(),
				'locale' => Util::getLocale(),
				'mode' => 'payment',
				'buttonType' => $this->getButtonType(),
				'size' => $this->getButtonSize(),
				'sizeMap' => self::BUTTON_SIZE_MAP,
				'theme' => $this->getButtonTheme(),
				'merchantId' => Util::getMerchantInfoFromJwtToken(),
				'apiSettings' => [
					'nonce' => [
						'activatePaymentMethod' => wp_create_nonce('wc-airwallex-admin-settings-activate-payment-method'),
					],
					'ajaxUrl' => [
						'activatePaymentMethod' => WC_AJAX::get_endpoint('airwallex_activate_payment_method'),
					],
				],
			];

			return $data;
		} catch (Exception $e) {
			LogService::getInstance()->error( 'Failed to load express checkout settings script data.', LogService::exceptionMetadata( $e ) );
			return [];
		}
	}

	public function isMethodEnabled($method) {
		return in_array($this->enabled, ['yes', 1, true, '1'], true) && in_array($method, (array) $this->get_option('payment_methods'), true);
	}

	public function isCardGatewayEnabled() {
		return in_array($this->cardGateway->enabled, ['yes', 1, true, '1'], true);
	}

	public function addOrderMeta($order_id, $posted_data) {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( empty( $_POST['payment_method_type'] ) || ! isset( $_POST['payment_method'] ) || 'airwallex_express_checkout' !== $_POST['payment_method'] ) {
			return;
		}

		$order = wc_get_order( $order_id );

		// phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wc_clean() recursively sanitizes the value, but the sniff doesn't recognize it.
		$paymentMethodType = wc_clean( wp_unslash( $_POST['payment_method_type'] ) );

		if ( 'applepay' === $paymentMethodType ) {
			$order->set_payment_method_title( 'Apple Pay' );
			$order->save();
		} elseif ( 'googlepay' === $paymentMethodType ) {
			$order->set_payment_method_title( 'Google Pay' );
			$order->save();
		}
	}

	public function enqueueScripts() {
		wp_enqueue_script('airwallex-express-checkout');
		wp_enqueue_style('airwallex-css');
	}

	public function displayExpressCheckoutButtonHtml() {
		$gateways = WC()->payment_gateways->get_available_payment_gateways();

		if (!isset($gateways['airwallex_card']) || !isset($gateways['airwallex_express_checkout'])) {
			return;
		}

		if (empty($this->get_option('payment_methods'))) {
			return;
		}

		if (!$this->isPageSupported()) {
			return;
		}

		if (!$this->shouldShowExpressCheckoutButton()) {
			return;
		}
		$this->enqueueScripts();
	?>
		<div id="awx-express-checkout-wrapper" style="clear:both;padding-top:1.5em;display:none;">
		<div class="awx-express-checkout-error"></div>
			<?php if (PluginHelper::isCheckoutPage()) : ?>
				<fieldset id="awx-express-checkout-button" class="awx-express-checkout-button-set">
				<legend><?php esc_html_e('Express Checkout', 'airwallex-online-payments-gateway'); ?></legend>
			<?php else : ?>
				<div id="awx-express-checkout-button" class="awx-express-checkout-button">
			<?php endif; ?>

			<?php if ($this->isMethodEnabled('apple_pay')) : ?>
				<div id="awx-ec-apple-pay-btn" class="awx-ec-button awx-apple-pay-btn">
				</div>
			<?php endif; ?>

			<?php if ($this->isMethodEnabled('google_pay')) : ?>
				<div id="awx-ec-google-pay-btn" class="awx-ec-button awx-google-pay-btn">
				</div>
			<?php endif; ?>

			<?php if (PluginHelper::isCheckoutPage()) : ?>
				</fieldset>
			<?php else : ?>
				</div>
			<?php endif; ?>
		</div>
	<?php
	}

	public function displayExpressCheckoutButtonSeparatorHtml() {
		?>
		<p id="awx-express-checkout-button-separator" style="margin-top:1.5em;text-align:center;display:none;">&mdash; <?php esc_html_e('OR', 'airwallex-online-payments-gateway'); ?> &mdash;</p>
		<?php
	}

	/**
	 * Returns true if the current page supports express checkout button, false otherwise.
	 *
	 * @return  boolean  True if the current page is supported, false otherwise.
	 */
	private function isPageSupported() {
		return $this->isProduct()
			|| $this->isCartOrCheckout()
			|| is_wc_endpoint_url('order-pay');
	}

	/**
	 * Checks if this is a product page or content contains a product_page shortcode.
	 *
	 * @return boolean
	 */
	public function isProduct() {
		return is_product() || wc_post_content_has_shortcode('product_page');
	}

	/**
	 * Checks if this is a product page or content contains a product_page shortcode.
	 *
	 * @return boolean
	 */
	public function isCartOrCheckout() {
		return is_cart() || ( PluginHelper::isCheckoutPage() && ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) );
	}

	/**
	 * Checks whether cart contains a subscription product or this is a subscription product page.
	 * 
	 * @return boolean
	 */
	public function hasSubscriptionProduct() {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) || is_admin() ) {
			return false;
		}

		if ( $this->isProduct() ) {
			$product = $this->getProduct();
			if ( $product && \WC_Subscriptions_Product::is_subscription( $product ) ) {
				return true;
			}
		} elseif ( $this->isCartOrCheckout() ) {
			foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
				$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );
				if ( \WC_Subscriptions_Product::is_subscription( $_product ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Returns true if Payment Request Buttons are supported on the current page, false
	 * otherwise.
	 *
	 * @return  boolean  True if express checkout buttons are supported on current page, false otherwise
	 */
	public function shouldShowExpressCheckoutButton() {
		if (!Util::getClientId() || !Util::getApiKey()) {
			LogService::getInstance()->debug('API Key and client secret are not set correctly.');
			return false;
		}

		if (!is_ssl()) {
			LogService::getInstance()->debug('Airwallex Express Checkout requires SSL.');
			return false;
		}

		// Don't show on the cart or checkout page if items in the cart are not supported.
		if (
			$this->isCartOrCheckout()
			&& !$this->isCartItemsAllowed()
		) {
			return false;
		}

		if (PluginHelper::isCheckoutPage()) {
			return $this->shouldShowButtonOnPage('checkout');
		}

		if (is_cart()) {
			return $this->shouldShowButtonOnPage('cart');
		}

		// Don't show if product page is disabled.
		if ($this->isProduct() && !$this->shouldShowButtonOnPage('product_detail')) {
			return false;
		}

		// Don't show if product on current page is not supported.
		$product = $this->isProduct() ? $this->getProduct() : false;
		if ($this->isProduct() && !$this->isProductSupported($product)) {
			return false;
		}

		if ($this->isProduct() && is_object($product) && in_array($product->get_type(), ['variable', 'variable-subscription'], true)) {
			$stock_availability = array_column($product->get_available_variations(), 'is_in_stock');
			// Don't show if all product variations are out-of-stock.
			if (!in_array(true, $stock_availability, true)) {
				return false;
			}
		}

		return true;
	}

	public function getSupportedProductTypes() {
		return apply_filters(
			'airwallex_express_checkout_supported_product_types',
			[
				'simple',
				'variable',
				'variation',
				'subscription',
				'variable-subscription',
				'subscription_variation',
				'booking',
				'bundle',
				'composite',
			]
		);
	}

	/**
	 * Get product from product page or product_page shortcode.
	 *
	 * @return WC_Product Product object.
	 */
	public function getProduct() {
		global $post;

		if ( ! is_object( $post ) ) {
			return false;
		}

		if (is_product()) {
			return wc_get_product($post->ID);
		} elseif (wc_post_content_has_shortcode('product_page')) {
			// Get id from product_page shortcode.
			preg_match('/\[product_page id="(?<id>\d+)"\]/', (string) $post->post_content, $shortcode_match);

			if (!isset($shortcode_match['id'])) {
				return false;
			}

			return wc_get_product($shortcode_match['id']);
		}

		return false;
	}

	/**
	 * Returns boolean on whether product is charged upon release.
	 *
	 * @param object $product
	 *
	 * @return bool
	 */
	public function isPreOrderProductChargedUponRelease( $product ) {
		return class_exists( 'WC_Pre_Orders' ) && class_exists( 'WC_Pre_Orders_Product' ) && \WC_Pre_Orders_Product::product_is_charged_upon_release( $product );
	}

	/**
	 * Returns true if a the provided product is supported, false otherwise.
	 *
	 * @param WC_Product $param  The product that's being checked for support.
	 *
	 * @return boolean  True if the provided product is supported, false otherwise.
	 */
	private function isProductSupported($product) {
		if (!is_object($product) || !in_array($product->get_type(), $this->getSupportedProductTypes(), true)) {
			return false;
		}

		// Pre Orders charge upon release not supported.
		if ( $this->isPreOrderProductChargedUponRelease( $product ) ) {
			return false;
		}

		// Composite products are not supported on the product page.
		if ( class_exists( 'WC_Composite_Products' ) && function_exists( 'is_composite_product' ) && is_composite_product() ) {
			return false;
		}

		// File upload addon not supported
		if (class_exists('WC_Product_Addons_Helper')) {
			$product_addons = \WC_Product_Addons_Helper::get_product_addons($product->get_id());
			foreach ($product_addons as $addon) {
				if ('file_upload' === $addon['type']) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Returns pre-order product from cart.
	 *
	 * @return object|null
	 */
	public function getPreOrderProductFromCart() {
		if ( ! class_exists( 'WC_Pre_Orders' ) || ! class_exists( 'WC_Pre_Orders_Cart' ) ) {
			return false;
		}
		return \WC_Pre_Orders_Cart::get_pre_order_product();
	}

	public function isCartItemsAllowed() {
		// Pre Orders compatibility, do we support charge upon release.
		if ( $this->isPreOrderProductChargedUponRelease( $this->getPreOrderProductFromCart() ) ) {
			return false;
		}

		// when loading cart or checkout blocks, the cart could be unavailable
		if (is_null(WC()->cart)) {
			return true;
		}

		foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
			$_product = apply_filters('woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key);

			if (!is_object($_product) || !in_array($_product->get_type(), $this->getSupportedProductTypes(), true)) {
				return false;
			}
		}

		// multiple packages order
		$packages = WC()->cart->get_shipping_packages();
		if ( 1 < count( $packages ) ) {
			return false;
		}

		return true;
	}

	public function shouldShowButtonOnPage($pageType) {
		return in_array($pageType, $this->getShowButtonOn(), true);
	}

	/**
	 * Checks whether account creation is possible upon checkout.
	 *
	 * @return bool
	 */
	public function isAccountCreationPossible() {
		// If automatically generate username/password are disabled, the Payment Request API
		// can't include any of those fields, so account creation is not possible.
		return (
			'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' ) &&
			'yes' === get_option( 'woocommerce_registration_generate_username', 'yes' ) &&
			'yes' === get_option( 'woocommerce_registration_generate_password', 'yes' )
		);
	}

	/**
	 * Checks whether authentication is required for checkout.
	 *
	 * @return bool
	 */
	public function isAuthenticationRequired() {
		// If guest checkout is disabled and account creation upon checkout is not possible, authentication is required.
		if ( 'no' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) && ! $this->isAccountCreationPossible() ) {
			return true;
		}
		// If cart contains subscription and account creation upon checkout is not possible, authentication is required.
		if ( $this->hasSubscriptionProduct() && ! $this->isAccountCreationPossible() ) {
			return true;
		}

		return false;
	}

	/**
	 * Settings array for the user authentication dialog and redirection.
	 *
	 * @return array
	 */
	public function getLoginConfirmationSettings() {
		if ( is_user_logged_in() || ! $this->isAuthenticationRequired() ) {
			return false;
		}

		$message      = __( 'To complete your transaction with the selected payment method, you must log in or create an account with our site.', 'airwallex-online-payments-gateway' );
		$redirect_url = add_query_arg(
			[
				'_wpnonce'                               => wp_create_nonce( 'wc-airwallex-set-redirect-url' ),
			],
			home_url()
		);

		return [
			'message'      => $message,
			'redirect_url' => wp_sanitize_redirect( esc_url_raw( $redirect_url ) ),
		];
	}

	public function registrationEmailExistsError($message, $email = '') {
		$accountLink = get_option( 'woocommerce_myaccount_page_id' ) ? wc_get_account_endpoint_url( 'dashboard' ) : wp_login_url();

		return sprintf(
			/* translators: Placeholder 1: Email. Placeholder 2: Account page url */
			__( 'An account is already registered with email address %1$s. <a href="%2$s" target="_blank">Please log in</a> and refresh the page.', 'airwallex-online-payments-gateway' ),
			esc_html( $email ),
			esc_url( $accountLink )
		);
	}

	public function getActiveCardSchemes($countryCode, $currencyCode) {
		$cacheKey     = 'wc_airwallex_ec_card_schemas_' . strtoupper( (string) $countryCode ) . '_' . strtoupper( (string) $currencyCode );
		$current      = ClientFactory::current();
		$cacheService = $current instanceof ConnectedAccount
			? ClientFactory::cacheServiceFor( $current )
			: $this->cacheService;
		$schemes      = $cacheService->get( $cacheKey );

		if (!empty($schemes)) {
			return $schemes;
		}

		$schemes = [
			'googlepay' => [
				'oneoff' => [],
				'recurring' => [],
			],
			'applepay' => [
				'oneoff' => [],
				'recurring' => [],
			],
		];

		$fetched = false;
		try {
			$activePaymentMethodTypeItems = (new GetPaymentMethodTypesList())
				->setCacheTime(600)
				->setActive(true)
				->setIncludeResources(true)
				->setCountryCode($countryCode)
				->setTransactionCurrency($currencyCode)
				->get();


			if (empty($activePaymentMethodTypeItems)) {
				return $schemes;
			}

			/** @var StructPaymentMethodType $activePaymentMethodTypeItem */
			foreach ($activePaymentMethodTypeItems as $activePaymentMethodTypeItem) {
				if ( 'googlepay' === $activePaymentMethodTypeItem->getName() || 'applepay' === $activePaymentMethodTypeItem->getName()) {
					$type = $activePaymentMethodTypeItem->getName();
					$mode = $activePaymentMethodTypeItem->getTransactionMode();
					foreach ($activePaymentMethodTypeItem->getCardSchemes() as $scheme) {
						$schemes[$type][$mode][] = $scheme['name'];
					}
				}
			}

			$fetched = true;
		} catch (Exception $e) {
			LogService::getInstance()->error( 'Failed to get active card schemes.', LogService::exceptionMetadata( $e ) );
		}

		$defaultNetworks = [ 'visa', 'mastercard', 'amex', 'unionpay', 'jcb', 'discover', 'diners', 'maestro' ];

		foreach ( [ 'googlepay', 'applepay' ] as $type ) {
			foreach ( [ 'oneoff', 'recurring' ] as $mode ) {
				if ( empty( $schemes[ $type ][ $mode ] ) ) {
					$schemes[ $type ][ $mode ] = $defaultNetworks;
				}
			}
		}

		if ( $fetched ) {
			$cacheService->set( $cacheKey, $schemes, MINUTE_IN_SECONDS );
		}

		return $schemes;
	}

	public function isVirtualPurchase(): bool {
		if ($this->isProduct()) {
			$product = $this->getProduct();
			return is_object( $product ) && $product->is_virtual();
		} elseif ($this->isCartOrCheckout()) {
			foreach ( WC()->cart->get_cart_contents() as $item ) {
				if ( isset( $item['data'] ) && method_exists( $item['data'], 'is_virtual' ) && !$item['data']->is_virtual() ) {
					return false;
				}
			}
			return true;
		}
		return false;
	}

	public function isVirtualProductPage() {
		if (!$this->isProduct()) {
			return false;
		}

		$product = $this->getProduct();
		if (!$product) {
			return false;
		}

		return $product->is_virtual();
	}

	public function getCheckoutDetail() {
		if (is_admin()) {
			return [];
		}

		$requiresShipping = false;
		$subTotal         = 0;

		if ($this->isProduct()) {
			$product = $this->getProduct();
			if ($product) {
				$requiresShipping = $product->needs_shipping();
				$subTotal         = $product->get_price();
			}
		} elseif ($this->isCartOrCheckout()) {
			WC()->cart->calculate_totals();
			$requiresShipping = WC()->cart->needs_shipping();
			$subTotal         = WC()->cart->get_total( false );
		}

		$countryCode = wc_get_base_location()['country'] ?? '';
		return [
			'autoCapture'   => $this->cardGateway->is_capture_immediately(),
			'countryCode' => $countryCode,
			'currencyCode' => get_woocommerce_currency(),
			'requiresShipping'    => $requiresShipping,
			'requiresPhone' => 'required' === get_option('woocommerce_checkout_phone_field', 'required'),
			'totalPriceLabel' => get_bloginfo('name'),
			'totalPriceStatus' => 'ESTIMATED',
			'subTotal' => $subTotal,
			'isVirtualPurchase' => $this->isVirtualPurchase(),
			'isSkipBillingForVirtual' => $this->isOptionChecked('is_skip_billing_for_virtual'),
		];
	}


    /**
     * Load API data for Express Checkout without relying on wp_add_inline_script
     */
	public function getExpressCheckoutData() {
		check_ajax_referer('wc-airwallex-get-express-checkout-data', 'security');
		wp_send_json([
				'success' => true,
				'data' => $this->getExpressCheckoutScriptData(false),
		]);
	}

	public function getExpressCheckoutScriptData($isBlock) {
		if ( ! is_user_logged_in() && WC()->session ) {
			WC()->session->set_customer_session_cookie( true );
		}
		$data = [];
		$countryCode = wc_get_base_location()['country'] ?? '';
		try {
			$data = [
				'ajaxUrl' => WC_AJAX::get_endpoint('%%endpoint%%'),
				'env' => $this->is_sandbox() ? Util::ENV_SANDBOX : Util::ENV_PROD,
				'locale' => Util::getLocale(),
				'login_confirmation' => $this->getLoginConfirmationSettings(),
				'googlePayEnabled' => $this->isMethodEnabled('google_pay'),
				'applePayEnabled' => $this->isMethodEnabled('apple_pay'),
				'supportedProductTypes' => $this->getSupportedProductTypes(),
				'merchantInfo' => array_merge(
					$this->previewMerchantInfo(),
					['businessName' => get_bloginfo('name')]
				),
				'allowedCardNetworks' => $this->getActiveCardSchemes($countryCode, strtolower((string) get_woocommerce_currency())),
				'button' => [
					'buttonType' => $this->getButtonType(),
					'theme' => $this->getButtonTheme(),
					'height' => self::BUTTON_SIZE_MAP[$this->getButtonSize()],
				],
				'nonce'              => [
					'payment'                   => wp_create_nonce('wc-airwallex-express-checkout'),
					'shipping'                  => wp_create_nonce('wc-airwallex-express-checkout-shipping'),
					'updateShipping'           => wp_create_nonce('wc-airwallex-express-checkout-update-shipping-method'),
					'checkout'                  => wp_create_nonce('woocommerce-process_checkout'),
					'addToCart'               => wp_create_nonce('wc-airwallex-express-checkout-add-to-cart'),
					'startPaymentSession' => wp_create_nonce('wc-airwallex-express-checkout-start-payment-session'),
					'estimateCart' => wp_create_nonce('wc-airwallex-express-checkout-estimate-cart'),
				],
				'errorMsg' => [
					'cannotShowPaymentSheet' => __('Failed to start the payment, please refresh and try again.', 'airwallex-online-payments-gateway')
				],
				'transactionId' => Util::generateUuidV4(),
				'supports' => $this->supports,
				'isShowButtonOnProductPage' => $this->shouldShowButtonOnPage('product_detail'),
				'isCheckout' => PluginHelper::isCheckoutPage(),
			];

			return $data;
		} catch (Exception $ex) {
			LogService::getInstance()->error( 'Failed to load express checkout script data.', LogService::exceptionMetadata( $ex ) );
			return [];
		}
	}

	/**
	 * Get is capture immediately option
	 *
	 * @return bool
	 */
	public function is_capture_immediately(): bool {
		return in_array( $this->cardGateway->get_option( 'capture_immediately' ), array( true, 'yes' ), true );
	}

	public function subscription_payment_information( $paymentMethodName, $subscription ) {
		$customerId = (int) $subscription->get_customer_id( '' );
		if ( $subscription->get_payment_method() !== $this->id || ! $customerId ) {
			return $paymentMethodName;
		}
		//add additional payment details
		return $paymentMethodName;
	}

	public function process_payment( $order_id ): array {
		// Create payment intent
		$response = [];
		try {
			$order = wc_get_order( $order_id );

			if ( empty( $order ) ) {
				LogService::getInstance()->debug(__METHOD__ . ' can not find order', array( 'orderId' => $order_id ) );
				throw new Exception( 'Order not found: ' . $order_id );
			}

			$this->recordAirwallexGatewayOnOrder( $order );

			// Activate the routed account before looking up the customer, so a
			// subscription customer id belongs to the same account as the Payment Intent.
			$client = ClientFactory::forCheckout( $order );

			$orderContainsSubscription = $this->orderService->containsSubscription( $order->get_id() );

			// create customer if subscription
			$airwallexCustomerId = null;
			$currentUserId       = get_current_user_id();
			if ( $orderContainsSubscription && $currentUserId > 0 && (int) $order->get_customer_id( '' ) === $currentUserId ) {
				$airwallexCustomerId = $this->orderService->getAirwallexCustomerIdForOrder( $currentUserId, $order );
			}

			// phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotValidated,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Called from WC process_payment() which is gated by WC's checkout nonce; wc_clean() sanitizes the value; result is constrained to a known allowlist below.
			$paymentMethodType = isset( $_POST['payment_method_type'] ) ? wc_clean( wp_unslash( $_POST['payment_method_type'] ) ) : '';
			if ( !in_array($paymentMethodType, ['googlepay', 'applepay'], true) ) {
				$paymentMethodType = '';
			}
			LogService::getInstance()->debug(__METHOD__ . ' before create intent', array( 'orderId' => $order_id ) );
			$paymentIntent = $client->createPaymentIntent( $order->get_total(), $order->get_id(), $this->is_submit_order_details(), $airwallexCustomerId, $paymentMethodType );
			/** @var StructPaymentIntent $paymentIntent */
			if ( $paymentIntent->isAuthorized() || $paymentIntent->isCaptured() ) {
				return [
					'result' => 'success',
					'redirect_url' => $order->get_checkout_order_received_url(),
				];
			}
			WC()->session->set( 'airwallex_payment_intent_id', $paymentIntent->getId() );

			$order->update_meta_data( OrderService::META_KEY_INTENT_ID, $paymentIntent->getId() );
			$order->save();
			WC()->session->set( 'airwallex_order', $order_id );

			$confirmationUrl  = $this->get_payment_confirmation_url($order_id, $paymentIntent->getId());
			$response         = [
				'result' => 'success',
				'payload' => [
					'paymentIntentId' => $paymentIntent->getId(),
					'orderId'       => $order_id,
					'createConsent' => ! empty( $airwallexCustomerId ),
					'customerId'    => ! empty( $airwallexCustomerId ) ? $airwallexCustomerId : '',
					'currency'      => $order->get_currency( '' ),
					'clientSecret'  => $paymentIntent->getClientSecret(),
					'autoCapture'   => $this->cardGateway->is_capture_immediately(),
					'confirmationUrl' => $confirmationUrl,
				],
			];
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Express checkout payment intent creation failed.',
				LogService::exceptionMetadata( $e, array( 'order_id' => $order_id ) ),
				(string) WC()->session->get( 'airwallex_express_checkout_payment_method' ),
				RemoteLog::ON_PAYMENT_CREATION_ERROR
			);
			$errorMessage = __( 'Failed to complete payment.', 'airwallex-online-payments-gateway' );
			wc_add_notice( $errorMessage, 'error' );
			$response = [
				'result'  => 'failure',
				'success' => false,
				'message' => $errorMessage,
			];
		}

		return $response;
	}

	public static function getMetaData(): array {
		$settings = self::getSettings();
		$settings = is_array( $settings ) ? $settings : array();

		$data = [
			'enabled' => isset($settings['enabled']) ? (string) $settings['enabled'] : 'no',
			'methods' => isset($settings['payment_methods']) ? $settings['payment_methods'] : '',
		];

		return $data;
	}

	public function isMiniCartEnabled() {
		return $this->shouldShowButtonOnPage('mini_cart');
	}

	public function shouldShowExpressCheckoutInMiniCart() {
		if ( ! $this->isMiniCartEnabled() ) {
			return false;
		}
		if ($this->isCartOrCheckout()) {
			return false;
		}
		if ($this->isProduct() && $this->shouldShowButtonOnPage('product_detail')) {
			return false;
		}
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX && $this->shouldShowButtonOnPage('product_detail') ) {
			$referer = wp_get_referer();
			if ($referer) {
				$post_id = url_to_postid($referer);
				if ($post_id && 'product' === get_post_type($post_id)) {
					return false;
				}
			}
		}
		if (!$this->isCartItemsAllowed()) {
			return false;
		}
		if ( empty( $this->get_option('payment_methods') ) ) {
			return false;
		}

		$gateways = WC()->payment_gateways->get_available_payment_gateways();
		if ( ! isset( $gateways['airwallex_card'] ) || ! isset( $gateways['airwallex_express_checkout'] ) ) {
			return false;
		}

		return true;
	}

	public function displayMiniCartButtons() {
		try {
			if ( ! $this->shouldShowExpressCheckoutInMiniCart() ) {
				return;
			}

			include AIRWALLEX_PLUGIN_PATH . 'html/express-checkout-mini-cart-buttons.php';
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'Failed to render express checkout mini-cart buttons.', LogService::exceptionMetadata( $e ) );
		}
	}

	public function enqueueMiniCartScripts() {
		wp_enqueue_script('airwallex-lib-js');
		wp_enqueue_script('airwallex-common-js');
		wp_enqueue_script('airwallex-express-checkout');
		wp_enqueue_style('airwallex-css');
		wp_add_inline_script('airwallex-express-checkout', 'var awxMiniCartEnabled = true;', 'before');
	}
}
