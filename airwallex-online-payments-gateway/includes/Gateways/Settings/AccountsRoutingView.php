<?php

namespace Airwallex\Gateways\Settings;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\RoutingRules;
use Airwallex\Services\Util;
use Airwallex\Services\WebhookProvisioningService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccountsRoutingView {

	public static function renderAccounts() {
		$repository       = new AccountRepository();
		$env              = Util::getEnvironment();
		$hasRegistry      = $repository->registryExists();
		$accounts         = $repository->listAccounts( $env );
		$defaultAccountId = $repository->getDefaultAccountId( $env );
		$postUrl          = admin_url( 'admin-post.php' );
		$notice           = self::redirectNotice();
		$secretMask       = APISettings::SECRET_MASK;
		$accountRows      = array();
		foreach ( $accounts as $account ) {
			$accountId   = $account->getAccountId();
			$isDefault   = $accountId === $defaultAccountId;
			$accountName = $account->getAccountName();
			if ( '' === $accountName && $isDefault ) {
				$accountName = __( '[Default Account]', 'airwallex-online-payments-gateway' );
			}
			$accountRows[] = array(
				'id'               => $accountId,
				'name'             => $accountName,
				'rawName'          => $account->getAccountName(),
				'isDefault'        => $isDefault,
				'clientId'         => $account->getClientId(),
				'apiKey'           => '' !== $account->getApiKey() ? $secretMask : '',
				'canEdit'          => $hasRegistry && '' !== $accountId,
				'canChangeDefault' => $hasRegistry && ! $isDefault,
				'webhookMissing'   => $account->hasCredentials() && ( '' === trim( $account->getWebhookSecret() ) || WebhookProvisioningService::hasCachedWebhookFailure( $account, $env ) ),
				'updateFormId'     => 'awx-update-account-' . $accountId,
				'defaultFormId'    => 'awx-default-account-' . $accountId,
				'removeFormId'     => 'awx-remove-account-' . $accountId,
			);
		}

		include AIRWALLEX_PLUGIN_PATH . 'html/admin/accounts.php';

		// These forms must live outside WooCommerce's #mainform. A form nested inside
		// it is discarded by the browser, so its button submits the settings page and
		// nothing is saved.
		$nonce            = AccountsSettings::NONCE;
		$actionAdd        = AccountsSettings::ACTION_ADD;
		$actionUpdate     = AccountsSettings::ACTION_UPDATE;
		$actionSetDefault = AccountsSettings::ACTION_SET_DEFAULT;
		$actionRemove     = AccountsSettings::ACTION_REMOVE;
		add_action(
			'woocommerce_after_settings_checkout',
			static function () use ( $accountRows, $postUrl, $hasRegistry, $nonce, $actionAdd, $actionUpdate, $actionSetDefault, $actionRemove ) {
				include AIRWALLEX_PLUGIN_PATH . 'html/admin/accounts-forms.php';
			}
		);
	}

	public static function renderRouting() {
		$env                 = Util::getEnvironment();
		$repository          = new AccountRepository();
		$accounts            = $repository->listAccounts( $env );
		$routing             = RoutingRules::load( $env );
		$postUrl             = admin_url( 'admin-post.php' );
		$notice              = self::redirectNotice();
		$defaultAccount      = $repository->getDefault( $env );
		$defaultAccountLabel = $defaultAccount ? self::accountLabel( $defaultAccount ) : '';
		$basisLabels         = array(
			RoutingRules::BASIS_SHIPPING_COUNTRY => __( 'Shipping address country (recommended)', 'airwallex-online-payments-gateway' ),
			RoutingRules::BASIS_BILLING_COUNTRY  => __( 'Billing address country', 'airwallex-online-payments-gateway' ),
			RoutingRules::BASIS_CURRENCY         => __( 'Checkout currency', 'airwallex-online-payments-gateway' ),
		);
		$accountOptions      = array();
		foreach ( $accounts as $account ) {
			$accountOptions[] = array(
				'id'    => $account->getAccountId(),
				'label' => self::accountLabel( $account ),
			);
		}
		$ruleRows = array();
		foreach ( $routing->getRules() as $rule ) {
			$ruleRows[] = array(
				'match'     => ! empty( $rule['match'] ) && is_array( $rule['match'] ) ? implode( ', ', $rule['match'] ) : '',
				'accountId' => isset( $rule['account_id'] ) ? $rule['account_id'] : '',
			);
		}
		$matchPlaceholder = RoutingRules::BASIS_CURRENCY === $routing->getBasis() ? 'GBP, EUR' : 'US, CA';
		$previewCopy      = array(
			'labels'         => array(
				'shipping_country' => __( 'Shipping country', 'airwallex-online-payments-gateway' ),
				'billing_country'  => __( 'Billing country', 'airwallex-online-payments-gateway' ),
				'currency'         => __( 'Currency', 'airwallex-online-payments-gateway' ),
			),
			'defaultAccount' => $defaultAccountLabel,
			'defaultNote'    => __( 'default account', 'airwallex-online-payments-gateway' ),
			'routingOff'     => __( 'Routing is off. Every order uses the default account.', 'airwallex-online-payments-gateway' ),
		);

		$matchCodes = array(
			'country'  => RoutingRules::validMatchCodes( RoutingRules::BASIS_SHIPPING_COUNTRY ),
			'currency' => RoutingRules::validMatchCodes( RoutingRules::BASIS_CURRENCY ),
		);
		$validationCopy = array(
			'country'  => __( 'Enter valid country codes from the reference list.', 'airwallex-online-payments-gateway' ),
			'currency' => __( 'Enter valid currency codes from the reference list.', 'airwallex-online-payments-gateway' ),
		);

		include AIRWALLEX_PLUGIN_PATH . 'html/admin/routing.php';

		// This form must live outside WooCommerce's #mainform. A nested form is discarded by the browser.
		$nonce  = RoutingSettings::NONCE;
		$action = RoutingSettings::ACTION;
		add_action(
			'woocommerce_after_settings_checkout',
			static function () use ( $postUrl, $nonce, $action ) {
				include AIRWALLEX_PLUGIN_PATH . 'html/admin/routing-form.php';
			}
		);
	}

	private static function accountLabel( $account ): string {
		return '' !== $account->getAccountName() ? $account->getAccountName() : $account->getAccountId();
	}

	private static function redirectNotice(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of a redirect status.
		$status  = isset( $_GET['awx_status'] ) && is_string( $_GET['awx_status'] ) ? sanitize_text_field( wp_unslash( $_GET['awx_status'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- rawurldecode must run before sanitize_text_field so encoded characters are filtered.
		$message = isset( $_GET['awx_message'] ) && is_string( $_GET['awx_message'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['awx_message'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return array(
			'message' => $message,
			'class'   => 'success' === $status ? 'notice-success' : 'notice-error',
		);
	}
}
