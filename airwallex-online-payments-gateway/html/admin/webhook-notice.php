<?php defined( 'ABSPATH' ) || exit(); ?>
<div class="notice notice-warning is-dismissible awx-webhook-notice" style="padding:12px 38px 12px 12px"
	<?php if ( $dismissiblePermanently ) : ?>
		data-dismiss-url="<?php echo esc_url( $dismissUrl ); ?>" data-dismiss-nonce="<?php echo esc_attr( $dismissNonce ); ?>" data-dismiss-env="<?php echo esc_attr( $dismissEnv ); ?>"
	<?php endif; ?>
>
	<p><strong><?php echo esc_html( $notice['title'] ); ?></strong></p>
	<?php foreach ( $notice['paragraphs'] as $airwallex_paragraph ) : ?>
		<p><?php echo esc_html( $airwallex_paragraph ); ?></p>
	<?php endforeach; ?>
	<?php if ( '' !== $targetUrl ) : ?>
		<p><a class="button-primary" href="<?php echo esc_url( $targetUrl ); ?>"><?php echo esc_html( $buttonText ); ?></a></p>
	<?php endif; ?>
</div>
<?php if ( $dismissiblePermanently ) : ?>
<script>
(function () {
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest && e.target.closest('.awx-webhook-notice .notice-dismiss');
		if (!btn) {
			return;
		}
		var box = btn.closest('.awx-webhook-notice');
		if (!box || !box.dataset.dismissUrl || !box.dataset.dismissNonce) {
			return;
		}
		var body = new URLSearchParams({
			action: '<?php echo esc_js( $dismissAction ); ?>',
			security: box.dataset.dismissNonce,
			env: box.dataset.dismissEnv || ''
		});
		fetch(box.dataset.dismissUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		});
	});
})();
</script>
<?php endif; ?>
