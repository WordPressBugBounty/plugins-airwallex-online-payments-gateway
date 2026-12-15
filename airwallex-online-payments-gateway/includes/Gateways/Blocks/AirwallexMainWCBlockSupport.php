<?php

namespace Airwallex\Gateways\Blocks;

use Airwallex\Gateways\GatewayFactory;
use Airwallex\Gateways\Main;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
class AirwallexMainWCBlockSupport extends AirwallexWCBlockSupport {

	protected $name = 'airwallex_main';

	/**
	 * Initializes the payment method type.
	 */
	public function initialize(): void {
		$settings       = get_option( 'airwallex-online-payments-gatewayairwallex_main_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
		$this->enabled  = ! empty( $this->settings['enabled'] ) && in_array( $this->settings['enabled'], array( 'yes', 1, true, '1' ), true ) ? 'yes' : 'no';
		$this->gateway  = GatewayFactory::create(Main::class);
	}

	/**
	 * Returns an associative array of data to be exposed for the payment method's client side.
	 */
	public function get_payment_method_data(): array {
		$data = array(
			'enabled'     => $this->is_active(),
			'name'        => $this->name,
			'title'       => $this->settings['title'] ?? '',
			'description' => $this->settings['description'] ?? '',
			'methods'     => $this->settings['methods'] ?? array(),
			'icons'       => $this->getActivePaymentLogos(),
			'supports'    => $this->get_supported_features(),
		);

		return $data;
	}

	public function getActivePaymentLogos(): array {
		$this->gateway->bindPreviewAccount();
		$logos       = $this->gateway->getPaymentLogos();
		$chosenLogos = $this->gateway->get_option( 'icons' );
		if ( empty( $chosenLogos ) || ! is_array( $chosenLogos ) ) {
			return [];
		}

		$chosenLogoUrls = array();
		foreach ( $chosenLogos as $name ) {
			if ( ! empty( $logos[ $name ] ) ) {
				$chosenLogoUrls[ $name ] = $logos[ $name ];
			}
		}

		return $chosenLogoUrls;
	}
}
