<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Client\AdminClient;
use Airwallex\Client\CardClient;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Init as CommonLibraryInit;
use Airwallex\PayappsPlugin\CommonLibrary\Util\UrlHelper;
use Exception;

class Util {

	const ENV_SANDBOX = 'sandbox';
	const ENV_PROD    = 'prod';

	/**
	 * Legacy sandbox env identifier kept for backward compatibility.
	 */
	const ENV_DEMO = 'demo';

	const SIGNATURE_MAX_AGE_MS = 300000;

	public static function canPayOrder( $order, string $orderKey, bool $allowEmailChallenge = false ): bool {
		if ( ! is_a( $order, 'WC_Order' )
			|| '' === $orderKey
			|| ! hash_equals( (string) $order->get_order_key(), $orderKey )
			|| ! $order->needs_payment()
			|| $order->has_status( 'checkout-draft' ) ) {
			return false;
		}
		$orderId       = (int) $order->get_id();
		$orderUserId   = (int) $order->get_customer_id( '' );
		$currentUserId = get_current_user_id();
		if ( ( $orderUserId > 0 && ( $currentUserId <= 0 || $orderUserId !== $currentUserId ) )
			|| ! current_user_can( 'pay_for_order', $orderId ) ) {
			return false;
		}
		if ( class_exists( '\Automattic\WooCommerce\Internal\Utilities\Users' )
			&& method_exists( '\Automattic\WooCommerce\Internal\Utilities\Users', 'should_user_verify_order_email' ) ) {
			$suppliedEmail = null;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via wp_verify_nonce() below using WooCommerce's wc_verify_email nonce.
			if ( $allowEmailChallenge && isset( $_POST['check_submission'], $_POST['email'] ) && is_string( $_POST['check_submission'] ) && is_string( $_POST['email'] )
				&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['check_submission'] ) ), 'wc_verify_email' ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
				$suppliedEmail = sanitize_email( wp_unslash( $_POST['email'] ) );
			}
			if ( \Automattic\WooCommerce\Internal\Utilities\Users::should_user_verify_order_email( $orderId, $suppliedEmail, 'order-pay' ) ) {
				return false;
			}
		}
		return true;
	}

	public static function guestNonceUserId( $userId, $action ) {
		if ( $userId || ! is_string( $action ) ) {
			return $userId;
		}
		// Guest nonces for these actions are bound to the WooCommerce session so a
		// nonce scraped from one visitor cannot be replayed against another.
		$sessionBoundActions = array( 'wc-airwallex-update-order-status-after-payment-decline' );
		if ( 0 !== strpos( $action, 'wc-airwallex-express-checkout' ) && ! in_array( $action, $sessionBoundActions, true ) ) {
			return $userId;
		}
		if ( function_exists( 'WC' ) && WC()->session && WC()->session->has_session() ) {
			return WC()->session->get_customer_id();
		}
		return $userId;
	}

	public static function amountsEqualAtCurrencyPrecision( $amountA, $amountB, $currency ): bool {
		if ( ! is_numeric( $amountA ) || ! is_numeric( $amountB ) || ! is_finite( (float) $amountA ) || ! is_finite( (float) $amountB ) ) {
			return false;
		}
		$decimalPlaces = \Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent::CURRENCY_TO_DECIMAL[ strtoupper( (string) $currency ) ] ?? 2;
		return number_format( (float) $amountA, $decimalPlaces, '.', '' ) === number_format( (float) $amountB, $decimalPlaces, '.', '' );
	}
	public static function getLocale(): string {
		$locale = strtolower( (string) get_bloginfo( 'language' ) );
		$locale = str_replace( '_', '-', $locale );
		if ( substr_count( $locale, '-' ) > 1 ) {
			$parts  = explode( '-', $locale );
			$locale = $parts[0] . '-' . $parts[1];
		}
		if ( strpos( $locale, '-' ) !== false ) {
			$parts = explode( '-', $locale );
			if ( 'zh' === $parts[0] && in_array( $parts[1], array( 'tw', 'hk', 'hant' ), true ) ) {
				$locale = 'zh-HK';
			} else {
				$locale = $parts[0];
			}
		}
		return $locale;
	}

	public static function getPluginUrl( string $path = '' ): string {
		return PluginHelper::getPluginUrl( $path );
	}

	public static function isCheckoutPage(): bool {
		return PluginHelper::isCheckoutPage();
	}

	/**
	 * Truncate string to given length
	 *
	 * @param string $str    Original string.
	 * @param int    $len    [optional] Maximum number of characters of the returned string excluding the suffix.
	 * @param string $suffix [optional] Suffix to be attached to the end of the string.
	 * @return string
	 */
	public static function truncateString( string $str, int $len = 128, string $suffix = '' ): string {
		if ( mb_strlen( $str ) <= $len ) {
			return $str;
		}

		return mb_substr( $str, 0, $len ) . $suffix;
	}

	/**
	 * Rounds a value to a specified precision using a specified rounding mode.
	 *
	 * @param mixed $val The value to be rounded. Can be numeric or a string representation of a number.
	 * @param int $precision [optional] The number of decimal places to round to.
	 * @param int $mode [optional] The rounding mode to be used (defaults to PHP_ROUND_HALF_UP).
	 * @return float The rounded value.
	 */
	public static function round( $val, $precision = 0, $mode = PHP_ROUND_HALF_UP ): float {
		if ( ! is_numeric( $val ) ) {
			$val = floatval( $val );
		}
		return round( $val, $precision, $mode );
	}

	/**
	 * Get the current environment setting
	 * 
	 * @return string The current environment
	 */
	public static function getEnvironment(): string {
		return self::isSandboxEnabled() ? self::ENV_SANDBOX : self::ENV_PROD;
	}

	/**
	 * Whether sandbox mode is enabled in plugin settings.
	 *
	 * @return bool
	 */
	public static function isSandboxEnabled(): bool {
		return in_array( get_option( 'airwallex_enable_sandbox' ), array( true, 'yes' ), true );
	}

	/**
	 * Whether the given environment identifier refers to sandbox (accepts legacy "demo").
	 *
	 * @param string $env
	 * @return bool
	 */
	public static function isSandboxEnvironment( $env = '' ): bool {
		$targetEnv = $env ? $env : self::getEnvironment();

		return in_array( $targetEnv, array( self::ENV_SANDBOX, self::ENV_DEMO ), true );
	}

	/**
	 * Normalize environment identifiers to sandbox or prod.
	 *
	 * @param string $env
	 * @return string
	 */
	public static function normalizeEnvironment( $env ): string {
		return self::isSandboxEnvironment( $env ) ? self::ENV_SANDBOX : self::ENV_PROD;
	}

	/**
	 * Environment identifier for Common Library / REST API authentication.
	 *
	 * @return string
	 */
	public static function getApiEnvironment(): string {
		return self::getEnvironment();
	}

	/**
	 * Normalize environment identifiers for Common Library / API authentication.
	 *
	 * @param string $env
	 * @return string
	 */
	public static function normalizeApiEnvironment( $env ): string {
		return self::normalizeEnvironment( $env );
	}

	/**
	 * Legacy storage key segment for wp_options (e.g. bind_demo_pos_device, _demo suffix).
	 *
	 * @param string $env
	 * @return string
	 */
	public static function getEnvironmentStorageKey( $env = '' ): string {
		return self::isSandboxEnvironment( $env ) ? self::ENV_DEMO : self::ENV_PROD;
	}

	/**
	 * Validate a supported environment identifier.
	 *
	 * @param string $env
	 * @return bool
	 */
	public static function isValidEnvironment( $env ): bool {
		return in_array( $env, array( self::ENV_SANDBOX, self::ENV_DEMO, self::ENV_PROD ), true );
	}

	/**
	 * Get the api kay
	 * 
	 * @return string API Key
	 */
	public static function getApiKey($env = ''): string {
		$account = self::resolveDefaultAccount( $env );
		if ( null !== $account ) {
			return $account->getApiKey();
		}

		return self::getLegacyApiKey( $env );
	}

	/**
	 * Get the client id
	 * 
	 * @return string Client id
	 */
	public static function getClientId($env = ''): string {
		$account = self::resolveDefaultAccount( $env );
		if ( null !== $account ) {
			return $account->getClientId();
		}

		return self::getLegacyClientId( $env );
	}

	/**
	 * Get the webhook secret
	 * 
	 * @return string Webhook secret
	 */
	public static function getWebhookSecret($env = ''): string {
		$account = self::resolveDefaultAccount( $env );
		if ( null !== $account ) {
			return $account->getWebhookSecret();
		}

		return self::getLegacyWebhookSecret( $env );
	}

	/**
	 * Verify Airwallex x-timestamp and x-signature.
	 *
	 * @param array  $headers
	 * @param string $msg
	 * @param string $secret
	 * @throws Exception
	 */
	public static function verifySignature( $headers, $msg, $secret ) {
		$timestamp = isset( $headers['x-timestamp'] ) && is_string( $headers['x-timestamp'] ) ? $headers['x-timestamp'] : '';
		$signature = isset( $headers['x-signature'] ) && is_string( $headers['x-signature'] ) ? $headers['x-signature'] : '';

		if ( ! is_string( $secret ) || '' === $secret ) {
			throw new Exception( 'Signature secret is not configured; refusing to process the request.' );
		}
		if ( '' === $timestamp || '' === $signature ) {
			throw new Exception( 'Missing webhook timestamp or signature.' );
		}

		self::assertTimestampFresh( $timestamp );

		$calculatedSignature = hash_hmac( 'sha256', $timestamp . $msg, $secret );
		if ( ! hash_equals( $calculatedSignature, $signature ) ) {
			throw new Exception( 'Invalid signature.' );
		}
	}

	/**
	 * Reject expired or malformed webhook timestamps.
	 *
	 * @param string $timestamp
	 * @throws Exception
	 */
	private static function assertTimestampFresh( $timestamp ) {
		if ( ! preg_match( '/^\d{13}$/', $timestamp ) ) {
			throw new Exception( 'Invalid webhook timestamp.' );
		}

		$nowMs = (int) round( microtime( true ) * 1000 );
		if ( abs( $nowMs - (int) $timestamp ) > self::SIGNATURE_MAX_AGE_MS ) {
			throw new Exception( 'Webhook timestamp is outside the allowed window.' );
		}
	}

	/**
	 * Use a safe correlation identifier for logging.
	 *
	 * @param mixed $candidate
	 * @return string
	 */
	public static function correlationId( $candidate ) {
		if ( is_string( $candidate ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $candidate ) ) {
			return $candidate;
		}

		try {
			return bin2hex( random_bytes( 8 ) );
		} catch ( Exception $e ) {
			return 'unavailable';
		}
	}

	/**
	 * Get the account id
	 * 
	 * @return string Account id
	 */
	public static function getAccountId($env = ''): string {
		$account = self::resolveDefaultAccount( $env );
		if ( null !== $account ) {
			return $account->getAccountId();
		}
		$targetEnv = $env ? $env : self::getEnvironment();

		return (string) ( self::isSandboxEnvironment( $targetEnv ) ? get_option( 'airwallex_account_id_demo', '' ) : get_option( 'airwallex_account_id', '' ) );
	}

	/**
	 * Get the account name
	 * 
	 * @param string $env
	 * @return string Account name
	 */
	public static function getAccountName($env = ''): string {
		$account = self::resolveDefaultAccount( $env );
		if ( null !== $account ) {
			return $account->getAccountName();
		}
		$targetEnv = $env ? $env : self::getEnvironment();

		return (string) ( self::isSandboxEnvironment( $targetEnv ) ? get_option( 'airwallex_account_name_demo', '' ) : get_option( 'airwallex_account_name', '' ) );
	}

	private static function resolveDefaultAccount( $env = '' ): ?ConnectedAccount {
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return null;
		}
		return $repository->getDefault( (string) $env );
	}

	private static function legacyOption( string $key, $env = '' ): string {
		$targetEnv = $env ? $env : self::getEnvironment();
		$suffix    = self::isSandboxEnvironment( $targetEnv ) ? '_demo' : '';
		return (string) get_option( 'airwallex_' . $key . $suffix, '' );
	}

	public static function getLegacyClientId( $env = '' ): string {
		return self::legacyOption( 'client_id', $env );
	}

	public static function getLegacyApiKey( $env = '' ): string {
		return self::legacyOption( 'api_key', $env );
	}

	public static function getLegacyWebhookSecret( $env = '' ): string {
		return self::legacyOption( 'webhook_secret', $env );
	}

	public static function getLegacyAccountId( $env = '' ): string {
		return self::legacyOption( 'account_id', $env );
	}

	public static function getLegacyAccountName( $env = '' ): string {
		return self::legacyOption( 'account_name', $env );
	}

	/**
	 * Run a callback while preserving CommonLibraryInit's active credentials and environment.
	 *
	 * @param callable $callback
	 * @return mixed
	 */
	public static function withPreservedInit( callable $callback ) {
		$init     = CommonLibraryInit::getInstance();
		$previous = array(
			'env'       => $init->get( 'env' ),
			'client_id' => $init->get( 'client_id' ),
			'api_key'   => $init->get( 'api_key' ),
		);
		try {
			return $callback();
		} finally {
			$init->updateConfig( $previous );
		}
	}

	/**
	 * Authenticate candidate credentials and return the Airwallex account ID without mutating CommonLibraryInit.
	 *
	 * @param string $env
	 * @param string $clientId
	 * @param string $apiKey
	 * @return string
	 */
	public static function resolveAccountId( string $env, string $clientId, string $apiKey ): string {
		return (string) self::withPreservedInit(
			function () use ( $env, $clientId, $apiKey ) {
				try {
					return AdminClient::getInstance()->getAuthenticatedAccountId( $env, $clientId, $apiKey );
				} catch ( \Throwable $e ) {
					return '';
				}
			}
		);
	}

	/**
	 * Get account ID from JWT token
	 * 
	 * @return string Account ID
	 */
	public static function accountIdFromJwt( $token ): string {
		if ( ! is_string( $token ) || '' === $token ) {
			return '';
		}
		$base64Codes = explode( '.', $token );
		if ( empty( $base64Codes[1] ) ) {
			return '';
		}
		$base64  = str_replace( '_', '/', str_replace( '-', '+', $base64Codes[1] ) );
		$payload = base64_decode( $base64, true );
		if ( false === $payload ) {
			return '';
		}
		$decoded = json_decode( urldecode( $payload ), true );
		return is_array( $decoded ) && ! empty( $decoded['account_id'] ) ? (string) $decoded['account_id'] : '';
	}

	public static function getMerchantInfoFromJwtToken(): ?array {
		try {
			$token = CardClient::getInstance()->getToken();
			$accountId = self::accountIdFromJwt( is_string( $token ) ? $token : '' );
			$merchantInfo = [];

			if ( '' !== $accountId ) {
				$merchantInfo = [
					'accountId' => $accountId,
				];
			}

			return $merchantInfo;
		} catch (Exception $ex) {
			LogService::getInstance()->error( 'Failed to get merchant info from JWT token.', LogService::exceptionMetadata( $ex ) );
			return null;
		}
	}

	/**
	 * Get currency format
	 * 
	 * @return array Currency format
	 */
	public static function getCurrencyFormat(): array {
		$position = get_option( 'woocommerce_currency_pos' );
		$symbol   = html_entity_decode( (string) get_woocommerce_currency_symbol() );
		$prefix   = '';
		$suffix   = '';

		switch ( $position ) {
			case 'left_space':
				$prefix = $symbol . ' ';
				break;
			case 'left':
				$prefix = $symbol;
				break;
			case 'right_space':
				$suffix = ' ' . $symbol;
				break;
			case 'right':
				$suffix = $symbol;
				break;
		}
		
		return [
			'currencyCode'              => (string) get_woocommerce_currency(),
			'currencySymbol'            => $symbol,
			'currencyMinorUnit'         => (int) wc_get_price_decimals(),
			'currencyDecimalSeparator'  => (string) wc_get_price_decimal_separator(),
			'currencyThousandSeparator' => (string) wc_get_price_thousand_separator(),
			'currencyPrefix'            => $prefix,
			'currencySuffix'            => $suffix,
		];
	}

	/**
	 * Generate a Version 4 UUID
	 * 
	 * @return string
	 */
	public static function generateUuidV4(): string {
		// Generate 16 bytes (128 bits) of random data or use the openssl random pseudo bytes function.
		$data = '';
		if ( function_exists( 'random_bytes' ) ) {
			$data = random_bytes(16);
		} else if ( function_exists( 'openssl_random_pseudo_bytes' ) ) {
			$data = openssl_random_pseudo_bytes(16);
		} else {
			$characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$charactersLength = strlen( $characters );
			for ($i = 0; $i < 16; $i++) {
				$data .= $characters[wp_rand( 0, $charactersLength - 1 )];
			}
		}
	
		// Set the version to 0100 (4 in binary) to indicate it's a version 4 UUID.
		$data[6] = chr( ord($data[6] ) & 0x0f | 0x40);
		
		// Set the bits for variant to 10.
		$data[8] = chr( ord($data[8] ) & 0x3f | 0x80);
		
		// Output the 36 character UUID.
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex($data), 4 ) );
	}

	/**
	 * Get the host for checkout UI according to the environment
	 * 
	 * @param string $env
	 * @return string
	 */
	public static function getCheckoutUIEnvHost($env): string {
		$envHosts = [
			'staging' => 'https://checkout-staging.airwallex.com',
			self::ENV_SANDBOX => 'https://checkout.sandbox.airwallex.com',
			self::ENV_DEMO => 'https://checkout.sandbox.airwallex.com',
			self::ENV_PROD => 'https://checkout.airwallex.com',
		];

		$normalizedEnv = self::normalizeEnvironment( $env );
		if ( self::ENV_SANDBOX === $normalizedEnv ) {
			return $envHosts[ self::ENV_SANDBOX ];
		}

		return isset( $envHosts[ $env ] ) ? $envHosts[ $env ] : $envHosts[ self::ENV_PROD ];
	}

	/**
	 * Check whether the client is new
	 * 
	 * @return bool
	 */
	public static function isNewClient($env = ''): bool {
		return empty(self::getApiKey($env)) || empty(self::getClientId($env));
	}

	/**
	 * A fresh store has no credentials saved for either environment.
	 *
	 * @return bool
	 */
	public static function isFreshStore(): bool {
		$prodHasCredentials    = '' !== (string) get_option( 'airwallex_client_id', '' ) && '' !== (string) get_option( 'airwallex_api_key', '' );
		$sandboxHasCredentials = '' !== (string) get_option( 'airwallex_client_id_demo', '' ) && '' !== (string) get_option( 'airwallex_api_key_demo', '' );
		return ! $prodHasCredentials && ! $sandboxHasCredentials;
	}

	/**
	 * Get the domain url
	 */
	public static function getDomainUrl($env = ''): string {
		$targetEnv = $env ? $env : self::getEnvironment();

		$domainUrls = [
			'staging' => 'https://staging.airwallex.com',
			self::ENV_SANDBOX => 'https://www.sandbox.airwallex.com',
			self::ENV_DEMO => 'https://www.sandbox.airwallex.com',
			self::ENV_PROD => 'https://www.airwallex.com',
		];

		$normalizedEnv = self::normalizeEnvironment( $targetEnv );

		if ( self::ENV_SANDBOX === $normalizedEnv ) {
			return $domainUrls[ self::ENV_SANDBOX ];
		}

		return $domainUrls[ $targetEnv ] ?? 'https://staging.airwallex.com';
	}

	/**
	 * Get the origin from the URL
	 * 
	 * @param string $url
	 * @return string
	 */
	public static function getOriginFromUrl($url): string {
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$urlComponents = wp_parse_url($url);

		if ( ! is_array( $urlComponents ) || ! isset($urlComponents['scheme'], $urlComponents['host'])) {
			return ''; // Handle the error for an invalid URL
		}

		$origin = $urlComponents['scheme'] . '://' . $urlComponents['host'];

		if (isset($urlComponents['port']) && !in_array($urlComponents['port'], [80, 443])) {
			$origin .= ':' . $urlComponents['port'];
		}

		return $origin;
	}

	/**
	 * Whether $host is this store's host, as sent by window.location.host.
	 *
	 * @param string $host
	 * @return bool
	 */
	public static function isStoreHost( $host ): bool {
		if ( ! is_string( $host ) || '' === $host || false !== strpbrk( $host, " \t\r\n/\\@?#" ) ) {
			return false;
		}

		$parts = wp_parse_url( self::getOriginFromUrl( home_url() ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$storeHost = strtolower( $parts['host'] );
		$host      = strtolower( $host );
		if ( $host === $storeHost ) {
			return true;
		}

		return ! empty( $parts['port'] ) && $host === $storeHost . ':' . $parts['port'];
	}

	/**
	 * Whether $url is an https Apple Pay merchant validation URL.
	 *
	 * @param string $url
	 * @return bool
	 */
	public static function isApplePayValidationUrl( $url ): bool {
		if ( ! is_string( $url ) || '' === $url || false !== strpbrk( $url, " \t\r\n\\" ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return false;
		}

		$host = strtolower( $parts['host'] );

		return 1 === preg_match( '/^(?:[a-z0-9]+-)*apple-pay-gateway(?:-[a-z0-9]+)*\.apple\.com$/', $host );
	}

	/**
	 * Resolve the merchant_website_url reported for Mastercard AN 6022.
	 *
	 * Returns the store origin (scheme + host, with a trailing slash) where the
	 * customer completes the transaction, derived from the WooCommerce store
	 * home URL. Returns an empty string when a valid http(s) origin cannot be
	 * determined so the optional field is simply omitted rather than breaking
	 * checkout.
	 *
	 * @return string
	 */
	public static function getMerchantWebsiteUrl(): string {
		return (string) UrlHelper::toOrigin( (string) home_url( '/' ) );
	}

	/**
	 * Get request headers
	 * 
	 * @return array
	 */
	public static function getRequestHeaders(): array {
		$headers = array();
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $k => $v ) {
				$headers[ strtolower( (string) $k ) ] = $v;
			}
			return $headers;
		}

		foreach ( $_SERVER as $name => $value ) {
			$name = (string) $name;
			if ( substr( $name, 0, 5 ) === 'HTTP_' ) {
				$headers[ str_replace( ' ', '-', strtolower( str_replace( '_', ' ', substr( $name, 5 ) ) ) ) ] = $value;
			}
		}
		return $headers;
	}

	public static function getConnectionTypeOptionKey( $env = '' ): string {
		return self::isSandboxEnvironment( $env ) ? 'airwallex_connection_type_demo' : 'airwallex_connection_type';
	}

	/**
	 * Check whether the store is connected via connection flow
	 * 
	 * @return boolean
	 */
	public static function isConnectedViaConnectionFlow( $env = '' ): bool {
		return 'connection_flow' === get_option( self::getConnectionTypeOptionKey( $env ), '' );
	}

	/**
	 * Check whether the store is connected by API key
	 * 
	 * @return boolean
	 */
	public static function isConnectedViaAPIKey( $env = '' ): bool {
		return 'api_key' === get_option( self::getConnectionTypeOptionKey( $env ), '' );
	}
}
