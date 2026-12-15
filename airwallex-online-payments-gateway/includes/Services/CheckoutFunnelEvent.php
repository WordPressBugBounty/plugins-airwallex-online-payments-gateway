<?php

namespace Airwallex\Services;

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Pure helper for checkout funnel telemetry (EPP-1214).
 */
class CheckoutFunnelEvent {

	const MAX_SESSION_LENGTH = 64;
	const MAX_METHOD_LENGTH  = 64;
	const MAX_REASON_LENGTH  = 255;

	const EVENTS = array(
		'CHECKOUT_ELEMENT_RENDERED',
		'PAYMENT_METHOD_SELECTED',
		'PAYMENT_SUBMITTED',
		'PAYMENT_INTENT_CREATED',
		'PAYMENT_INTENT_CONFIRMED',
		'CHECKOUT_SUCCEEDED',
		'CHECKOUT_FAILED',
		'ORDER_STATUS_UPDATED',
	);

	public static function isValidEvent( $eventName ): bool {
		return in_array( $eventName, self::EVENTS, true );
	}

	public static function isPaidOrderStatus( $status ): bool {
		$status = str_replace( 'wc-', '', (string) $status );
		$paid   = class_exists( OrderStatus::class )
			? array( OrderStatus::PROCESSING, OrderStatus::COMPLETED )
			: array( 'processing', 'completed' );
		return in_array( $status, $paid, true );
	}

	public static function normalizeId( $value ): string {
		$value = substr( trim( (string) $value ), 0, self::MAX_SESSION_LENGTH );
		return ( '' !== $value && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ) ) ? $value : '';
	}

	public static function normalizeIntentId( $intentId ): string {
		$intentId = trim( (string) $intentId );
		return strlen( $intentId ) <= self::MAX_SESSION_LENGTH ? self::normalizeId( $intentId ) : '';
	}

	public static function normalizeSessionId( $sessionId ): string {
		return self::normalizeId( $sessionId );
	}

	public static function funnelPaymentMethod( $methodCode, $from = '' ): string {
		$from = strtolower( trim( (string) $from ) );
		if ( in_array( $from, array( 'googlepay', 'applepay' ), true ) ) {
			return $from;
		}
		if ( in_array( $from, array( 'card', 'vault' ), true ) ) {
			return 'card';
		}

		$code = str_replace( array( 'airwallex_payments_', 'airwallex_' ), '', (string) $methodCode );
		if ( 'card' === $code || 'vault' === $code ) {
			return 'card';
		}
		if ( 'main' === $code ) {
			return 'apm';
		}
		if ( 'wechat' === $code ) {
			return 'wechatpay';
		}
		return ( 'express_checkout' === $code && '' !== $from ) ? $from : $code;
	}

	public static function buildConfirmMessage( $sessionId, $intentId, $paymentMethod ): array {
		return self::buildMessage(
			'PAYMENT_INTENT_CONFIRMED',
			$sessionId,
			self::funnelPaymentMethod( $paymentMethod, $paymentMethod ),
			false,
			'',
			array( 'intent_id' => $intentId )
		);
	}

	public static function buildMessage( $eventName, $sessionId, $paymentMethod = '', $isDefault = false, $errorReason = '', array $extra = array() ): array {
		$sessionId     = (string) $sessionId;
		$paymentMethod = (string) $paymentMethod;
		$errorReason   = (string) $errorReason;
		$message = array(
			'funnel' => 'checkout',
			'event'  => (string) $eventName,
		);
		if ( '' !== $sessionId ) {
			$message['session_id'] = $sessionId;
		}
		if ( '' !== $paymentMethod ) {
			$message['payment_method'] = substr( $paymentMethod, 0, self::MAX_METHOD_LENGTH );
		}
		if ( $isDefault ) {
			$message['is_default'] = true;
		}
		if ( '' !== $errorReason ) {
			$message['error_reason'] = substr( $errorReason, 0, self::MAX_REASON_LENGTH );
		}
		foreach ( $extra as $key => $value ) {
			if ( '' !== (string) $value ) {
				$message[ $key ] = $value;
			}
		}

		return $message;
	}
}
