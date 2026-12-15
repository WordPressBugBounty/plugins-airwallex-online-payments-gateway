<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\RoutingRules;
use Airwallex\Services\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoutingSettings extends AbstractAirwallexSettings {

	const ID     = 'airwallex_routing';
	const ACTION = 'airwallex_save_routing';
	const NONCE  = 'airwallex-routing-settings';

	public function __construct() {
		$this->id          = self::ID;
		$this->tabTitle    = __( 'Payment routing', 'airwallex-online-payments-gateway' );
		$this->customTitle = __( 'Airwallex - Payment routing', 'airwallex-online-payments-gateway' );
		parent::__construct();
	}

	public function init_form_fields() {
		$this->form_fields = array();
	}

	public function hooks() {
		parent::hooks();
		add_filter( 'wc_airwallex_settings_nav_tabs', array( $this, 'adminNavTab' ), 17 );
		add_action( 'woocommerce_airwallex_settings_checkout_' . $this->id, array( $this, 'admin_options' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleSave' ) );
	}

	public function adminNavTab( $tabs ) {
		return AccountsSettings::shouldDisplayMultiAccountTab( self::ID ) ? parent::adminNavTab( $tabs ) : $tabs;
	}

	public function outputOptions() {
		// Routing posts to admin-post.php. WooCommerce's Save changes button
		// belongs to the wrapping settings form and does not save these rules.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce reads this global by name to hide its Save button.
		$GLOBALS['hide_save_button'] = true;
		echo wp_kses_post( '<div class="wc-airwallex-settings-container ' . $this->id . '">' );
		$this->displayCustomHeader();
		AccountsRoutingView::renderRouting();
		echo wp_kses_post( '</div>' );
	}

	public function handleSave() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Airwallex routing.', 'airwallex-online-payments-gateway' ) );
		}
		check_admin_referer( self::NONCE );

		$enabled = ! empty( $_POST['routing_enabled'] );

		$basis = isset( $_POST['routing_basis'] ) && is_string( $_POST['routing_basis'] ) ? sanitize_text_field( wp_unslash( $_POST['routing_basis'] ) ) : RoutingRules::BASIS_SHIPPING_COUNTRY;
		if ( ! in_array( $basis, RoutingRules::validBases(), true ) ) {
			$basis = RoutingRules::BASIS_SHIPPING_COUNTRY;
		}

		// Rules belong to the environment the store is currently running, so a
		// sandbox save cannot touch the production rules.
		$env      = Util::getEnvironment();
		$previous = RoutingRules::load( $env );
		$rules    = array();
		// Parallel arrays: match_values[] (comma separated) and rule_account_id[].
		$matchValues  = isset( $_POST['match_values'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['match_values'] ) ) : array();
		$ruleAccounts = isset( $_POST['rule_account_id'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['rule_account_id'] ) ) : array();
		$repository   = new AccountRepository();

		foreach ( $ruleAccounts as $accountId ) {
			if ( '' === $accountId ) {
				continue;
			}
			if ( ! $repository->getByAccountId( $accountId, $env ) ) {
				$this->redirectWithMessage(
					'error',
					sprintf(
						/* translators: %s: Airwallex account id submitted with a routing rule. */
						__( 'Routing was not saved. Account %s is not connected in the current environment.', 'airwallex-online-payments-gateway' ),
						$accountId
					)
				);
			}
		}

		foreach ( $ruleAccounts as $i => $accountId ) {
			$raw = isset( $matchValues[ $i ] ) ? $matchValues[ $i ] : '';
			if ( '' === $accountId || '' === $raw ) {
				continue;
			}
			list( $match, $invalid ) = RoutingRules::parseMatchList( $raw, $basis );
			if ( '' !== $invalid ) {
				$this->redirectWithMessage(
					'error',
					sprintf(
						RoutingRules::BASIS_CURRENCY === $basis
							/* translators: %s: Invalid currency code submitted with a routing rule. */
							? __( 'Routing was not saved. %s is not a valid currency code.', 'airwallex-online-payments-gateway' )
							/* translators: %s: Invalid country code submitted with a routing rule. */
							: __( 'Routing was not saved. %s is not a valid country code.', 'airwallex-online-payments-gateway' ),
						$invalid
					)
				);
			}
			if ( ! empty( $match ) ) {
				$rules[] = array(
					'match'      => $match,
					'account_id' => $accountId,
				);
			}
		}

		$basisChanged = $previous->getBasis() !== $basis;

		$routing = new RoutingRules(
			array(
				'enabled' => $enabled,
				'basis'   => $basis,
				'rules'   => $rules,
			)
		);
		$routing->save( $env );
		$this->redirectWithMessage(
			'success',
			$basisChanged && empty( $rules )
				? __( 'Routing basis changed. Existing rules were cleared.', 'airwallex-online-payments-gateway' )
				: __( 'Routing settings saved.', 'airwallex-online-payments-gateway' )
		);
	}

	/**
	 * @param string $status
	 * @param string $message
	 */
	private function redirectWithMessage( $status, $message ) {
		$url = add_query_arg(
			array(
				'page'        => 'wc-settings',
				'tab'         => 'checkout',
				'section'     => self::ID,
				'awx_status'  => $status,
				'awx_message' => rawurlencode( $message ),
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
