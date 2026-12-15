<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Account\RoutingRules;
use Airwallex\Client\AbstractClient;
use Airwallex\Main;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Exception\PermissionException;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\Webhook\HealthCheck;
use Airwallex\PayappsPlugin\CommonLibrary\UseCase\Webhook\Provisioner;
use Exception;
use Throwable;

class WebhookProvisioningService {

	const STATUS_CONFIGURED       = HealthCheck::STATUS_CONFIGURED;
	const STATUS_UNCONFIGURED     = HealthCheck::STATUS_UNCONFIGURED;
	const STATUS_FORBIDDEN        = HealthCheck::STATUS_FORBIDDEN;
	const STATUS_UNKNOWN          = HealthCheck::STATUS_UNKNOWN;
	const STATUS_CACHE_KEY_PREFIX = HealthCheck::STATUS_CACHE_KEY_PREFIX;
	const STATUS_CACHE_TTL        = HealthCheck::STATUS_CACHE_TTL;
	const TRANSIENT_CACHE_TTL     = HealthCheck::TRANSIENT_CACHE_TTL;
	const OPTION_DISMISSED_PREFIX = 'airwallex_webhook_notice_dismissed_';
	const ACTION_DISMISS_NOTICE   = 'airwallex_dismiss_webhook_notice';
	const NONCE_DISMISS_NOTICE    = 'wc-airwallex-dismiss-webhook-notice';

	public function provision( ConnectedAccount $account, $env ): string {
		try {
			if ( ! Util::isValidEnvironment( $env ) || '' === $account->getAccountId() ) {
				throw new Exception( 'Invalid account or environment.' );
			}
			$url = self::resolveWebhookUrl();
			return ClientFactory::withAccount(
				$account,
				function () use ( $account, $env, $url ) {
					$option      = self::optionKey( $env, $account->getAccountId(), $url );
					$record      = get_option( $option, array() );
					$preferredId = is_array( $record ) && ! empty( $record['id'] ) ? (string) $record['id'] : '';

					$webhook     = ( new Provisioner() )->provision( $url, $preferredId );
					$replacedIds = is_array( $record ) && isset( $record['replaced_ids'] ) && is_array( $record['replaced_ids'] )
						? array_map( 'strval', $record['replaced_ids'] )
						: array();
					if ( '' !== $preferredId && $preferredId !== $webhook->getId() ) {
						$replacedIds[] = $preferredId;
					}
					$replacedIds = array_values( array_diff( array_unique( array_filter( $replacedIds ) ), array( $webhook->getId() ) ) );
					$nextRecord  = array( 'id' => $webhook->getId() );
					if ( ! empty( $replacedIds ) ) {
						$nextRecord['replaced_ids'] = $replacedIds;
					}
					update_option( $option, $nextRecord, false );

					return $webhook->getSecret();
				},
				$env
			);
		} catch ( PermissionException $e ) {
			if ( $account->hasCredentials() && Util::isValidEnvironment( $env ) ) {
				$cache = ClientFactory::cacheServiceFor( $account, $env );
				$cache->set(
					self::scopedStatusCacheKey( $account, $env, '' ),
					self::STATUS_FORBIDDEN,
					self::STATUS_CACHE_TTL
				);
				$existingSecret = trim( $account->getWebhookSecret() );
				if ( '' !== $existingSecret ) {
					$cache->set(
						self::scopedStatusCacheKey( $account, $env, $existingSecret ),
						self::STATUS_FORBIDDEN,
						self::STATUS_CACHE_TTL
					);
				}
			}
			LogService::getInstance()->log( 'Webhook provisioning failed: API key lacks webhook management permissions.', 'error' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain localized message escaped at output.
			throw new Exception( self::permissionErrorMessage() );
		} catch ( Exception $e ) {
			if ( $account->hasCredentials() && Util::isValidEnvironment( $env ) ) {
				self::clearStatusCache( $account, $env, '' );
				$existingSecret = trim( $account->getWebhookSecret() );
				if ( '' !== $existingSecret ) {
					self::clearStatusCache( $account, $env, $existingSecret );
				}
			}
			LogService::getInstance()->log( 'Webhook provisioning failed. Check API credentials and webhook management permissions.', 'error' );
			// Upstream error bodies can contain secrets; expose only our own message.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain localized message escaped at output.
			throw new Exception( self::setupErrorMessage() );
		}
	}

	public static function setupErrorMessage(): string {
		return __( 'Settings were not saved. Ensure your store uses a public HTTPS URL and your API key has webhook management permissions, then retry.', 'airwallex-online-payments-gateway' );
	}

	public static function permissionErrorMessage(): string {
		return __( 'Settings were not saved because your API key does not have webhook management permissions. Update your API key with webhook management permissions or reconnect your account, then retry.', 'airwallex-online-payments-gateway' );
	}

	public static function sandboxProvisionWarningMessage(): string {
		return __( 'Credentials were saved, but webhooks could not be configured automatically. Ensure your store uses a public HTTPS URL and your API key has webhook management permissions, then re-save to sync webhooks.', 'airwallex-online-payments-gateway' );
	}

	public static function shouldAutoProvision( string $env ): bool {
		return (bool) apply_filters( 'airwallex_auto_provision_webhooks', true, Util::normalizeEnvironment( $env ), self::resolveWebhookUrl() );
	}

	public static function disconnectRemoteCleanupWarningMessage(): string {
		return __( 'Account disconnected. The remote webhook could not be removed automatically; delete it in your Airwallex dashboard if it still exists.', 'airwallex-online-payments-gateway' );
	}

	public static function recordProvisionOutcome( ConnectedAccount $account, string $env, string $previousSecret, string $secret, bool $provisioned ): void {
		if ( '' !== $secret && $previousSecret !== $secret ) {
			LogService::getInstance()->log( '' === $previousSecret ? 'Webhook secret created.' : 'Webhook secret updated.', 'info' );
		}
		if ( $provisioned ) {
			self::cleanupReplacedWebhook( $account, $env );
			self::markWebhookConfigured( $account, $env, $secret );
		} elseif ( '' !== trim( $secret ) ) {
			self::clearStatusCache( $account, $env, $secret );
		}
	}

	private static function cleanupReplacedWebhook( ConnectedAccount $account, string $env ): void {
		if ( ! $account->hasCredentials() || '' === $account->getAccountId() || ! Util::isValidEnvironment( $env ) ) {
			return;
		}
		$option      = self::optionKey( $env, $account->getAccountId() );
		$record      = get_option( $option, array() );
		$replacedIds = is_array( $record ) && ! empty( $record['replaced_ids'] ) && is_array( $record['replaced_ids'] ) ? $record['replaced_ids'] : array();
		if ( empty( $replacedIds ) ) {
			return;
		}
		$remaining = self::deleteRemoteWebhooks( $account, $env, $replacedIds );
		if ( empty( $remaining ) ) {
			unset( $record['replaced_ids'] );
		} else {
			$record['replaced_ids'] = $remaining;
		}
		update_option( $option, $record, false );
	}

	private static function deleteRemoteWebhooks( ConnectedAccount $account, string $env, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$remaining = array();
		ClientFactory::withAccount(
			$account,
			static function () use ( $ids, &$remaining ): void {
				$provisioner = new Provisioner();
				foreach ( $ids as $id ) {
					try {
						$provisioner->remove( $id );
					} catch ( Throwable $e ) {
						$remaining[] = $id;
					}
				}
			},
			$env
		);
		return $remaining;
	}

	public static function cleanupReplacedAccount(
		AccountRepository $repository,
		ConnectedAccount $account,
		string $env,
		bool $clearCaches = false,
		string $secret = ''
	): void {
		$accountId = $account->getAccountId();
		if ( '' === $accountId || ! $account->hasCredentials() ) {
			return;
		}
		if ( $repository->registryExists() && null !== $repository->getByAccountId( $accountId, $env ) ) {
			return;
		}
		if ( ! empty( get_option( self::optionKey( $env, $accountId ), array() ) ) ) {
			( new self() )->remove( $account, $env );
		}
		if ( $clearCaches ) {
			self::clearDisconnectedCaches( $account, $env, $secret );
		}
	}

	public static function clearDisconnectedCaches( ConnectedAccount $account, string $env, string $secret = '' ): void {
		$effectiveSecret = '' !== trim( $secret ) ? trim( $secret ) : trim( $account->getWebhookSecret() );
		if ( '' !== $effectiveSecret ) {
			self::clearStatusCache( $account, $env, $effectiveSecret );
		}
		self::clearStatusCache( $account, $env, '' );
		delete_option( self::OPTION_DISMISSED_PREFIX . Util::normalizeEnvironment( $env ) );
		if ( $account->hasCredentials() ) {
			$apiEnv = Util::normalizeApiEnvironment( $env ? $env : Util::getApiEnvironment() );
			$cache  = ClientFactory::cacheServiceFor( $account, $apiEnv );
			$cache->remove( AbstractClient::CACHE_ACCESS_TOKEN_NAME );
			$cache->remove(
				CacheManager::scopedKeyFor(
					AbstractApi::ACCESS_TOKEN_CACHE_KEY,
					$apiEnv,
					$account->getClientId(),
					$account->getApiKey()
				)
			);
			$cache->remove( AbstractApi::ACCESS_TOKEN_CACHE_KEY );
		}
	}

	public function remove( ConnectedAccount $account, $env ): bool {
		if ( ! Util::isValidEnvironment( $env ) || '' === $account->getAccountId() ) {
			return true;
		}
		$option = self::optionKey( $env, $account->getAccountId() );
		$record = get_option( $option, array() );
		if ( empty( $record ) ) {
			return true;
		}

		$pendingIds    = is_array( $record ) && isset( $record['replaced_ids'] ) && is_array( $record['replaced_ids'] ) ? $record['replaced_ids'] : array();
		$webhookIds    = is_array( $record )
			? array_values( array_unique( array_filter( array_map( 'strval', array_merge( array( $record['id'] ?? '' ), $pendingIds ) ) ) ) )
			: array();
		$remaining     = self::deleteRemoteWebhooks( $account, $env, $webhookIds );
		$remoteRemoved = empty( $remaining );
		if ( ! $remoteRemoved ) {
			LogService::getInstance()->warning( 'Could not remove remote webhook while disconnecting account.' );
		}

		if ( $remoteRemoved ) {
			delete_option( $option );
		} elseif ( count( $remaining ) !== count( $webhookIds ) ) {
			$nextRecord = array( 'id' => array_shift( $remaining ) );
			if ( ! empty( $remaining ) ) {
				$nextRecord['replaced_ids'] = $remaining;
			}
			update_option( $option, $nextRecord, false );
		}
		return $remoteRemoved;
	}

	public static function optionKey( $env, string $accountId, string $url = '' ): string {
		return HealthCheck::registrationKey( Util::normalizeEnvironment( $env ), $accountId, self::resolveWebhookUrl( $url ) );
	}

	public static function statusCacheKey( string $env, string $secret, string $url = '' ): string {
		return ( new HealthCheck() )->statusCacheKey( Util::normalizeEnvironment( $env ), self::resolveWebhookUrl( $url ), $secret );
	}

	public static function scopedStatusCacheKey( ConnectedAccount $account, string $env, string $secret, string $url = '' ): string {
		$apiEnv = Util::normalizeApiEnvironment( $env ? $env : Util::getApiEnvironment() );
		return CacheManager::scopedKeyFor(
			self::statusCacheKey( $env, $secret, $url ),
			$apiEnv,
			$account->getClientId(),
			$account->getApiKey()
		);
	}

	public static function markWebhookConfigured( ConnectedAccount $account, string $env, string $secret = '', string $url = '' ): void {
		$effectiveSecret = '' !== $secret ? trim( $secret ) : trim( $account->getWebhookSecret() );
		if ( ! $account->hasCredentials() || '' === $effectiveSecret ) {
			return;
		}
		ClientFactory::cacheServiceFor( $account, $env )->set(
			self::scopedStatusCacheKey( $account, $env, $effectiveSecret, $url ),
			self::STATUS_CONFIGURED,
			self::STATUS_CACHE_TTL
		);
	}

	public static function clearStatusCache( ConnectedAccount $account, string $env, ?string $secret = null, string $url = '' ): void {
		$effectiveSecret = null !== $secret ? trim( $secret ) : trim( $account->getWebhookSecret() );
		if ( ! $account->hasCredentials() ) {
			return;
		}
		$cache = ClientFactory::cacheServiceFor( $account, $env );
		$cache->remove( self::scopedStatusCacheKey( $account, $env, $effectiveSecret, $url ) );
		$cache->remove( self::statusCacheKey( $env, $effectiveSecret, $url ) );
	}

	public static function hasCachedWebhookFailure( ConnectedAccount $account, string $env, string $secret = '', string $url = '' ): bool {
		$effectiveSecret = '' !== $secret ? trim( $secret ) : trim( $account->getWebhookSecret() );
		if ( ! $account->hasCredentials() || '' === $effectiveSecret ) {
			return false;
		}
		$cached = ClientFactory::cacheServiceFor( $account, $env )->get(
			self::scopedStatusCacheKey( $account, $env, $effectiveSecret, $url )
		);
		return self::STATUS_UNCONFIGURED === $cached;
	}

	public function getWebhookStatus( ConnectedAccount $account, string $env, string $url = '' ): string {
		if ( ! $account->hasCredentials() || ! Util::isValidEnvironment( $env ) ) {
			return self::STATUS_UNCONFIGURED;
		}
		$webhookUrl = self::resolveWebhookUrl( $url );
		return (string) ClientFactory::withAccount(
			$account,
			function () use ( $account, $env, $webhookUrl ): string {
				return ( new HealthCheck() )->getStatus(
					Util::normalizeEnvironment( $env ),
					$webhookUrl,
					$account->getWebhookSecret(),
					ConnectedAccount::CONNECTION_TYPE_FLOW === $account->getConnectionType()
				);
			},
			$env
		);
	}

	private static function resolveWebhookUrl( string $url = '' ): string {
		$raw = '' !== $url ? $url : ( function_exists( 'WC' ) && WC() ? (string) WC()->api_request_url( Main::ROUTE_SLUG_WEBHOOK ) : '' );
		if ( 0 === preg_match( '/[^\x00-\x7F]/', $raw ) ) {
			return $raw;
		}
		if ( function_exists( 'idn_to_ascii' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) && preg_match( '#^(https?://)([^/?\#:]+)(.*)$#iu', $raw, $parts ) ) {
			$asciiHost = idn_to_ascii( $parts[2], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( is_string( $asciiHost ) && '' !== $asciiHost ) {
				$raw = $parts[1] . $asciiHost . $parts[3];
			}
		}
		return (string) preg_replace_callback( '/[^\x00-\x7F]+/', static fn( array $m ): string => rawurlencode( $m[0] ), $raw );
	}

	private static function singleNoticeAccount( string $env = '' ): ?ConnectedAccount {
		$targetEnv = Util::normalizeEnvironment( '' !== $env ? $env : Util::getEnvironment() );
		if ( RoutingRules::load( $targetEnv )->isEnabled() ) {
			return null;
		}
		$accounts = ( new AccountRepository() )->listAccounts( $targetEnv );
		if ( 1 !== count( $accounts ) ) {
			return null;
		}
		$account = $accounts[0];
		return ( $account instanceof ConnectedAccount && $account->hasCredentials() ) ? $account : null;
	}

	private static function noticeDismissFingerprint( ConnectedAccount $account, string $env ): string {
		return HealthCheck::dismissFingerprint(
			Util::normalizeEnvironment( $env ),
			$account->getAccountId(),
			$account->getClientId(),
			$account->getApiKey(),
			$account->getWebhookSecret()
		);
	}

	public static function isNoticeDismissed( ConnectedAccount $account, string $env ): bool {
		if ( '' === trim( $account->getWebhookSecret() ) ) {
			return false;
		}
		$stored = (string) get_option( self::OPTION_DISMISSED_PREFIX . Util::normalizeEnvironment( $env ), '' );
		return '' !== $stored && hash_equals( self::noticeDismissFingerprint( $account, $env ), $stored );
	}

	public static function dismissNotice( string $env = '' ): bool {
		if ( '' !== $env && ! Util::isValidEnvironment( $env ) ) {
			return false;
		}
		$targetEnv = Util::normalizeEnvironment( '' !== $env ? $env : Util::getEnvironment() );
		$account   = self::singleNoticeAccount( $targetEnv );
		if ( ! $account instanceof ConnectedAccount || '' === trim( $account->getWebhookSecret() ) ) {
			return false;
		}
		if ( self::STATUS_FORBIDDEN !== ( new self() )->getWebhookStatus( $account, $targetEnv ) ) {
			return false;
		}
		update_option( self::OPTION_DISMISSED_PREFIX . $targetEnv, self::noticeDismissFingerprint( $account, $targetEnv ), false );
		return true;
	}

	/**
	 * Return structured admin notice details for a single-account store whose webhook configuration needs attention.
	 * Multi-account stores, stores with payment routing enabled, and permanently dismissed notices are skipped.
	 *
	 * @param string $env
	 * @return array|null
	 */
	public static function getAdminNotice( string $env = '' ): ?array {
		$targetEnv = Util::normalizeEnvironment( '' !== $env ? $env : Util::getEnvironment() );
		$account   = self::singleNoticeAccount( $targetEnv );
		if ( ! $account instanceof ConnectedAccount || self::isNoticeDismissed( $account, $targetEnv ) ) {
			return null;
		}
		$status = ( new self() )->getWebhookStatus( $account, $targetEnv );
		if ( self::STATUS_CONFIGURED === $status || self::STATUS_UNKNOWN === $status ) {
			return null;
		}
		if ( self::STATUS_FORBIDDEN === $status && '' !== trim( $account->getWebhookSecret() ) ) {
			return array(
				'status'                  => self::STATUS_FORBIDDEN,
				'title'                   => __( 'Have you verified that your webhook is working?', 'airwallex-online-payments-gateway' ),
				'paragraphs'              => array(
					__( "Airwallex uses webhooks to notify your WooCommerce store of payment and transaction updates. If your webhook isn't working, your store may not receive important payment updates, which could affect order statuses and payment processing workflows.", 'airwallex-online-payments-gateway' ),
					__( 'By dismissing this warning, you acknowledge and confirm that you have manually tested your webhook and verified that it is working correctly.', 'airwallex-online-payments-gateway' ),
				),
				'dismissible_permanently' => true,
			);
		}
		return array(
			'status'                  => self::STATUS_UNCONFIGURED,
			'title'                   => __( 'Webhook secret is missing or webhook configuration is incomplete.', 'airwallex-online-payments-gateway' ),
			'paragraphs'              => array(
				__( 'Ensure your store uses a public HTTPS URL and your API key has webhook management permissions, then click "Connect with API key" in API settings or reconnect your account.', 'airwallex-online-payments-gateway' ),
			),
			'dismissible_permanently' => false,
		);
	}

	/**
	 * Return admin warning messages for a single-account store whose webhook configuration is missing or not verified remotely.
	 * Multi-account stores and stores with payment routing enabled are skipped.
	 *
	 * @param string $env
	 * @return string[]
	 */
	public static function getAdminWarnings( string $env = '' ): array {
		$notice = self::getAdminNotice( $env );
		if ( null === $notice ) {
			return array();
		}
		return array(
			implode( "\n", array_merge( array( $notice['title'] ), $notice['paragraphs'] ) ),
		);
	}
}
