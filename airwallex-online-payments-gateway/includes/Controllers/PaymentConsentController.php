<?php

namespace Airwallex\Controllers;

if (!defined('ABSPATH')) {
	exit;
}

use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Gateways\AirwallexGatewayTrait;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\Gateways\Card;
use Airwallex\PayappsPlugin\CommonLibrary\Cache\CacheManager;
use Exception;

class PaymentConsentController {

	use AirwallexGatewayTrait;

	protected $cacheService;
	protected $orderService;

	public function __construct() {
		$this->cacheService = CacheManager::getInstance();
		$this->orderService = OrderService::getInstance();
	}

	public function syncAllConsents() {
		check_ajax_referer( 'wc-airwallex-sync-all-consents', 'security' );

		if ( ! is_user_logged_in() || ! current_user_can('administrator') || !function_exists('wcs_get_subscriptions') ) {
			wp_send_json_error(['message' => 'Access denied.']);
			return;
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long-running consent sync over potentially thousands of subscriptions; needs to bypass the default 30s PHP timeout.
		set_time_limit(0);
		$paged = 1;
		$maxPages = 1000;
		$done = [];
		try {
			while ($paged <= $maxPages) {
				$subscriptions = wcs_get_subscriptions(['subscriptions_per_page' => 100, 'paged' => $paged]);
				if (count($subscriptions) === 0) {
					break;
				}
				$paged++;

				foreach ($subscriptions as $subscription) {
					$wpUserId = (int) $subscription->get_customer_id( '' );
					$airwallexCustomerId = $subscription->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, true );
					if ($wpUserId <= 0 || empty($airwallexCustomerId)) continue;
					// The consents belong to the subscription's account, so the
					// listing has to run there. The same customer id can exist on
					// more than one account, so the account is part of the key too.
					$account   = $this->subscriptionAccount( $subscription );
					$accountId = $account instanceof ConnectedAccount ? $account->getAccountId() : '';
					$doneKey   = "$wpUserId-$airwallexCustomerId-$accountId";
					if (isset($done[$doneKey])) continue;
					$sync = function () use ($airwallexCustomerId, $wpUserId) {
						Card::getInstance()->syncSaveCards($airwallexCustomerId, $wpUserId);
					};
					if ($account instanceof ConnectedAccount) {
						ClientFactory::withAccount($account, $sync);
					} else {
						$sync();
					}
					$done[$doneKey] = true;
				}
			}
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Failed to sync payment consents.',
				LogService::exceptionMetadata( $e ),
				'card',
				RemoteLog::ON_SAVE_CARD_ERROR
			);
			wp_send_json([
				'success' => false,
				'message' => __( 'Failed to sync payment consents. Please try again.', 'airwallex-online-payments-gateway' ),
			]);
			return;
		}
		wp_send_json([
			'success' => true,
		]);
	}
}
