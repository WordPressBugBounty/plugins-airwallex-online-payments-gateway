<?php defined( 'ABSPATH' ) || exit(); ?>
<?php if ( '' !== $notice['message'] ) : ?>
	<div class="notice <?php echo esc_attr( $notice['class'] ); ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
<?php endif; ?>

<p><?php echo esc_html__( 'Connected Airwallex accounts for the current environment. Route checkout traffic between them from the Payment routing tab.', 'airwallex-online-payments-gateway' ); ?></p>

<table class="widefat striped" style="max-width:1100px;margin-bottom:24px;">
	<thead>
		<tr>
			<th><?php echo esc_html__( 'Account name', 'airwallex-online-payments-gateway' ); ?></th>
			<th><?php echo esc_html__( 'Account ID', 'airwallex-online-payments-gateway' ); ?></th>
			<th><?php echo esc_html__( 'Default', 'airwallex-online-payments-gateway' ); ?></th>
			<th><?php echo esc_html__( 'Actions', 'airwallex-online-payments-gateway' ); ?></th>
		</tr>
	</thead>
	<tbody>
	<?php foreach ( $accountRows as $airwallex_account ) : ?>
		<tr>
			<td><?php echo esc_html( '' !== $airwallex_account['name'] ? $airwallex_account['name'] : '—' ); ?></td>
			<td><code><?php echo esc_html( $airwallex_account['id'] ); ?></code></td>
			<td><?php echo $airwallex_account['isDefault'] ? esc_html__( 'yes', 'airwallex-online-payments-gateway' ) : ''; ?></td>
			<td>
				<?php if ( ! empty( $airwallex_account['webhookMissing'] ) ) : ?>
					<p class="description" style="color:#b32d2e;margin:0 0 6px;"><?php echo esc_html__( 'Webhook secret is missing or unverified. Save credentials to sync.', 'airwallex-online-payments-gateway' ); ?></p>
				<?php endif; ?>
				<?php if ( $airwallex_account['canEdit'] ) : ?>
					<details style="margin-bottom:8px;">
						<summary><?php echo esc_html__( 'Update credentials', 'airwallex-online-payments-gateway' ); ?></summary>
						<div style="margin-top:8px;">
							<?php
							foreach ( array(
								'account_name'   => array( __( 'Account name', 'airwallex-online-payments-gateway' ), 'text', $airwallex_account['rawName'] ),
								'client_id'      => array( __( 'Client ID', 'airwallex-online-payments-gateway' ), 'text', $airwallex_account['clientId'] ),
								'api_key'        => array( __( 'API key', 'airwallex-online-payments-gateway' ), 'password', $airwallex_account['apiKey'] ),
							) as $airwallex_field_name => $airwallex_field ) :
								?>
								<p>
									<label for="<?php echo esc_attr( $airwallex_account['updateFormId'] . '-' . $airwallex_field_name ); ?>"><?php echo esc_html( $airwallex_field[0] ); ?></label><br />
									<input type="<?php echo esc_attr( $airwallex_field[1] ); ?>" id="<?php echo esc_attr( $airwallex_account['updateFormId'] . '-' . $airwallex_field_name ); ?>" name="<?php echo esc_attr( $airwallex_field_name ); ?>" form="<?php echo esc_attr( $airwallex_account['updateFormId'] ); ?>" class="regular-text" value="<?php echo esc_attr( $airwallex_field[2] ); ?>" required
									<?php
									if ( 'password' === $airwallex_field[1] ) :
										?>
										autocomplete="new-password"<?php endif; ?> />
								</p>
							<?php endforeach; ?>
							<p class="submit"><button type="submit" class="button" form="<?php echo esc_attr( $airwallex_account['updateFormId'] ); ?>"><?php echo esc_html__( 'Save credentials', 'airwallex-online-payments-gateway' ); ?></button></p>
						</div>
					</details>
				<?php endif; ?>
				<?php if ( $airwallex_account['canChangeDefault'] ) : ?>
					<button type="submit" class="button button-secondary" form="<?php echo esc_attr( $airwallex_account['defaultFormId'] ); ?>"><?php echo esc_html__( 'Make default', 'airwallex-online-payments-gateway' ); ?></button>
					<button type="submit" class="button button-link-delete" form="<?php echo esc_attr( $airwallex_account['removeFormId'] ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Disconnect this account?', 'airwallex-online-payments-gateway' ) ); ?>');"><?php echo esc_html__( 'Disconnect', 'airwallex-online-payments-gateway' ); ?></button>
				<?php else : ?>
					<span class="description"><?php echo esc_html__( 'Default / fallback', 'airwallex-online-payments-gateway' ); ?></span>
				<?php endif; ?>
			</td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>

<h3><?php echo esc_html__( 'Add an account', 'airwallex-online-payments-gateway' ); ?></h3>
<p class="description"><?php echo esc_html__( 'Paste the Client ID and API key for the account you want to add. Webhooks are configured automatically.', 'airwallex-online-payments-gateway' ); ?></p>

<table class="form-table" style="max-width:640px">
	<tr>
		<th><label for="awx_account_name"><?php echo esc_html__( 'Account name', 'airwallex-online-payments-gateway' ); ?></label></th>
		<td><input type="text" id="awx_account_name" name="account_name" form="awx-add-account" class="regular-text" required /></td>
	</tr>
	<tr>
		<th><label for="awx_client_id"><?php echo esc_html__( 'Client ID', 'airwallex-online-payments-gateway' ); ?></label></th>
		<td><input type="text" id="awx_client_id" name="client_id" form="awx-add-account" class="regular-text" required /></td>
	</tr>
	<tr>
		<th><label for="awx_api_key"><?php echo esc_html__( 'API key', 'airwallex-online-payments-gateway' ); ?></label></th>
		<td><input type="password" id="awx_api_key" name="api_key" form="awx-add-account" class="regular-text" required autocomplete="new-password" /></td>
	</tr>
</table>
<p class="submit"><button type="submit" class="button button-primary" form="awx-add-account"><?php echo esc_html__( 'Add account', 'airwallex-online-payments-gateway' ); ?></button></p>
