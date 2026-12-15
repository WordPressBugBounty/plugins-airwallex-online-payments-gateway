<?php

namespace Airwallex\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runtime helpers kept in a standalone class so lazy-loaded gateways, blocks,
 * and templates never fail during an in-place WordPress plugin upgrade when an
 * older Util class is already loaded in memory from plugins_loaded.
 */
class PluginHelper {

	public static function getPluginUrl( string $path = '' ): string {
		$baseUrl = function_exists( 'plugins_url' ) && defined( 'AIRWALLEX_PLUGIN_FILE' )
			? untrailingslashit( plugins_url( '', AIRWALLEX_PLUGIN_FILE ) )
			: AIRWALLEX_PLUGIN_URL;

		return '' === $path ? $baseUrl : $baseUrl . '/' . ltrim( $path, '/' );
	}

	public static function isCheckoutPage(): bool {
		return ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( ( ! function_exists( 'is_admin' ) || ! is_admin() )
				&& ( ! function_exists( 'is_singular' ) || is_singular() )
				&& function_exists( 'has_block' )
				&& has_block( 'woocommerce/checkout' ) );
	}
}
