<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Account\RoutingRules;
use Airwallex\Client\AdminClient;
use Airwallex\Services\Util;
use Airwallex\Services\WebhookProvisioningService;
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
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 16 );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'admin_options' ) );
		add_action( 'admin_post_' . self::ACTION_ADD, array( $this, 'handleAddAccount' ) );
		add_action( 'admin_post_' . self::ACTION_UPDATE, array( $this, 'handleUpdateAccount' ) );
		add_action( 'admin_post_' . self::ACTION_SET_DEFAULT, array( $this, 'handleSetDefault' ) );
		add_action( 'admin_post_' . self::ACTION_REMOVE, array( $this, 'handleRemoveAccount' ) );
	}

	public function adminNavTab( $tabs ) {
		return self::shouldDisplayMultiAccountTab( self::ID ) ? parent::adminNavTab( $tabs ) : $tabs;
	}

	public static function shouldDisplayMultiAccountTab( string $sectionId ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen routing.
		$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		return self::isMultiAccountActive() || $sectionId === $section;
	}

	public static function isMultiAccountActive( string $env = '' ): bool {
		$targetEnv  = '' !== $env ? $env : Util::getEnvironment();
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return false;
		}
		return count( $repository->listAccounts( $targetEnv ) ) > 1
			|| RoutingRules::load( $targetEnv )->isEnabled();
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
		$post        = $this->requireAdminPost( array( 'account_name', 'client_id', 'api_key' ) );
		$env         = Util::getEnvironment();
		$accountName = $post['account_name'] ?? '';
		$clientId    = $post['client_id'] ?? '';
		$apiKey      = $post['api_key'] ?? '';

		if ( '' === $accountName || '' === $clientId || '' === $apiKey ) {
			$this->redirectBack( 'error', __( 'Account name, Client ID and API key are required.', 'airwallex-online-payments-gateway' ) );
		}

		if ( ! AdminClient::getInstance()->testAuth( $env, $clientId, $apiKey ) ) {
			$this->redirectBack( 'error', __( 'Could not authenticate with the provided credentials.', 'airwallex-online-payments-gateway' ) );
		}

		$accountId = Util::resolveAccountId( $env, $clientId, $apiKey );
		if ( '' === $accountId ) {
			$this->redirectBack( 'error', __( 'Could not resolve the Airwallex account for these credentials.', 'airwallex-online-payments-gateway' ) );
		}

		$repository = new AccountRepository();
		if ( ! $repository->hasRegisteredAccounts( $env ) && ! $repository->legacyAccountCanBeMigrated( $env ) ) {
			$this->redirectBack( 'error', __( 'Could not identify the account already connected to this store. Check its API key before adding another account.', 'airwallex-online-payments-gateway' ) );
		}
		if ( $repository->getByAccountId( $accountId, $env ) instanceof ConnectedAccount ) {
			$this->redirectBack( 'error', __( 'This account is already connected, or could not be added.', 'airwallex-online-payments-gateway' ) );
		}

		$provisionResult = $this->provisionWebhook( $accountId, $clientId, $apiKey, $env );
		if ( '' !== $provisionResult['error'] ) {
			$this->redirectBack( 'error', $provisionResult['error'] );
		}
		$webhookSecret = $provisionResult['secret'];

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
		$ok      = $repository->addAccount( $account, $env );
		$saved   = $ok ? $repository->getByAccountId( $accountId, $env ) : null;
		if ( ! $saved || ! hash_equals( $webhookSecret, $saved->getWebhookSecret() ) ) {
			$this->redirectBack( 'error', __( 'This account is already connected, or could not be added.', 'airwallex-online-payments-gateway' ) );
		}

		WebhookProvisioningService::recordProvisionOutcome( $account, $env, '', $webhookSecret, $provisionResult['provisioned'] );
		$this->redirectBack(
			'success',
			'' !== $provisionResult['warning'] ? $provisionResult['warning'] : __( 'Account added.', 'airwallex-online-payments-gateway' )
		);
	}

	public function handleUpdateAccount() {
		$post       = $this->requireAdminPost( array( 'account_id', 'account_name', 'client_id', 'api_key' ) );
		$env        = Util::getEnvironment();
		$repository = new AccountRepository();
		$accountId  = $post['account_id'] ?? '';
		$existing   = $repository->getByAccountId( $accountId, $env );
		if ( ! $existing instanceof ConnectedAccount ) {
			$this->redirectBack( 'error', __( 'That account is not connected.', 'airwallex-online-payments-gateway' ) );
		}

		$clientId    = $post['client_id'] ?? '';
		$apiKey      = $post['api_key'] ?? '';
		$accountName = $post['account_name'] ?? $existing->getAccountName();
		if ( '' === $apiKey || APISettings::isMaskedSecret( $apiKey ) ) {
			$apiKey = $existing->getApiKey();
		}
		if ( '' === $accountName || '' === $clientId || '' === $apiKey ) {
			$this->redirectBack( 'error', __( 'Account name, Client ID and API key are required.', 'airwallex-online-payments-gateway' ) );
		}

		$resolvedId = Util::resolveAccountId( $env, $clientId, $apiKey );
		if ( '' === $resolvedId || $resolvedId !== $accountId ) {
			$this->redirectBack( 'error', __( 'These credentials do not belong to this account.', 'airwallex-online-payments-gateway' ) );
		}

		$nameChanged        = $accountName !== $existing->getAccountName();
		$credentialsChanged = $clientId !== $existing->getClientId() || ! hash_equals( $existing->getApiKey(), $apiKey );
		$webhookSecret      = $existing->getWebhookSecret();
		$mustProvision      = $credentialsChanged
			|| '' === trim( $webhookSecret )
			|| ( ConnectedAccount::CONNECTION_TYPE_API_KEY === $existing->getConnectionType() && ! $nameChanged );
		$needsWebhookResync = ConnectedAccount::CONNECTION_TYPE_API_KEY === $existing->getConnectionType()
			&& WebhookProvisioningService::hasCachedWebhookFailure( $existing, $env );
		$provisioned        = false;
		$warning            = '';
		if ( $mustProvision || $needsWebhookResync ) {
			$provisionResult = $this->provisionWebhook( $accountId, $clientId, $apiKey, $env, $webhookSecret );
			if ( '' !== $provisionResult['error'] ) {
				if ( $mustProvision ) {
					$this->redirectBack( 'error', $provisionResult['error'] );
				}
				$warning = WebhookProvisioningService::sandboxProvisionWarningMessage();
			} else {
				$webhookSecret = $provisionResult['secret'];
				$provisioned   = $provisionResult['provisioned'];
				$warning       = $provisionResult['warning'];
			}
		}

		$connectionType = $credentialsChanged ? ConnectedAccount::CONNECTION_TYPE_API_KEY : $existing->getConnectionType();
		$ok             = $repository->updateAccount(
			new ConnectedAccount(
				array(
					'account_id'       => $accountId,
					'account_name'     => $accountName,
					'client_id'        => $clientId,
					'api_key'          => $apiKey,
					'webhook_secret'   => $webhookSecret,
					'connection_type'  => $connectionType,
					'enabled'          => $existing->isEnabled(),
					'migrated_from_v1' => $existing->isMigratedFromV1(),
				)
			),
			$env
		);
		$saved          = $ok ? $repository->getByAccountId( $accountId, $env ) : null;
		if ( ! $saved
			|| $saved->getClientId() !== $clientId
			|| ! hash_equals( $apiKey, $saved->getApiKey() )
			|| $saved->getConnectionType() !== $connectionType
			|| ! hash_equals( $webhookSecret, $saved->getWebhookSecret() ) ) {
			$this->redirectBack( 'error', __( 'Could not update this account.', 'airwallex-online-payments-gateway' ) );
		}

		if ( '' === $warning ) {
			WebhookProvisioningService::recordProvisionOutcome( $saved, $env, $existing->getWebhookSecret(), $webhookSecret, $provisioned );
		}
		$this->redirectBack(
			'success',
			'' !== $warning ? $warning : __( 'Account credentials updated.', 'airwallex-online-payments-gateway' )
		);
	}

	public function handleSetDefault() {
		$post      = $this->requireAdminPost( array( 'account_id' ) );
		$accountId = $post['account_id'] ?? '';
		$ok        = ( new AccountRepository() )->setDefaultAccountId( $accountId, Util::getEnvironment() );
		$this->redirectBack(
			$ok ? 'success' : 'error',
			$ok ? __( 'Default account updated.', 'airwallex-online-payments-gateway' )
				: __( 'Could not update the default account.', 'airwallex-online-payments-gateway' )
		);
	}

	public function handleRemoveAccount() {
		$post      = $this->requireAdminPost( array( 'account_id' ) );
		$env       = Util::getEnvironment();
		$accountId = $post['account_id'] ?? '';

		if ( $this->accountReferencedByRule( $accountId, $env ) ) {
			$this->redirectBack( 'error', __( 'This account is used by a routing rule. Remove the rule first.', 'airwallex-online-payments-gateway' ) );
		}

		$repository = new AccountRepository();
		$account    = $repository->getByAccountId( $accountId, $env );
		if ( ! $account instanceof ConnectedAccount || $accountId === $repository->getDefaultAccountId( $env ) ) {
			$this->redirectBack( 'error', __( 'Could not disconnect the account (the default account cannot be removed).', 'airwallex-online-payments-gateway' ) );
		}

		$removed = $repository->removeAccount( $accountId, $env )
			&& null === $repository->getByAccountId( $accountId, $env );
		if ( ! $removed ) {
			$this->redirectBack( 'error', __( 'Could not disconnect the account (the default account cannot be removed).', 'airwallex-online-payments-gateway' ) );
		}
		$remoteRemoved = ( new WebhookProvisioningService() )->remove( $account, $env );
		WebhookProvisioningService::clearDisconnectedCaches( $account, $env );

		$message = $remoteRemoved
			? __( 'Account disconnected.', 'airwallex-online-payments-gateway' )
			: WebhookProvisioningService::disconnectRemoteCleanupWarningMessage();
		$this->redirectBack( 'success', $message );
	}

	private function requireAdminPost( array $fields ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex accounts.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );
		$post = array();
		foreach ( $fields as $field ) {
			$post[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] )
				? sanitize_text_field( wp_unslash( $_POST[ $field ] ) )
				: null;
		}
		return $post;
	}

	private function accountReferencedByRule( string $accountId, string $env ): bool {
		foreach ( RoutingRules::load( $env )->getRules() as $rule ) {
			if ( isset( $rule['account_id'] ) && $rule['account_id'] === $accountId ) {
				return true;
			}
		}
		return false;
	}

	private function provisionWebhook( string $accountId, string $clientId, string $apiKey, string $env, string $fallbackSecret = '' ): array {
		if ( ! WebhookProvisioningService::shouldAutoProvision( $env ) ) {
			return array(
				'secret'      => $fallbackSecret,
				'provisioned' => false,
				'warning'     => '',
				'error'       => '',
			);
		}
		try {
			$secret = ( new WebhookProvisioningService() )->provision(
				new ConnectedAccount(
					array(
						'account_id'     => $accountId,
						'client_id'      => $clientId,
						'api_key'        => $apiKey,
						'webhook_secret' => $fallbackSecret,
					)
				),
				$env
			);
			return array(
				'secret'      => $secret,
				'provisioned' => true,
				'warning'     => '',
				'error'       => '',
			);
		} catch ( Exception $e ) {
			if ( Util::isSandboxEnvironment( $env ) ) {
				return array(
					'secret'      => $fallbackSecret,
					'provisioned' => false,
					'warning'     => WebhookProvisioningService::sandboxProvisionWarningMessage(),
					'error'       => '',
				);
			}
			return array(
				'secret'      => $fallbackSecret,
				'provisioned' => false,
				'warning'     => '',
				'error'       => $e->getMessage(),
			);
		}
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
