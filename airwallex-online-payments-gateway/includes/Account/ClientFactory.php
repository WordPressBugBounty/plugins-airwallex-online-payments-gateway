<?php

namespace Airwallex\Account;

use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\Services\CacheService;
use Airwallex\Services\LogService;
use Airwallex\Services\Util;

class ClientFactory {

	/**
	 * Accounts saved by withAccount(), innermost last. A single slot could not
	 * survive nesting: the inner restore() overwrote the outer saved account,
	 * so the outer scope came back on the wrong credentials.
	 *
	 * @var array
	 */
	private static array $accountStack = array();

	private static ?ConnectedAccount $currentAccount = null;

	private static string $currentEnv = '';

	/**
	 * One cache per credential pair, shared by CacheManager and CardClient.
	 *
	 * @var array<string, CacheService>
	 */
	private static array $caches = array();

	public static function forAccount( ConnectedAccount $account, string $env = '' ): CardClient {
		self::apply( $account, $env );

		return new CardClient();
	}

	public static function forOrder( $order, string $env = '' ): CardClient {
		$account = ( new AccountRepository() )->getForOrder( $order, $env );
		return self::forAccount( $account, $env );
	}

	public static function forCheckout( $order, string $env = '' ): CardClient {
		$account = ( new AccountRouter() )->assignToOrder( $order, $env );
		if ( ! $account instanceof ConnectedAccount ) {
			return self::forDefault( $env );
		}
		return self::forAccount( $account, $env );
	}

	public static function forDefault( string $env = '' ): CardClient {
		$account = ( new AccountRepository() )->getDefault( $env );
		return self::forAccount( $account, $env );
	}

	public static function cacheServiceFor( ConnectedAccount $account, string $env = '' ): CacheService {
		$apiEnv = Util::normalizeApiEnvironment( $env ? $env : Util::getApiEnvironment() );
		$salt   = $apiEnv . '-' . $account->getClientId() . '-' . $account->getApiKey();
		if ( ! isset( self::$caches[ $salt ] ) ) {
			self::$caches[ $salt ] = new CacheService( $salt );
		}
		return self::$caches[ $salt ];
	}

	public static function apply( ConnectedAccount $account, string $env = '' ): void {
		$apiEnv = Util::normalizeApiEnvironment( $env ? $env : Util::getApiEnvironment() );

		CommonLibraryInit::getInstance()->updateConfig(
			array(
				'env'                    => $apiEnv,
				'client_id'              => $account->getClientId(),
				'api_key'                => $account->getApiKey(),
				'account_id'             => $account->getAccountId(),
				'remote_logging_enabled' => LogService::isRemoteLogActive(),
			)
		);

		CacheManager::setInstance( self::cacheServiceFor( $account, $apiEnv ) );

		self::$currentAccount = $account;
		self::$currentEnv     = $apiEnv;
	}

	/**
	 * Return to the account saved by the matching withAccount() call. An
	 * unbalanced restore() falls back to the default account for the store's
	 * active environment, which is all the global config can be trusted to hold
	 * once the stack is empty.
	 *
	 * @param string $env
	 */
	public static function restore( string $env = '' ): void {
		$frame   = array_pop( self::$accountStack );
		$account = is_array( $frame ) ? ( $frame['account'] ?? null ) : $frame;
		if ( is_array( $frame ) && '' === $env ) {
			$env = (string) ( $frame['env'] ?? '' );
		}
		if ( ! $account instanceof ConnectedAccount ) {
			$env     = '' !== $env ? $env : Util::getEnvironment();
			$account = ( new AccountRepository() )->getDefault( $env );
		}
		if ( $account instanceof ConnectedAccount ) {
			self::apply( $account, $env );
		}
	}

	public static function withAccount( ConnectedAccount $account, callable $callback, string $env = '' ) {
		$previousEnv          = self::$currentAccount instanceof ConnectedAccount
			? self::$currentEnv
			: '';
		self::$accountStack[] = array(
			'account' => self::$currentAccount,
			'env'     => $previousEnv,
		);
		self::apply( $account, $env );
		try {
			return $callback();
		} finally {
			self::restore();
		}
	}

	public static function current(): ?ConnectedAccount {
		return self::$currentAccount;
	}
}
