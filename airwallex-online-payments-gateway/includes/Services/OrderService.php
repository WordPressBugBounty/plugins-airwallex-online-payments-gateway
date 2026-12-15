<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Gateways\Card;
use Airwallex\Gateways\ExpressCheckout;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\AbstractApi;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Exception;
use WC_Order;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Customer\Retrieve as RetrieveCustomer;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Util\AmountHelper;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Capture as CapturePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Customer\Create as CreateAirwallexCustomer;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\Services\LogService;

class OrderService {
    protected static ?self $instance = null;

    private static array $resolvedCustomerIds = array();

    const META_KEY_PREFIX_PAYMENT_PROCESSED = 'airwallex_payment_processed_';
    const META_KEY_INTENT_ID = '_tmp_airwallex_payment_intent';
    const META_KEY_ORDER_ORIGINAL_CURRENCY = '_tmp_airwallex_order_original_currency';
    const META_KEY_ORDER_ORIGINAL_AMOUNT = '_tmp_airwallex_order_original_amount';
    const META_KEY_AIRWALLEX_CUSTOMER_ID = 'airwallex_customer_id';
    const META_KEY_AIRWALLEX_CONSENT_ID = 'airwallex_consent_id';
    const META_KEY_AIRWALLEX_PAYMENT_METHOD_TYPE = 'airwallex_payment_method_type';
    const META_KEY_AIRWALLEX_GATEWAY_ID = 'airwallex_gateway_id';
    const META_KEY_CHECKOUT_SESSION = '_airwallex_checkout_session_id';
    const META_KEY_AIRWALLEX_PAYMENT_CLIENT_RATE = '_tmp_airwallex_payment_client_rate';
    const META_KEY_PPCP_PAYPAL_ORDER_ID = '_ppcp_paypal_order_id';
    const META_KEY_UPSELL_CONSUMED_PAYMENT_INTENTS = '_airwallex_upsell_consumed_payment_intents';
    const META_REFUND_ID = '_airwallex_refund_id_';

    public static function getInstance(): self {
        if ( ! isset( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getOrderMetaTableName(): string {
        if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
            return (string) OrdersTableDataStore::get_meta_table_name();
        }
        global $wpdb;
        return (string) $wpdb->postmeta;
    }

    public function getOrderIdColumnNameFromMetaTable(): string {
        if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
            return 'order_id';
        }
        return 'post_id';
    }

	public static function getRefundOrderMetaKey( $refundId ): string {
		return self::META_REFUND_ID . $refundId;
	}

	public function getRefundRequestId( $order, $amount, $reason = '' ): string {
		$currency        = (string) $order->get_currency();
		$decimalPlaces   = StructPaymentIntent::CURRENCY_TO_DECIMAL[ strtoupper( $currency ) ] ?? 2;
		$formattedAmount = AmountHelper::formatAmount( (float) $amount, $currency );

		// Client ID and UTC date keep this id from matching another platform that
		// hashes the same order, amount and reason. Same-day retries stay idempotent.
		$fingerprint = implode(
			'|',
			array(
				$order->get_id(),
				number_format( $formattedAmount, $decimalPlaces, '.', '' ),
				(string) $reason,
				$this->countMatchingRefunds( $order, $amount, $reason ),
				Util::getClientId(),
				gmdate( 'Y-m-d' ),
			)
		);

		return 'awx_wc_refund_' . md5( $fingerprint );
	}

	public function getOrderRefundLockName( $orderId ): string {
		return 'awx_refund_order_' . (int) $orderId;
	}

	public function acquireOrderRefundLock( $orderId ): bool {
		global $wpdb;

		$orderId = (int) $orderId;
		if ( $orderId <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory lock; must not be cached.
		$acquired = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT GET_LOCK(%s, %d)',
				$this->getOrderRefundLockName( $orderId ),
				0
			)
		);

		return '1' === (string) $acquired;
	}

	public function releaseOrderRefundLock( $orderId ): void {
		global $wpdb;

		$orderId = (int) $orderId;
		if ( $orderId <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the connection-scoped advisory lock.
		$wpdb->get_var(
			$wpdb->prepare(
				'SELECT RELEASE_LOCK(%s)',
				$this->getOrderRefundLockName( $orderId )
			)
		);
	}

	public function reloadOrder( $orderId ) {
		$orderId = (int) $orderId;

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $orderId );
		}

		if ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $orderId );
			} catch ( \Throwable $e ) {
				LogService::getInstance()->debug( 'Order cache clear skipped.', LogService::exceptionMetadata( $e, array( 'order_id' => $orderId ) ) );
			}
		}

		$order = wc_get_order( $orderId );
		if ( $order && method_exists( $order, 'read_meta_data' ) ) {
			$order->read_meta_data( true );
		}

		return $order;
	}

	public function countMatchingRefunds( $order, $amount, $reason = '' ): int {
		return count( $this->matchingRefundValues( $order, $amount, $reason ) );
	}

	private function matchingRefundValues( $order, $amount, $reason ): array {
		$currency        = (string) $order->get_currency();
		$formattedAmount = AmountHelper::formatAmount( (float) $amount, $currency );
		$reason          = (string) $reason;
		$matches         = array();

		foreach ( $order->get_meta_data() as $meta ) {
			$key   = is_object( $meta ) ? ( $meta->key ?? '' ) : ( $meta['key'] ?? '' );
			$value = is_object( $meta ) ? ( $meta->value ?? null ) : ( $meta['value'] ?? null );
			if ( 0 !== strpos( (string) $key, self::META_REFUND_ID ) || ! is_array( $value ) ) {
				continue;
			}
			if ( ! isset( $value['amount'] ) ) {
				continue;
			}
			if ( (string) ( $value['reason'] ?? '' ) !== $reason ) {
				continue;
			}
			if ( Util::amountsEqualAtCurrencyPrecision( (float) $value['amount'], $formattedAmount, $currency ) ) {
				$matches[] = $value;
			}
		}

		return $matches;
	}

	/**
	 * Get order by payment intent ID
	 *
	 * @param $paymentIntentId
	 * @return WC_Order|null
	 */
	public function getOrderByPaymentIntentId( $paymentIntentId ) {
		if ( ! is_string( $paymentIntentId ) || '' === trim( $paymentIntentId ) ) {
			return null;
		}
		global $wpdb;
		$orderId = null;
		if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS enabled
			$ordersTable = esc_sql( OrdersTableDataStore::get_orders_table_name() );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct order lookup by payment intent ID; table name from trusted WC class, escaped via esc_sql(); cannot be cached as order rows mutate during payment processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name interpolated from trusted WC class, escaped via esc_sql().
					"SELECT id FROM {$ordersTable}
					WHERE
						type = 'shop_order'
							AND
						payment_method LIKE %s
							AND
						transaction_id = %s",
					array(
						'airwallex_%',
						$paymentIntentId,
					)
				)
			);
			if ( $row ) {
				$orderId = (int) $row->id;
			}
		} else {
			// HPOS disabled
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct order lookup by payment intent ID; table names from trusted $wpdb properties; cannot be cached as order rows mutate during payment processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'
					SELECT p.ID FROM ' . $wpdb->posts . ' p
						JOIN ' . $wpdb->postmeta . " pm ON (p.ID = pm.post_id AND pm.meta_key = '_transaction_id')
						JOIN " . $wpdb->postmeta . " pm_payment ON (p.ID = pm_payment.post_id AND pm_payment.meta_key = '_payment_method' AND pm_payment.meta_value LIKE %s)
					WHERE
						p.post_type = 'shop_order'
							AND
						pm.meta_value = %s",
					array(
						'airwallex_%',
						$paymentIntentId,
					)
				)
			);
			if ( $row ) {
				$orderId = (int) $row->ID;
			}
		}

		if ( $orderId ) {
			$order = wc_get_order( $orderId );
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}
		return null;
	}

	public function getRefundByAmountAndTime( $orderId, $amount ) {
		global $wpdb;

		$startTime       = ( new \DateTime( 'now - 600 seconds', new \DateTimeZone( '+0000' ) ) )->format( 'Y-m-d H:i:s' );
		$endTime         = ( new \DateTime( 'now + 600 seconds', new \DateTimeZone( '+0000' ) ) )->format( 'Y-m-d H:i:s' );
		$decimals        = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$formattedAmount = number_format( (float) $amount, $decimals, '.', '' );

		if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS enabled

			$ordersTable = esc_sql( OrdersTableDataStore::get_orders_table_name() );
			$metaTable   = esc_sql( OrdersTableDataStore::get_meta_table_name() );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct refund lookup by amount/time window; table names from trusted WC class, escaped via esc_sql(); cannot be cached as refund rows mutate during refund processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names interpolated from trusted WC class, escaped via esc_sql().
					"SELECT o.id FROM {$ordersTable} o JOIN {$ordersTable} o_parent ON (o.parent_order_id = o_parent.id) JOIN {$metaTable} pm ON (o.id = pm.order_id AND pm.meta_key = '_refund_amount') LEFT JOIN {$metaTable} pm_refund_id ON (o.id = pm_refund_id.order_id AND pm_refund_id.meta_key = '_airwallex_refund_id')
							WHERE
								o_parent.payment_method LIKE %s
									AND
								o.type = 'shop_order_refund'
									AND
								o.parent_order_id = %s
									AND
								o.date_created_gmt > %s
									AND
								o.date_created_gmt < %s
									AND
								pm.meta_value = %s
									AND
								pm_refund_id.meta_value IS NULL",
					array(
						'airwallex_%',
						$orderId,
						$startTime,
						$endTime,
						$formattedAmount,
					)
				)
			);
			if ( $row ) {
				return $row->id;
			}
		} else {
			// HPOS disabled

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct refund lookup by amount/time window; table names from trusted $wpdb properties; cannot be cached as refund rows mutate during refund processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT p.ID FROM
							 ' . $wpdb->posts . ' p
							 JOIN ' . $wpdb->postmeta . " pm ON (p.ID = pm.post_id AND pm.meta_key = '_refund_amount')
							 JOIN " . $wpdb->postmeta . " pm_payment ON (p.post_parent = pm_payment.post_id AND pm_payment.meta_key = '_payment_method' AND  pm_payment.meta_value LIKE %s)
							 LEFT JOIN " . $wpdb->postmeta . " pm_refund_id ON (p.ID = pm_refund_id.post_id AND pm_refund_id.meta_key = '_airwallex_refund_id')
							WHERE
								p.post_type = 'shop_order_refund'
									AND
								p.post_parent = %s
									AND
								p.post_date_gmt > %s
									AND
								p.post_date_gmt < %s
									AND
								pm.meta_value = %s
									AND
								pm_refund_id.meta_value IS NULL",
					array(
						'airwallex_%',
						$orderId,
						$startTime,
						$endTime,
						$formattedAmount,
					)
				)
			);
			if ( $row ) {
				return $row->ID;
			}
		}

		return null;
	}

	/**
	 * Get WC refund id by airwallex refund ID
	 *
	 * @param string $refundId
	 * @return null|string
	 */
	public function getRefundIdByAirwallexRefundId( $refundId ) {
		if ( ! is_string( $refundId ) || '' === trim( $refundId ) ) {
			return null;
		}
		global $wpdb;
		if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS enabled
			$ordersTable = esc_sql( OrdersTableDataStore::get_orders_table_name() );
			$metaTable   = esc_sql( OrdersTableDataStore::get_meta_table_name() );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct refund-row lookup by airwallex refund ID; table names from trusted WC class, escaped via esc_sql(); cannot be cached as refund rows mutate during refund processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names interpolated from trusted WC class, escaped via esc_sql().
					"SELECT o.id FROM {$ordersTable} o JOIN {$metaTable} pm ON (o.id = pm.order_id AND pm.meta_key = '_airwallex_refund_id')
						WHERE
							o.type = 'shop_order_refund'
								AND
							pm.meta_value = %s",
					array(
						$refundId,
					)
				)
			);
			if ( $row ) {
				return $row->id;
			}
		} else {
			// HPOS disabled
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct refund-row lookup by airwallex refund ID; table names from trusted $wpdb properties; cannot be cached as refund rows mutate during refund processing.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'
						SELECT p.ID FROM ' . $wpdb->posts . ' p
							JOIN ' . $wpdb->postmeta . " pm ON (p.ID = pm.post_id AND pm.meta_key = '_airwallex_refund_id')
						WHERE
							p.post_type = 'shop_order_refund'
								AND
							pm.meta_value = %s",
					array(
						$refundId,
					)
				)
			);
			if ( $row ) {
				return $row->ID;
			}
		}
		return null;
	}

	/**
	 * Get WC order by airwallex refund ID
	 *
	 * @param string $refundId
	 * @return bool|WC_Order
	 */
	public function getOrderByAirwallexRefundId( $refundId ) {
		if ( ! is_string( $refundId ) || '' === trim( $refundId ) ) {
			return false;
		}
		global $wpdb;
		if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS enabled
			$ordersTable = esc_sql( OrdersTableDataStore::get_orders_table_name() );
			$metaTable   = esc_sql( OrdersTableDataStore::get_meta_table_name() );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct order lookup by airwallex refund meta; table names from trusted WC class, escaped via esc_sql(); cannot be cached as the meta is written during refund processing.
			$orderId = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names interpolated from trusted WC class, escaped via esc_sql().
					"SELECT wc_order.id FROM {$ordersTable} wc_order INNER JOIN {$metaTable} order_meta ON wc_order.id = order_meta.order_id
						WHERE wc_order.type = 'shop_order' AND order_meta.meta_key = %s",
					self::getRefundOrderMetaKey($refundId)
				)
			);
		} else {
			// HPOS disabled
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct order lookup by airwallex refund meta; table names from trusted $wpdb properties; cannot be cached as the meta is written during refund processing.
			$orderId = $wpdb->get_var(
				$wpdb->prepare(
					"
						SELECT wc_order.ID
						FROM {$wpdb->posts} wc_order
						INNER JOIN {$wpdb->postmeta} order_meta ON wc_order.ID = order_meta.post_id
						WHERE wc_order.post_type = 'shop_order' AND order_meta.meta_key = %s",
					self::getRefundOrderMetaKey($refundId)
				)
			);
		}

		return empty( $orderId ) ? false : wc_get_order( $orderId );
	}

	/**
	 * Get airwallex customer ID
	 *
	 * A customer belongs to one connected account, so the caller must say which
	 * account it means. Pass $account whenever it is known; callers that leave
	 * it out fall back to the account ClientFactory currently holds, which is
	 * only correct when the account was activated immediately before this call.
	 *
	 * @param int                   $wordpressCustomerId
	 * @param ConnectedAccount|null $account
	 * @return int|mixed
	 * @throws Exception
	 */
	public function getAirwallexCustomerId( $wordpressCustomerId, $account = null, $env = '' ) {
		$wordpressCustomerId = (int) $wordpressCustomerId;
		// Even for guests buying subscriptions or Autoship items, WooCommerce
		// creates and authenticates the WP user in process_customer() before
		// invoking process_payment(), so a valid caller always has an ID > 0.
		if ( $wordpressCustomerId <= 0 ) {
			throw new Exception( 'A positive WordPress customer ID is required.' );
		}
		$explicitEnv = '' !== (string) $env;
		$env         = $explicitEnv ? Util::normalizeEnvironment( $env ) : Util::getEnvironment();
		if ( ! $account instanceof ConnectedAccount && $explicitEnv ) {
			$account = ( new AccountRepository() )->getDefault( $env );
		}
		$accountId = $this->customerAccountId( $account );
		$cacheKey  = (string) $wordpressCustomerId . '|' . $accountId;
		if ( '' === $accountId ) {
			$cacheKey .= '|' . $env;
		}
		if ( array_key_exists( $cacheKey, self::$resolvedCustomerIds ) ) {
			return self::$resolvedCustomerIds[ $cacheKey ];
		}
		$resolve = function () use ( $wordpressCustomerId, $accountId, $env ) {
			$legacyKey = '' !== $accountId ? 'airwallex_customer_id_' . $accountId : 'airwallex_customer_id';
			$suffix    = ( '' !== $accountId ? '_' . $accountId : '' )
				. ( Util::isSandboxEnvironment( $env ) ? '_sandbox' : '' );
			$metaKey   = 'airwallex_customer_id' . $suffix;

			$airwallexCustomerId = get_user_meta( $wordpressCustomerId, $metaKey, true );
			if ( $airwallexCustomerId && $this->customerExistsOnCurrentAccount( $airwallexCustomerId ) ) {
				return $airwallexCustomerId;
			}
			if ( $airwallexCustomerId ) {
				delete_user_meta( $wordpressCustomerId, $metaKey );
				LogService::getInstance()->debug( 'Airwallex customer ' . $airwallexCustomerId . ' was not found on the current account. Creating a new customer.' );
			}
			if ( $metaKey !== $legacyKey ) {
				$legacyCustomerId = get_user_meta( $wordpressCustomerId, $legacyKey, true );
				if ( $legacyCustomerId && $this->customerExistsOnCurrentAccount( $legacyCustomerId, false ) ) {
					update_user_meta( $wordpressCustomerId, $metaKey, $legacyCustomerId );
					return $legacyCustomerId;
				}
			}
			$customer            = ( new CreateAirwallexCustomer() )->setCustomerId( (string) $wordpressCustomerId )->send();
			$airwallexCustomerId = $customer->getId();
			update_user_meta( $wordpressCustomerId, $metaKey, $airwallexCustomerId );
			return $airwallexCustomerId;
		};
		// Reading and creating the customer must use the account the meta key
		// names, not whichever account the global config holds.
		$airwallexCustomerId = $account instanceof ConnectedAccount
			? ClientFactory::withAccount( $account, $resolve, $env )
			: $resolve();
		self::$resolvedCustomerIds[ $cacheKey ] = $airwallexCustomerId;
		return $airwallexCustomerId;
	}

	/**
	 * A stored customer id from another account comes back as resource_not_found.
	 * Any other failure leaves the stored id in place.
	 *
	 * @param string $customerId
	 * @return bool
	 */
	private function customerExistsOnCurrentAccount( $customerId, bool $failOpen = true ) {
		try {
			( new RetrieveCustomer() )->setCustomerId( (string) $customerId )->send();
			return true;
		} catch ( \Throwable $e ) {
			$error      = json_decode( $e->getMessage(), true );
			$errorCode  = is_array( $error ) && isset( $error['code'] ) ? (string) $error['code'] : '';
			$statusCode = (int) $e->getCode();
			if ( ! $failOpen ) {
				if (
					in_array(
						$errorCode,
						array(
							AbstractApi::ERROR_RESOURCE_NOT_FOUND,
							AbstractApi::ERROR_NOT_FOUND,
							AbstractApi::ERROR_UNAUTHORIZED,
							AbstractApi::ERROR_VALIDATION_ERROR,
						),
						true
					)
					|| in_array( $statusCode, array( 400, 401, 403, 404 ), true )
				) {
					return false;
				}
				throw $e;
			}
			if ( AbstractApi::ERROR_RESOURCE_NOT_FOUND === $errorCode ) {
				return false;
			}
			return true;
		}
	}

	/**
	 * Account that owns the customer record, as an account id.
	 *
	 * @param ConnectedAccount|null $account
	 * @return string
	 */
	private function customerAccountId( $account ) {
		if ( $account instanceof ConnectedAccount && '' !== $account->getAccountId() ) {
			return $account->getAccountId();
		}
		$current = ClientFactory::current();
		if ( $current instanceof ConnectedAccount && '' !== $current->getAccountId() ) {
			return $current->getAccountId();
		}
		$merchantInfo = Util::getMerchantInfoFromJwtToken();
		if ( $merchantInfo && ! empty( $merchantInfo['accountId'] ) ) {
			return (string) $merchantInfo['accountId'];
		}
		return '';
	}

	/**
	 * Customer id for the account an order is routed to. Use this instead of
	 * relying on an earlier ClientFactory call having set the right account.
	 *
	 * @param int    $wordpressCustomerId
	 * @param object $order
	 * @param string $env
	 * @return int|mixed
	 * @throws Exception
	 */
	public function getAirwallexCustomerIdForOrder( $wordpressCustomerId, $order, $env = '' ) {
		$wordpressCustomerId = (int) $wordpressCustomerId;
		if ( is_object( $order ) ) {
			$orderCustomerId = is_callable( array( $order, 'get_customer_id' ) )
				? (int) $order->get_customer_id( '' )
				: ( is_callable( array( $order, 'get_user_id' ) ) ? (int) $order->get_user_id( '' ) : $wordpressCustomerId );
			if ( $orderCustomerId !== $wordpressCustomerId ) {
				throw new Exception( 'WordPress customer ID does not match the order owner.' );
			}
		}
		$account = ( new AccountRepository() )->getForOrder( $order, $env );
		return $this->getAirwallexCustomerId( $wordpressCustomerId, $account, $env );
	}

	/**
	 * Customer id for a specific account id. Falls back to the implicit current
	 * account when the id is not in the registry.
	 *
	 * @param int    $wordpressCustomerId
	 * @param string $accountId
	 * @param string $env
	 * @return int|mixed
	 * @throws Exception
	 */
	public function getAirwallexCustomerIdForAccountId( $wordpressCustomerId, $accountId, $env = '' ) {
		$account = '' !== (string) $accountId
			? ( new AccountRepository() )->getByAccountId( $accountId, $env )
			: null;
		return $this->getAirwallexCustomerId( $wordpressCustomerId, $account, $env );
	}

	public function containsSubscription( $orderId ): bool {
		return ( function_exists( 'wcs_order_contains_subscription' ) && ( wcs_order_contains_subscription( $orderId ) || wcs_is_subscription( $orderId ) || wcs_order_contains_renewal( $orderId ) ) );
	}

	protected function getPendingPaymentOrdersIds() {
		global $wpdb;

		$cutoffGmt = gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) );
		$cursor    = max( 0, (int) get_option( 'airwallex_pending_order_poll_cursor', 0 ) );

		if ( class_exists(OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			// HPOS enabled
			$ordersTable = esc_sql( OrdersTableDataStore::get_orders_table_name() );
			$metaTable   = esc_sql( OrdersTableDataStore::get_meta_table_name() );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cron-driven scan for pending Airwallex orders; table names from trusted WC class, escaped via esc_sql(); cannot be cached as we need fresh status each tick.
			$ordersIds = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names interpolated from trusted WC class, escaped via esc_sql().
					"SELECT wc_order.id FROM {$ordersTable} wc_order LEFT JOIN {$metaTable} order_meta_intent_not_found ON (wc_order.id = order_meta_intent_not_found.order_id AND order_meta_intent_not_found.meta_key = '_airwallex_payment_intent_not_found')
					WHERE
						payment_method = 'airwallex_card'
							AND
						type = 'shop_order'
							AND
						status = 'wc-pending'
							AND
						wc_order.date_created_gmt >= %s
							AND
						order_meta_intent_not_found.meta_value IS NULL
							AND
						(%d = 0 OR wc_order.id < %d)
					ORDER BY wc_order.id DESC
					LIMIT 100",
					$cutoffGmt,
					$cursor,
					$cursor
				)
			);
		} else {
			// HPOS disabled
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cron-driven scan for pending Airwallex orders; table names from trusted $wpdb properties; cannot be cached as we need fresh status each tick.
			$ordersIds = $wpdb->get_col(
				$wpdb->prepare(
					'
					SELECT p.ID FROM ' . $wpdb->posts . ' p
						JOIN ' . $wpdb->postmeta . " pm ON (p.ID = pm.post_id AND pm.meta_key = '_payment_method' AND pm.meta_value = 'airwallex_card')
						LEFT JOIN " . $wpdb->postmeta . " pm_intent_not_found ON (p.ID = pm_intent_not_found.post_id AND pm_intent_not_found.meta_key = '_airwallex_payment_intent_not_found')
					WHERE
						p.post_type = 'shop_order'
							AND
						p.post_status = 'wc-pending'
							AND
						p.post_date_gmt >= %s
							AND
						pm_intent_not_found.meta_value IS NULL
							AND
						(%d = 0 OR p.ID < %d)
					ORDER BY p.ID DESC
					LIMIT 100",
					$cutoffGmt,
					$cursor,
					$cursor
				)
			);
		}

		if ( ! is_array( $ordersIds ) ) {
			return array();
		}
		// Advance past skipped orders too; offsets drift when reconciled orders leave the pending set.
		update_option( 'airwallex_pending_order_poll_cursor', count( $ordersIds ) >= 100 ? min( array_map( 'intval', $ordersIds ) ) : 0, false );
		return $ordersIds;
	}

	public function checkPendingTransactions() {
		static $isStarted;
		if ( empty( $isStarted ) ) {
			$isStarted = true;
		} else {
			return;
		}

		$logService        = LogService::getInstance();
		$accountRepository = new AccountRepository();
		$ordersIds         = $this->getPendingPaymentOrdersIds();
		foreach ( $ordersIds as $orderId ) {
			$order = wc_get_order( (int) $orderId );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$paymentIntentId = $order->get_transaction_id() ?: (string) $order->get_meta( self::META_KEY_INTENT_ID );
			if ( '' === $paymentIntentId ) {
				continue;
			}
			$paymentMethod = ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() )
				? $order->get_payment_method()
				: $order->get_meta( '_payment_method' );
			if ( Card::GATEWAY_ID !== $paymentMethod ) {
				continue;
			}
			try {
				ClientFactory::withAccount(
					$accountRepository->getForOrder( $order ),
					function () use ( $order, $paymentIntentId, $logService ) {
						try {
							/** @var StructPaymentIntent $paymentIntent */
							$paymentIntent = ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntentId )->send();
						} catch ( Exception $e ) {
							$error = json_decode( $e->getMessage(), true );
							if ( is_array( $error ) && isset( $error['code'] ) && AbstractApi::ERROR_RESOURCE_NOT_FOUND === $error['code'] ) {
								$order->update_meta_data( '_airwallex_payment_intent_not_found', true );
								$order->save();
							}
							$logService->error(
								'Pending transaction intent retrieval failed.',
								LogService::exceptionMetadata(
									$e,
									array(
										'order_id'          => $order->get_id(),
										'payment_intent_id' => $paymentIntentId,
									)
								),
								'',
								RemoteLog::ON_API_REQUEST_ERROR
							);
							return;
						}
						if ( StructPaymentIntent::STATUS_CANCELLED === $paymentIntent->getStatus() ) {
							$order->update_meta_data( '_airwallex_payment_intent_not_found', true );
							$order->save();
							return;
						}
						try {
							$this->setPaymentSuccess( $order, $paymentIntent, __METHOD__ );
						} catch ( Exception $e ) {
							$logService->error(
								'Pending transaction order status update failed.',
								LogService::exceptionMetadata(
									$e,
									array(
										'order_id'          => $order->get_id(),
										'payment_intent_id' => $paymentIntentId,
									)
								),
								'',
								RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
							);
						}
					}
				);
			} catch ( Exception $e ) {
				$logService->error(
					'Pending transaction check failed.',
					LogService::exceptionMetadata(
						$e,
						array(
							'order_id'          => $order->get_id(),
							'payment_intent_id' => $paymentIntentId,
						)
					),
					'',
					RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
				);
			}
		}
	}

	public function update_consent($paymentIntent, $order)
	{
		/** @var StructPaymentIntent $paymentIntent */
		$orderId = $order->get_id();
		if ( $paymentIntent->getPaymentConsentId() ) {
			$order->update_meta_data( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, $paymentIntent->getPaymentConsentId() );
			$order->update_meta_data( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, $paymentIntent->getCustomerId() );
			$order->save_meta_data();

			if ( function_exists( 'wcs_get_subscriptions_for_order' ) ) {
				$subscriptions = wcs_get_subscriptions_for_order( $orderId );
				if ( !empty( $subscriptions ) ) {
					$accountId = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
					foreach ( $subscriptions as $subscription ) {
						$subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, $paymentIntent->getPaymentConsentId() );
						$subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, $paymentIntent->getCustomerId() );
						if ( '' !== $accountId ) {
							$subscription->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $accountId );
						}
						$subscription->save_meta_data();
					}
				}
			}
		}
	}

	public function updateOrderDetails(WC_Order $order, StructPaymentIntent $paymentIntent) {
		/** @var StructPaymentIntent $paymentIntent */
		if (empty($paymentIntent->getBaseCurrency()) || empty($paymentIntent->getCurrency())) {
			return;
		}
		if ($paymentIntent->getCurrency() === $paymentIntent->getBaseCurrency()) {
			return;
		}
		$rate = $order->get_meta(self::META_KEY_AIRWALLEX_PAYMENT_CLIENT_RATE, true);
		if (empty($rate)) {
			if ($paymentIntent->getBaseAmount() == 0) {
				return;
			}
			$rate = $paymentIntent->getAmount() / $paymentIntent->getBaseAmount();
		}
		$orderItemTypes = array( 'line_item', 'shipping', 'fee', 'tax', 'coupon' );
		foreach ( $orderItemTypes as $type ) {
			foreach ( $order->get_items( $type ) as $item ) {
				switch ($type) {
					case 'line_item':
						if (is_callable([$item, 'set_subtotal']) && is_callable([$item, 'get_subtotal'])) {
							$item->set_subtotal($item->get_subtotal(false) * $rate);
						}
						if (is_callable([$item, 'set_total']) && is_callable([$item, 'get_total'])) {
							$item->set_total($item->get_total(false) * $rate);
						}
						$this->scaleItemTaxes( $item, (float) $rate );
						break;
					case 'shipping':
						if (is_callable([$item, 'set_total']) && is_callable([$item, 'get_total'])) {
							$item->set_total($item->get_total(false) * $rate);
						}
						$this->scaleItemTaxes( $item, (float) $rate );
						break;
					case 'fee':
						if (is_callable([$item, 'set_total']) && is_callable([$item, 'get_total'])) {
							$item->set_total($item->get_total(false) * $rate);
						}
						if (is_callable([$item, 'set_amount']) && is_callable([$item, 'get_amount'])) {
							$item->set_amount($item->get_amount(false) * $rate);
						}
						$this->scaleItemTaxes( $item, (float) $rate );
						break;
					case 'tax':
						if (is_callable([$item, 'set_tax_total']) && is_callable([$item, 'get_tax_total'])) {
							$item->set_tax_total($item->get_tax_total(false) * $rate);
						}
						if ( is_callable( array( $item, 'set_shipping_tax_total' ) ) && is_callable( array( $item, 'get_shipping_tax_total' ) ) ) {
							$item->set_shipping_tax_total( $item->get_shipping_tax_total( false ) * $rate );
						}
						break;
					case 'coupon':
						if (is_callable([$item, 'set_discount']) && is_callable([$item, 'get_discount'])) {
							$item->set_discount($item->get_discount(false) * $rate);
						}
						if ( is_callable( array( $item, 'set_discount_tax' ) ) && is_callable( array( $item, 'get_discount_tax' ) ) ) {
							$item->set_discount_tax( $item->get_discount_tax( false ) * $rate );
						}
						break;
					default:
						break;
				}
			}
		}

		if ( is_callable( array( $order, 'update_taxes' ) ) ) {
			$order->update_taxes();
		}
		$order->calculate_totals( false );
		$order->set_total( (string) $paymentIntent->getAmount() );
		$order->set_currency($paymentIntent->getCurrency());
		$order->add_meta_data('airwallex_payment_currency', $paymentIntent->getCurrency());
		$order->save();
	}

	private function scaleItemTaxes( $item, float $rate ): void {
		if ( ! is_callable( array( $item, 'get_taxes' ) ) || ! is_callable( array( $item, 'set_taxes' ) ) ) {
			return;
		}
		$taxes = $item->get_taxes();
		if ( ! is_array( $taxes ) || empty( $taxes ) ) {
			return;
		}
		foreach ( $taxes as $group => $amounts ) {
			if ( ! is_array( $amounts ) ) {
				continue;
			}
			foreach ( $amounts as $rateId => $amount ) {
				if ( is_numeric( $amount ) ) {
					$taxes[ $group ][ $rateId ] = (float) $amount * $rate;
				}
			}
		}
		$item->set_taxes( $taxes );
	}

	private function refreshOrderForProcessing( $order, int $orderId ) {
		$reloaded = $this->reloadOrder( $orderId );
		if ( $reloaded ) {
			return $reloaded;
		}
		$order->read_meta_data( true );
		return $order;
	}

	public function paymentCompleteByCapture($order, $referrer, $paymentIntent) {
		global $wpdb;

		$tableName = esc_sql( $this->getOrderMetaTableName() );
		$orderIdColumnName = esc_sql( $this->getOrderIdColumnNameFromMetaTable() );
		$orderId = $order->get_id();
		$metaKey = self::META_KEY_PREFIX_PAYMENT_PROCESSED . $orderId;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- START TRANSACTION for the SELECT...FOR UPDATE row lock during payment capture; cannot be cached.
		$wpdb->query( "START TRANSACTION" );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SELECT...FOR UPDATE row lock during payment capture; table/column names from trusted internal helpers, escaped via esc_sql(); cannot be cached.
			$wpdb->get_row(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table/column names from trusted internal helpers, escaped via esc_sql().
				$wpdb->prepare( "SELECT * FROM {$tableName} WHERE {$orderIdColumnName} = %d  AND meta_key = %s FOR UPDATE",
					$orderId,
					self::META_KEY_INTENT_ID
				)
			);
			$order = $this->refreshOrderForProcessing( $order, (int) $orderId );
			$isProcessed = $order->meta_exists( $metaKey );
			if ( !$isProcessed ) {
				$this->update_consent( $paymentIntent, $order );
				$this->syncPaymentMethodOnSuccess( $order );
				$order->payment_complete( $paymentIntent->getId() );
				$order->add_meta_data( $metaKey, 'processed' );
				$order->save_meta_data();
				$order->add_order_note( __( 'Airwallex payment complete', 'airwallex-online-payments-gateway' ) );
				$this->addCardAuthenticationNotes( $order, $paymentIntent );
				CheckoutFunnelLog::checkoutSucceeded( $order, $paymentIntent->getId(), $referrer );
				LogService::getInstance()->debug( $referrer . ': paymentCompleteByCapture', array('payment_intent_id' => $paymentIntent->getId()) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- COMMIT for the SELECT...FOR UPDATE row lock during payment capture; cannot be cached.
			$wpdb->query( "COMMIT" );
			if ( !$isProcessed ) {
				$this->updateOrderDetails( $order, $paymentIntent );
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- ROLLBACK for the SELECT...FOR UPDATE row lock during payment capture; cannot be cached.
			$wpdb->query( "ROLLBACK" );
			LogService::getInstance()->error(
				'Order completion by capture failed.',
				LogService::exceptionMetadata(
					$e,
					array(
						'order_id'          => $orderId,
						'payment_intent_id' => $paymentIntent->getId(),
						'referrer'          => (string) $referrer,
					)
				),
				'',
				RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
			);
			throw $e;
		}
	}

	public function paymentCompleteByAuthorize($order, $referrer, $paymentIntent) {
		global $wpdb;

		$logService = LogService::getInstance();
		$tableName = esc_sql( $this->getOrderMetaTableName() );
		$orderIdColumnName = esc_sql( $this->getOrderIdColumnNameFromMetaTable() );
		$orderId = $order->get_id();
		$metaKey = self::META_KEY_PREFIX_PAYMENT_PROCESSED . $orderId;

		$paymentGateway = wc_get_payment_gateway_by_order( $order );
		$shouldCapture  = ( $paymentGateway instanceof Card || $paymentGateway instanceof ExpressCheckout
			|| in_array( $paymentIntent->getPaymentMethodType(), array( 'card', 'googlepay', 'applepay' ), true ) )
			&& Card::getInstance()->is_capture_immediately();

		if ( $shouldCapture ) {
			$order = $this->refreshOrderForProcessing( $order, (int) $orderId );
			if ( $order->meta_exists( $metaKey ) ) {
				return;
			}
			$logService->debug( $referrer . ' start capture: ' . $paymentIntent->getId() );
			try {
				$paymentIntentAfterCapture = ( new CapturePaymentIntent() )
					->setPaymentIntentId( $paymentIntent->getId() )
					->setAmount( $paymentIntent->getAmount() )
					->send();
			} catch ( \Throwable $e ) {
				$order = $this->refreshOrderForProcessing( $order, (int) $orderId );
				if ( $order->meta_exists( $metaKey ) ) {
					return;
				}
				$alreadyCaptured = false;
				try {
					$liveIntent      = ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntent->getId() )->send();
					$alreadyCaptured = $liveIntent instanceof StructPaymentIntent && $liveIntent->isCaptured();
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall through to report the original capture failure.
				}
				if ( ! $alreadyCaptured ) {
					$logService->error(
						'Order payment capture failed.',
						LogService::exceptionMetadata(
							$e,
							array(
								'order_id'          => $orderId,
								'payment_intent_id' => $paymentIntent->getId(),
								'referrer'          => (string) $referrer,
							)
						),
						'',
						RemoteLog::ON_PAYMENT_CAPTURE_ERROR
					);
					throw $e;
				}
				$paymentIntentAfterCapture = $liveIntent;
			}
			if ( ! $paymentIntentAfterCapture->isCaptured() ) {
				$logService->error(
					'Order payment capture failed.',
					array(
						'payment_intent_id' => $paymentIntent->getId(),
						'order_id'          => $orderId,
						'status'            => $paymentIntentAfterCapture->getStatus(),
						'error_code'        => RemoteLog::ERROR_CODE_UNEXPECTED_STATUS,
					),
					'',
					RemoteLog::ON_PAYMENT_CAPTURE_ERROR
				);
				throw new Exception( 'Airwallex payment error: capture failed.' );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- START TRANSACTION for the SELECT...FOR UPDATE row lock during payment authorize; cannot be cached.
		$wpdb->query( "START TRANSACTION" );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SELECT...FOR UPDATE row lock during payment authorize; table/column names from trusted internal helpers, escaped via esc_sql(); cannot be cached.
			$wpdb->get_row(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table/column names from trusted internal helpers, escaped via esc_sql().
				$wpdb->prepare("SELECT * FROM {$tableName} WHERE {$orderIdColumnName} = %d  AND meta_key = %s FOR UPDATE",
					$orderId,
					self::META_KEY_INTENT_ID
				)
			);
			$order = $this->refreshOrderForProcessing( $order, (int) $orderId );
			$isProcessed = $order->meta_exists( $metaKey );
			if ( !$isProcessed ) {
				$this->update_consent( $paymentIntent, $order );
				$this->setAuthorizedStatus( $order );
				$this->syncPaymentMethodOnSuccess( $order );
				$order->payment_complete( $paymentIntent->getId() );
				$order->add_meta_data( $metaKey, 'processed' );
				$order->save_meta_data();
				$order->add_order_note(
					$shouldCapture
						? __( 'Airwallex payment captured', 'airwallex-online-payments-gateway' )
						: __( 'Airwallex payment authorized', 'airwallex-online-payments-gateway' )
				);
				$this->addCardAuthenticationNotes( $order, $paymentIntent );
				CheckoutFunnelLog::checkoutSucceeded( $order, $paymentIntent->getId(), $referrer );
				$logService->debug(
					$shouldCapture ? $referrer . ' payment success: ' . $paymentIntent->getId() : $referrer . ': paymentCompleteByAuthorize',
					$shouldCapture ? null : array( 'payment_intent_id' => $paymentIntent->getId() )
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- COMMIT for the SELECT...FOR UPDATE row lock during payment authorize; cannot be cached.
			$wpdb->query( "COMMIT" );
			if ( !$isProcessed ) {
				$this->updateOrderDetails( $order, $paymentIntent );
			}
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- ROLLBACK for the SELECT...FOR UPDATE row lock during payment authorize; cannot be cached.
			$wpdb->query( "ROLLBACK" );
			$logService->error(
				'Order completion by authorize failed.',
				LogService::exceptionMetadata(
					$e,
					array(
						'order_id'          => $orderId,
						'payment_intent_id' => $paymentIntent->getId(),
						'referrer'          => (string) $referrer,
					)
				),
				'',
				RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
			);
			throw $e;
		}
	}

	public function setPaymentSuccess( $order, $paymentIntent, $referrer = 'webhook' ) {
		if ( empty( $order ) ) {
			throw new Exception( esc_html__( 'Order not found.', 'airwallex-online-payments-gateway' ) );
		}

		// Account stored on the order. An order with no marker uses the current default.
		ClientFactory::forOrder( $order );

		/** @var StructPaymentIntent $paymentIntent */
		$metadata = $paymentIntent->getMetadata();
		if (!empty($metadata) && !empty($metadata['wp_order_id']) && intval($metadata['wp_order_id']) !== $order->get_id()) {
			throw new Exception(
				esc_html( sprintf(
					/* translators: 1: expected WooCommerce order ID, 2: order ID received in the payment intent metadata. */
					__('Order ID mismatched: expected %1$d, got %2$s', 'airwallex-online-payments-gateway'),
					$order->get_id(),
					$metadata['wp_order_id'] ?? 'null'
				) )
			);
		}

		if ( $paymentIntent->isCaptured() || $paymentIntent->isAuthorized() ) {
			$this->assertPaymentMatchesOrder( $order, $paymentIntent );
		}

		if ( $paymentIntent->isCaptured() ) {
			$this->paymentCompleteByCapture($order, $referrer, $paymentIntent);
		} elseif ( $paymentIntent->isAuthorized() ) {
			$this->paymentCompleteByAuthorize($order, $referrer, $paymentIntent);
		}
	}

	/**
	 * Record AVS and 3DS notes once inside the payment-processed lock so
	 * refreshing the confirmation URL cannot duplicate them.
	 *
	 * @param WC_Order            $order
	 * @param StructPaymentIntent $paymentIntent
	 * @return void
	 */
	private function addCardAuthenticationNotes( $order, StructPaymentIntent $paymentIntent ) {
		if ( StructPaymentIntent::PAYMENT_METHOD_TYPE_CARD !== strtolower( (string) $paymentIntent->getPaymentMethodType() ) ) {
			return;
		}
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'add_order_note' ) ) ) {
			return;
		}
		$order->add_order_note( $this->getCardAVSResult( $paymentIntent ) );
		$order->add_order_note( $this->getThreeDSAuthenticationData( $paymentIntent ) );
	}

	/**
	 * @param StructPaymentIntent|\Airwallex\Struct\PaymentIntent $paymentIntent
	 * @return string
	 */
	public function getCardAVSResult( $paymentIntent ): string {
		$attempt        = $paymentIntent->getLatestPaymentAttempt();
		$additionalInfo = array(
			'avs_check' => $attempt['authentication_data']['avs_result'] ?? '',
			'brand'     => $attempt['payment_method']['card']['brand'] ?? '',
			'last4'     => $attempt['payment_method']['card']['last4'] ?? '',
			'cvc_check' => $attempt['authentication_data']['cvc_result'] ?? '',
		);

		return sprintf(
			'<p>%1$s</p>
			<ul>
				<li>%2$s</li>
				<li>%3$s</li>
				<li>%4$s</li>
				<li>%5$s</li>
			</ul>',
			__( 'Address Verification Result', 'airwallex-online-payments-gateway' ),
			__( 'AVS:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( (string) $additionalInfo['avs_check'] ),
			__( 'Card Brand:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( strtoupper( (string) $additionalInfo['brand'] ) ),
			__( 'Card Last Digits:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( (string) $additionalInfo['last4'] ),
			__( 'CVC:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( (string) $additionalInfo['cvc_check'] )
		);
	}

	/**
	 * @param StructPaymentIntent|\Airwallex\Struct\PaymentIntent $paymentIntent
	 * @return string
	 */
	public function getThreeDSAuthenticationData( $paymentIntent ): string {
		$attempt  = $paymentIntent->getLatestPaymentAttempt();
		$authData = array(
			'threeDS_triggered' => ! empty( $attempt['authentication_data']['ds_data']['version'] ),
			'frictionless'      => $attempt['authentication_data']['ds_data']['frictionless'] ?? '',
			'authenticated'     => $attempt['authentication_data']['ds_data']['pa_res_status'] ?? '',
		);

		return $authData['threeDS_triggered'] ? sprintf(
			'<p>%1$s</p>
			<ul>
				<li>%2$s</li>
				<li>%3$s</li>
				<li>%4$s</li>
			</ul>',
			__( '3D Secure Data', 'airwallex-online-payments-gateway' ),
			__( 'Triggered:', 'airwallex-online-payments-gateway' ) . ' ' . __( 'Y - Triggered', 'airwallex-online-payments-gateway' ),
			__( 'Frictionless:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( StructPaymentIntent::THREE_DS_FRICTIONLESS_MAP[ $authData['frictionless'] ] ?? $authData['frictionless'] ),
			__( 'Authenticated:', 'airwallex-online-payments-gateway' ) . ' ' . esc_html( StructPaymentIntent::THREE_DS_AUTHENTICATED_MAP[ $authData['authenticated'] ] ?? $authData['authenticated'] )
		) : sprintf(
			'<p>%1$s</p>
			<ul>
				<li>%2$s</li>
			</ul>',
			__( '3D Secure Data', 'airwallex-online-payments-gateway' ),
			__( 'Triggered:', 'airwallex-online-payments-gateway' ) . ' ' . __( 'N - Not Triggered', 'airwallex-online-payments-gateway' )
		);
	}

	/**
	 * Reject a captured or authorized intent that does not pay the checkout amount.
	 *
	 * The amount due is the total stored when the checkout intent was created. The live
	 * order total can include a later upsell, so it is not the amount of the original payment.
	 * A currency-switcher payment matches on the intent base amount and base currency.
	 *
	 * @param WC_Order            $order
	 * @param StructPaymentIntent $paymentIntent
	 * @return void
	 * @throws Exception
	 */
	private function assertPaymentMatchesOrder( $order, StructPaymentIntent $paymentIntent ) {
		list( $expectedAmount, $expectedCurrency ) = $this->checkoutAmountDue( $order );
		$intentCurrency = strtoupper( (string) $paymentIntent->getCurrency() );
		$baseCurrency   = strtoupper( (string) $paymentIntent->getBaseCurrency() );

		if ( '' !== $intentCurrency && $intentCurrency === $expectedCurrency ) {
			$paidAmount = (float) $paymentIntent->getAmount();
		} elseif ( '' !== $baseCurrency && $baseCurrency === $expectedCurrency ) {
			$paidAmount = (float) $paymentIntent->getBaseAmount();
		} else {
			throw new Exception( esc_html__( 'Payment currency does not match the order.', 'airwallex-online-payments-gateway' ) );
		}

		if ( ! Util::amountsEqualAtCurrencyPrecision( $paidAmount, $expectedAmount, $expectedCurrency ) ) {
			throw new Exception( esc_html__( 'Payment amount does not match the order.', 'airwallex-online-payments-gateway' ) );
		}
	}

	/**
	 * Checkout total stored with the intent, before any upsell is added to the order.
	 *
	 * Only trust the stored original checkout total after a FunnelKit upsell has
	 * actually been consumed on the order; otherwise an unpaid order whose cart
	 * was upgraded before paying a stale intent would validate against the old
	 * smaller amount.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	private function checkoutAmountDue( $order ) {
		if ( $this->hasConsumedUpsellIntents( $order ) ) {
			$amount   = $order->get_meta( self::META_KEY_ORDER_ORIGINAL_AMOUNT, true );
			$currency = strtoupper( (string) $order->get_meta( self::META_KEY_ORDER_ORIGINAL_CURRENCY, true ) );
			if ( is_numeric( $amount ) && '' !== $currency ) {
				return array( (float) $amount, $currency );
			}
		}
		return array( (float) $order->get_total(), strtoupper( (string) $order->get_currency() ) );
	}

	private function hasConsumedUpsellIntents( $order ) {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_meta' ) ) ) {
			return false;
		}
		$raw     = $order->get_meta( self::META_KEY_UPSELL_CONSUMED_PAYMENT_INTENTS, true );
		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $decoded ) && ! empty( $decoded );
	}

	/**
	 * Set the WooCommerce payment method from the gateway recorded when Airwallex payment started.
	 * Runs at payment success so a later failed attempt via another gateway (e.g. PayPal) cannot
	 * leave a stale payment method on the order.
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function syncPaymentMethodOnSuccess( WC_Order $order ) {
		$gatewayId = (string) $order->get_meta( self::META_KEY_AIRWALLEX_GATEWAY_ID, true );
		if ( empty( $gatewayId ) ) {
			return;
		}

		// Clear PPCP meta before save so WooCommerce PayPal Payments cannot revert the gateway.
		$this->clearPaypalMeta( $order );

		if ( $order->get_payment_method() === $gatewayId ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( ! isset( $gateways[ $gatewayId ] ) ) {
			return;
		}

		$order->set_payment_method( $gateways[ $gatewayId ] );
	}

	/**
	 * Clear the PayPal order ID meta left by WooCommerce PayPal Payments (PPCP).
	 *
	 * PPCP's `woocommerce_before_order_object_save` hook reverts the payment method back to
	 * PayPal when this meta is present, so it must be removed before the order is saved.
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function clearPaypalMeta( WC_Order $order ) {
		$order->delete_meta_data( self::META_KEY_PPCP_PAYPAL_ORDER_ID );
	}

	/**
	 * Set temporary order status after the payment is declined.
	 *
	 * Returns false when the Payment Intent cannot be read on the order's account,
	 * so the caller does not report the status change as done.
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	public function setTemporaryOrderStateAfterDecline( $order ) {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_payment_method' ) ) || ! is_callable( array( $order, 'get_status' ) )
			|| 0 !== strpos( (string) $order->get_payment_method(), 'airwallex_' ) ) {
			return false;
		}
		$allowedStatuses = array( 'pending', 'airwallex-pending', 'failed' );
		$pendingStatus   = preg_replace( '/^wc-/', '', (string) get_option( 'airwallex_order_status_pending', '' ) );
		if ( '' !== $pendingStatus && ! in_array( $pendingStatus, array( 'processing', 'completed', 'refunded', 'cancelled' ), true ) ) {
			$allowedStatuses[] = $pendingStatus;
		}
		if ( ! in_array( preg_replace( '/^wc-/', '', (string) $order->get_status() ), $allowedStatuses, true ) ) {
			return false;
		}

		$paymentIntentId = $order->get_transaction_id() ?: $order->get_meta(OrderService::META_KEY_INTENT_ID);
		if ($paymentIntentId) {
			try {
				ClientFactory::forOrder( $order );
				/** @var StructPaymentIntent $paymentIntent */
				$paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
				if ($paymentIntent->isAuthorized() || $paymentIntent->isCaptured()) {
					return true;
				}
			} catch (Exception $e) {
				LogService::getInstance()->error(
					'Failed to retrieve payment intent after decline.',
					LogService::exceptionMetadata(
						$e,
						array(
							'order_id'          => $order->get_id(),
							'payment_intent_id' => $paymentIntentId,
						)
					),
					'',
					RemoteLog::ON_API_REQUEST_ERROR
				);
				return false;
			}
		}

		$orderStatus = (string) get_option( 'airwallex_temporary_order_status_after_decline', '' );
		if ( '' !== $orderStatus ) {
			$order->update_status( $orderStatus, 'Airwallex status update (decline)' );
		}
		return true;
	}

	/**
	 * Set pending status to order
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function setPendingStatus( $order, StructPaymentIntent $paymentIntent ) {
		$orderStatus = (string) get_option( 'airwallex_order_status_pending', '' );
		if ( '' === $orderStatus || StructPaymentIntent::STATUS_REQUIRES_CUSTOMER_ACTION !== $paymentIntent->getStatus() ) {
			return;
		}
		global $wpdb;
		$orderId = $order->get_id();
		$tableName = esc_sql( $this->getOrderMetaTableName() );
		$orderIdColumnName = esc_sql( $this->getOrderIdColumnNameFromMetaTable() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- START TRANSACTION for the SELECT...FOR UPDATE row lock while marking a payment pending; cannot be cached.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new Exception( 'Unable to start pending payment transaction.' );
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SELECT...FOR UPDATE row lock while marking a payment pending; cannot be cached.
			$lockedRow = $wpdb->get_row( $wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column names come from trusted internal helpers and are escaped with esc_sql().
				"SELECT * FROM {$tableName} WHERE {$orderIdColumnName} = %d AND meta_key = %s FOR UPDATE",
				$orderId,
				self::META_KEY_INTENT_ID
			) );
			if ( ! $lockedRow ) {
				throw new Exception( 'Unable to lock the pending payment order.' );
			}
			$freshOrder = $this->reloadOrder( $orderId );
			if ( $freshOrder
				&& (string) $freshOrder->get_meta( self::META_KEY_INTENT_ID ) === (string) $paymentIntent->getId()
				&& ! $freshOrder->is_paid()
				&& ! $freshOrder->has_status( array( 'completed', 'processing', 'refunded', 'cancelled' ) )
				&& ! $freshOrder->meta_exists( self::META_KEY_PREFIX_PAYMENT_PROCESSED . $orderId )
			) {
				$freshOrder->update_status( $orderStatus, 'Airwallex status update (pending)' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- COMMIT for the SELECT...FOR UPDATE row lock while marking a payment pending; cannot be cached.
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new Exception( 'Unable to commit pending payment transaction.' );
			}
		} catch ( \Exception $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- ROLLBACK for the SELECT...FOR UPDATE row lock while marking a payment pending; cannot be cached.
			$wpdb->query( 'ROLLBACK' );
			throw $exception;
		}
	}

	/**
	 * Set authorized status to order
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function setAuthorizedStatus( $order ) {
		$orderStatus = (string) get_option( 'airwallex_order_status_authorized', '' );
		if ( '' !== $orderStatus ) {
			$order->update_status( $orderStatus, 'Airwallex status update (authorized)' );
		}
	}
}
