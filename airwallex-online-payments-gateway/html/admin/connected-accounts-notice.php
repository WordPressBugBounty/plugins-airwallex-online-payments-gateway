<?php defined( 'ABSPATH' ) || exit(); ?>
<div class="notice notice-info inline"><p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: number of connected Airwallex accounts. */
			__( 'Connected accounts: %d', 'airwallex-online-payments-gateway' ),
			$count
		)
	);
	?>
	<a href="<?php echo esc_url( $accountsUrl ); ?>">
		<?php echo esc_html__( 'Manage accounts', 'airwallex-online-payments-gateway' ); ?>
	</a>
</p></div>
