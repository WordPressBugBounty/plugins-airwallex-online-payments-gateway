<?php defined( 'ABSPATH' ) || exit(); ?>
<div class="awx-webhook-url">
	<p class="description" style="display:flex;align-items:center;gap:8px;">
		<span style="white-space:nowrap;flex-shrink:0;"><?php echo esc_html__( 'Webhook URL:', 'airwallex-online-payments-gateway' ); ?></span>
		<code style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0;" title="<?php echo esc_attr( $webhookUrl ); ?>"><?php echo esc_html( $webhookUrl ); ?></code>
		<button type="button" class="button awx-copy-webhook-url" style="white-space:nowrap;flex-shrink:0;" data-success="<?php echo esc_attr__( 'URL copied.', 'airwallex-online-payments-gateway' ); ?>" data-failure="<?php echo esc_attr__( 'Unable to copy. Select the URL and copy it manually.', 'airwallex-online-payments-gateway' ); ?>"><?php echo esc_html__( 'Copy URL', 'airwallex-online-payments-gateway' ); ?></button>
	</p>
	<span class="description" role="status" aria-live="polite"></span>
</div>
