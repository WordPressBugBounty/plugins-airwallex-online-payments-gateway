<?php

namespace Airwallex\Account;

use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\Services\CacheService;
use Airwallex\Services\Util;

class ClientFactory {

	/**
	 * Accounts saved by withAccount(), innermost last. A single slot could not
	 * survive nesting: the inner restore() overwrote the outer saved account,
	 * so the outer scope came back on the wrong credentials.
	 *
	 * @var array
	 */
	private static $accountStack = array();

	private static $currentAccount = null;

	/**
	 * One cache per credential pair, shared by CacheManager and CardClient.
	 *
	 * @var array<string, CacheService>
	 */
	private static $caches = array();

	public static function forAccount( ConnectedAccount $account, $env = '' ) {
		self::apply( $account, $env );

		return new CardClient();
	}

	public static function forOrder( $order, $env = '' ) {
		$account = ( new AccountRepository() )->getForOrder( $order, $env );
		return self::forAccount( $account, $env );
	}

	public static function forCheckout( $order, $env = '' ) {
		$account = ( new AccountRouter() )->assignToOrder( $order, $env );
		if ( ! $account instanceof ConnectedAccount ) {
			return self::forDefault( $env );
		}
		return self::forAccount( $account, $env );
	}

	public static function forDefault( $env = '' ) {
		$account = ( new AccountRepository() )->getDefault( $env );
		return self::forAccount( $account, $env );
	}

	public static function cacheServiceFor( ConnectedAccount $account ) {
		$salt = $account->getClientId() . '-' . $account->getApiKey();
		if ( ! isset( self::$caches[ $salt ] ) ) {
			self::$caches[ $salt ] = new CacheService( $salt );
		}
		return self::$caches[ $salt ];
	}

	public static function apply( ConnectedAccount $account, $env = '' ) {
		$apiEnv = Util::normalizeApiEnvironment( $env ? $env : Util::getApiEnvironment() );

		CommonLibraryInit::getInstance()->updateConfig(
			array(
				'env'       => $apiEnv,
				'client_id' => $account->getClientId(),
				'api_key'   => $account->getApiKey(),
			)
		);

		CacheManager::setInstance( self::cacheServiceFor( $account ) );

		self::$currentAccount = $account;
	}

	/**
	 * Return to the account saved by the matching withAccount() call. An
	 * unbalanced restore() falls back to the default account, which is all the
	 * global config can be trusted to hold once the stack is empty.
	 *
	 * @param string $env
	 */
	public static function restore( $env = '' ) {
		$account = array_pop( self::$accountStack );
		if ( ! $account instanceof ConnectedAccount ) {
			$account = ( new AccountRepository() )->getDefault( $env );
		}
		if ( $account instanceof ConnectedAccount ) {
			self::apply( $account, $env );
		}
	}

	public static function withAccount( ConnectedAccount $account, callable $callback, $env = '' ) {
		self::$accountStack[] = self::$currentAccount;
		self::apply( $account, $env );
		try {
			return $callback();
		} finally {
			self::restore( $env );
		}
	}

	public static function current() {
		return self::$currentAccount;
	}
}
