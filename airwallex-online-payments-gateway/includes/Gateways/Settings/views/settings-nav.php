<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $current_section;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook name is intentionally namespaced with the 'wc_airwallex' prefix.
$airwallexAdminNavTabs    = apply_filters( 'wc_airwallex_settings_nav_tabs', array() );
$airwallexTabsCnt         = count( $airwallexAdminNavTabs );
$airwallexCurrentIdx      = 0;
$airwallexActiveTabExist  = false;
?>
<div class="wc-airwallex-settings-logo">
	<img class="airwallex-logo" src="<?php echo esc_attr( \Airwallex\Services\PluginHelper::getPluginUrl( 'assets/images/logo.svg' ) ); ?>"/>
	<span id="awx-account-connected" style="display: none; padding: 3px 8px; font-weight:bold; border-radius:3px; background-color:#E0F7E7">Connected</span>
	<span id="awx-account-not-connected" style="display: none; padding: 3px 8px; font-weight:bold; border-radius:3px; background-color:#FFADAD">Not Connected</span>
</div>
<div class="wc-airwallex-connect-wrapper" style="display: <?php echo esc_attr( $this->isConnected() ? 'none' : 'block' ); ?>;">
	<div class="wc-airwallex-connect-banner">
		<img class="airwallex-rocket" src="<?php echo esc_attr( \Airwallex\Services\PluginHelper::getPluginUrl( 'assets/images/airwallex_rocket.svg' ) ); ?>" />
		<div class="wc-airwallex-connect-banner-text">
			<div style="font-weight: 700; font-size: 1.3em; margin-bottom: 5px"><?php esc_html_e('Activate your Airwallex plug-in', 'airwallex-online-payments-gateway'); ?></div>
			<div><?php esc_html_e('Before you can receive payments with Airwallex, you need to connect your Airwallex account.', 'airwallex-online-payments-gateway'); ?></div>
			<div><?php esc_html_e('Add your Airwallex credentials to your WooCommerce store to activate your plug-in.', 'airwallex-online-payments-gateway'); ?></div>
		</div>
		<div>
			<div class="wc-airwallex-connect-banner-button" onclick="window.open('https://www.airwallex.com/signup?utm_source=gtm-partner&utm_medium=partner_referral&utm_campaign=v01_glbl_multi_ib_dg_prtmk_bofu_woo_global&utm_content=in_app_banner', '_blank', 'noopener')"><?php esc_html_e('Get credentials', 'airwallex-online-payments-gateway'); ?></div>
		</div>
	</div>
</div>
<div class="airwallex-settings-nav">
	<?php
	foreach ( $airwallexAdminNavTabs as $airwallexTabId => $airwallexTab ) :
		++$airwallexCurrentIdx;
		?>
		<a class="nav-tab 
		<?php 
		if ( $current_section === $airwallexTabId || ( ! $airwallexActiveTabExist && $airwallexTabsCnt === $airwallexCurrentIdx ) ) {
			echo esc_attr( 'nav-tab-active' );
			$airwallexActiveTabExist = true;
		}
		?>
		"
		   href="<?php echo esc_url(admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $airwallexTabId )); ?>"><?php echo esc_attr( $airwallexTab ); ?></a>
	<?php endforeach; ?>
</div>
<div class="clear"></div>
