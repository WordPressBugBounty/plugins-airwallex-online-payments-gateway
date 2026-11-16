<?php defined( 'ABSPATH' ) || exit(); ?>
<form id="awx-add-account" method="post" action="<?php echo esc_url( $postUrl ); ?>">
	<?php wp_nonce_field( $nonce ); ?>
	<input type="hidden" name="action" value="<?php echo esc_attr( $actionAdd ); ?>" />
</form>
<?php
if ( ! $hasRegistry ) {
	return;
}
foreach ( $accountRows as $airwallex_account ) {
	if ( '' === $airwallex_account['id'] ) {
		continue;
	}
	?>
	<form id="<?php echo esc_attr( $airwallex_account['updateFormId'] ); ?>" method="post" action="<?php echo esc_url( $postUrl ); ?>">
		<?php wp_nonce_field( $nonce ); ?>
		<input type="hidden" name="action" value="<?php echo esc_attr( $actionUpdate ); ?>" />
		<input type="hidden" name="account_id" value="<?php echo esc_attr( $airwallex_account['id'] ); ?>" />
	</form>
	<?php if ( $airwallex_account['canChangeDefault'] ) : ?>
		<form id="<?php echo esc_attr( $airwallex_account['defaultFormId'] ); ?>" method="post" action="<?php echo esc_url( $postUrl ); ?>">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( $actionSetDefault ); ?>" />
			<input type="hidden" name="account_id" value="<?php echo esc_attr( $airwallex_account['id'] ); ?>" />
		</form>
		<form id="<?php echo esc_attr( $airwallex_account['removeFormId'] ); ?>" method="post" action="<?php echo esc_url( $postUrl ); ?>">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( $actionRemove ); ?>" />
			<input type="hidden" name="account_id" value="<?php echo esc_attr( $airwallex_account['id'] ); ?>" />
		</form>
	<?php endif; ?>
	<?php
}
?>
<script>
(function () {
	function clearUnloadWarning() {
		window.onbeforeunload = null;
	}
	var forms = document.querySelectorAll('#awx-add-account, form[id^="awx-update-account-"]');
	Array.prototype.forEach.call(forms, function (form) {
		form.addEventListener('submit', clearUnloadWarning);
	});
	var buttons = document.querySelectorAll('button[type="submit"][form="awx-add-account"], button[type="submit"][form^="awx-update-account-"]');
	Array.prototype.forEach.call(buttons, function (button) {
		button.addEventListener('click', clearUnloadWarning);
	});
})();
</script>
