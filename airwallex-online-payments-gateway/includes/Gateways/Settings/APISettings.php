<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Gateways\Settings\AbstractAirwallexSettings;
use Airwallex\Services\LogService;
use Airwallex\Services\PluginHelper;
use Airwallex\Services\Util;
use Airwallex\Services\WebhookProvisioningService;
use WC_AJAX;
use Airwallex\Gateways\Card;

if (!defined('ABSPATH')) {
	exit;
}

class APISettings extends AbstractAirwallexSettings {
	const ID = 'airwallex_general';
	const CONNECTION_FAILED_HELP_LINK = 'https://www.airwallex.com/docs/payments__plugins__woocommerce__install-the-woocommerce-plugin#configure-api-settings-and-webhooks';
	const SECRET_MASK = '********';

	private static bool $suppressWebhookNotice = false;

	public static function shouldSuppressWebhookNotice(): bool {
		return self::$suppressWebhookNotice;
	}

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
				'default' => '',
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
				$this->form_fields['use_api_key_connection'],
				$this->form_fields['client_id'],
				$this->form_fields['api_key'],
				$this->form_fields['connect_via_api_key']
			);
		}
	}

	public function outputOptions() {
		$this->init_form_fields();
		$this->init_settings();
		parent::outputOptions();
	}

	public function displayCustomHeader() {
		parent::displayCustomHeader();
		$this->renderMultiAccountNotice();
	}

	private function multipleAccountsConnected( string $env = '' ): bool {
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return false;
		}
		return count( $repository->listAccounts( '' !== $env ? $env : Util::getEnvironment() ) ) > 1;
	}

	private function renderMultiAccountNotice() {
		$repository  = new AccountRepository();
		$accountsUrl = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=airwallex_accounts' );

		if ( $repository->registryExists() ) {
			$count = count( $repository->listAccounts( Util::getEnvironment() ) );
			if ( $count > 1 ) {
				include AIRWALLEX_PLUGIN_PATH . 'html/admin/connected-accounts-notice.php';
				return;
			}
		}

		if ( Util::isNewClient() ) {
			return;
		}
		include AIRWALLEX_PLUGIN_PATH . 'html/admin/add-another-account.php';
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

		$env               = Util::getEnvironment();
		$credentialGetters = array(
			'client_id'      => Util::getClientId( $env ),
			'api_key'        => Util::getApiKey( $env ),
			'webhook_secret' => Util::getWebhookSecret( $env ),
		);

		foreach ( $this->settings as $key => $value ) {
			if ( array_key_exists( $key, $credentialGetters ) ) {
				$this->settings[ $key ] = $credentialGetters[ $key ];
			} else {
				$this->settings[ $key ] = get_option( 'airwallex_' . $key, $value );
			}
		}

		foreach ( $credentialGetters as $key => $value ) {
			if ( isset( $this->form_fields[ $key ] ) ) {
				$this->settings[ $key ] = $value;
			}
		}

		foreach ( array( 'api_key', 'webhook_secret' ) as $secretKey ) {
			if ( ! empty( $this->settings[ $secretKey ] ) ) {
				$this->settings[ $secretKey ] = self::SECRET_MASK;
			}
		}
	}

	public function process_admin_options(): bool {
		self::$suppressWebhookNotice = false;
		$wasNew      = Util::isFreshStore();
		$repository  = new AccountRepository();
		$hadRegistry = $repository->registryExists();
		$data        = $this->get_post_data();

		$env = Util::getEnvironment();
		if ( isset( $this->form_fields['enable_sandbox'] ) ) {
			$enableSandbox = $this->get_field_value( 'enable_sandbox', $this->form_fields['enable_sandbox'], $data );
			$env           = 'yes' === $enableSandbox ? Util::ENV_SANDBOX : Util::ENV_PROD;
		}

		$useApiKey       = ! isset( $this->form_fields['use_api_key_connection'] )
			|| 'yes' === $this->get_field_value( 'use_api_key_connection', $this->form_fields['use_api_key_connection'], $data );
		$explicitConnect = isset( $data['awx_connect_api_key'] ) && '1' === (string) $data['awx_connect_api_key'];
		$editCredentials = ! $this->multipleAccountsConnected( $env )
			&& isset( $this->form_fields['client_id'], $this->form_fields['api_key'] )
			&& ( $explicitConnect || $useApiKey || ! Util::isConnectedViaConnectionFlow( $env ) );

		if ( ! $editCredentials ) {
			$saved = $this->saveNonCredentialSettings();
			if ( $repository->registryExists() ) {
				$repository->resolveUnseededLegacyAccount( $env );
			}
			ClientFactory::apply( $repository->getDefault( $env ), $env );
			return $saved;
		}

		$existingClientId = Util::getClientId( $env );
		$existingApiKey   = Util::getApiKey( $env );
		$previousSecret   = Util::getWebhookSecret( $env );

		$clientId  = trim( (string) $this->get_field_value( 'client_id', $this->form_fields['client_id'], $data ) );
		$rawApiKey = (string) $this->get_field_value( 'api_key', $this->form_fields['api_key'], $data );
		$apiKey    = self::isMaskedSecret( $rawApiKey ) ? $existingApiKey : trim( $rawApiKey );

		$hasCredentials      = '' !== $clientId || '' !== $apiKey;
		$credentialsChanged  = $existingClientId !== $clientId || $existingApiKey !== $apiKey;
		$clearingCredentials = ! $hasCredentials && ( '' !== $existingClientId || '' !== $existingApiKey || '' !== $previousSecret );
		$existingAccountId   = $hadRegistry ? $repository->getDefaultAccountId( $env ) : Util::getLegacyAccountId( $env );
		$existingAccount     = new ConnectedAccount(
			array(
				'account_id'      => $existingAccountId,
				'account_name'    => Util::getLegacyAccountName( $env ),
				'client_id'       => $existingClientId,
				'api_key'         => $existingApiKey,
				'webhook_secret'  => $previousSecret,
				'connection_type' => (string) get_option( Util::getConnectionTypeOptionKey( $env ), '' ),
			)
		);
		$mustProvision       = $explicitConnect || $credentialsChanged || '' === trim( $previousSecret );
		$needsWebhookResync  = WebhookProvisioningService::hasCachedWebhookFailure( $existingAccount, $env );

		if ( $clearingCredentials ) {
			return $this->handleDisconnectCredentials( $repository, $env, $hadRegistry, $existingAccount );
		}

		if ( $hasCredentials && ( $mustProvision || $needsWebhookResync ) ) {
			$saved = $this->handleProvisionCredentials( $repository, $env, $wasNew, $hadRegistry, $existingAccount, $clientId, $apiKey, $previousSecret, $mustProvision );
			if ( ! $saved ) {
				self::$suppressWebhookNotice = true;
			}
			return $saved;
		}

		return $this->handleUnchangedCredentialsSave( $repository, $env, $clientId, $apiKey, $previousSecret );
	}

	private function handleDisconnectCredentials(
		AccountRepository $repository,
		string $env,
		bool $hadRegistry,
		ConnectedAccount $existingAccount
	): bool {
		$envSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		if ( ! $this->persistWebhookSecretOption( $envSuffix, '' ) ) {
			return false;
		}

		// Clear legacy options BEFORE clearSingleAccount() per AccountRepository contract so
		// syncMissingEnvironments() cannot re-seed the disconnected account from leftover options.
		$repository->mirrorDefaultToLegacyOptions( new ConnectedAccount( array( 'connection_type' => '' ) ), $env );
		$this->setCredentialSettings( '', '', '' );

		if ( $hadRegistry && ! $repository->clearSingleAccount( $env ) ) {
			$repository->mirrorDefaultToLegacyOptions( $existingAccount, $env );
			$this->setCredentialSettings( $existingAccount->getClientId(), $existingAccount->getApiKey(), $existingAccount->getWebhookSecret() );
			LogService::getInstance()->log( 'Could not clear connected account credentials.', 'error' );
			\WC_Admin_Settings::add_error( __( 'Could not disconnect the account. Please retry.', 'airwallex-online-payments-gateway' ) );
			return false;
		}

		$this->saveNonCredentialSettings();

		if ( '' !== $existingAccount->getAccountId() ) {
			$remoteRemoved = ( new WebhookProvisioningService() )->remove( $existingAccount, $env );
			if ( ! $remoteRemoved && method_exists( '\WC_Admin_Settings', 'add_message' ) ) {
				\WC_Admin_Settings::add_message( WebhookProvisioningService::disconnectRemoteCleanupWarningMessage() );
			}
		}

		WebhookProvisioningService::clearDisconnectedCaches( $existingAccount, $env, $existingAccount->getWebhookSecret() );
		ClientFactory::apply( $repository->getDefault( $env ), $env );
		return true;
	}

	private function handleProvisionCredentials(
		AccountRepository $repository,
		string $env,
		bool $wasNew,
		bool $hadRegistry,
		ConnectedAccount $existingAccount,
		string $clientId,
		string $apiKey,
		string $previousSecret,
		bool $mustProvision = true
	): bool {
		$accountId = Util::resolveAccountId( $env, $clientId, $apiKey );
		if ( '' === $accountId ) {
			\WC_Admin_Settings::add_error( __( 'Settings were not saved. Could not authenticate. Check your Client ID and API key, then retry.', 'airwallex-online-payments-gateway' ) );
			return false;
		}

		$existingAccountId = $existingAccount->getAccountId();
		if ( '' === $existingAccountId && $existingAccount->hasCredentials() ) {
			$existingAccountId = ( $existingAccount->getClientId() === $clientId && hash_equals( $existingAccount->getApiKey(), $apiKey ) )
				? $accountId
				: Util::resolveAccountId( $env, $existingAccount->getClientId(), $existingAccount->getApiKey() );
		}
		$sameAccount   = '' !== $existingAccountId && $existingAccountId === $accountId;
		$targetAccount = new ConnectedAccount(
			array(
				'account_id'     => $accountId,
				'client_id'      => $clientId,
				'api_key'        => $apiKey,
				'webhook_secret' => $sameAccount ? $previousSecret : '',
			)
		);
		$provisioned   = false;
		$secret        = $sameAccount ? $previousSecret : '';
		if ( WebhookProvisioningService::shouldAutoProvision( $env ) ) {
			try {
				$secret      = ( new WebhookProvisioningService() )->provision( $targetAccount, $env );
				$provisioned = true;
			} catch ( \Exception $e ) {
				if ( ! Util::isSandboxEnvironment( $env ) ) {
					if ( ! $mustProvision ) {
						return $this->handleUnchangedCredentialsSave( $repository, $env, $clientId, $apiKey, $previousSecret );
					}
					self::$suppressWebhookNotice = true;
					\WC_Admin_Settings::add_error( $e->getMessage() );
					return false;
				}
				self::$suppressWebhookNotice = true;
				if ( method_exists( '\WC_Admin_Settings', 'add_message' ) ) {
					\WC_Admin_Settings::add_message( WebhookProvisioningService::sandboxProvisionWarningMessage() );
				}
			}
		}

		$envSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		if ( ! $this->persistWebhookSecretOption( $envSuffix, $secret ) ) {
			return false;
		}
		if ( $wasNew || $hadRegistry ) {
			if ( ! $this->syncProvisionedAccount( $repository, $env, $wasNew, $hadRegistry, $targetAccount, $secret )
				|| ! $this->matchesProvisionedAccount( $repository->readRegistryDefaultAccount( $env ), $targetAccount, $secret ) ) {
				update_option( 'airwallex_webhook_secret' . $envSuffix, $previousSecret, true );
				LogService::getInstance()->log( 'Could not save API credentials.', 'error' );
				\WC_Admin_Settings::add_error( __( 'Could not save API credentials. Please retry.', 'airwallex-online-payments-gateway' ) );
				return false;
			}
		}

		$this->saveNonCredentialSettings();
		$this->persistCredentialOptions( $envSuffix, $clientId, $apiKey, $secret );
		update_option( 'airwallex_account_id' . $envSuffix, $accountId, true );
		if ( ! $sameAccount && $existingAccount->hasCredentials() && ! $wasNew && ! $hadRegistry ) {
			update_option( 'airwallex_account_name' . $envSuffix, '', true );
		}
		update_option( Util::getConnectionTypeOptionKey( $env ), ConnectedAccount::CONNECTION_TYPE_API_KEY, true );

		if ( ! $sameAccount && '' !== $existingAccountId ) {
			$replacedAccount = new ConnectedAccount( array_merge( $existingAccount->toArray(), array( 'account_id' => $existingAccountId ) ) );
			WebhookProvisioningService::cleanupReplacedAccount( $repository, $replacedAccount, $env, true, $previousSecret );
		}

		WebhookProvisioningService::recordProvisionOutcome( $targetAccount, $env, $previousSecret, $secret, $provisioned );

		ClientFactory::apply( $repository->getDefault( $env ), $env );
		return true;
	}

	private function handleUnchangedCredentialsSave(
		AccountRepository $repository,
		string $env,
		string $clientId,
		string $apiKey,
		string $secret
	): bool {
		$envSuffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		if ( ! $this->persistWebhookSecretOption( $envSuffix, $secret ) ) {
			return false;
		}

		$saved = $this->saveNonCredentialSettings();
		$this->persistCredentialOptions( $envSuffix, $clientId, $apiKey, $secret );
		if ( $repository->registryExists() ) {
			$repository->resolveUnseededLegacyAccount( $env );
		}

		ClientFactory::apply( $repository->getDefault( $env ), $env );
		return $saved;
	}

	private function persistWebhookSecretOption( string $envSuffix, string $secret ): bool {
		// Verify the secret before saving credentials or switching environments.
		if ( get_option( 'airwallex_webhook_secret' . $envSuffix, '' ) !== $secret ) {
			update_option( 'airwallex_webhook_secret' . $envSuffix, $secret, true );
		}
		if ( get_option( 'airwallex_webhook_secret' . $envSuffix, '' ) !== $secret ) {
			LogService::getInstance()->log( 'Could not save webhook secret.', 'error' );
			\WC_Admin_Settings::add_error( __( 'Could not save webhook secret.', 'airwallex-online-payments-gateway' ) );
			return false;
		}
		return true;
	}

	private function saveNonCredentialSettings(): bool {
		$savedFields = $this->form_fields;
		unset( $this->form_fields['client_id'], $this->form_fields['api_key'] );
		try {
			$saved = (bool) parent::process_admin_options();
		} finally {
			$this->form_fields = $savedFields;
		}

		unset( $this->settings['client_id'], $this->settings['api_key'], $this->settings['webhook_secret'] );
		foreach ( $this->settings as $key => $value ) {
			update_option( 'airwallex_' . $key, $value, true );
		}

		return $saved;
	}

	private function setCredentialSettings( string $clientId, string $apiKey, string $secret ): void {
		$this->settings['client_id']      = $clientId;
		$this->settings['api_key']        = '' !== $apiKey ? self::SECRET_MASK : '';
		$this->settings['webhook_secret'] = '' !== $secret ? self::SECRET_MASK : '';
	}

	private function persistCredentialOptions( string $envSuffix, string $clientId, string $apiKey, string $secret ): void {
		update_option( 'airwallex_client_id' . $envSuffix, $clientId, true );
		update_option( 'airwallex_api_key' . $envSuffix, $apiKey, true );
		$this->setCredentialSettings( $clientId, $apiKey, $secret );
	}

	private function syncProvisionedAccount(
		AccountRepository $repository,
		string $env,
		bool $wasNew,
		bool $hadRegistry,
		ConnectedAccount $targetAccount,
		string $secret
	): bool {
		$default     = $hadRegistry ? $repository->readRegistryDefaultAccount( $env ) : null;
		$sameAccount = $default instanceof ConnectedAccount && $targetAccount->getAccountId() === $default->getAccountId();
		$account     = new ConnectedAccount(
			array(
				'account_id'       => $targetAccount->getAccountId(),
				'account_name'     => $hadRegistry ? ( $sameAccount ? $default->getAccountName() : '' ) : Util::getLegacyAccountName( $env ),
				'client_id'        => $targetAccount->getClientId(),
				'api_key'          => $targetAccount->getApiKey(),
				'webhook_secret'   => $secret,
				'connection_type'  => ConnectedAccount::CONNECTION_TYPE_API_KEY,
				'enabled'          => $default instanceof ConnectedAccount ? $default->isEnabled() : true,
				'migrated_from_v1' => $sameAccount && $default->isMigratedFromV1(),
			)
		);
		return $repository->syncConnectedDefault( $account, $env, $wasNew );
	}

	private function matchesProvisionedAccount( ?ConnectedAccount $storedAccount, ConnectedAccount $targetAccount, string $secret ): bool {
		return $storedAccount instanceof ConnectedAccount
			&& $storedAccount->getAccountId() === $targetAccount->getAccountId()
			&& $storedAccount->getClientId() === $targetAccount->getClientId()
			&& hash_equals( $targetAccount->getApiKey(), $storedAccount->getApiKey() )
			&& hash_equals( $secret, $storedAccount->getWebhookSecret() )
			&& $storedAccount->getConnectionType() === ConnectedAccount::CONNECTION_TYPE_API_KEY;
	}

	/**
	 * @param mixed $value
	 * @return bool
	 */
	public static function isMaskedSecret( $value ): bool {
		return self::SECRET_MASK === $value;
	}

	public function enqueueAdminScripts(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'woocommerce_page_wc-settings' !== $screen->id ) {
			return;
		}

		$this->enqueueAdminSettingsScripts();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing; value is compared against known section ids.
		$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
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
			'var awxAdminSettings = ' . wp_json_encode( $scriptData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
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
	private function maybeForcePaymentPageTemplate(): bool {
		$force = Util::isNewClient( Util::ENV_SANDBOX ) && Util::isNewClient( Util::ENV_PROD ) && ! get_option( 'airwallex_payment_page_template' );
		if ( $force ) {
			update_option( 'airwallex_payment_page_template', 'wordpress_page' );
		}

		return $force;
	}

	/**
	 * @return array
	 */
	private function getPaymentMethodStatusScriptData(): array {
		return array(
			'nonce' => wp_create_nonce( 'wc-airwallex-admin-settings-is-payment-method-enabled' ),
			'url'   => WC_AJAX::get_endpoint( 'airwallex_is_payment_method_enabled' ),
		);
	}

	/**
	 * @param string $env
	 * @return array
	 */
	private function getCredentialFlags( string $env ): array {
		return array(
			'client_id'   => Util::getClientId( $env ),
			'api_key_set' => '' !== Util::getApiKey( $env ),
		);
	}

	/**
	 * @param bool $isForceSetPaymentFormAsWPPage
	 * @return array
	 */
	public function getSettingsScriptData( bool $isForceSetPaymentFormAsWPPage = false ): array {
		return [
			'pluginUrl' => esc_attr( PluginHelper::getPluginUrl() ),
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
						'requiredFields' => __('Please fill in all required fields: Client ID and API Key.', 'airwallex-online-payments-gateway'),
						'successMessage' => __('Connection successful! Saving settings and refreshing...', 'airwallex-online-payments-gateway'),
						'failedMessage' => __('Connection failed. Please check your credentials.', 'airwallex-online-payments-gateway'),
						'errorMessage' => __('Connection test failed. Please try again.', 'airwallex-online-payments-gateway'),
					],
				],
				'isForceSetPaymentFormAsWPPage' => $isForceSetPaymentFormAsWPPage
			],
		];
	}

	private function isConnectionFailed(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Admin settings page indicator only; wc_clean() sanitizes the value but the sniff doesn't recognize it; value is compared against a known literal.
		return isset($_GET['error']) && is_string($_GET['error']) && 'connection_failed' === wc_clean( wp_unslash( $_GET['error'] ) );
	}
}
