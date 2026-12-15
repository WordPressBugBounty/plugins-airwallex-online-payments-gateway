<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Client\CardClient;
use Airwallex\Services\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AirwallexSettingsTrait {
	protected $tabTitle;
	protected $customTitle;
	protected $customDescription = '';
	public static $connected = null;

	private $adminOutput = false;

	public function adminNavTab( $tabs ) {
		$tabs[ $this->id ] = $this->tabTitle;

		return $tabs;
	}

	public function isActive( $key ): bool {
		return (bool) wc_string_to_bool( $this->get_option( $key ) );
	}

	public function admin_options() {
		if ( $this->adminOutput ) {
			return;
		}
		$this->displayErrors();
		$this->outputSettingsNav();
		$this->outputOptions();
		$this->adminOutput = true;
	}

	public function outputSettingsNav() {
		include AIRWALLEX_PLUGIN_PATH . 'includes/Gateways/Settings/views/settings-nav.php';
	}

	public function outputOptions() {
		echo wp_kses_post( '<div class="wc-airwallex-settings-container ' . $this->id . '">' );
		$this->displayCustomHeader();
		parent::admin_options();
		echo wp_kses_post( '</div>' );
	}

	public function displayCustomHeader() {
		if ($this->customTitle) {
			echo wp_kses_post( '<h2>' . $this->customTitle );
			wc_back_link( __( 'Return to payments', 'airwallex-online-payments-gateway' ), admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
			echo wp_kses_post( '</h2>' );
			echo wp_kses_post( wpautop( $this->customDescription ) );
		}
	}

	/**
	 * Display admin error messages.
	 */
	public function displayErrors() {
		$errors = $this->get_errors();
		if ( $errors ) {
			echo wp_kses_post( '<div id="woocommerce_errors" class="error notice inline is-dismissible">' );
			foreach ( $errors as $error ) {
				echo wp_kses_post( '<p>' . $error . '</p>' );
			}
			echo wp_kses_post( '</div>' );
		}
	}

	public function isOptionChecked($optionName): bool {
		return in_array( $this->get_option( $optionName ), array( true, 'yes', 'true', 1 ,'1' ), true );
	}

	public function getPrefix(): string {
		return $this->plugin_id . $this->id . '_';
	}

	public function generate_airwallex_button_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'class'       => '',
				'style'       => '',
				'desc' => '',
				'desc_tip'    => false,
				'id'          => 'wc-airwallex-button_' . $key,
				'disabled'    => false,
				'css'         => '',
			)
		);
		ob_start();

		include 'views/button.php';

		return ob_get_clean();
	}

	public function isConnected(): bool {
		$env       = Util::getEnvironment();
		$clientId  = Util::getClientId( $env );
		$apiKey    = Util::getApiKey( $env );
		$connected = CardClient::getInstance()->testAuth( Util::normalizeApiEnvironment( $env ), $clientId, $apiKey );
		if ( $connected ) {
			$this->backfillLegacyAccountId( $env, $clientId, $apiKey );
		}
		return $connected;
	}

	/**
	 * A valid connection carries the account id. Write it back when an older
	 * install never stored it.
	 *
	 * @param string $env
	 * @param string $clientId
	 * @param string $apiKey
	 */
	private function backfillLegacyAccountId( string $env, string $clientId, string $apiKey ): void {
		$storedId = Util::getLegacyAccountId( $env );
		if ( '' !== $storedId ) {
			return;
		}
		$accountId = CardClient::getInstance()->getAuthenticatedAccountId( $env, $clientId, $apiKey );
		if ( '' === $accountId ) {
			return;
		}
		$suffix = Util::isSandboxEnvironment( $env ) ? '_demo' : '';
		update_option( 'airwallex_account_id' . $suffix, $accountId, true );
	}

	public function enqueueAdminSettingsScripts() {
		wp_enqueue_style('airwallex-admin-css');
		wp_enqueue_script('airwallex-admin-settings');
	}
}
