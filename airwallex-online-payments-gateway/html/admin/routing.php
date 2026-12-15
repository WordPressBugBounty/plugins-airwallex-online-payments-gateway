<?php defined( 'ABSPATH' ) || exit(); ?>
<?php if ( '' !== $notice['message'] ) : ?>
	<div class="notice <?php echo esc_attr( $notice['class'] ); ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
<?php endif; ?>

<p><?php echo esc_html__( 'Route each order to a connected account based on a signal you choose. Rules are evaluated top to bottom; the first match wins. Orders that match no rule use the default account.', 'airwallex-online-payments-gateway' ); ?></p>

<div style="max-width:820px">
	<table class="form-table">
		<tr>
			<th><?php echo esc_html__( 'Enable routing', 'airwallex-online-payments-gateway' ); ?></th>
			<td>
				<label>
					<input type="checkbox" id="awx_routing_enabled" name="routing_enabled" value="1" form="awx-save-routing" <?php checked( $routing->isEnabled() ); ?> />
					<?php echo esc_html__( 'Route payments across connected accounts', 'airwallex-online-payments-gateway' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th><label for="awx_routing_basis"><?php echo esc_html__( 'Route account based on', 'airwallex-online-payments-gateway' ); ?></label></th>
			<td>
				<select id="awx_routing_basis" name="routing_basis" form="awx-save-routing">
					<?php foreach ( $basisLabels as $airwallex_basis_value => $airwallex_basis_label ) : ?>
						<option value="<?php echo esc_attr( $airwallex_basis_value ); ?>" <?php selected( $routing->getBasis(), $airwallex_basis_value ); ?>><?php echo esc_html( $airwallex_basis_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php echo esc_html__( 'Changing the basis clears the rules below.', 'airwallex-online-payments-gateway' ); ?></p>
			</td>
		</tr>
	</table>

	<h3><?php echo esc_html__( 'Rules', 'airwallex-online-payments-gateway' ); ?></h3>
	<p class="description" id="awx-routing-guidance">
		<span data-basis="country"
		<?php
		if ( 'currency' === $routing->getBasis() ) :
			?>
			hidden<?php endif; ?>>
			<?php echo esc_html__( 'Match values:', 'airwallex-online-payments-gateway' ); ?>
			<a href="https://www.iban.com/country-codes" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'ISO-3166 Alpha-2 country codes', 'airwallex-online-payments-gateway' ); ?></a>
			<?php echo esc_html__( '(e.g. US, CA).', 'airwallex-online-payments-gateway' ); ?>
		</span>
		<span data-basis="currency"
		<?php
		if ( 'currency' !== $routing->getBasis() ) :
			?>
			hidden<?php endif; ?>>
			<?php echo esc_html__( 'Match values:', 'airwallex-online-payments-gateway' ); ?>
			<a href="https://www.iban.com/currency-codes" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'ISO-4217 currency codes', 'airwallex-online-payments-gateway' ); ?></a>
			<?php echo esc_html__( '(e.g. USD, CAD).', 'airwallex-online-payments-gateway' ); ?>
		</span>
		<?php echo esc_html__( 'Routing will be based on the first row matched.', 'airwallex-online-payments-gateway' ); ?>
	</p>

	<style>
		.awx-routing-rules .awx-routing-error:not([hidden]) {
			display: block;
			margin-top: 4px;
		}
		.awx-routing-rules td.awx-routing-delete {
			vertical-align: middle;
			padding-right: 20px;
		}
		.awx-routing-rules .awx-delete-rule,
		.awx-routing-rules .awx-delete-rule:hover,
		.awx-routing-rules .awx-delete-rule:focus {
			border: 0;
			box-shadow: none;
			background: transparent;
			padding: 0;
			outline: none;
		}
	</style>
	<table class="widefat striped awx-routing-rules" style="max-width:820px">
		<thead>
			<tr>
				<th style="width:55%"><?php echo esc_html__( 'Match values', 'airwallex-online-payments-gateway' ); ?></th>
				<th><?php echo esc_html__( 'Destination account', 'airwallex-online-payments-gateway' ); ?></th>
				<th style="width:80px"></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $ruleRows as $airwallex_rule ) : ?>
			<tr>
				<td>
					<input type="text" name="match_values[]" form="awx-save-routing" class="regular-text awx-routing-match" value="<?php echo esc_attr( $airwallex_rule['match'] ); ?>" placeholder="<?php echo esc_attr( $matchPlaceholder ); ?>" />
					<span class="awx-routing-error" role="status" hidden style="color:#b32d2e;"></span>
				</td>
				<td>
					<select name="rule_account_id[]" form="awx-save-routing" class="awx-routing-account">
						<option value=""><?php echo esc_html__( '— none —', 'airwallex-online-payments-gateway' ); ?></option>
						<?php foreach ( $accountOptions as $airwallex_option ) : ?>
							<option value="<?php echo esc_attr( $airwallex_option['id'] ); ?>" <?php selected( $airwallex_rule['accountId'], $airwallex_option['id'] ); ?>>
								<?php echo esc_html( $airwallex_option['label'] ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
				<td class="awx-routing-delete">
					<button type="button" class="button-link button-link-delete awx-delete-rule"><?php echo esc_html__( 'Delete', 'airwallex-online-payments-gateway' ); ?></button>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p><button type="button" class="button" id="awx-add-rule"><?php echo esc_html__( 'Add rule', 'airwallex-online-payments-gateway' ); ?></button></p>

	<template id="awx-routing-rule-template">
		<tr>
			<td>
				<input type="text" name="match_values[]" form="awx-save-routing" class="regular-text awx-routing-match" value="" />
				<span class="awx-routing-error" role="status" hidden style="color:#b32d2e;"></span>
			</td>
			<td>
				<select name="rule_account_id[]" form="awx-save-routing" class="awx-routing-account">
					<option value=""><?php echo esc_html__( '— none —', 'airwallex-online-payments-gateway' ); ?></option>
					<?php foreach ( $accountOptions as $airwallex_option ) : ?>
						<option value="<?php echo esc_attr( $airwallex_option['id'] ); ?>">
							<?php echo esc_html( $airwallex_option['label'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td class="awx-routing-delete">
				<button type="button" class="button-link button-link-delete awx-delete-rule"><?php echo esc_html__( 'Delete', 'airwallex-online-payments-gateway' ); ?></button>
			</td>
		</tr>
	</template>

	<h3><?php echo esc_html__( 'Preview', 'airwallex-online-payments-gateway' ); ?></h3>
	<p class="description"><?php echo esc_html__( 'Try a country or currency against the rules on this page, including any order changes you have not saved yet.', 'airwallex-online-payments-gateway' ); ?></p>
	<p>
		<label for="awx-routing-preview-value" id="awx-routing-preview-label"><?php echo esc_html__( 'Shipping country', 'airwallex-online-payments-gateway' ); ?></label>
		<input type="text" id="awx-routing-preview-value" class="regular-text" style="width:8em" placeholder="GB" autocomplete="off" />
	</p>
	<p id="awx-routing-preview-result" class="description"></p>

	<p class="submit"><button type="submit" class="button button-primary" form="awx-save-routing"><?php echo esc_html__( 'Save routing', 'airwallex-online-payments-gateway' ); ?></button></p>
	<script>
		( function () {
			var matchCodes = <?php echo wp_json_encode( $matchCodes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
			var validationCopy = <?php echo wp_json_encode( $validationCopy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
			var previewCopy = <?php echo wp_json_encode( $previewCopy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
			var basis = document.getElementById( 'awx_routing_basis' );
			var enabled = document.getElementById( 'awx_routing_enabled' );
			var table = document.querySelector( '.awx-routing-rules' );
			var template = document.getElementById( 'awx-routing-rule-template' );
			var addButton = document.getElementById( 'awx-add-rule' );
			var previewValue = document.getElementById( 'awx-routing-preview-value' );
			var previewLabel = document.getElementById( 'awx-routing-preview-label' );
			var previewResult = document.getElementById( 'awx-routing-preview-result' );
			if ( ! table || ! template || ! addButton ) {
				return;
			}
			var tbody = table.querySelector( 'tbody' );

			function placeholderText() {
				return basis && 'currency' === basis.value ? 'GBP, EUR' : 'US, CA';
			}

			function previewPlaceholder() {
				return basis && 'currency' === basis.value ? 'GBP' : 'GB';
			}

			function syncPlaceholders() {
				document.querySelectorAll( '#awx-routing-guidance [data-basis]' ).forEach( function ( hint ) {
					hint.hidden = hint.dataset.basis !== codeType();
				} );
				tbody.querySelectorAll( '.awx-routing-match' ).forEach( function ( input ) {
					input.placeholder = placeholderText();
				} );
				if ( previewValue ) {
					previewValue.placeholder = previewPlaceholder();
				}
				if ( previewLabel && basis && previewCopy.labels[ basis.value ] ) {
					previewLabel.textContent = previewCopy.labels[ basis.value ];
				}
			}

			function codeType() {
				return basis && 'currency' === basis.value ? 'currency' : 'country';
			}
			function showValidation( input, message ) {
				var error = input.parentElement.querySelector( '.awx-routing-error' );
				input.setCustomValidity( message );
				input.setAttribute( 'aria-invalid', message ? 'true' : 'false' );
				error.textContent = message;
				error.hidden = ! message;
			}
			function syncValidationIds() {
				tbody.querySelectorAll( 'tr' ).forEach( function ( row, index ) {
					var error = row.querySelector( '.awx-routing-error' );
					error.id = 'awx-routing-error-' + index;
					row.querySelector( '.awx-routing-match' ).setAttribute( 'aria-describedby', error.id );
				} );
			}
			function validateInput( input, allowPartial ) {
				var tokens = input.value.split( ',' );
				var codeLength = 'currency' === codeType() ? 3 : 2;
				var invalid = tokens.some( function ( token, index ) {
					var code = token.trim().toUpperCase();
					if ( code === '' || Object.prototype.hasOwnProperty.call( matchCodes[ codeType() ], code ) ) {
						return false;
					}
					return ! ( allowPartial && index === tokens.length - 1 && code.length < codeLength && /^[A-Z]+$/.test( code ) );
				} );
				showValidation( input, invalid ? validationCopy[ codeType() ] : '' );
				return ! invalid;
			}
			function validateRules() {
				var valid = true;
				tbody.querySelectorAll( '.awx-routing-match' ).forEach( function ( input ) {
					valid = validateInput( input ) && valid;
				} );
				return valid;
			}

			function updatePreview() {
				if ( ! previewValue || ! previewResult ) {
					return;
				}
				var value = previewValue.value.trim().toUpperCase();
				if ( '' === value ) {
					previewResult.textContent = '';
					return;
				}
				var basisKey = basis ? basis.value : 'shipping_country';
				var signalLabel = previewCopy.labels[ basisKey ] || previewCopy.labels.shipping_country;
				if ( enabled && ! enabled.checked ) {
					previewResult.textContent = signalLabel + ' = ' + value + ' → ' + previewCopy.defaultAccount + ' (' + previewCopy.defaultNote + '). ' + previewCopy.routingOff;
					return;
				}
				var matched = '';
				tbody.querySelectorAll( 'tr' ).forEach( function ( row ) {
					if ( matched ) {
						return;
					}
					var matchInput = row.querySelector( '.awx-routing-match' );
					var accountSelect = row.querySelector( '.awx-routing-account' );
					if ( ! matchInput || ! accountSelect || '' === accountSelect.value ) {
						return;
					}
					matchInput.value.split( ',' ).forEach( function ( token ) {
						var code = token.trim().toUpperCase();
						if ( Object.prototype.hasOwnProperty.call( matchCodes[ codeType() ], code ) && code === value ) {
							var option = accountSelect.options[ accountSelect.selectedIndex ];
							matched = option ? option.text : accountSelect.value;
						}
					} );
				} );
				var accountText = matched ? matched : previewCopy.defaultAccount + ' (' + previewCopy.defaultNote + ')';
				previewResult.textContent = signalLabel + ' = ' + value + ' → ' + accountText;
			}

			addButton.addEventListener( 'click', function () {
				var row = template.content.firstElementChild.cloneNode( true );
				var input = row.querySelector( '.awx-routing-match' );
				if ( input ) {
					input.placeholder = placeholderText();
				}
				tbody.appendChild( row );
				syncValidationIds();
			} );

			tbody.addEventListener( 'click', function ( event ) {
				var deleteButton = event.target.closest( '.awx-delete-rule' );
				var row = event.target.closest( 'tr' );
				if ( ! deleteButton || ! row || ! tbody.contains( row ) ) {
					return;
				}
				row.remove();
				syncValidationIds();
				updatePreview();
			} );

			tbody.addEventListener( 'input', function ( event ) {
				if ( event.target.matches( '.awx-routing-match' ) ) {
					validateInput( event.target, true );
				}
				updatePreview();
			} );
			tbody.addEventListener( 'blur', function ( event ) {
				if ( event.target.matches( '.awx-routing-match' ) ) {
					validateInput( event.target );
				}
			}, true );
			tbody.addEventListener( 'change', updatePreview );
			if ( previewValue ) {
				previewValue.addEventListener( 'input', updatePreview );
			}
			if ( enabled ) {
				enabled.addEventListener( 'change', updatePreview );
			}
			if ( basis ) {
				basis.addEventListener( 'change', function () {
					syncPlaceholders();
					tbody.querySelectorAll( '.awx-routing-match' ).forEach( function ( input ) {
						input.value = '';
					} );
					tbody.querySelectorAll( '.awx-routing-account' ).forEach( function ( select ) {
						select.value = '';
					} );
					validateRules();
					updatePreview();
				} );
			}
			document.addEventListener( 'submit', function ( event ) {
				if ( event.target.id === 'awx-save-routing' && ! validateRules() ) {
					event.preventDefault();
				}
			}, true );
			syncPlaceholders();
			syncValidationIds();
			validateRules();
		} )();
	</script>
</div>
