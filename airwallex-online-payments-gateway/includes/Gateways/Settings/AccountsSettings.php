<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Account\RoutingRules;
use Airwallex\Client\AdminClient;
use Airwallex\Services\LogService;
use Airwallex\Services\Util;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccountsSettings extends AbstractAirwallexSettings {

	const ID = 'airwallex_accounts';

	const ACTION_ADD         = 'airwallex_add_account';
	const ACTION_UPDATE      = 'airwallex_update_account';
	const ACTION_SET_DEFAULT = 'airwallex_set_default_account';
	const ACTION_REMOVE      = 'airwallex_remove_account';
	const NONCE              = 'airwallex-accounts-settings';

	public function __construct() {
		$this->id          = self::ID;
		$this->tabTitle    = __( 'Accounts', 'airwallex-online-payments-gateway' );
		$this->customTitle = __( 'Airwallex - Connected accounts', 'airwallex-online-payments-gateway' );
		parent::__construct();
	}

	public function init_form_fields() {
		$this->form_fields = array();
	}

	public function hooks() {
		parent::hooks();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		if ( ( new AccountRepository() )->registryExists() || self::ID === $section ) {
			add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 16 );
		}
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'admin_options' ) );
		add_action( 'admin_post_' . self::ACTION_ADD, array( $this, 'handleAddAccount' ) );
		add_action( 'admin_post_' . self::ACTION_UPDATE, array( $this, 'handleUpdateAccount' ) );
		add_action( 'admin_post_' . self::ACTION_SET_DEFAULT, array( $this, 'handleSetDefault' ) );
		add_action( 'admin_post_' . self::ACTION_REMOVE, array( $this, 'handleRemoveAccount' ) );
	}

	public function outputOptions() {
		// This screen posts to admin-post.php. WooCommerce's own Save changes
		// button belongs to the wrapping settings form and does not save accounts.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce reads this global by name to hide its Save button.
		$GLOBALS['hide_save_button'] = true;
		echo wp_kses_post( '<div class="wc-airwallex-settings-container ' . $this->id . '">' );
		$this->displayCustomHeader();
		AccountsRoutingView::renderAccounts();
		echo wp_kses_post( '</div>' );
	}

	public function handleAddAccount() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex accounts.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );
		$env = $this->currentEnv();

		$accountName   = isset( $_POST['account_name'] ) ? sanitize_text_field( wp_unslash( $_POST['account_name'] ) ) : '';
		$clientId      = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$apiKey        = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$webhookSecret = isset( $_POST['webhook_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['webhook_secret'] ) ) : '';

		if ( '' === $accountName || '' === $clientId || '' === $apiKey || '' === $webhookSecret ) {
			$this->redirectBack( 'error', __( 'Account name, Client ID, API key and Webhook secret are required.', 'airwallex-online-payments-gateway' ) );
		}

		// Validate the credentials before storing anything.
		if ( ! AdminClient::getInstance()->testAuth( $env, $clientId, $apiKey ) ) {
			$this->redirectBack( 'error', __( 'Could not authenticate with the provided credentials.', 'airwallex-online-payments-gateway' ) );
		}

		$accountId = $this->resolveAccountIdForCredentials( $env, $clientId, $apiKey );
		if ( '' === $accountId ) {
			$this->redirectBack( 'error', __( 'Could not resolve the Airwallex account for these credentials.', 'airwallex-online-payments-gateway' ) );
		}

		$account = new ConnectedAccount(
			array(
				'account_id'      => $accountId,
				'account_name'    => $accountName,
				'client_id'       => $clientId,
				'api_key'         => $apiKey,
				'webhook_secret'  => $webhookSecret,
				'connection_type' => ConnectedAccount::CONNECTION_TYPE_API_KEY,
			)
		);

		$repository = new AccountRepository();
		if ( ! $repository->registryExists() && ! $repository->legacyAccountCanBeMigrated( $env ) ) {
			$this->redirectBack( 'error', __( 'Could not identify the account already connected to this store. Check its API key before adding another account.', 'airwallex-online-payments-gateway' ) );
		}

		$ok = $repository->addAccount( $account, $env );
		if ( ! $ok ) {
			$this->redirectBack( 'error', __( 'This account is already connected, or could not be added.', 'airwallex-online-payments-gateway' ) );
		}
		$this->redirectBack( 'success', __( 'Account added.', 'airwallex-online-payments-gateway' ) );
	}

	public function handleUpdateAccount() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex accounts.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );
		$env       = $this->currentEnv();
		$accountId = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		$existing  = ( new AccountRepository() )->getByAccountId( $accountId, $env );
		if ( ! $existing instanceof ConnectedAccount ) {
			$this->redirectBack( 'error', __( 'That account is not connected.', 'airwallex-online-payments-gateway' ) );
		}

		$clientId      = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$apiKey        = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$webhookSecret = isset( $_POST['webhook_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['webhook_secret'] ) ) : '';
		$accountName   = isset( $_POST['account_name'] ) ? sanitize_text_field( wp_unslash( $_POST['account_name'] ) ) : $existing->getAccountName();
		if ( '' === $apiKey || APISettings::isMaskedSecret( $apiKey ) ) {
			$apiKey = $existing->getApiKey();
		}
		if ( '' === $webhookSecret || APISettings::isMaskedSecret( $webhookSecret ) ) {
			$webhookSecret = $existing->getWebhookSecret();
		}
		if ( '' === $accountName || '' === $clientId || '' === $apiKey || '' === $webhookSecret ) {
			$this->redirectBack( 'error', __( 'Account name, Client ID, API key and Webhook secret are required.', 'airwallex-online-payments-gateway' ) );
		}
		$resolvedId = $this->resolveAccountIdForCredentials( $env, $clientId, $apiKey );
		if ( '' === $resolvedId || $resolvedId !== $accountId ) {
			$this->redirectBack( 'error', __( 'These credentials do not belong to this account.', 'airwallex-online-payments-gateway' ) );
		}

		$ok = ( new AccountRepository() )->updateAccount(
			new ConnectedAccount(
				array(
					'account_id'       => $accountId,
					'account_name'     => $accountName,
					'client_id'        => $clientId,
					'api_key'          => $apiKey,
					'webhook_secret'   => $webhookSecret,
					'connection_type'  => $existing->getConnectionType(),
					'enabled'          => $existing->isEnabled(),
					'migrated_from_v1' => $existing->isMigratedFromV1(),
				)
			),
			$env
		);
		$this->redirectBack(
			$ok ? 'success' : 'error',
			$ok ? __( 'Account credentials updated.', 'airwallex-online-payments-gateway' )
				: __( 'Could not update this account.', 'airwallex-online-payments-gateway' )
		);
	}

	public function handleSetDefault() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex accounts.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );
		$accountId = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		$ok        = ( new AccountRepository() )->setDefaultAccountId( $accountId, $this->currentEnv() );
		$this->redirectBack(
			$ok ? 'success' : 'error',
			$ok ? __( 'Default account updated.', 'airwallex-online-payments-gateway' )
				: __( 'Could not update the default account.', 'airwallex-online-payments-gateway' )
		);
	}

	public function handleRemoveAccount() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex accounts.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );
		$accountId = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';

		if ( $this->accountReferencedByRule( $accountId ) ) {
			$this->redirectBack( 'error', __( 'This account is used by a routing rule. Remove the rule first.', 'airwallex-online-payments-gateway' ) );
		}

		$ok = ( new AccountRepository() )->removeAccount( $accountId, $this->currentEnv() );
		$this->redirectBack(
			$ok ? 'success' : 'error',
			$ok ? __( 'Account disconnected.', 'airwallex-online-payments-gateway' )
				: __( 'Could not disconnect the account (the default account cannot be removed).', 'airwallex-online-payments-gateway' )
		);
	}

	private function accountReferencedByRule( $accountId ) {
		foreach ( RoutingRules::load( $this->currentEnv() )->getRules() as $rule ) {
			if ( isset( $rule['account_id'] ) && $rule['account_id'] === $accountId ) {
				return true;
			}
		}
		return false;
	}

	private function resolveAccountIdForCredentials( $env, $clientId, $apiKey ) {
		try {
			return AdminClient::getInstance()->getAuthenticatedAccountId( $env, $clientId, $apiKey );
		} catch ( Exception $e ) {
			LogService::getInstance()->error( 'resolveAccountIdForCredentials failed: ' . $e->getMessage(), __METHOD__ );
		}
		return '';
	}

	private function currentEnv() {
		return Util::getEnvironment();
	}

	private function redirectBack( $status, $message ) {
		$url = add_query_arg(
			array(
				'page'        => 'wc-settings',
				'tab'         => 'checkout',
				'section'     => self::ID,
				'awx_status'  => $status,
				'awx_message' => rawurlencode( $message ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
