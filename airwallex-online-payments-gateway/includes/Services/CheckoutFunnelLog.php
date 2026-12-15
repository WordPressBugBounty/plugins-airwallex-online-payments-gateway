<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRouter;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Throwable;

/**
 * Info-level checkout funnel telemetry logger.
 */
class CheckoutFunnelLog {

	const EVENT_NAME = RemoteLog::ON_CHECKOUT_FUNNEL;

	public static function resolveAccountId(): string {
		$current = ClientFactory::current();
		if ( $current instanceof ConnectedAccount && '' !== $current->getAccountId() ) {
			return $current->getAccountId();
		}

		$sessionOrderAccountId = self::accountIdFromSessionOrder();
		if ( '' !== $sessionOrderAccountId ) {
			return $sessionOrderAccountId;
		}

		try {
			$previewAccount = ( new AccountRouter() )->resolveForPreview();
			if ( $previewAccount instanceof ConnectedAccount && '' !== $previewAccount->getAccountId() ) {
				return $previewAccount->getAccountId();
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}

		$accountId = (string) Util::getAccountId();
		if ( '' !== $accountId ) {
			return $accountId;
		}

		try {
			$cache = CacheManager::getInstance();
			$token = '';
			if ( $cache ) {
				$token = $cache->get( CacheManager::scopedKey( RemoteLog::ACCESS_TOKEN_CACHE_KEY ) );
				if ( ! is_string( $token ) || '' === $token ) {
					$token = $cache->get( RemoteLog::ACCESS_TOKEN_CACHE_KEY );
				}
			}
			$fromJwt = is_string( $token ) ? Util::accountIdFromJwt( $token ) : '';
			if ( '' !== $fromJwt ) {
				return $fromJwt;
			}
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}

		return 'unknown';
	}

	private static function accountIdFromSessionOrder(): string {
		try {
			if ( ! function_exists( 'WC' ) || ! WC()->session || ! function_exists( 'wc_get_order' ) ) {
				return '';
			}
			$orderId = (int) WC()->session->get( 'airwallex_order', 0 );
			if ( $orderId <= 0 ) {
				$orderId = (int) WC()->session->get( 'order_awaiting_payment', 0 );
			}
			$order = $orderId > 0 ? wc_get_order( $orderId ) : null;
			return ( is_object( $order ) && is_callable( array( $order, 'get_meta' ) ) )
				? (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID )
				: '';
		} catch ( Throwable $e ) {
			return '';
		}
	}

	public static function sessionIdFromRequest(): string {
		if ( empty( $_POST['awx_session_id'] ) || ! is_string( $_POST['awx_session_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}
		$raw = function_exists( 'wc_clean' ) ? wc_clean( wp_unslash( $_POST['awx_session_id'] ) ) : trim( wp_unslash( $_POST['awx_session_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return CheckoutFunnelEvent::normalizeSessionId( is_string( $raw ) ? $raw : '' );
	}

	public static function sessionIdFromOrder( $order ): string {
		if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
			$sessionId = CheckoutFunnelEvent::normalizeSessionId( (string) $order->get_meta( OrderService::META_KEY_CHECKOUT_SESSION ) );
			if ( '' !== $sessionId ) {
				return $sessionId;
			}
		}
		return self::sessionIdFromRequest();
	}

	public static function log( array $context ): void {
		self::info( self::EVENT_NAME, $context );
	}

	public static function info( $eventName, array $context = array() ): void {
		try {
			$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $context ) : json_encode( $context ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			RemoteLog::info(
				(string) $encoded,
				(string) $eventName,
				array(
					'account_id'    => self::resolveAccountId(),
					'source'        => 'woo_commerce',
					'include_trace' => false,
				)
			);
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
	}

	public static function checkoutSucceeded( $order, $intentId = '', $source = '' ) {
		try {
			if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_status' ) ) ) {
				return;
			}
			$status = (string) $order->get_status();
			if ( ! CheckoutFunnelEvent::isPaidOrderStatus( $status ) ) {
				return;
			}

			$sessionId     = self::sessionIdFromOrder( $order );
			$methodType    = is_callable( array( $order, 'get_meta' ) )
				? (string) $order->get_meta( OrderService::META_KEY_AIRWALLEX_PAYMENT_METHOD_TYPE )
				: '';
			$paymentMethod = is_callable( array( $order, 'get_payment_method' ) )
				? CheckoutFunnelEvent::funnelPaymentMethod( (string) $order->get_payment_method(), $methodType )
				: CheckoutFunnelEvent::funnelPaymentMethod( $methodType, $methodType );
			$orderNumber   = is_callable( array( $order, 'get_order_number' ) )
				? (string) $order->get_order_number()
				: ( is_callable( array( $order, 'get_id' ) ) ? (string) $order->get_id() : '' );

			if ( '' !== $sessionId ) {
				self::log(
					CheckoutFunnelEvent::buildMessage(
						'CHECKOUT_SUCCEEDED',
						$sessionId,
						$paymentMethod,
						false,
						'',
						array(
							'intent_id'         => (string) $intentId,
							'merchant_order_id' => $orderNumber,
						)
					)
				);
			}

			self::log(
				CheckoutFunnelEvent::buildMessage(
					'ORDER_STATUS_UPDATED',
					$sessionId,
					$paymentMethod,
					false,
					'',
					array(
						'order_status'      => str_replace( 'wc-', '', $status ),
						'intent_id'         => (string) $intentId,
						'merchant_order_id' => $orderNumber,
						'source'            => (string) $source,
					)
				)
			);
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
	}
}
