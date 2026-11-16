<?php defined( 'ABSPATH' ) || exit(); ?>
<form id="awx-save-routing" method="post" action="<?php echo esc_url( $postUrl ); ?>">
	<?php wp_nonce_field( $nonce ); ?>
	<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
</form>
