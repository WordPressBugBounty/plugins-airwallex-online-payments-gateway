<?php
namespace Airwallex\Gateways;

use Airwallex\Services\Util;

trait FunnelKitSnapshotTrait {
	private function rememberUpsellPaymentIntent( $order, $paymentIntentId, $offerId, $amount, $currency, array $package ) {
		$paymentIntentIds   = $this->getUpsellPaymentIntentIds( $order );
		$paymentIntentIds[] = (string) $paymentIntentId;
		$order->update_meta_data( self::AIRWALLEX_UPSELL_PAYMENT_INTENTS_META_KEY, wp_json_encode( array_values( array_unique( $paymentIntentIds ) ) ) );

		$snapshots = $this->getUpsellIntentMeta( $order, self::AIRWALLEX_UPSELL_PAYMENT_INTENT_SNAPSHOTS_META_KEY );
		$snapshots[ (string) $paymentIntentId ] = array(
			'offer_id' => (string) $offerId,
			'amount'   => (float) $amount,
			'currency' => strtoupper( (string) $currency ),
			'package'  => $package,
		);
		$order->update_meta_data( self::AIRWALLEX_UPSELL_PAYMENT_INTENT_SNAPSHOTS_META_KEY, wp_json_encode( $snapshots ) );

		if ( class_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core()->data ) ) {
			if ( method_exists( WFOCU_Core()->data, 'save' ) ) {
				WFOCU_Core()->data->save();
			}
			if ( method_exists( WFOCU_Core()->data, 'get_transient_key' ) ) {
				$sessionKey = (string) WFOCU_Core()->data->get_transient_key();
				if ( '' !== $sessionKey ) {
					$order->update_meta_data( self::AIRWALLEX_UPSELL_FUNNEL_SESSION_META_KEY, $sessionKey );
				}
			}
		}
		$order->save_meta_data();
	}

	private function upsellPackageToStore( $package ) {
		if ( ! is_array( $package ) || empty( $package['products'] ) || ! is_array( $package['products'] ) || ! isset( $package['total'] ) || ! is_numeric( $package['total'] ) ) {
			return null;
		}
		$products = array();
		foreach ( $package['products'] as $product ) {
			if ( ! is_array( $product ) || ! isset( $product['id'] ) ) {
				continue;
			}
			$products[] = array(
				'id'    => $product['id'],
				'qty'   => $product['qty'] ?? 0,
				'price' => $product['price'] ?? 0,
				'args'  => ( isset( $product['args'] ) && is_array( $product['args'] ) ) ? $product['args'] : array(),
				'hash'  => $product['hash'] ?? '',
			);
		}
		if ( array() === $products ) {
			return null;
		}
		return array(
			'products' => $products,
			'total'    => $package['total'],
			'shipping' => ( isset( $package['shipping'] ) && is_array( $package['shipping'] ) ) ? $package['shipping'] : null,
			'taxes'    => $package['taxes'] ?? 0,
		);
	}

	private function bookablePackageFromSnapshot( $snapshot ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['package'] ) || ! is_array( $snapshot['package'] ) || ! isset( $snapshot['package']['total'] ) || ! is_numeric( $snapshot['package']['total'] ) ) {
			return null;
		}
		$package  = $snapshot['package'];
		$currency = strtoupper( (string) ( $snapshot['currency'] ?? '' ) );
		if ( ! Util::amountsEqualAtCurrencyPrecision( (float) $package['total'], (float) $snapshot['amount'], $currency ) ) {
			return null;
		}
		if ( ! empty( $package['products'] ) && is_array( $package['products'] ) ) {
			foreach ( $package['products'] as $index => $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}
				$wcProduct = ( function_exists( 'wc_get_product' ) && ! empty( $product['id'] ) )
					? wc_get_product( $product['id'] )
					: ( $product['data'] ?? null );
				if ( null !== $wcProduct ) {
					$package['products'][ $index ]['data'] = $wcProduct;
				}
				if ( ! array_key_exists( '_recurring_price', $package['products'][ $index ] ) ) {
					$package['products'][ $index ]['_recurring_price'] = 0;
				}
				if ( ! isset( $package['products'][ $index ]['_offer_data'] ) || ! is_object( $package['products'][ $index ]['_offer_data'] ) ) {
					$productName = ( is_object( $wcProduct ) && method_exists( $wcProduct, 'get_name' ) )
						? (string) $wcProduct->get_name()
						: '';
					$package['products'][ $index ]['_offer_data'] = (object) array( 'name' => $productName );
				}
			}
		}
		return $package;
	}

	private function rememberUpsellRedirectUrl( $order, $paymentIntentId, $redirectUrl ) {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'update_meta_data' ) ) || ! is_string( $redirectUrl ) || '' === $redirectUrl ) {
			return;
		}
		$snapshots = $this->getUpsellIntentMeta( $order, self::AIRWALLEX_UPSELL_PAYMENT_INTENT_SNAPSHOTS_META_KEY );
		if ( ! isset( $snapshots[ (string) $paymentIntentId ] ) || ! is_array( $snapshots[ (string) $paymentIntentId ] ) ) {
			return;
		}
		$snapshots[ (string) $paymentIntentId ]['redirect_url'] = $redirectUrl;
		$order->update_meta_data( self::AIRWALLEX_UPSELL_PAYMENT_INTENT_SNAPSHOTS_META_KEY, wp_json_encode( $snapshots ) );
		if ( is_callable( array( $order, 'save_meta_data' ) ) ) {
			$order->save_meta_data();
		}
	}

	private function consumedUpsellRedirectUrl( $order, $paymentIntentId ) {
		$snapshot = $this->getUpsellPaymentIntentSnapshot( $order, $paymentIntentId );
		if ( is_array( $snapshot ) && ! empty( $snapshot['redirect_url'] ) && is_string( $snapshot['redirect_url'] ) ) {
			return $snapshot['redirect_url'];
		}
		if ( class_exists( 'WFOCU_Core' ) && function_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core() ) && is_object( WFOCU_Core()->public ) ) {
			$nextOffer = ( is_object( WFOCU_Core()->data ) && is_callable( array( WFOCU_Core()->data, 'get' ) ) )
				? WFOCU_Core()->data->get( 'current_offer' )
				: 0;
			if ( ! empty( $nextOffer ) && is_callable( array( WFOCU_Core()->public, 'get_the_upsell_url' ) ) ) {
				$upsellUrl = (string) WFOCU_Core()->public->get_the_upsell_url( $nextOffer );
				if ( '' !== $upsellUrl ) {
					return $upsellUrl;
				}
			}
			if ( is_callable( array( WFOCU_Core()->public, 'get_clean_order_received_url' ) ) ) {
				$cleanUrl = (string) WFOCU_Core()->public->get_clean_order_received_url( false, false );
				if ( '' !== $cleanUrl ) {
					return $cleanUrl;
				}
			}
		}
		if ( is_object( $order ) && is_callable( array( $order, 'get_checkout_order_received_url' ) ) ) {
			return (string) $order->get_checkout_order_received_url();
		}
		return '';
	}
}
