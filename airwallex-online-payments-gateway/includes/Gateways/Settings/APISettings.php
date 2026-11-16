<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Client\AdminClient;
use Airwallex\Gateways\Settings\AbstractAirwallexSettings;
use Airwallex\Main;
use Airwallex\Services\LogService;
use Airwallex\Services\Util;
use WC_AJAX;
use Airwallex\Gateways\Card;

if (!defined('ABSPATH')) {
	exit;
}

class APISettings extends AbstractAirwallexSettings {
	const ID = 'airwallex_general';
	const CONNECTION_FAILED_HELP_LINK = 'https://www.airwallex.com/docs/payments__plugins__woocommerce__install-the-woocommerce-plugin#configure-api-settings-and-webhooks';
	const SECRET_MASK = '********';

	public function __construct() {
		$this->id          = self::ID;
		$this->tabTitle    = __('API Settings', 'airwallex-online-payments-gateway');
		$this->customTitle = __('Airwallex - API Settings', 'airwallex-online-payments-gateway');

		parent::__construct();
	}

	public function hooks() {
		parent::hooks();
		add_action('woocommerce_update_options_checkout_' . $this->id, array($this, 'process_admin_options'));
		add_filter('wc_airwallex_settings_nav_tabs', array($this, 'adminNavTab'), 10);
		add_action('woocommerce_airwallex_settings_checkout_' . $this->id, array($this, 'admin_options'));
		add_action('admin_enqueue_scripts', [$this, 'enqueueAdminScripts']);
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'account_not_connected_alter' => [
				'type' => 'alert',
				'display' => false,
				'alert_type' => 'warning',
				'title' => __('Activate your Airwallex plug-in', 'airwallex-online-payments-gateway'),
				'text' => __('Before you can receive payments with Airwallex, you need to connect your Airwallex account.', 'airwallex-online-payments-gateway'),
				'class' => 'wc-airwallex-connection-alert wc-airwallex-account-not-connected',
				'showDismiss' => false,
			],
			'demo_account_not_connected_alter' => [
				'type' => 'alert',
				'display' => false,
				'alert_type' => 'warning',
				'title' => __('Connect your Airwallex demo account', 'airwallex-online-payments-gateway'),
				'text' => __('Before you can receive test payments with Airwallex, you need to connect your Airwallex account.', 'airwallex-online-payments-gateway'),
				'class' => 'wc-airwallex-connection-alert wc-airwallex-demo-account-not-connected',
				'showDismiss' => false,
			],
			'account_connected_alter' => [
				'type' => 'alert',
				'display' => false,
				'alert_type' => 'success',
				'title' => __('Your Airwallex plug-in is activated', 'airwallex-online-payments-gateway'),
				'text' => __('You can also manage which account is connected to your WooCommerce store.', 'airwallex-online-payments-gateway'),
				'class' => 'wc-airwallex-connection-alert wc-airwallex-account-connected',
				'showDismiss' => true,
			],
			'demo_account_connected_alter' => [
				'type' => 'alert',
				'display' => true,
				'alert_type' => 'info',
				'title' => __('You are connected to a demo account', 'airwallex-online-payments-gateway'),
				'text' => __('Before you can receive test payments with Airwallex, you need to connect your Airwallex demo account.', 'airwallex-online-payments-gateway'),
				'class' => 'wc-airwallex-connection-alert wc-airwallex-demo-account-connected',
				'showDismiss' => true,
			],
			'enable_sandbox'                       => array(
				'title'   => __( 'Enable sandbox', 'airwallex-online-payments-gateway' ),
				'type'    => 'checkbox',
				'default' => 'no',
				'id'      => 'airwallex_enable_sandbox',
				'value'   => get_option( 'airwallex_enable_sandbox' ),
				'class' => 'wc-airwallex-sandbox',
			),
			'use_api_key_connection' => array(
				'title' => __('Connect with API keys', 'airwallex-online-payments-gateway'),
				'type' => 'checkbox',
				'description' => __('Use API key authentication instead of OAuth connection flow', 'airwallex-online-payments-gateway'),
				'default' => 'no',
				'id' => 'airwallex_use_api_key_connection',
				'class' => 'wc-airwallex-use-api-key-checkbox',
			),
			'connection_failed_alter' => [
				'type' => 'alert',
				'display' => true,
				'alert_type' => 'critical',
				'title' => __('Connect using your client ID and API key', 'airwallex-online-payments-gateway'),
				'text' => sprintf(
					/* translators: Placeholder 1: Open link tag. Placeholder 2: Close link tag */
					__('We were unable to connect the Airwallex account as the business information of the account does not match this WooCommerce store. You can still connect the account using its unique client ID and API key, or connect a different account. %1$sLearn more%2$s', 'airwallex-online-payments-gateway'),
					'<a href="' . self::CONNECTION_FAILED_HELP_LINK . '" target="_blank">',
					'</a>'
                ),
				'class' => 'wc-airwallex-connection-alert wc-airwallex-connection-failed',
				'showDismiss' => true,
			],
			'connect_airwallex'                     => array(
				'title'   => __( 'Connected Airwallex account', 'airwallex-online-payments-gateway' ),
				'type'    => 'connect_airwallex',
				'default' => '',
				'id'      => 'connect_airwallex_button',
				'class' => 'wc-airwallex-connect-button button-secondary',
			),
			'client_id' => array(
				'title' => __('Unique Client ID', 'airwallex-online-payments-gateway'),
				'type' => 'text',
				'description' => '',
				'default' => Util::getClientId(),
				'id' => 'airwallex_client_id',
				'value' => Util::getClientId(),
			),
			'api_key' => array(
				'title' => __('API Key', 'airwallex-online-payments-gateway'),
				'type' => 'password',
				'description' => '',
				'default' => '',
				'id' => 'airwallex_api_key',
				'value' => '',
			),
			'webhook_secret' => array(
				'title' => __('Webhook Secret', 'airwallex-online-payments-gateway'),
				'type' => 'password',
				'description' => __('Webhook URL:', 'airwallex-online-payments-gateway') . WC()->api_request_url( Main::ROUTE_SLUG_WEBHOOK ),
				'default' => '',
				'id' => 'airwallex_webhook_secret',
				'value' => '',
			),
			'connect_via_api_key' => array(
				'title' => '',
				'type' => 'api_key_connect_buttons',
				'description' => '',
				'default' => '',
				'id' => 'api_key_connect_buttons',
				'value' => '',
				'class' => 'button-secondary'
			),
			'temporary_order_status_after_decline' => array(
				'title'   => __( 'Temporary order status after decline during checkout', 'airwallex-online-payments-gateway' ),
				'id'      => 'airwallex_temporary_order_status_after_decline',
				'type'    => 'select',
				'description'    => __( 'This order status is set, when the payment has been declined and the customer redirected to the checkout page to try again.', 'airwallex-online-payments-gateway' ),
				'options' => array(
					'pending' => _x( 'Pending payment', 'Order status', 'airwallex-online-payments-gateway' ),
					'failed'  => _x( 'Failed', 'Order status', 'airwallex-online-payments-gateway' ),
				),
				'value'   => get_option( 'airwallex_temporary_order_status_after_decline' ),
			),
			'order_status_pending'                 => array(
				'title'   => __( 'Order state for pending payments', 'airwallex-online-payments-gateway' ),
				'id'      => 'airwallex_order_status_pending',
				'type'    => 'select',
				'description'    => __( 'Certain local payment methods have asynchronous payment confirmations that can take up to a few days. Card payments are always instant.', 'airwallex-online-payments-gateway' ),
				'options' => array_merge( array( '' => __( '[Do not change status]', 'airwallex-online-payments-gateway' ) ), wc_get_order_statuses() ),
				'value'   => get_option( 'airwallex_order_status_pending' ),
			),
			'order_status_authorized'              => array(
				'title'   => __( 'Order state for authorized payments', 'airwallex-online-payments-gateway' ),
				'id'      => 'airwallex_order_status_authorized',
				'type'    => 'select',
				'description'    => __( 'Status for orders that are authorized but not captured', 'airwallex-online-payments-gateway' ),
				'options' => array_merge( array( '' => __( '[Do not change status]', 'airwallex-online-payments-gateway' ) ), wc_get_order_statuses() ),
				'value'   => get_option( 'airwallex_order_status_authorized' ),
			),
			'cronjob_interval'                     => array(
				'title'   => __( 'Cronjob interval', 'airwallex-online-payments-gateway' ),
				'id'      => 'airwallex_cronjob_interval',
				'type'    => 'select',
				'description'    => '',
				'options' => array(
					'3600'  => __( 'Every hour (recommended)', 'airwallex-online-payments-gateway' ),
					'14400' => __( 'Every 4 hours', 'airwallex-online-payments-gateway' ),
					'28800' => __( 'Every 8 hours', 'airwallex-online-payments-gateway' ),
					'43200' => __( 'Every 12 hours', 'airwallex-online-payments-gateway' ),
				),
				'value'   => get_option( 'airwallex_cronjob_interval' ),
			),
			'do_remote_logging'                    => array(
				'title'   => __( 'Activate remote logging', 'airwallex-online-payments-gateway' ),
				'description'    => __( 'Send diagnostic data to Airwallex', 'airwallex-online-payments-gateway' ) . '<br/><small>' . __( 'Help Airwallex easily resolve your issues and improve your experience by automatically sending diagnostic data. Diagnostic data may include order details.', 'airwallex-online-payments-gateway' ) . '</small>',
				'type'    => 'checkbox',
				'default' => '',
				'id'      => 'airwallex_do_remote_logging',
				'value'   => get_option( 'airwallex_do_remote_logging' ),
			),
			'payment_page_template'                => array(
				'title'   => __( 'Payment form template', 'airwallex-online-payments-gateway' ),
				'id'      => 'airwallex_payment_page_template',
				'type'    => 'select',
				'description'    => '',
				'options' => array(
					'default'        => __( 'Default', 'airwallex-online-payments-gateway' ),
					'wordpress_page' => __( 'WordPress page shortcodes', 'airwallex-online-payments-gateway' ),
				),
				'value'   => get_option( 'airwallex_payment_page_template' ),
				'default' => Util::isNewClient() ? 'wordpress_page' : 'default',
			),
			'payment_descriptor'  => array(
				'title' => __( 'Statement descriptor', 'airwallex-online-payments-gateway' ),
				'type' => 'text',
				'custom_attributes' => array(
					'maxlength' => 28,
				),
				/* translators: 1: Order ID placeholder, 2: Order number placeholder. */
				'description' => sprintf( __( 'Descriptor that will be displayed to the customer. For example, in customer\'s credit card statement. Use %1$s as a placeholder for the order\'s ID. Use %2$s as a placeholder for the order\'s number.', 'airwallex-online-payments-gateway' ), '%order%', '%order number%' ),
				'value' => get_option( 'airwallex_payment_descriptor'),
				'default' => Card::getDescriptorSetting(),
			),
		);

		if ( $this->multipleAccountsConnected() ) {
			unset(
				$this->form_fields['client_id'],
				$this->form_fields['api_key'],
				$this->form_fields['webhook_secret'],
				$this->form_fields['connect_via_api_key']
			);
		}
	}

	public function displayCustomHeader() {
		parent::displayCustomHeader();
		$this->renderMultiAccountNotice();
	}

	private function multipleAccountsConnected() {
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return false;
		}
		return count( $repository->listAccounts( Util::getEnvironment() ) ) > 1;
	}

	private function renderMultiAccountNotice() {
		$repository = new AccountRepository();
		$accountsUrl = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=airwallex_accounts' );

		if ( ! $repository->registryExists() ) {
			if ( Util::isNewClient() ) {
				return;
			}
			include AIRWALLEX_PLUGIN_PATH . 'html/admin/add-another-account.php';
			return;
		}

		$count = count( $repository->listAccounts( Util::getEnvironment() ) );
		if ( $count > 1 ) {
			include AIRWALLEX_PLUGIN_PATH . 'html/admin/connected-accounts-notice.php';
		}
	}

	public function generate_alert_html($key, $data) {
		$data = wp_parse_args(
			$data,
			array(
				'display' => 'none',
				'alert_type' => 'info',
				'title' => '',
				'id' => '',
				'class' => '',
			)
		);
		ob_start();

		$airwallexAlertAdditionalClass = $data['class'];
		$airwallexAlterShowDismiss = $data['showDismiss'];
		$airwallexAlterDisplay = $data['display'];
		$airwallexAlertType = $data['alert_type'];
		$airwallexAlertText = $data['text'];
		$airwallexAlertTitle = $data['title'];

		include AIRWALLEX_PLUGIN_PATH . 'templates/airwallex-alert-box.php';

		return ob_get_clean();
	}

	public function generate_connect_airwallex_html($key, $data) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'text'        => '',
				'class'       => '',
				'style'       => '',
				'desc'        => '',
				'desc_tip'    => false,
				'id'          => 'wc-airwallex-button_' . $key,
				'disabled'    => false,
				'css'         => '',
				'showDismiss' => false,
				'label'       => __('Connect Account', 'airwallex-online-payments-gateway'),
			)
		);
		ob_start();

		include AIRWALLEX_PLUGIN_PATH . 'includes/Gateways/Settings/views/connected_account.php';

		return ob_get_clean();
	}

	public function generate_api_key_connect_buttons_html($key, $data) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'text'        => '',
				'class'       => '',
				'style'       => '',
				'desc'        => '',
				'desc_tip'    => false,
				'id'          => 'wc-airwallex-button_' . $key,
				'disabled'    => false,
				'css'         => '',
				'showDismiss' => false,
				'label_via_api_key' => __('Connect with API key', 'airwallex-online-payments-gateway'),
			)
		);
		ob_start();

		include AIRWALLEX_PLUGIN_PATH . 'includes/Gateways/Settings/views/api_key_connect_buttons.php';

		return ob_get_clean();
	}

	public function init_settings() {
		parent::init_settings();

		$env = Util::getEnvironment();
		$envSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';

		foreach ($this->settings as $key => $value) {
			if (in_array($key, ['client_id', 'api_key', 'webhook_secret'], true)) {
				$this->settings[$key] = get_option('airwallex_' . $key . $envSuffix, get_option('airwallex_' . $key, $value));
			} else {
				$this->settings[$key] = get_option('airwallex_' . $key, $value);
			}
		}

		foreach ( array( 'api_key', 'webhook_secret' ) as $secretKey ) {
			if ( ! empty( $this->settings[ $secretKey ] ) ) {
				$this->settings[ $secretKey ] = self::SECRET_MASK;
			}
		}
	}

	public function process_admin_options() {
		$env         = Util::getEnvironment();
		$wasNew      = Util::isFreshStore();
		$repository  = new AccountRepository();
		$hadRegistry = $repository->registryExists();

		parent::process_admin_options();

		$envSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';

		foreach ($this->settings as $key => $value) {
			if ( in_array( $key, array( 'api_key', 'webhook_secret' ), true ) && self::isMaskedSecret( $value ) ) {
				$value = 'webhook_secret' === $key ? Util::getWebhookSecret( $env ) : Util::getApiKey( $env );
				$value = is_string( $value ) ? $value : '';
				$this->settings[ $key ] = $value;
			}
			if (in_array($key, ['client_id', 'api_key', 'webhook_secret'], true)) {
				update_option('airwallex_' . $key . $envSuffix, $value, 'yes');
			} else {
				update_option('airwallex_' . $key, $value, 'yes');
			}
		}

		// First save on a store that has never connected either environment.
		if ( $wasNew && ! $hadRegistry ) {
			$this->seedRegistryFromSavedCredentials( $env );
		}

		// This form still edits the one connected account. Several accounts are
		// edited on the Accounts tab, so leave the registry alone here.
		if ( $hadRegistry && ! $this->multipleAccountsConnected() ) {
			$this->syncDefaultAccountFromSettings( $env );
		}

		// The other environment may already have a registry while this
		// environment has no accounts yet. Copy in the credentials just saved.
		if ( $repository->registryExists() ) {
			$repository->resolveUnseededLegacyAccount( $env );
		}
	}

	private function seedRegistryFromSavedCredentials( $env ) {
		$clientId = Util::getLegacyClientId( $env );
		$apiKey   = Util::getLegacyApiKey( $env );
		if ( '' === $clientId || '' === $apiKey ) {
			return;
		}
		$accountId = AdminClient::getInstance()->getAuthenticatedAccountId( $env, $clientId, $apiKey );
		if ( '' === $accountId ) {
			return;
		}
		$suffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		update_option( 'airwallex_account_id' . $suffix, $accountId, 'yes' );
		( new AccountRepository() )->initializeFromFirstConnect(
			new ConnectedAccount(
				array(
					'account_id'      => $accountId,
					'account_name'    => Util::getLegacyAccountName( $env ),
					'client_id'       => $clientId,
					'api_key'         => $apiKey,
					'webhook_secret'  => Util::getLegacyWebhookSecret( $env ),
					'connection_type' => ConnectedAccount::CONNECTION_TYPE_API_KEY,
				)
			),
			$env
		);
	}

	private function syncDefaultAccountFromSettings( $env ) {
		$repository = new AccountRepository();
		$default    = $repository->getDefault( $env );
		if ( ! $default instanceof ConnectedAccount || '' === $default->getAccountId() ) {
			return;
		}
		$clientId      = Util::getLegacyClientId( $env );
		$apiKey        = Util::getLegacyApiKey( $env );
		$webhookSecret = Util::getLegacyWebhookSecret( $env );
		$accountId     = $default->getAccountId();
		$sameAccount   = true;
		$credentialsChanged = $default->getClientId() !== $clientId
			|| $default->getApiKey() !== $apiKey
			|| $default->getWebhookSecret() !== $webhookSecret;
		if ( $credentialsChanged ) {
			$resolved = AdminClient::getInstance()->getAuthenticatedAccountId( $env, $clientId, $apiKey );
			if ( '' === $resolved ) {
				LogService::getInstance()->error( 'Refusing to replace the default account: the new credentials did not return an account id.' );
				$repository->mirrorDefaultToLegacyOptions( $default, $env );
				return;
			}
			$sameAccount = $resolved === $accountId;
			$accountId   = $resolved;
		}
		$connectionType = $default->getConnectionType();
		if ( $default->getClientId() !== $clientId || $default->getApiKey() !== $apiKey ) {
			$connectionType = ConnectedAccount::CONNECTION_TYPE_API_KEY;
		}
		$repository->updateDefaultAccount(
			new ConnectedAccount(
				array(
					'account_id'       => $accountId,
					'account_name'     => $sameAccount ? $default->getAccountName() : '',
					'client_id'        => $clientId,
					'api_key'          => $apiKey,
					'webhook_secret'   => $webhookSecret,
					'connection_type'  => $connectionType,
					'enabled'          => $default->isEnabled(),
					'migrated_from_v1' => $sameAccount && $default->isMigratedFromV1(),
				)
			),
			$env
		);
	}

	/**
	 * @param mixed $value
	 * @return bool
	 */
	public static function isMaskedSecret( $value ) {
		return self::SECRET_MASK === $value;
	}

	public function enqueueAdminScripts() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'woocommerce_page_wc-settings' !== $screen->id ) {
			return;
		}

		$this->enqueueAdminSettingsScripts();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing; value is compared against known section ids.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		if ( self::ID === $section ) {
			$scriptData = $this->getSettingsScriptData( $this->maybeForcePaymentPageTemplate() );
		} else {
			$scriptData = array(
				'paymentMethodStatus' => $this->getPaymentMethodStatusScriptData(),
				'apiSettings'         => array(
					'connected' => false,
				),
			);
		}

		wp_add_inline_script(
			'airwallex-admin-settings',
			'var awxAdminSettings = ' . wp_json_encode( $scriptData ),
			'before'
		);
		wp_add_inline_script(
			'airwallex-admin-settings',
			'var awxAdminECSettings = "";',
			'before'
		);
	}

	/**
	 * @return bool
	 */
	private function maybeForcePaymentPageTemplate() {
		$force = Util::isNewClient( Util::ENV_SANDBOX ) && Util::isNewClient( Util::ENV_PROD ) && ! get_option( 'airwallex_payment_page_template' );
		if ( $force ) {
			update_option( 'airwallex_payment_page_template', 'wordpress_page' );
		}

		return $force;
	}

	/**
	 * @return array
	 */
	private function getPaymentMethodStatusScriptData() {
		return array(
			'nonce' => wp_create_nonce( 'wc-airwallex-admin-settings-is-payment-method-enabled' ),
			'url'   => WC_AJAX::get_endpoint( 'airwallex_is_payment_method_enabled' ),
		);
	}

	/**
	 * @param string $env
	 * @return array
	 */
	private function getCredentialFlags( $env ) {
		return array(
			'client_id'            => (string) Util::getClientId( $env ),
			'api_key_set'          => '' !== (string) Util::getApiKey( $env ),
			'webhook_secret_set'   => '' !== (string) Util::getWebhookSecret( $env ),
		);
	}

	/**
	 * @param bool $isForceSetPaymentFormAsWPPage
	 * @return array
	 */
	public function getSettingsScriptData( $isForceSetPaymentFormAsWPPage = false ) {
		return [
			'pluginUrl' => esc_attr(AIRWALLEX_PLUGIN_URL),
			'paymentMethodStatus' => $this->getPaymentMethodStatusScriptData(),
			'apiSettings' => [
				'env' => Util::getEnvironment(),
				'connected' => $this->isConnected(),
				'nonce' => [
					'connectionTest' => wp_create_nonce('wc-airwallex-admin-settings-connection-test'),
					'connectionClick' => wp_create_nonce('wc-airwallex-admin-settings-connection-click'),
					'startConnectionFlow' => wp_create_nonce('wc-airwallex-admin-settings-start-connection-flow'),
					'isPaymentMethodEnabled' => wp_create_nonce('wc-airwallex-admin-settings-is-payment-method-enabled'),
				],
				'ajaxUrl' => [
					'connectionTest' => WC_AJAX::get_endpoint('airwallex_connection_test'),
					'connectionClick' => WC_AJAX::get_endpoint('airwallex_connection_click'),
					'startConnectionFlow' => WC_AJAX::get_endpoint('airwallex_start_connection_flow'),
					'isPaymentMethodEnabled' => WC_AJAX::get_endpoint('airwallex_is_payment_method_enabled'),
				],
				'accountName' => [
					'sandbox' => Util::getAccountName( Util::ENV_SANDBOX ),
					'demo' => Util::getAccountName( Util::ENV_DEMO ),
					'prod' => Util::getAccountName( Util::ENV_PROD ),
				],
				'connectButtonText' => [
					'connect' => __('Connect Account', 'airwallex-online-payments-gateway'),
					'manage' => __('Manage', 'airwallex-online-payments-gateway'),
				],
				'connectionFailed' => $this->isConnectionFailed(),
				'connectedViaConnectionFlow' => Util::isConnectedViaConnectionFlow(),
				'connectedViaApiKey' => Util::isConnectedViaApiKey(),
				'useApiKey' => [
					'sandbox' => get_option('airwallex_connection_type_demo') === 'connection_flow' ? 'no' : 'yes',
					'demo' => get_option('airwallex_connection_type_demo') === 'connection_flow' ? 'no' : 'yes',
					'prod' => get_option('airwallex_connection_type') === 'connection_flow' ? 'no' : 'yes',
				],
				'secretMask' => self::SECRET_MASK,
				'credentials' => [
					'sandbox' => $this->getCredentialFlags( Util::ENV_SANDBOX ),
					'demo' => $this->getCredentialFlags( Util::ENV_DEMO ),
					'prod' => $this->getCredentialFlags( Util::ENV_PROD ),
				],
				'i18n' => [
					'connectionTest' => [
						'requiredFields' => __('Please fill in all required fields: Client ID, API Key, and Webhook Secret.', 'airwallex-online-payments-gateway'),
						'successMessage' => __('Connection successful! Saving settings and refreshing...', 'airwallex-online-payments-gateway'),
						'failedMessage' => __('Connection failed. Please check your credentials.', 'airwallex-online-payments-gateway'),
						'errorMessage' => __('Connection test failed. Please try again.', 'airwallex-online-payments-gateway'),
					],
				],
				'isForceSetPaymentFormAsWPPage' => $isForceSetPaymentFormAsWPPage
			],
		];
	}

	private function isConnectionFailed() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Admin settings page indicator only; wc_clean() sanitizes the value but the sniff doesn't recognize it; value is compared against a known literal.
		return isset($_GET['error']) && 'connection_failed' === wc_clean( wp_unslash( $_GET['error'] ) );
	}
}
