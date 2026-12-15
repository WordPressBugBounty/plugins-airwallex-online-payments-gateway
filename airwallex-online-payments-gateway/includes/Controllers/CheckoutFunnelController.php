<?php

namespace Airwallex\Controllers;

use Airwallex\Services\CacheService;
use Airwallex\Services\CheckoutFunnelEvent;
use Airwallex\Services\CheckoutFunnelLog;

defined( 'ABSPATH' ) || exit;

/**
 * Same-origin relay for browser checkout funnel events (EPP-1214).
 */
class CheckoutFunnelController {

	const NONCE_ACTION           = 'wc-airwallex-checkout-funnel';
	const RATE_LIMIT_KEY_PREFIX  = 'checkout_funnel_quota_';
	const RATE_LIMIT_TTL         = 900;
	const MAX_EVENTS_PER_SESSION = 200;
	const MAX_SEEN_KEYS          = 50;

	public function track(): void {
		try {
			$payload = $this->readPayload();
			$nonce   = isset( $payload['security'] ) && is_string( $payload['security'] ) ? $payload['security'] : '';
			if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
				wp_send_json( array( 'ok' => false, 'reason' => 'invalid_nonce' ), 403 );
			}

			$eventName = isset( $payload['eventName'] ) ? (string) $payload['eventName'] : '';
			$sessionId = CheckoutFunnelEvent::normalizeSessionId( isset( $payload['sessionId'] ) ? (string) $payload['sessionId'] : '' );
			if ( '' === $sessionId ) {
				wp_send_json( array( 'ok' => false, 'reason' => 'missing_session' ) );
			}
			if ( ! CheckoutFunnelEvent::isValidEvent( $eventName ) ) {
				wp_send_json( array( 'ok' => false, 'reason' => 'unknown_event' ) );
			}

			$paymentMethod = isset( $payload['paymentMethod'] ) ? (string) $payload['paymentMethod'] : '';
			$isDefault     = ! empty( $payload['isDefault'] );
			$errorReason   = isset( $payload['errorReason'] ) ? (string) $payload['errorReason'] : '';

			if ( 'PAYMENT_INTENT_CONFIRMED' === $eventName ) {
				$intentId = CheckoutFunnelEvent::normalizeIntentId( isset( $payload['intentId'] ) ? (string) $payload['intentId'] : '' );
				if ( '' === $intentId ) {
					wp_send_json( array( 'ok' => false, 'reason' => 'missing_intent' ) );
				}
				if ( ! $this->allowSessionEvent( $sessionId . ':PAYMENT_INTENT_CONFIRMED:' . $intentId ) ) {
					wp_send_json( array( 'ok' => false, 'reason' => 'rate_limited' ), 429 );
				}
				CheckoutFunnelLog::log(
					CheckoutFunnelEvent::buildConfirmMessage( $sessionId, $intentId, $paymentMethod )
				);
				wp_send_json( array( 'ok' => true ) );
			}

			$dedupKey = in_array( $eventName, array( 'CHECKOUT_ELEMENT_RENDERED', 'PAYMENT_METHOD_SELECTED', 'PAYMENT_INTENT_CREATED', 'CHECKOUT_SUCCEEDED', 'ORDER_STATUS_UPDATED' ), true )
				? $sessionId . ':' . $eventName . ':' . substr( $paymentMethod, 0, CheckoutFunnelEvent::MAX_METHOD_LENGTH )
				: '';
			if ( ! $this->allowSessionEvent( $dedupKey ) ) {
				wp_send_json( array( 'ok' => false, 'reason' => 'rate_limited' ), 429 );
			}

			CheckoutFunnelLog::log(
				CheckoutFunnelEvent::buildMessage( $eventName, $sessionId, $paymentMethod, $isDefault, $errorReason )
			);
			wp_send_json( array( 'ok' => true ) );
		} catch ( \Throwable $e ) {
			wp_send_json( array( 'ok' => false ) );
		}
	}

	/**
	 * Store quota state on the active WC session row, or by user/IP hash when no
	 * WC session exists, so client-supplied sessionIds never key wp_options.
	 *
	 * @param string $eventKey
	 * @return bool
	 */
	protected function allowSessionEvent( $eventKey ): bool {
		try {
			$now       = time();
			$wcSession = ( function_exists( 'WC' ) && WC()->session && WC()->session->has_session() ) ? WC()->session : null;
			if ( $wcSession ) {
				$state = $this->nextQuotaState( $wcSession->get( self::RATE_LIMIT_KEY_PREFIX ), $eventKey, $now );
				if ( null === $state ) {
					return false;
				}
				$wcSession->set( self::RATE_LIMIT_KEY_PREFIX, $state );
				return true;
			}

			$userId   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			$remoteIp = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$actorKey = $userId > 0 ? 'u_' . $userId : ( '' !== $remoteIp ? 'ip_' . md5( $remoteIp ) : '' );
			if ( '' === $actorKey ) {
				return false;
			}
			$cache    = CacheService::getInstance();
			$cacheKey = self::RATE_LIMIT_KEY_PREFIX . $actorKey;
			$state    = $this->nextQuotaState( $cache->get( $cacheKey ), $eventKey, $now );
			if ( null === $state ) {
				return false;
			}
			$cache->set( $cacheKey, $state, self::RATE_LIMIT_TTL );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private function nextQuotaState( $state, $eventKey, int $now ): ?array {
		if ( ! is_array( $state ) || empty( $state['expires'] ) || (int) $state['expires'] <= $now ) {
			$state = array(
				'count'   => 0,
				'seen'    => array(),
				'expires' => $now + self::RATE_LIMIT_TTL,
			);
		}
		$count = isset( $state['count'] ) ? (int) $state['count'] : 0;
		$seen  = isset( $state['seen'] ) && is_array( $state['seen'] ) ? $state['seen'] : array();
		if ( $count >= self::MAX_EVENTS_PER_SESSION || ( '' !== $eventKey && isset( $seen[ $eventKey ] ) ) ) {
			return null;
		}
		if ( '' !== $eventKey ) {
			if ( count( $seen ) >= self::MAX_SEEN_KEYS ) {
				$seen = array_slice( $seen, -( self::MAX_SEEN_KEYS - 1 ), null, true );
			}
			$seen[ $eventKey ] = 1;
		}
		return array(
			'count'   => $count + 1,
			'seen'    => $seen,
			'expires' => (int) $state['expires'],
		);
	}

	private function readPayload(): array {
		$raw     = file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $decoded ) ? $decoded : ( is_array( $_POST ) ? $_POST : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}
}
