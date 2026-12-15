<?php

namespace Airwallex\Account;

use Airwallex\Services\Util;

class RoutingRules {

	const OPTION_ROUTING_RULES = 'airwallex_routing_rules';

	const BASIS_SHIPPING_COUNTRY = 'shipping_country';
	const BASIS_BILLING_COUNTRY  = 'billing_country';
	const BASIS_CURRENCY         = 'currency';

	private string $basis;

	private array $rules;

	private bool $enabled;

	public function __construct( array $data = array() ) {
		$this->enabled = isset( $data['enabled'] ) ? (bool) $data['enabled'] : false;
		$this->basis   = isset( $data['basis'] ) ? (string) $data['basis'] : self::BASIS_SHIPPING_COUNTRY;
		$this->rules   = isset( $data['rules'] ) && is_array( $data['rules'] ) ? array_values( $data['rules'] ) : array();
	}

	/**
	 * Rules for one environment.
	 *
	 * Rules name account ids, and an account id only exists inside one
	 * environment's registry. Sharing a single set between sandbox and
	 * production therefore made a sandbox save overwrite the production rules,
	 * and the production orders they used to route then resolved to an account
	 * id that is absent from the production registry, so they silently fell
	 * back to the default account.
	 *
	 * @param string $env
	 * @return self
	 */
	public static function load( $env = '' ): self {
		$data = self::readStore();
		$key  = self::envKey( $env );
		return new self( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array() );
	}

	/**
	 * Store these rules against one environment only.
	 *
	 * @param string $env
	 */
	public function save( $env = '' ): void {
		$data         = self::readStore();
		$key          = self::envKey( $env );
		$data[ $key ] = array(
			'enabled' => $this->enabled,
			'basis'   => $this->basis,
			'rules'   => array_values( $this->rules ),
		);
		update_option( self::OPTION_ROUTING_RULES, $data, 'yes' );
	}

	/**
	 * The stored rules keyed by environment, migrating the shared pre-routing
	 * shape on the way out.
	 *
	 * @return array
	 */
	private static function readStore(): array {
		$data = get_option( self::OPTION_ROUTING_RULES, array() );
		$data = is_array( $data ) ? $data : array();
		if ( ! self::isSharedShape( $data ) ) {
			return $data;
		}

		// The shared blob was written against whichever environment was live at
		// the time, so it cannot be attributed with certainty. Production is the
		// only safe home for it: a store configures routing for the orders it
		// actually takes, and leaving sandbox empty keeps test checkouts on the
		// sandbox default account instead of inheriting rules that point at
		// production accounts. Rewrite it now so the next sandbox save cannot
		// overwrite production again.
		$migrated = array( Util::ENV_PROD => $data );
		foreach ( array( Util::ENV_PROD, Util::ENV_SANDBOX ) as $env ) {
			if ( isset( $data[ $env ] ) && is_array( $data[ $env ] ) ) {
				$migrated[ $env ] = $data[ $env ];
				unset( $migrated[ Util::ENV_PROD ][ $env ] );
			}
		}
		update_option( self::OPTION_ROUTING_RULES, $migrated, 'yes' );
		return $migrated;
	}

	/**
	 * Whether the option still holds one set of rules for both environments.
	 *
	 * @param array $data
	 * @return bool
	 */
	private static function isSharedShape( array $data ): bool {
		return isset( $data['enabled'] ) || isset( $data['basis'] ) || isset( $data['rules'] );
	}

	/**
	 * Registry key for an environment, defaulting to the live one.
	 *
	 * @param string $env
	 * @return string
	 */
	private static function envKey( $env = '' ): string {
		return Util::normalizeEnvironment( $env ? $env : Util::getEnvironment() );
	}

	public function isEnabled(): bool {
		return $this->enabled;
	}

	public function getBasis(): string {
		return $this->basis;
	}

	public function getRules(): array {
		return $this->rules;
	}

	public static function validBases(): array {
		return array( self::BASIS_SHIPPING_COUNTRY, self::BASIS_BILLING_COUNTRY, self::BASIS_CURRENCY );
	}

	public function resolveSignal( $order ): string {
		if ( ! is_object( $order ) ) {
			return '';
		}
		switch ( $this->basis ) {
			case self::BASIS_BILLING_COUNTRY:
				return $this->orderValue( $order, 'get_billing_country' );
			case self::BASIS_CURRENCY:
				return $this->orderValue( $order, 'get_currency' );
			case self::BASIS_SHIPPING_COUNTRY:
			default:
				return $this->orderValue( $order, 'get_shipping_country' );
		}
	}

	public function resolvePreviewSignal(): string {
		switch ( $this->basis ) {
			case self::BASIS_BILLING_COUNTRY:
				return $this->sessionCountry( 'get_billing_country' );
			case self::BASIS_CURRENCY:
				return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
			case self::BASIS_SHIPPING_COUNTRY:
			default:
				return $this->sessionCountry( 'get_shipping_country' );
		}
	}

	private function orderValue( $order, $method ): string {
		return is_callable( array( $order, $method ) ) ? (string) $order->$method() : '';
	}

	private function sessionCountry( $method ): string {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->customer || ! is_callable( array( WC()->customer, $method ) ) ) {
			return '';
		}
		return (string) WC()->customer->$method();
	}

	public static function parseMatchList( $raw, $basis ): array {
		$tokens = array();
		foreach ( explode( ',', (string) $raw ) as $piece ) {
			$token = strtoupper( trim( $piece ) );
			if ( '' === $token ) {
				continue;
			}
			if ( ! self::isAcceptedMatchCode( $token, $basis ) ) {
				return array( array(), $token );
			}
			$tokens[] = $token;
		}
		return array( $tokens, '' );
	}

	private static function isAcceptedMatchCode( $token, $basis ): bool {
		$pattern = self::BASIS_CURRENCY === $basis ? '/^[A-Z]{3}$/' : '/^[A-Z]{2}$/';
		return 1 === preg_match( $pattern, $token ) && isset( self::validMatchCodes( $basis )[ $token ] );
	}

	public static function validMatchCodes( $basis ): array {
		if ( self::BASIS_CURRENCY === $basis ) {
			return get_woocommerce_currencies();
		}
		return WC()->countries->get_countries();
	}

	public function matchAccountId( $signal ): string {
		if ( '' === (string) $signal ) {
			return '';
		}
		$signal = strtoupper( (string) $signal );
		foreach ( $this->rules as $rule ) {
			if ( empty( $rule['account_id'] ) || empty( $rule['match'] ) || ! is_array( $rule['match'] ) ) {
				continue;
			}
			foreach ( $rule['match'] as $candidate ) {
				if ( strtoupper( (string) $candidate ) === $signal ) {
					return (string) $rule['account_id'];
				}
			}
		}
		return '';
	}
}
