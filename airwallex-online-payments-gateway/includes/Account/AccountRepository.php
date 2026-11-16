<?php

namespace Airwallex\Account;

use Airwallex\Client\AdminClient;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\Services\Util;
use Exception;

class AccountRepository {

	const OPTION_CONNECTED_ACCOUNTS = 'airwallex_connected_accounts';

	const LEGACY_RESOLVE_DEFERRED = 'legacy_resolve_deferred';

	private static $syncingEnvironments = false;

	private static $resolvingLegacyAccountId = false;

	private $resolvedLegacyAccountIds = array();

	private $pendingLegacyDefer = array();

	public function registryExists() {
		$registry = get_option( self::OPTION_CONNECTED_ACCOUNTS, null );
		return is_array( $registry ) && ! empty( $registry );
	}

	protected function readRegistry() {
		$registry = get_option( self::OPTION_CONNECTED_ACCOUNTS, array() );
		return is_array( $registry ) ? $registry : array();
	}

	protected function writeRegistry( array $registry ) {
		update_option( self::OPTION_CONNECTED_ACCOUNTS, $registry, 'yes' );
	}

	protected function envKey( $env = '' ) {
		return Util::normalizeEnvironment( $env ? $env : Util::getEnvironment() );
	}

	public function getDefault( $env = '' ) {
		if ( ! $this->registryExists() ) {
			return ConnectedAccount::fromLegacyOptions( $env );
		}
		$this->syncMissingEnvironments();

		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( empty( $registry[ $envKey ]['accounts'] ) ) {
			return ConnectedAccount::fromLegacyOptions( $env );
		}

		$accounts  = $registry[ $envKey ]['accounts'];
		$defaultId = isset( $registry[ $envKey ]['default_account_id'] ) ? $registry[ $envKey ]['default_account_id'] : '';
		if ( '' !== $defaultId && isset( $accounts[ $defaultId ] ) ) {
			return $this->hydrate( $defaultId, $accounts[ $defaultId ] );
		}

		// Fallback: first account in the map.
		if ( empty( $accounts ) ) {
			return ConnectedAccount::fromLegacyOptions( $env );
		}
		$keys    = array_keys( $accounts );
		$firstId = $keys[0];
		return $this->hydrate( $firstId, $accounts[ $firstId ] );
	}

	public function listAccounts( $env = '' ) {
		if ( ! $this->registryExists() ) {
			return array( ConnectedAccount::fromLegacyOptions( $env ) );
		}
		$this->syncMissingEnvironments();

		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( empty( $registry[ $envKey ]['accounts'] ) ) {
			return array( ConnectedAccount::fromLegacyOptions( $env ) );
		}

		$list = array();
		foreach ( $registry[ $envKey ]['accounts'] as $accountId => $data ) {
			$list[] = $this->hydrate( $accountId, $data );
		}
		return $list;
	}

	public function getByAccountId( $accountId, $env = '' ) {
		if ( '' === (string) $accountId ) {
			return null;
		}

		if ( ! $this->registryExists() ) {
			$legacy = ConnectedAccount::fromLegacyOptions( $env );
			return ( $legacy->getAccountId() === (string) $accountId ) ? $legacy : null;
		}
		$this->syncMissingEnvironments();

		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( isset( $registry[ $envKey ]['accounts'][ $accountId ] ) ) {
			return $this->hydrate( $accountId, $registry[ $envKey ]['accounts'][ $accountId ] );
		}
		return null;
	}

	public function getForOrder( $order, $env = '' ) {
		if ( is_object( $order ) && is_callable( array( $order, 'get_meta' ) ) ) {
			$accountId = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
			if ( '' !== $accountId ) {
				$account = $this->getByAccountId( $accountId, $env );
				if ( $account ) {
					return $account;
				}
				throw new Exception(
					esc_html(
						sprintf(
							/* translators: %s: Airwallex account id stored on the order. */
							__( 'The Airwallex account %s recorded on this order is no longer connected.', 'airwallex-online-payments-gateway' ),
							$accountId
						)
					)
				);
			}
		}
		// Orders placed before account routing have no account id. Refunds,
		// captures, lookups, and renewals then use the current default account.
		// A gateway error from that account is returned unchanged.
		return $this->getDefault( $env );
	}

	public function getDefaultAccountId( $env = '' ) {
		if ( ! $this->registryExists() ) {
			return Util::getAccountId( $env );
		}
		$this->syncMissingEnvironments();
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		return isset( $registry[ $envKey ]['default_account_id'] ) ? (string) $registry[ $envKey ]['default_account_id'] : '';
	}

	protected function hydrate( $accountId, array $data ) {
		$data['account_id'] = $accountId;
		return new ConnectedAccount( $data );
	}

	public function initializeFromFirstConnect( ConnectedAccount $account, $env = '' ) {
		if ( $this->registryExists() ) {
			return false;
		}
		if ( '' === $account->getAccountId() ) {
			return false;
		}

		$envKey   = $this->envKey( $env );
		$registry = $this->initialRegistry( $env, $account );

		$this->writeRegistry( $registry );
		$this->mirrorDefaultToLegacyOptions( $account, $env );
		return true;
	}

	public function addAccount( ConnectedAccount $newAccount, $env = '' ) {
		if ( '' === $newAccount->getAccountId() ) {
			return false;
		}

		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();

		if ( ! $this->registryExists() || empty( $registry[ $envKey ]['accounts'] ) ) {
			if ( ! $this->legacyAccountCanBeMigrated( $env ) ) {
				return false;
			}
			if ( ! is_array( $registry ) ) {
				$registry = array();
			}
			$otherEnv = Util::ENV_PROD === $envKey ? Util::ENV_SANDBOX : Util::ENV_PROD;
			$this->putLegacyEnvironment( $registry, $otherEnv, true );
			$this->putLegacyEnvironment( $registry, $env, true );
			$accounts  = isset( $registry[ $envKey ]['accounts'] ) && is_array( $registry[ $envKey ]['accounts'] ) ? $registry[ $envKey ]['accounts'] : array();
			$defaultId = isset( $registry[ $envKey ]['default_account_id'] ) ? (string) $registry[ $envKey ]['default_account_id'] : '';

			if ( isset( $accounts[ $newAccount->getAccountId() ] ) ) {
				// Same GA as the existing one; reject as a duplicate.
				return false;
			}

			$accounts[ $newAccount->getAccountId() ] = $newAccount->toArray();
			if ( '' === $defaultId ) {
				$defaultId = $newAccount->getAccountId();
			}

			$registry[ $envKey ] = array(
				'default_account_id' => $defaultId,
				'accounts'           => $accounts,
			);
			$this->writeRegistry( $registry );

			$default = $this->getByAccountId( $defaultId, $env );
			if ( $default ) {
				$this->mirrorDefaultToLegacyOptions( $default, $env );
			}
			return true;
		}

		// Registry already present: append (reject duplicate account_id).
		if ( isset( $registry[ $envKey ]['accounts'][ $newAccount->getAccountId() ] ) ) {
			return false;
		}
		$registry[ $envKey ]['accounts'][ $newAccount->getAccountId() ] = $newAccount->toArray();
		$this->writeRegistry( $registry );
		$this->syncMissingEnvironments( true );
		return true;
	}

	/**
	 * Both environments are assembled before the option is written. A later read
	 * can still seed an environment that had no legacy credentials at this moment.
	 *
	 * @param string                 $activeEnv
	 * @param ConnectedAccount|null $activeAccount Account being connected, when this is the first connect.
	 * @return array
	 */
	private function initialRegistry( $activeEnv, $activeAccount = null ) {
		$registry = array();
		$activeKey = $this->envKey( $activeEnv );
		$otherEnv  = Util::ENV_PROD === $activeKey ? Util::ENV_SANDBOX : Util::ENV_PROD;
		$this->putLegacyEnvironment( $registry, $otherEnv, true );
		if ( $activeAccount instanceof ConnectedAccount ) {
			$registry[ $activeKey ] = array(
				'default_account_id' => $activeAccount->getAccountId(),
				'accounts'           => array(
					$activeAccount->getAccountId() => $activeAccount->toArray(),
				),
			);
			return $registry;
		}
		$this->putLegacyEnvironment( $registry, $activeEnv, true );
		return $registry;
	}

	private function putLegacyEnvironment( array &$registry, $env, $resolveMissingIds ) {
		$key = $this->envKey( $env );
		if ( ! empty( $registry[ $key ]['accounts'] ) ) {
			return;
		}
		$migrated = $this->migratedLegacyAccount( $env, $resolveMissingIds, false );
		if ( $migrated instanceof ConnectedAccount ) {
			$registry[ $key ] = array(
				'default_account_id' => $migrated->getAccountId(),
				'accounts'           => array(
					$migrated->getAccountId() => $migrated->toArray(),
				),
			);
			return;
		}
		if ( isset( $this->pendingLegacyDefer[ $key ] ) ) {
			$registry[ $key ] = array(
				'default_account_id'         => '',
				'accounts'                   => array(),
				self::LEGACY_RESOLVE_DEFERRED => $this->pendingLegacyDefer[ $key ],
			);
		}
	}

	/**
	 * Whether the legacy account for this environment can be copied into the
	 * registry without writing anything. Credentials with no stored account id
	 * are identified once and remembered on this object.
	 *
	 * @param string $env
	 * @return bool
	 */
	public function legacyAccountCanBeMigrated( $env = '' ) {
		$stored = $this->storedLegacyCredentials( $env );
		if ( null === $stored || '' !== $stored['account_id'] ) {
			return true;
		}
		$key = $this->envKey( $env );
		if ( isset( $this->resolvedLegacyAccountIds[ $key ] ) && '' !== $this->resolvedLegacyAccountIds[ $key ] ) {
			return true;
		}
		$accountId = $this->accountIdForLegacyCredentials( $env, $stored['client_id'], $stored['api_key'] );
		if ( '' === $accountId ) {
			return false;
		}
		$this->resolvedLegacyAccountIds[ $key ] = $accountId;
		return true;
	}
	private function syncMissingEnvironments( $resolveMissingIds = false ) {
		if ( self::$syncingEnvironments || ! $this->registryExists() ) {
			return;
		}
		self::$syncingEnvironments = true;
		try {
			foreach ( array( Util::ENV_PROD, Util::ENV_SANDBOX ) as $env ) {
				$this->seedLegacyEnvironment( $env, $resolveMissingIds );
			}
		} finally {
			self::$syncingEnvironments = false;
		}
	}

	/**
	 * Try once to identify the legacy account for an environment that is not in
	 * the registry yet. A failed attempt is remembered for these credentials so
	 * later saves do not log in again until the client id or API key changes.
	 *
	 * @param string $env
	 */
	public function resolveUnseededLegacyAccount( $env = '' ) {
		if ( ! $this->registryExists() ) {
			return;
		}
		$this->seedLegacyEnvironment( $env, true );
	}

	private function seedLegacyEnvironment( $env, $resolveMissingIds = false ) {
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( ! empty( $registry[ $envKey ]['accounts'] ) ) {
			return;
		}
		$migrated = $this->migratedLegacyAccount( $env, $resolveMissingIds );
		if ( ! $migrated instanceof ConnectedAccount ) {
			return;
		}
		$registry[ $envKey ] = array(
			'default_account_id' => $migrated->getAccountId(),
			'accounts'           => array(
				$migrated->getAccountId() => $migrated->toArray(),
			),
		);
		$this->writeRegistry( $registry );
		$this->mirrorDefaultToLegacyOptions( $migrated, $env );
	}

	private function migratedLegacyAccount( $env, $resolveMissingIds = false, $writeDefer = true ) {
		$stored = $this->storedLegacyCredentials( $env );
		if ( null === $stored ) {
			return null;
		}
		$key       = $this->envKey( $env );
		$accountId = $stored['account_id'];
		if ( '' === $accountId && isset( $this->resolvedLegacyAccountIds[ $key ] ) ) {
			$accountId = $this->resolvedLegacyAccountIds[ $key ];
		}
		if ( '' === $accountId ) {
			if ( ! $resolveMissingIds || $this->legacyResolveIsDeferred( $env, $stored ) ) {
				return null;
			}
			$accountId = $this->accountIdForLegacyCredentials( $env, $stored['client_id'], $stored['api_key'] );
			if ( '' === $accountId ) {
				if ( $writeDefer ) {
					$this->deferLegacyResolve( $env, $stored );
				} else {
					$this->pendingLegacyDefer[ $key ] = $this->legacyCredentialFingerprint( $stored );
				}
				return null;
			}
			$this->resolvedLegacyAccountIds[ $key ] = $accountId;
		}
		return new ConnectedAccount(
			array(
				'account_id'       => $accountId,
				'account_name'     => $stored['account_name'],
				'client_id'        => $stored['client_id'],
				'api_key'          => $stored['api_key'],
				'webhook_secret'   => $stored['webhook_secret'],
				'connection_type'  => Util::isConnectedViaConnectionFlow( $env ) ? ConnectedAccount::CONNECTION_TYPE_FLOW : ConnectedAccount::CONNECTION_TYPE_API_KEY,
				'enabled'          => true,
				'migrated_from_v1' => true,
			)
		);
	}

	/**
	 * Credentials saved on this environment itself. Sandbox must not inherit the
	 * production client id, or an empty sandbox account id would be filled in
	 * with the production account.
	 *
	 * @param string $env
	 * @return array|null
	 */
	private function storedLegacyCredentials( $env ) {
		$suffix   = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		$clientId = get_option( 'airwallex_client_id' . $suffix, '' );
		$apiKey   = get_option( 'airwallex_api_key' . $suffix, '' );
		if ( ! is_string( $clientId ) || '' === $clientId || ! is_string( $apiKey ) || '' === $apiKey ) {
			return null;
		}
		$accountId = get_option( 'airwallex_account_id' . $suffix, '' );
		$webhook   = get_option( 'airwallex_webhook_secret' . $suffix, '' );
		$name      = get_option( 'airwallex_account_name' . $suffix, '' );
		return array(
			'client_id'      => $clientId,
			'api_key'        => $apiKey,
			'account_id'     => is_string( $accountId ) ? $accountId : '',
			'webhook_secret' => is_string( $webhook ) ? $webhook : '',
			'account_name'   => is_string( $name ) ? $name : '',
		);
	}

	private function legacyCredentialFingerprint( array $stored ) {
		return md5( $stored['client_id'] . "\n" . $stored['api_key'] );
	}

	private function legacyResolveIsDeferred( $env, array $stored ) {
		$registry = $this->readRegistry();
		$envKey   = $this->envKey( $env );
		$deferred = isset( $registry[ $envKey ][ self::LEGACY_RESOLVE_DEFERRED ] ) ? (string) $registry[ $envKey ][ self::LEGACY_RESOLVE_DEFERRED ] : '';
		return '' !== $deferred && $deferred === $this->legacyCredentialFingerprint( $stored );
	}

	private function deferLegacyResolve( $env, array $stored ) {
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( ! isset( $registry[ $envKey ] ) || ! is_array( $registry[ $envKey ] ) ) {
			$registry[ $envKey ] = array(
				'default_account_id' => '',
				'accounts'           => array(),
			);
		}
		$registry[ $envKey ][ self::LEGACY_RESOLVE_DEFERRED ] = $this->legacyCredentialFingerprint( $stored );
		$this->writeRegistry( $registry );
	}

	private function accountIdForLegacyCredentials( $env, $clientId, $apiKey ) {
		if ( self::$resolvingLegacyAccountId ) {
			return '';
		}
		self::$resolvingLegacyAccountId = true;
		$init     = CommonLibraryInit::getInstance();
		$previous = array(
			'env'       => $init->get( 'env' ),
			'client_id' => $init->get( 'client_id' ),
			'api_key'   => $init->get( 'api_key' ),
		);
		try {
			return AdminClient::getInstance()->getAuthenticatedAccountId( $this->envKey( $env ), $clientId, $apiKey );
		} catch ( \Throwable $e ) {
			return '';
		} finally {
			CommonLibraryInit::getInstance()->updateConfig( $previous );
			self::$resolvingLegacyAccountId = false;
		}
	}

	public function updateDefaultAccount( ConnectedAccount $account, $env = '' ) {
		if ( ! $this->registryExists() ) {
			return false;
		}
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();

		$accountId = $account->getAccountId();
		if ( '' === $accountId ) {
			$accountId = isset( $registry[ $envKey ]['default_account_id'] ) ? $registry[ $envKey ]['default_account_id'] : '';
		}
		if ( '' === $accountId ) {
			return false;
		}

		// A different account id becomes the new default. The previous account
		// stays in the registry so historical orders, webhooks, and routing
		// rules can still resolve it.
		$registry[ $envKey ]['accounts'][ $accountId ] = $account->toArray();
		$registry[ $envKey ]['default_account_id']     = $accountId;
		$this->writeRegistry( $registry );

		$this->mirrorDefaultToLegacyOptions( $this->getByAccountId( $accountId, $env ), $env );
		return true;
	}

	public function updateAccount( ConnectedAccount $account, $env = '' ) {
		if ( ! $this->registryExists() || '' === $account->getAccountId() ) {
			return false;
		}
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( empty( $registry[ $envKey ]['accounts'][ $account->getAccountId() ] ) ) {
			return false;
		}
		$registry[ $envKey ]['accounts'][ $account->getAccountId() ] = $account->toArray();
		$this->writeRegistry( $registry );
		$defaultId = isset( $registry[ $envKey ]['default_account_id'] ) ? (string) $registry[ $envKey ]['default_account_id'] : '';
		if ( $defaultId === $account->getAccountId() ) {
			$this->mirrorDefaultToLegacyOptions( $account, $env );
		}
		return true;
	}

	public function setDefaultAccountId( $accountId, $env = '' ) {
		if ( ! $this->registryExists() ) {
			return false;
		}
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( empty( $registry[ $envKey ]['accounts'][ $accountId ] ) ) {
			return false;
		}
		$registry[ $envKey ]['default_account_id'] = $accountId;
		$this->writeRegistry( $registry );

		$this->mirrorDefaultToLegacyOptions( $this->getByAccountId( $accountId, $env ), $env );
		return true;
	}

	public function removeAccount( $accountId, $env = '' ) {
		if ( ! $this->registryExists() ) {
			return false;
		}
		$envKey   = $this->envKey( $env );
		$registry = $this->readRegistry();
		if ( ! isset( $registry[ $envKey ]['accounts'][ $accountId ] ) ) {
			return false;
		}
		// Never delete the current default account through this path.
		if ( isset( $registry[ $envKey ]['default_account_id'] ) && $registry[ $envKey ]['default_account_id'] === $accountId ) {
			return false;
		}
		unset( $registry[ $envKey ]['accounts'][ $accountId ] );
		$this->writeRegistry( $registry );
		return true;
	}

	public function mirrorDefaultToLegacyOptions( $account, $env = '' ) {
		if ( ! $account instanceof ConnectedAccount ) {
			return;
		}
		$suffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';

		update_option( 'airwallex_client_id' . $suffix, $account->getClientId(), 'yes' );
		update_option( 'airwallex_api_key' . $suffix, $account->getApiKey(), 'yes' );
		update_option( 'airwallex_webhook_secret' . $suffix, $account->getWebhookSecret(), 'yes' );
		update_option( 'airwallex_account_id' . $suffix, $account->getAccountId(), 'yes' );
		update_option( 'airwallex_account_name' . $suffix, $account->getAccountName(), 'yes' );
		update_option( Util::getConnectionTypeOptionKey( $env ), $account->getConnectionType(), 'yes' );
	}
}
