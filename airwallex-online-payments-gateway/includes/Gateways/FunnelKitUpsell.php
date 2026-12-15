<?php

namespace Airwallex\Gateways;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Airwallex\Gateways\Settings\AirwallexSettingsTrait;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Airwallex\Services\Util;
use WC_Order;
use WFOCU_Gateway;
use WFOCU_AJAX_Controller;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentConsent\Retrieve as RetrievePaymentConsent;
use Airwallex\Client\UpsellConfirmPaymentIntent as ConfirmPaymentIntentRequest;
use Airwallex\Client\UpsellCreatePaymentIntent as CreatePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Cancel as CancelPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentConsent as StructPaymentConsent;
use Exception;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\Refund\Create as CreateRefund;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Refund as StructRefund;
use Airwallex\PayappsPlugin\CommonLibrary\Util\AmountHelper;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( class_exists( 'WFOCU_Gateway' ) ) {
    class FunnelKitUpsell extends WFOCU_Gateway {
        use AirwallexGatewayTrait;
        use AirwallexSettingsTrait;
        use FunnelKitSnapshotTrait;
        use FunnelKitPricingTrait;
        use FunnelKitIntentTrait;

        const THREEDS_RESULT_PAGE_ROUTE_SLUG = 'airwallex_3ds_return_page';
        const AIRWALLEX_UPSELL_PAYMENT_INTENTS_META_KEY = '_tmp_airwallex_upsell_payment_intents';
        const AIRWALLEX_UPSELL_PAYMENT_INTENT_SNAPSHOTS_META_KEY = '_airwallex_upsell_payment_intent_snapshots';
        const AIRWALLEX_UPSELL_FUNNEL_SESSION_META_KEY = '_airwallex_upsell_funnel_session';
        const AIRWALLEX_UPSELL_CONSUMED_PAYMENT_INTENTS_META_KEY = OrderService::META_KEY_UPSELL_CONSUMED_PAYMENT_INTENTS;
        const AIRWALLEX_UPSELL_PAY_BY_TOKEN_META_KEY = '_tmp_airwallex_pay_by_token';
        const AIRWALLEX_UPSELL_REQUIRES_CVC_META_KEY = '_tmp_airwallex_requires_cvc';
        const FKWCS_SOURCE_ID_META_KEY = '_fkwcs_source_id';
        const GATEWAY_ID = 'airwallex_card';

        const AIRWALLEX_UPSELL_ATTEMPTS_META_KEY = '_airwallex_upsell_attempts';
        private ?string $lockedOrderId = null;
        private ?string $fulfillingOrderId = null;
        protected static ?self $instance = null;

        public $key = 'airwallex_card';
        public $method_description = '';
        public $description = '';
        public $title = '';
        public $id = self::GATEWAY_ID;
        public $supports = [ 'no-gateway-upsells' ];
        public $refund_supported = true;
        public ?LogService $logService = null;

        public function __construct() {
            parent::__construct();
            add_action( 'wfocu_footer_before_print_scripts', array( $this, 'maybe_render_in_offer_transaction_scripts' ), 999 );
            add_filter( 'wfocu_allow_ajax_actions_for_charge_setup', array( $this, 'allow_check_action' ) );
            add_action( 'wc_ajax_wfocu_front_handle_fkwcs_airwallex_payments', [ $this, 'process_client_payment' ] );
            add_action( 'wfocu_subscription_created_for_upsell', array( $this, 'save_airwallex_consent_to_subscription' ), 10, 3 );
            add_action( 'wfocu_subscription_created_for_upsell', array( $this, 'rememberUpsellSubscriptionPrice' ), 100, 3 );
            add_action( 'wfocu_offer_accepted_and_processed', array( $this, 'rememberConsumedUpsellIntent' ), 0, 5 );
            add_action( 'woocommerce_api_' . self::THREEDS_RESULT_PAGE_ROUTE_SLUG, array( $this, 'threeDSReturnPage' ) );
        }

        public function save_airwallex_consent_to_subscription( $subscription, $key, $order ) {
            try {
                $paymentIntentId = is_object( $order ) && method_exists( $order, 'get_meta' )
                    ? (string) $order->get_meta( self::FKWCS_SOURCE_ID_META_KEY )
                    : '';
                if ( '' === $paymentIntentId && is_object( $order ) ) {
                    $this->reloadOrderMeta( $order );
                    $paymentIntentId = method_exists( $order, 'get_meta' )
                        ? (string) $order->get_meta( self::FKWCS_SOURCE_ID_META_KEY )
                        : '';
                }
                if ( '' === $paymentIntentId && class_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core()->data ) && method_exists( WFOCU_Core()->data, 'get' ) ) {
                    $paymentIntentId = (string) WFOCU_Core()->data->get( '_transaction_id' );
                }
                if ( '' === $paymentIntentId ) {
                    return;
                }
                ClientFactory::forOrder( $order );
                $paymentIntent = ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntentId )->send();
                if ( $paymentIntent->getPaymentConsentId() ) {
                    $subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, $paymentIntent->getCustomerId() );
                    $subscription->update_meta_data( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, $paymentIntent->getPaymentConsentId() );
                    $accountId = is_object( $order ) && method_exists( $order, 'get_meta' )
                        ? (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID )
                        : '';
                    if ( '' !== $accountId ) {
                        $subscription->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $accountId );
                    }
                    $subscription->save_meta_data();
                }
            } catch (Exception $e) {
                LogService::getInstance()->error(
                    'FunnelKit upsell subscription intent setup failed.',
                    LogService::exceptionMetadata( $e, array( 'order_id' => $order->get_id() ) ),
                    '',
                    RemoteLog::ON_PAYMENT_CREATION_ERROR
                );
                $this->handle_api_error(
                    __( "We couldn't link your saved payment method to this subscription. Please contact us if you don't see your subscription updated.", 'airwallex-online-payments-gateway' ),
                    $e->getMessage(),
                    $order
                );
            }
        }

        /**
         * Runs after FunnelKit finishes creating the upsell subscription.
         *
         * @param mixed    $subscription
         * @param mixed    $key
         * @param WC_Order $order
         */
        public function rememberUpsellSubscriptionPrice( $subscription, $key, $order ) {
            unset( $key );
            $this->applyUpsellRecurringPrice( $subscription, $order );
        }

        /**
         * FunnelKit creates the upsell subscription from the catalog product price.
         * For a subscription whose price lives on the offer, that catalog price is 0,
         * so the subscription and every renewal are 0 even though the offer charge was not.
         * Write the offer line total onto any zero-priced subscription item.
         *
         * @param mixed    $subscription
         * @param WC_Order $order
         */
        private function applyUpsellRecurringPrice( $subscription, $order ) {
            if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_items' ) || ! is_object( $order ) ) {
                return;
            }
            $package = $this->upsellPackageForSubscription( $order );
            if ( ! is_array( $package ) ) {
                return;
            }
            $applied = array();
            foreach ( $subscription->get_items() as $item ) {
                if ( ! is_object( $item ) || ! method_exists( $item, 'get_total' ) || ! method_exists( $item, 'set_total' ) ) {
                    continue;
                }
                if ( (float) $item->get_total() > 0 ) {
                    continue;
                }
                $productId = 0;
                if ( method_exists( $item, 'get_variation_id' ) && $item->get_variation_id() ) {
                    $productId = (int) $item->get_variation_id();
                } elseif ( method_exists( $item, 'get_product_id' ) ) {
                    $productId = (int) $item->get_product_id();
                }
                $lineTotal = $this->upsellRecurringLineTotal( $package, $productId );
                if ( $lineTotal <= 0 ) {
                    continue;
                }
                $item->set_subtotal( $lineTotal );
                $item->set_total( $lineTotal );
                $item->save();
                $applied[] = array( $item, $lineTotal );
            }
            if ( array() === $applied ) {
                return;
            }
            if ( method_exists( $subscription, 'calculate_totals' ) ) {
                $subscription->calculate_totals( false );
            }
            $total = 0.0;
            foreach ( $applied as $row ) {
                $item      = $row[0];
                $lineTotal = $row[1];
                if ( (float) $item->get_total() <= 0 ) {
                    $item->set_subtotal( $lineTotal );
                    $item->set_total( $lineTotal );
                    $item->save();
                }
                $total += (float) $item->get_total();
            }
            if ( method_exists( $subscription, 'get_total' ) && (float) $subscription->get_total() <= 0 && method_exists( $subscription, 'set_total' ) ) {
                $subscription->set_total( $total );
            }
            if ( method_exists( $subscription, 'save' ) ) {
                $subscription->save();
            }
        }

        private function upsellPackageForSubscription( $order ) {
            if ( class_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core()->data ) ) {
                $package = WFOCU_Core()->data->get( '_upsell_package' );
                if ( is_array( $package ) && ! empty( $package['products'] ) ) {
                    return $package;
                }
            }
            if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
                return null;
            }
            $paymentIntentId = (string) $order->get_meta( self::FKWCS_SOURCE_ID_META_KEY );
            $snapshot        = $this->getUpsellPaymentIntentSnapshot( $order, $paymentIntentId );
            return ( is_array( $snapshot ) && isset( $snapshot['package'] ) && is_array( $snapshot['package'] ) ) ? $snapshot['package'] : null;
        }

        /**
         * Offer line total for a subscription product. The stored total already includes quantity.
         *
         * @param array $package
         * @param int   $productId
         * @return float
         */
        private function upsellRecurringLineTotal( $package, $productId ) {
            if ( ! is_array( $package ) || empty( $package['products'] ) || ! is_array( $package['products'] ) ) {
                return 0.0;
            }
            $only = null;
            foreach ( $package['products'] as $product ) {
                if ( ! is_array( $product ) ) {
                    continue;
                }
                $total = $product['args']['total'] ?? ( $product['price'] ?? 0 );
                if ( ! is_numeric( $total ) || (float) $total <= 0 ) {
                    continue;
                }
                if ( null === $only ) {
                    $only = (float) $total;
                }
                if ( (int) $productId > 0 && (int) ( $product['id'] ?? 0 ) === (int) $productId ) {
                    return (float) $total;
                }
            }
            return 1 === count( $package['products'] ) && null !== $only ? $only : 0.0;
        }

        /**
         * A browser accept loads these options during init. The succeeded webhook does not,
         * and FunnelKit treats a missing order_behavior as a new order.
         *
         * @param WC_Order $order
         * @param mixed    $offerId
         */
        private function loadUpsellFunnelOptions( $order, $offerId ) {
            if ( ! class_exists( 'WFOCU_Core' ) ) {
                return;
            }
            $funnel = WFOCU_Core();
            if ( ! is_object( $funnel ) ) {
                return;
            }
            if ( is_object( $funnel->funnels ) && method_exists( $funnel->funnels, 'setup_funnel_options' ) ) {
                $funnelId = $this->upsellFunnelId( $order, $offerId );
                if ( '' !== $funnelId ) {
                    $funnel->funnels->setup_funnel_options( $funnelId );
                }
            }
            if ( ! is_object( $funnel->data ) || ! method_exists( $funnel->data, 'get' ) || ! method_exists( $funnel->data, 'set' ) ) {
                return;
            }
            if ( ! is_object( $funnel->data->get( '_current_offer' ) ) && is_object( $funnel->offers ) && method_exists( $funnel->offers, 'get_offer' ) ) {
                $offerData = $funnel->offers->get_offer( $offerId );
                if ( is_object( $offerData ) ) {
                    $defaults            = method_exists( $funnel->offers, 'get_default_offer_setting' ) ? (array) $funnel->offers->get_default_offer_setting() : array();
                    $offerSettings       = ( isset( $offerData->settings ) && is_object( $offerData->settings ) ) ? (array) $offerData->settings : array();
                    $offerData->settings = (object) array_merge(
                        array(
                            'upsell_page_purchase_code' => '',
                            'check_add_offer_purchase'  => false,
                        ),
                        $defaults,
                        $offerSettings
                    );
                    $funnel->data->set( '_current_offer', $offerData );
                }
            }
            if ( '' === (string) $funnel->data->get( '_current_offer_type' ) ) {
                $offerType = ( is_object( $funnel->offers ) && method_exists( $funnel->offers, 'get_offer_attributes' ) )
                    ? $funnel->offers->get_offer_attributes( (int) $offerId, 'type' )
                    : '';
                $funnel->data->set( '_current_offer_type', ! empty( $offerType ) ? $offerType : 'upsell' );
            }
            if ( '' === (string) $funnel->data->get( '_current_offer_type_index' ) ) {
                $offerIndex = ( is_object( $funnel->offers ) && method_exists( $funnel->offers, 'get_offer_attributes' ) )
                    ? $funnel->offers->get_offer_attributes( (int) $offerId, 'index' )
                    : '';
                $funnel->data->set( '_current_offer_type_index', '' !== (string) $offerIndex ? $offerIndex : 1 );
            }
        }

        /**
         * @param WC_Order $order
         * @param mixed    $offerId
         * @return string
         */
        private function upsellFunnelId( $order, $offerId ) {
            $funnelId = '';
            if ( class_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core() ) && is_object( WFOCU_Core()->data ) && method_exists( WFOCU_Core()->data, 'get_funnel_id' ) ) {
                $funnelId = WFOCU_Core()->data->get_funnel_id();
            }
            if ( $this->upsellFunnelIdIsEmpty( $funnelId ) && is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
                $funnelId = $order->get_meta( '_wfocu_funnel_id' );
            }
            if ( $this->upsellFunnelIdIsEmpty( $funnelId ) && class_exists( 'WFOCU_Core' ) && is_object( WFOCU_Core() ) && is_object( WFOCU_Core()->offers ) && method_exists( WFOCU_Core()->offers, 'get_parent_funnel' ) ) {
                $funnelId = WFOCU_Core()->offers->get_parent_funnel( $offerId );
            }
            return $this->upsellFunnelIdIsEmpty( $funnelId ) ? '' : (string) $funnelId;
        }

        /**
         * @param mixed $funnelId
         * @return bool
         */
        private function upsellFunnelIdIsEmpty( $funnelId ) {
            return ! is_scalar( $funnelId ) || '' === (string) $funnelId || '0' === (string) $funnelId;
        }

        private function fulfillChargedUpsell( $order, $paymentIntent, $offerId ) {
            $paymentIntentId = (string) $paymentIntent->getId();
            if ( ! $this->upsellIntentMatches( $paymentIntent, $order, $offerId ) ) {
                return false;
            }
            if ( ! $this->acquireUpsellAcceptLock( $order->get_id() ) ) {
                return false;
            }
            try {
                $this->reloadOrderMeta( $order );
                if ( $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                    return array( 'redirect_url' => $this->consumedUpsellRedirectUrl( $order, $paymentIntentId ) );
                }
                $package = $this->bookablePackageFromSnapshot( $this->getUpsellPaymentIntentSnapshot( $order, $paymentIntentId ) );
                if ( null === $package || ! class_exists( 'WFOCU_Core' ) || ! is_object( WFOCU_Core()->data ) || ! is_object( WFOCU_Core()->process_offer ) ) {
                    return false;
                }
                WFOCU_Core()->data->set( '_upsell_package', $package );
                WFOCU_Core()->data->set( '_transaction_id', $paymentIntentId );
                $order->update_meta_data( self::FKWCS_SOURCE_ID_META_KEY, $paymentIntentId );
                $order->set_payment_method( self::GATEWAY_ID );
                $order->save();
                if ( method_exists( WFOCU_Core()->data, 'get' ) ) {
                    $sessionOrder = WFOCU_Core()->data->get( 'porder', false, '_orders' );
                    if ( is_object( $sessionOrder ) && $sessionOrder !== $order && method_exists( $sessionOrder, 'update_meta_data' ) ) {
                        $sessionOrder->update_meta_data( self::FKWCS_SOURCE_ID_META_KEY, $paymentIntentId );
                    }
                }
                $this->loadUpsellFunnelOptions( $order, $offerId );
                $this->fulfillingOrderId = (string) $order->get_id();
                try {
                    $result = WFOCU_Core()->process_offer->_handle_upsell_charge( true );
                } finally {
                    $this->fulfillingOrderId = null;
                }
                $this->reloadOrderMeta( $order );
                if ( ! $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                    return false;
                }
                if ( is_array( $result ) && ! empty( $result['redirect_url'] ) && is_string( $result['redirect_url'] ) ) {
                    $this->rememberUpsellRedirectUrl( $order, $paymentIntentId, $result['redirect_url'] );
                }
                return is_array( $result ) ? $result : array();
            } catch ( Exception $e ) {
                $this->reloadOrderMeta( $order );
                if ( $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                    return array( 'redirect_url' => $this->consumedUpsellRedirectUrl( $order, $paymentIntentId ) );
                }
                LogService::getInstance()->error(
                    'Upsell payment fulfillment failed.',
                    LogService::exceptionMetadata(
                        $e,
                        array(
                            'payment_intent_id' => $paymentIntentId,
                            'order_id'          => $order->get_id(),
                        )
                    ),
                    '',
                    RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                );
                return false;
            } finally {
                $this->releaseUpsellAcceptLock( $order->get_id() );
            }
        }

        private function acquireUpsellAcceptLock( $orderId ) {
            if ( $this->lockedOrderId === (string) $orderId ) {
                return true;
            }
            global $wpdb;
            if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
                return false;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped advisory lock; must not be cached.
            $acquired = $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT GET_LOCK(%s, %d)',
                    'awx_upsell_order_' . (int) $orderId,
                    5
                )
            );
            return '1' === (string) $acquired;
        }

        private function releaseUpsellAcceptLock( $orderId ) {
            if ( $this->lockedOrderId === (string) $orderId ) {
                return;
            }
            global $wpdb;
            if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
                return;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the connection-scoped advisory lock.
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT RELEASE_LOCK(%s)',
                    'awx_upsell_order_' . (int) $orderId
                )
            );
        }

        public function process_refund_offer( $order ) {
            $refundData = wc_clean( $_POST );  // phpcs:ignore WordPress.Security.NonceVerification.Missing

            $txnId        = $refundData['txn_id'] ?? '';
            $amt          = $refundData['amt'] ?? '';
            $refundReason = $refundData['refund_reason'] ?? '';

            // The refund screen only proves the caller may refund THIS order.
            // txn_id and amt arrive from the request, so without checking them
            // against what this order actually charged, any intent could be
            // refunded for any amount.
            if ( ! $this->upsellRefundIsForOrder( $order, $txnId, $amt ) ) {
                LogService::getInstance()->error(
                    'FunnelKit upsell refund rejected due to order or amount mismatch.',
                    array(
                        'order_id'          => $order->get_id(),
                        'payment_intent_id' => (string) $txnId,
                        'error_code'        => RemoteLog::ERROR_CODE_AMOUNT_MISMATCH,
                    ),
                    '',
                    RemoteLog::ON_REFUND_ERROR
                );
                return false;
            }
            try {
                ClientFactory::forOrder( $order );
                /** @var StructRefund $refund */
                $refund = (new CreateRefund())->setPaymentIntentId($txnId)->setAmount($amt)->setReason($refundReason)->send();
                return $refund && $refund->getId();
            } catch ( Exception $e ) {
                LogService::getInstance()->error(
                    'FunnelKit upsell refund failed.',
                    LogService::exceptionMetadata(
                        $e,
                        array(
                            'order_id'          => $order->get_id(),
                            'payment_intent_id' => (string) $txnId,
                        )
                    ),
                    '',
                    RemoteLog::ON_REFUND_ERROR
                );
                return false;
            }
        }

        /**
         * Whether a refund of $amount against $paymentIntentId is something this
         * order actually paid for.
         *
         * The intent has to be one this order recorded - an upsell intent from
         * rememberUpsellPaymentIntent(), or the order's own payment intent - and
         * the amount has to be within what that intent charged. Partial refunds
         * are allowed, refunding more than was taken is not.
         *
         * @param WC_Order $order
         * @param string   $paymentIntentId
         * @param mixed    $amount
         * @return bool
         */
        private function upsellRefundIsForOrder( $order, $paymentIntentId, $amount ) {
            $paymentIntentId = (string) $paymentIntentId;
            if ( '' === $paymentIntentId || ! is_numeric( $amount ) || (float) $amount <= 0 ) {
                return false;
            }

            $snapshot = $this->getUpsellPaymentIntentSnapshot( $order, $paymentIntentId );
            if ( null !== $snapshot
                && in_array( $paymentIntentId, array_map( 'strval', $this->getUpsellPaymentIntentIds( $order ) ), true ) ) {
                return $this->refundAmountWithinCharge( $amount, $snapshot['amount'], $snapshot['currency'] );
            }

            // The offer refund screen can also be pointed at the intent that paid
            // for the order itself.
            $orderIntentId = (string) $order->get_transaction_id();
            if ( '' === $orderIntentId ) {
                $orderIntentId = (string) $order->get_meta( OrderService::META_KEY_INTENT_ID );
            }
            if ( '' !== $orderIntentId && hash_equals( $orderIntentId, $paymentIntentId ) ) {
                return $this->refundAmountWithinCharge( $amount, $order->get_total(), $order->get_currency() );
            }

            return false;
        }

        /**
         * Whether $amount is no more than the $charged amount in $currency.
         *
         * @param mixed  $amount
         * @param mixed  $charged
         * @param string $currency
         * @return bool
         */
        private function refundAmountWithinCharge( $amount, $charged, $currency ) {
            if ( ! is_numeric( $charged ) ) {
                return false;
            }
            // Equality is checked at the currency's precision so a value that only
            // differs by float noise still counts as the full amount.
            return Util::amountsEqualAtCurrencyPrecision( $amount, $charged, $currency )
                || (float) $amount < (float) $charged;
        }

        public function process_client_payment() {
            check_ajax_referer( 'wfocu_front_charge', 'nonce' );
            $order = WFOCU_Core()->data->get_parent_order();
            if ( ! $order || ! $this->acquireUpsellAcceptLock( $order->get_id() ) ) {
                wp_send_json( array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) ) );
                return;
            }
            $this->lockedOrderId = (string) $order->get_id();
            try {
                $this->reloadOrderMeta( $order );
                $response = $this->processLockedClientPayment();
            } catch ( Exception $exception ) {
                LogService::getInstance()->error(
                    'FunnelKit upsell client payment verification failed.',
                    LogService::exceptionMetadata( $exception, array( 'order_id' => $order->get_id() ) ),
                    '',
                    RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                );
                $response = $this->upsellErrorResponse( $order, __( 'Unable to verify upsell payment. Please contact support before retrying.', 'airwallex-online-payments-gateway' ), $exception->getMessage(), false );
            } finally {
                $this->lockedOrderId = null;
                $this->releaseUpsellAcceptLock( $order->get_id() );
            }
            wp_send_json( $response );
        }

        private function processLockedClientPayment() {

            $parentOrder = WFOCU_Core()->data->get_parent_order();
            if ( $parentOrder ) {
                ClientFactory::forOrder( $parentOrder );
            }

            $currentOffer = WFOCU_Core()->data->get( 'current_offer' );
            WFOCU_Core()->data->set( '_offer_result', true );

            // Nonce wfocu_front_charge is checked in process_client_payment() before this private method runs.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $hasPaymentIntentId = array_key_exists( 'payment_intent_id', $_POST );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same nonce as above. sanitize_text_field() rejects a non-string by returning ''.
            $paymentIntentId = $hasPaymentIntentId && is_string( $_POST['payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_intent_id'] ) ) : ( $hasPaymentIntentId ? '' : null );
            if ( $hasPaymentIntentId && '' === $paymentIntentId ) {
                return array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) );
            }
            if ( is_string( $paymentIntentId ) && '' !== $paymentIntentId ) {
                $snapshot = $parentOrder ? $this->getUpsellPaymentIntentSnapshot( $parentOrder, $paymentIntentId ) : null;
                if ( is_array( $snapshot ) && ! empty( $snapshot['offer_id'] )
                    && ( $this->upsellFunnelIdIsEmpty( $currentOffer ) || $this->upsellPaymentIntentIsConsumed( $parentOrder, $paymentIntentId ) ) ) {
                    $currentOffer = $snapshot['offer_id'];
                }
                $snapshotPackage = $this->bookablePackageFromSnapshot( $snapshot );
                if ( null !== $snapshotPackage ) {
                    WFOCU_Core()->data->set( '_upsell_package', $snapshotPackage );
                }
                try {
                    $paymentIntent = (new RetrievePaymentIntent())->setPaymentIntentId($paymentIntentId)->send();
                } catch (Exception $e) {
                    LogService::getInstance()->error(
                        'Failed to retrieve upsell payment intent.',
                        LogService::exceptionMetadata(
                            $e,
                            array(
                                'payment_intent_id' => $paymentIntentId,
                                'order_id'          => $parentOrder->get_id(),
                            )
                        ),
                        '',
                        RemoteLog::ON_API_REQUEST_ERROR
                    );
                    return $this->upsellErrorResponse(
                        $parentOrder,
                        __( "We couldn't verify your payment details. Please try again.", 'airwallex-online-payments-gateway' ),
                        $e->getMessage(),
                        false
                    );
                }

                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce wfocu_front_charge is checked in process_client_payment() before this private method runs.
                $is3dsCancelled = isset( $_POST['is_3ds_cancelled'] ) && is_string( $_POST['is_3ds_cancelled'] ) ? sanitize_text_field( wp_unslash( $_POST['is_3ds_cancelled'] ) ) : '';
                if ( 'true' === $is3dsCancelled ) {
                    if ( ! $this->upsellIntentMatches( $paymentIntent, $parentOrder, $currentOffer ) ) {
                        $logMessage = 'Rejected 3DS cancellation for an intent that is not this upsell.';
                        LogService::getInstance()->error(
                            $logMessage,
                            array(
                                'payment_intent_id' => $paymentIntent->getId(),
                                'order_id'          => $parentOrder->get_id(),
                                'error_code'        => RemoteLog::ERROR_CODE_ORDER_MISMATCH,
                            ),
                            '',
                            RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                        );
                        return $this->upsellErrorResponse(
                            $parentOrder,
                            __( "We couldn't verify this upsell payment. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                            $logMessage,
                            false
                        );
                    }
                    $paymentIntent = $this->cancelUpsellPaymentIntent( $paymentIntent );
                    if ( ! $paymentIntent ) {
                        return $this->upsellErrorResponse(
                            $parentOrder,
                            __( "We couldn't cancel this verification. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                            'Upsell 3DS intent could not be retrieved after cancellation.',
                            false
                        );
                    }
                    if ( StructPaymentIntent::STATUS_SUCCEEDED === $paymentIntent->getStatus() ) {
                        return $this->paymentIntentResponse( $paymentIntent, $parentOrder, $currentOffer );
                    }
                    if ( StructPaymentIntent::STATUS_CANCELLED !== $paymentIntent->getStatus() ) {
                        return $this->upsellErrorResponse(
                            $parentOrder,
                            __( "We couldn't cancel this verification. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                            'Upsell 3DS intent was not cancelled.',
                            false
                        );
                    }
                    WFOCU_Core()->public->handle_failed_upsell();
                    $get_offer = WFOCU_Core()->offers->get_the_next_offer();
                    $data['redirect_url'] = WFOCU_Core()->public->get_the_upsell_url( $get_offer );
                    WFOCU_Core()->data->set( 'current_offer', $get_offer );
                    WFOCU_Core()->data->save();
                    $error = '3D Secure authentication was canceled by the user.';
                    $this->handle_api_error(__( '3D Secure authentication was canceled by the user.', 'airwallex-online-payments-gateway' ), $error, $parentOrder);
                    return array(
                            'result'                => 'success',
                            'payment_intent_status' => $paymentIntent->getStatus(),
                            'next_action'           => $paymentIntent->getNextAction(),
                            'data'                  => $data
                    );
                }

                return $this->paymentIntentResponse( $paymentIntent, $parentOrder, $currentOffer );
            }

            $currentOfferMeta = WFOCU_Core()->offers->get_offer_meta( $currentOffer );
            $postedData       = WFOCU_Core()->process_offer->parse_posted_data( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

            if ( false === WFOCU_AJAX_Controller::validate_charge_request( $postedData ) ) {
                return array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) );
            }

            WFOCU_Core()->process_offer->execute( $currentOfferMeta );

            // The upsell is charged on the parent order's account, so the
            // customer must come from that account rather than from whichever
            // account happens to be active when there is no parent order.
            $currentUserId          = get_current_user_id();
            $storedParentCustomerId = $parentOrder
                ? (string) $parentOrder->get_meta( OrderService::META_KEY_AIRWALLEX_CUSTOMER_ID, true )
                : '';
            if ( $currentUserId > 0 && ( ! $parentOrder || (int) $parentOrder->get_customer_id( '' ) === $currentUserId ) ) {
                $airwallexCustomerId = $parentOrder
                    ? OrderService::getInstance()->getAirwallexCustomerIdForOrder( $currentUserId, $parentOrder )
                    : OrderService::getInstance()->getAirwallexCustomerId( $currentUserId );
            } else {
                $airwallexCustomerId = $storedParentCustomerId;
            }

            $upsellPackage = WFOCU_Core()->data->get( '_upsell_package' );

            $upsellPackage = $this->packagePricedFromOffer( $upsellPackage, $currentOfferMeta, $parentOrder );
            if ( null === $upsellPackage ) {
                $logMessage = 'Upsell price could not be calculated from the offer.';
                LogService::getInstance()->error(
                    $logMessage,
                    array(
                        'order_id'   => $parentOrder->get_id(),
                        'error_code' => RemoteLog::ERROR_CODE_AMOUNT_MISMATCH,
                    ),
                    '',
                    RemoteLog::ON_PAYMENT_CREATION_ERROR
                );
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't process this upsell offer. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                    $logMessage,
                    true
                );
            }
            WFOCU_Core()->data->set( '_upsell_package', $upsellPackage );
            $attempts = $this->getUpsellIntentMeta( $parentOrder, self::AIRWALLEX_UPSELL_ATTEMPTS_META_KEY );
            $attemptKey = (string) $currentOffer;
            $packageHash = hash( 'sha256', wp_json_encode( $this->upsellPackageToStore( $upsellPackage ) ) );
            $attempt = $attempts[$attemptKey] ?? null;
            if ( is_array( $attempt ) && ( $attempt['package_hash'] ?? '' ) !== $packageHash ) {
                return array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) );
            }
            if ( ! is_array( $attempt ) ) {
                foreach ( $this->getUpsellPaymentIntentIds( $parentOrder ) as $recordedId ) {
                    $snapshot = $this->getUpsellPaymentIntentSnapshot( $parentOrder, $recordedId );
                    if ( $snapshot && (string) $snapshot['offer_id'] === $attemptKey ) {
                        return $this->paymentIntentResponse(
                            ( new RetrievePaymentIntent() )->setPaymentIntentId( $recordedId )->send(),
                            $parentOrder, $currentOffer
                        );
                    }
                }
                $attempt = array( 'create_request_id' => Util::generateUuidV4(), 'confirm_request_id' => Util::generateUuidV4(), 'package_hash' => $packageHash );
                $attempts[$attemptKey] = $attempt;
                $parentOrder->update_meta_data( self::AIRWALLEX_UPSELL_ATTEMPTS_META_KEY, wp_json_encode( $attempts ) );
                $parentOrder->save_meta_data();
            }
            if ( ! empty( $attempt['intent_id'] ) ) {
                $existingIntent = ( new RetrievePaymentIntent() )->setPaymentIntentId( $attempt['intent_id'] )->send();
                if ( ! $this->upsellIntentMatches( $existingIntent, $parentOrder, $currentOffer ) ) {
                    return array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) );
                }
                if ( ! in_array( $existingIntent->getStatus(), array( StructPaymentIntent::STATUS_CREATED, StructPaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD ), true ) ) {
                    return $this->paymentIntentResponse( $existingIntent, $parentOrder, $currentOffer );
                }
            }
            if ( ! $this->has_token( $parentOrder ) ) {
                return array( 'result' => 'error', 'data' => array( 'redirect_url' => '' ) );
            }


            $hasSubscription = false;
            $products = [];
            if ( !empty( $upsellPackage['products'] ) ) {
                foreach ( $upsellPackage['products'] as $productData ) {
                    if ($productData['qty'] <= 0) continue;
                    if ( class_exists('\WC_Subscriptions_Product') && \WC_Subscriptions_Product::is_subscription( $productData['id'] ) ) {
                        $hasSubscription = true;
                    }
                    $item = $productData['data'];
                    $product = [
                        'name'       => ( mb_strlen( $item->get_name() ) <= 120 ? $item->get_name() : mb_substr( $item->get_name(), 0, 117 ) . '...' ),
                        'quantity'   => $productData['qty'],
                        'sku'        => $item->get_sku(),
                        'type'       => $item->get_type(),
                        'unit_price' => $productData['price'],
                    ];
                    $productUrl = $item->get_permalink();
                    if ( ! empty( $productUrl ) ) {
                        $product['url'] = $productUrl;
                    }
                    $products[] = $product;
                }
            }

            try {
                if ( isset( $existingIntent ) ) {
                    $paymentIntent = $existingIntent;
                } else {
                    if ( ! empty( $attempt['creation_started'] ) ) {
                        return $this->upsellErrorResponse( $parentOrder, __( 'Payment initialization is unresolved. Please contact support before retrying.', 'airwallex-online-payments-gateway' ), 'Upsell create result is unknown; refusing another create request.', false );
                    }
                    $attempt['creation_started'] = true;
                    $attempts[$attemptKey] = $attempt;
                    $parentOrder->update_meta_data( self::AIRWALLEX_UPSELL_ATTEMPTS_META_KEY, wp_json_encode( $attempts ) );
                    $parentOrder->save_meta_data();
                    $createPaymentIntent = (new CreatePaymentIntent( $attempt['create_request_id'] ))
                        ->setAmount($upsellPackage['total'])
                        ->setCurrency($parentOrder->get_currency())
                        ->setMerchantOrderId((string) $parentOrder->get_id())
                        ->setOrder(['products' => $products])
                        ->setReferrerDataType(Card::CARD_REFERRER_DATA_TYPE)
                        ->setCustomerId($airwallexCustomerId)
                        ->setMetadata([
                            'is_funnelkit'   => 'yes',
                            'wp_order_id'    => (string) $parentOrder->get_id(),
                            'wfocu_offer_id' => (string) $currentOffer,
                        ] + ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_current_blog_id' )
                            ? [ 'wp_blog_id' => (int) get_current_blog_id() ]
                            : [] ));
                    // Report the store origin as merchant_website_url (Mastercard AN 6022).
                    $merchantWebsiteUrl = Util::getMerchantWebsiteUrl();
                    if (!empty($merchantWebsiteUrl)) {
                        $createPaymentIntent = $createPaymentIntent->setMerchantWebsiteUrl($merchantWebsiteUrl);
                    }
                    $paymentIntent = $createPaymentIntent->send();
                    LogService::getInstance()->debug('Upsell payment intent created: ' . $paymentIntent->getId());
                }
            } catch (Exception $e) {
                LogService::getInstance()->error(
                    'Failed to create FunnelKit upsell payment intent.',
                    LogService::exceptionMetadata( $e, array( 'order_id' => $parentOrder->get_id() ) ),
                    '',
                    RemoteLog::ON_PAYMENT_CREATION_ERROR
                );
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't process this upsell offer. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                    $e->getMessage(),
                    false
                );
            }

            $currency = strtoupper( (string) $parentOrder->get_currency() );
            if (
                ! $paymentIntent->getId()
                || ! isset( $upsellPackage['total'] )
                || ! is_numeric( $upsellPackage['total'] )
                || strtoupper( (string) $paymentIntent->getCurrency() ) !== $currency
                || ! Util::amountsEqualAtCurrencyPrecision( (float) $paymentIntent->getAmount(), (float) $upsellPackage['total'], $currency )
            ) {
                $logMessage = 'Created upsell intent does not match the offer amount. Confirmation was skipped.';
                LogService::getInstance()->error(
                    $logMessage,
                    array(
                        'payment_intent_id' => $paymentIntent->getId(),
                        'order_id'          => $parentOrder->get_id(),
                        'currency'          => $currency,
                        'error_code'        => RemoteLog::ERROR_CODE_AMOUNT_MISMATCH,
                    ),
                    '',
                    RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                );
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't process this upsell offer. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                    $logMessage,
                    true
                );
            }
            $storedPackage = $this->upsellPackageToStore( $upsellPackage );
            if ( null === $storedPackage ) {
                $logMessage = 'Created upsell intent has no package to book. Confirmation was skipped.';
                LogService::getInstance()->error(
                    $logMessage,
                    array(
                        'payment_intent_id' => $paymentIntent->getId(),
                        'order_id'          => $parentOrder->get_id(),
                        'error_code'        => RemoteLog::ERROR_CODE_INTERNAL_ERROR,
                    ),
                    '',
                    RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                );
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't process this upsell offer. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                    $logMessage,
                    true
                );
            }
            $this->rememberUpsellPaymentIntent( $parentOrder, $paymentIntent->getId(), $currentOffer, $upsellPackage['total'], $currency, $storedPackage );

            $attempt['intent_id'] = (string) $paymentIntent->getId();
            $attempts[$attemptKey] = $attempt;
            $parentOrder->update_meta_data( self::AIRWALLEX_UPSELL_ATTEMPTS_META_KEY, wp_json_encode( $attempts ) );
            $parentOrder->save_meta_data();
            $tokenId          = $parentOrder->get_meta( self::AIRWALLEX_UPSELL_PAY_BY_TOKEN_META_KEY, true );
            $paymentConsentId = '';
            if ( ! empty( $tokenId ) ) {
                $token = \WC_Payment_Tokens::get( $tokenId );
                if ( $this->isValidUpsellTokenForOrder( $token, $parentOrder ) && is_callable( array( $token, 'get_token' ) ) ) {
                    $paymentConsentId = (string) $token->get_token();
                }
            } elseif ( $parentOrder->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, true ) ) {
                $paymentConsentId = (string) $parentOrder->get_meta( OrderService::META_KEY_AIRWALLEX_CONSENT_ID, true );
            }
            if ( '' === $paymentConsentId ) {
                $log = "Missing both payment consent and token. At least one is required.";
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( 'Missing both payment consent and token. At least one is required.', 'airwallex-online-payments-gateway' ),
                    $log,
                    true
                );
            }
            try {
                /** @var StructPaymentConsent $paymentConsent */
                $paymentConsent = (new RetrievePaymentConsent())->setPaymentConsentId($paymentConsentId)->send();

                if (empty($paymentConsent->getPaymentMethod()['id'])) {
                    throw new Exception(__( 'Invalid payment consent id: ', 'airwallex-online-payments-gateway' ) . $paymentConsentId);
                }
                LogService::getInstance()->debug('Upsell checkout by Payment Method ID: ' .$paymentConsent->getPaymentMethod()['id']);

                $intentConfirmRequest = ( new ConfirmPaymentIntentRequest( $attempt['confirm_request_id'] ) )
                    ->setPaymentIntentId( $paymentIntent->getId() )
                    ->setReturnUrl( WC()->api_request_url( self::THREEDS_RESULT_PAGE_ROUTE_SLUG ) );
                    
                if ($hasSubscription) {
                    $intentConfirmRequest->setPaymentConsent([
                        'next_triggered_by' => StructPaymentConsent::TRIGGERED_BY_MERCHANT,
                        'merchant_trigger_reason' => StructPaymentConsent::MERCHANT_TRIGGER_REASON_SCHEDULED,
                    ]);
                    $intentConfirmRequest->setPaymentMethod( [
                        'id' => $paymentConsent->getPaymentMethod()['id'] ?? '',
                        'type' => 'card',
                    ] );
                } else {
                    $intentConfirmRequest->setPaymentConsentId( $paymentConsentId );
                }
                $paymentIntentAfterCapture = $intentConfirmRequest->send();
            } catch (Exception $e) {
                LogService::getInstance()->error(
                    'FunnelKit upsell payment confirmation failed.',
                    LogService::exceptionMetadata(
                        $e,
                        array(
                            'payment_intent_id' => $paymentIntent->getId(),
                            'order_id'          => $parentOrder->get_id(),
                        )
                    ),
                    '',
                    RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                );
                // The card may already have been charged. Leave the funnel open so the
                // succeeded webhook can record the offer from the snapshot saved before confirm.
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't complete this upsell payment. Your original order is unaffected. If you see a charge, please contact us.", 'airwallex-online-payments-gateway' ),
                    $e->getMessage(),
                    false
                );
            }

            return $this->paymentIntentResponse( $paymentIntentAfterCapture, $parentOrder, $currentOffer );
        }

        public function recordChargedUpsellFromWebhook( $order, $paymentIntent ) {
            if ( StructPaymentIntent::STATUS_SUCCEEDED !== $paymentIntent->getStatus() || ! class_exists( 'WFOCU_Core' ) ) {
                return;
            }
            $paymentIntentId = (string) $paymentIntent->getId();
            if ( $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                return;
            }
            $snapshot = $this->getUpsellPaymentIntentSnapshot( $order, $paymentIntentId );
            if ( null === $snapshot || ! $this->upsellIntentMatches( $paymentIntent, $order, $snapshot['offer_id'] ) || null === $this->bookablePackageFromSnapshot( $snapshot ) ) {
                return;
            }
            $funnel     = WFOCU_Core();
            $sessionKey = (string) $order->get_meta( self::AIRWALLEX_UPSELL_FUNNEL_SESSION_META_KEY, true );
            if ( '' === $sessionKey || ! is_object( $funnel ) || ! is_object( $funnel->data ) || ! method_exists( $funnel->data, 'load_funnel_from_session' ) ) {
                throw new Exception( esc_html( 'Upsell webhook could not restore the funnel session for intent ' . $paymentIntentId ) );
            }
            $funnel->data->transient_key = $sessionKey;
            $funnel->data->load_funnel_from_session();
            if ( (string) $funnel->data->get( 'current_offer' ) !== (string) $snapshot['offer_id'] ) {
                $this->reloadOrderMeta( $order );
                if ( $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                    return;
                }
                throw new Exception( esc_html( 'Upsell webhook could not match the offer for intent ' . $paymentIntentId ) );
            }
            if ( false === $this->fulfillChargedUpsell( $order, $paymentIntent, $snapshot['offer_id'] ) && ! $this->upsellPaymentIntentIsConsumed( $order, $paymentIntentId ) ) {
                throw new Exception( esc_html( 'Could not record upsell intent ' . $paymentIntentId ) );
            }
        }

        public function processPaymentIntentAndUpdateOrder( $paymentIntent, $parentOrder, $offerId ) {
            wp_send_json( $this->paymentIntentResponse( $paymentIntent, $parentOrder, $offerId ) );
        }

        private function paymentIntentResponse( $paymentIntent, $parentOrder, $offerId ) {
            if (empty($paymentIntent) || !$this->upsellIntentMatches( $paymentIntent, $parentOrder, $offerId )) {
                return $this->upsellErrorResponse(
                    $parentOrder,
                    __( "We couldn't process this upsell offer. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                    'Upsell payment intent was empty or not bound to this offer.',
                    false
                );
            }
            $dataFromHandleUpsellCharge = [];
            if ( $paymentIntent->getStatus() === StructPaymentIntent::STATUS_SUCCEEDED ) {
                $fulfilled = $this->fulfillChargedUpsell( $parentOrder, $paymentIntent, $offerId );
                if ( false === $fulfilled ) {
                    $logMessage = 'Rejected upsell payment intent that is not bound to the current offer.';
                    LogService::getInstance()->error(
                        $logMessage,
                        array(
                            'payment_intent_id' => $paymentIntent->getId(),
                            'order_id'          => $parentOrder->get_id(),
                            'error_code'        => RemoteLog::ERROR_CODE_ORDER_MISMATCH,
                        ),
                        '',
                        RemoteLog::ON_PAYMENT_CONFIRMATION_ERROR
                    );
                    return $this->upsellErrorResponse(
                        $parentOrder,
                        __( "We couldn't verify this upsell payment. Your original order is unaffected.", 'airwallex-online-payments-gateway' ),
                        $logMessage,
                        false
                    );
                }
                $dataFromHandleUpsellCharge = $fulfilled;
            }
            return array(
                    'result'                => 'success',
                    'payment_intent_status' => $paymentIntent->getStatus(),
                    'payment_intent_id'     => $paymentIntent->getId(),
                    'next_action'           => $paymentIntent->getNextAction(),
                    'data'                  => $dataFromHandleUpsellCharge,
            );
        }

        private function upsellErrorResponse( $parentOrder, $customerMessage, $logMessage, $endFunnel ) {
            $this->handle_api_error( $customerMessage, $logMessage, $parentOrder );
            return array(
                'result' => 'error',
                'data'   => $endFunnel ? WFOCU_Core()->process_offer->_handle_upsell_charge( false ) : array( 'redirect_url' => '' ),
            );
        }


        private function cancelUpsellPaymentIntent( $paymentIntent ) {
            $paymentIntentId = (string) $paymentIntent->getId();
            try {
                $cancelled = ( new CancelPaymentIntent() )
                    ->setPaymentIntentId( $paymentIntentId )
                    ->setCancellationReason( 'abandoned' )
                    ->send();
                if ( $cancelled instanceof StructPaymentIntent && StructPaymentIntent::STATUS_CANCELLED === $cancelled->getStatus() ) {
                    return $cancelled;
                }
            } catch ( Exception $e ) {
                LogService::getInstance()->error(
                    'Upsell 3DS payment intent cancellation failed.',
                    LogService::exceptionMetadata( $e, array( 'payment_intent_id' => $paymentIntentId ) ),
                    '',
                    RemoteLog::ON_REFUND_ERROR
                );
            }
            try {
                return ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntentId )->send();
            } catch ( Exception $e ) {
                LogService::getInstance()->error(
                    'Upsell 3DS payment intent retrieval after cancellation failed.',
                    LogService::exceptionMetadata( $e, array( 'payment_intent_id' => $paymentIntentId ) ),
                    '',
                    RemoteLog::ON_API_REQUEST_ERROR
                );
                return null;
            }
        }

        public function allow_check_action( $actions ) {
            $actions[] = 'wfocu_front_handle_fkwcs_airwallex_payments';
            return $actions;
        }

        /**
         * Validate that a saved payment token belongs to the current logged-in
         * shopper, that the order itself belongs to that shopper, and that the
         * token was issued on the same Airwallex account that processed the order.
         *
         * @param mixed    $token
         * @param WC_Order $order
         * @return bool
         */
        private function isValidUpsellTokenForOrder( $token, $order ) {
            if ( ! is_object( $token ) || ! is_object( $order ) ) {
                return false;
            }
            if ( ! is_callable( array( $token, 'get_gateway_id' ) ) || Card::GATEWAY_ID !== $token->get_gateway_id() ) {
                return false;
            }
            $currentUserId = get_current_user_id();
            $tokenUserId   = is_callable( array( $token, 'get_user_id' ) ) ? (int) $token->get_user_id( '' ) : 0;
            $orderUserId   = is_callable( array( $order, 'get_customer_id' ) ) ? (int) $order->get_customer_id( '' ) : 0;
            if ( $currentUserId <= 0 || $tokenUserId !== $currentUserId || $orderUserId !== $currentUserId ) {
                return false;
            }

            return $this->tokenBelongsToOrderAccount( $token, $order );
        }

        private function tokenBelongsToOrderAccount( $token, $order ) {
            try {
                $repository   = new AccountRepository();
                $orderAccount = $repository->getForOrder( $order );
            } catch ( Exception $e ) {
                return false;
            }
            if ( ! $orderAccount instanceof ConnectedAccount || '' === $orderAccount->getAccountId() ) {
                return true;
            }
            $detail = is_callable( array( $token, 'get_meta' ) )
                ? $token->get_meta( Card::TOKEN_META_KEY_CONSENT_DETAIL )
                : null;
            if ( ! is_array( $detail ) && function_exists( 'get_metadata' ) && is_callable( array( $token, 'get_id' ) ) ) {
                $detail = get_metadata( 'payment_token', $token->get_id(), Card::TOKEN_META_KEY_CONSENT_DETAIL, true );
            }
            $tokenAccountId = '';
            if ( is_array( $detail ) && ! empty( $detail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ] ) ) {
                $tokenAccountId = (string) $detail[ ConnectedAccount::TOKEN_META_ACCOUNT_ID ];
            }
            if ( '' === $tokenAccountId ) {
                $tokenAccountId = (string) $repository->getDefaultAccountId();
            }
            if ( '' === $tokenAccountId ) {
                return true;
            }
            return $tokenAccountId === $orderAccount->getAccountId();
        }

        public function has_token( $order ): bool {
            if ( $this->fulfillingOrderId === (string) $order->get_id() ) {
                return true;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token id is cast to int and validated against the current user / order owner / account below.
            if ( ! empty( $_GET['token_id'] ) ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token id is cast to int and validated against the current user / order owner / account below.
                $tokenIdFromRequest = intval( $_GET['token_id'] );
                $token              = \WC_Payment_Tokens::get( $tokenIdFromRequest );
                if ( $this->isValidUpsellTokenForOrder( $token, $order ) ) {
                    $order->update_meta_data( self::AIRWALLEX_UPSELL_PAY_BY_TOKEN_META_KEY, $tokenIdFromRequest );
                    $order->save_meta_data();
                }
            }
            $paymentIntentId = $order->get_meta( OrderService::META_KEY_INTENT_ID );
            if (empty($paymentIntentId)) {
                return false;
            }
            ClientFactory::forOrder( $order );
            try {
                /** @var StructPaymentIntent $paymentIntent */
                $paymentIntent = ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntentId )->send();
            } catch (Exception $e) {
                LogService::getInstance()->error(
                    'Failed to retrieve payment intent for upsell eligibility.',
                    LogService::exceptionMetadata(
                        $e,
                        array(
                            'payment_intent_id' => $paymentIntentId,
                            'order_id'          => $order->get_id(),
                        )
                    ),
                    '',
                    RemoteLog::ON_API_REQUEST_ERROR
                );
                return false;
            }

            if ( ! $paymentIntent->isAuthorized() && ! $paymentIntent->isCaptured() ) {
                return false;
            }

            $order->read_meta_data(true);
            if (!$paymentIntent->getPaymentConsentId() && !$order->get_meta( self::AIRWALLEX_UPSELL_PAY_BY_TOKEN_META_KEY, true )) {
                return false;
            }

            $cardNumberType = $paymentIntent->getLatestPaymentAttempt()['payment_method']['card']['number_type'] ?? '';
            if ( ! Card::getInstance()->is_skip_cvc_enabled() && (empty( $cardNumberType ) || $cardNumberType === 'PAN') ) {
                $order->update_meta_data( self::AIRWALLEX_UPSELL_REQUIRES_CVC_META_KEY, 'yes' );
                $order->save_meta_data();
                return false;
            }

            return true;
        }


        public static function get_instance(): self {
            if ( is_null( self::$instance ) ) {
                self::$instance = new self();
            }

            return self::$instance;
        }

        public function filter_upsell_skip_reason( $order, $skip_key, $reason_messages, $edit_link, $contact_support, $upsell_s_link ) {
            $custom_note = '';

            // Check if the skip reason corresponds to Stripe UPE mode being incompatible
            if ( $skip_key === 6 ) {

                if ($order->get_meta( self::AIRWALLEX_UPSELL_REQUIRES_CVC_META_KEY, true ) === 'yes' ) {
                    $title = __( 'CVC Required.', 'airwallex-online-payments-gateway' );
                    $description = __( "The payment method token requires CVC, which isn't supported during upsell.", 'airwallex-online-payments-gateway' );
                } else {
                    $title = __( 'No token found.', 'airwallex-online-payments-gateway' );
                    $description = __( 'The shopper completed the purchase using a new card.', 'airwallex-online-payments-gateway' );
                }

                /* translators: 1: error icon URL, 2: upsell skipped heading, 3: failure title, 4: failure description. */
                $custom_note = sprintf( '<div style="display:flex;align-items:center;margin-bottom:4px;gap:4px;padding-left:20px !important;background: url(%1$s) no-repeat left !important;">
                        <strong style="font-size:13px;">%2$s</strong>
                    </div>
                    <strong>%3$s</strong> %4$s ',
                    esc_url( WFOCU_PLUGIN_URL . '/admin/assets/img/icon_error.svg' ),
                    __( 'Upsell Skipped', 'airwallex-online-payments-gateway' ),
                    $title,
                    $description
                );
            }

            return [
                'skip_id' => $skip_key,
                'note'    => ! empty( $custom_note ) ? $custom_note : ( $reason_messages[ $skip_key ] ?? '' )
            ];
        }

        public function threeDSReturnPage() {
            $code = "3DS-Success";
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 3DS return page reached via redirect; success flag is compared against a known literal.
            if (empty($_GET['succeeded']) || $_GET['succeeded'] !== 'true') {
                $code = "3DS-Error";
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 3DS return page reached via redirect; value is escaped via esc_js() at the output sink below.
            $paymentIntentId = isset( $_GET['payment_intent_id'] ) && is_string( $_GET['payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_intent_id'] ) ) : '';
            echo '<html lang="en">
                    <body>
                        <script type="text/javascript">
                            window.parent.postMessage({
                                code: "' . esc_js( $code ) . '",
                                payment_intent_id: "' . esc_js( $paymentIntentId ) . '"
                            }, window.location.origin);
                        </script>
                    </body>
                </html>';
            exit;
        }

        public function maybe_render_in_offer_transaction_scripts() {
            $order = WFOCU_Core()->data->get_current_order();

            if ( ! $order instanceof WC_Order ) {
                return;
            }

            if ( $this->get_key() !== $order->get_payment_method() ) {
                return;
            }
            ?>
            <script>
                (function ($) {
                    "use strict";
                    $(document).off('wfocu_external').on('wfocu_external', function (e, Bucket) {
                        if (0 !== Bucket.getTotal()) {
                            Bucket.inOfferTransaction = true;
                            let getBucketData = Bucket.getBucketSendData();

                            let postData = $.extend(getBucketData, {action: 'wfocu_front_handle_fkwcs_airwallex_payments'});

                            let action = $.post(wfocu_vars.wc_ajax_url.toString().replace('%%endpoint%%', 'wfocu_front_handle_fkwcs_airwallex_payments'), postData);

                            action.done(function (processPaymentResponse) {
                                var redirectUrl = (processPaymentResponse && processPaymentResponse.data && processPaymentResponse.data.redirect_url) || wfocu_vars.order_received_url;
                                if (processPaymentResponse.result === 'error') {
                                    Bucket.swal.show({
                                        'text': wfocu_vars.messages.offer_msg_pop_failure,
                                        'type': 'warning'
                                    });
                                    setTimeout(()=>{
                                        window.location = redirectUrl;
                                    }, 2500)
                                    return;
                                }
                                if (processPaymentResponse.payment_intent_status === 'SUCCEEDED') {
                                    Bucket.swal.show({
                                        'text': wfocu_vars.messages.offer_success_message_pop,
                                        'type': 'success'
                                    });
                                    setTimeout(()=>{
                                        window.location = redirectUrl;
                                    }, 2500)
                                    return;
                                }
                                let iframeContainer = document.createElement('div');
                                let iframe = null;
                                if (processPaymentResponse.payment_intent_status === 'REQUIRES_CUSTOMER_ACTION' && processPaymentResponse.next_action.url) {
                                    iframeContainer.style.position = "fixed";
                                    iframeContainer.style.top = "0";
                                    iframeContainer.style.left = "0";
                                    iframeContainer.style.width = "100vw";
                                    iframeContainer.style.height = "100vh";
                                    iframeContainer.style.padding = "0";
                                    iframeContainer.style.margin = "0";
                                    iframeContainer.style.boxSizing = "border-box";
                                    iframeContainer.style.zIndex = "9999999";
                                    iframeContainer.style.backgroundColor = "white";
                                    iframeContainer.style.display = 'flex';
                                    iframeContainer.style.flexDirection = 'column';

                                    let cancelButton = document.createElement('button');
                                    cancelButton.innerText = '✕';
                                    cancelButton.style.alignSelf = 'flex-end';
                                    cancelButton.style.margin = '10px';
                                    cancelButton.style.padding = '6px 12px';
                                    cancelButton.style.fontSize = '14px';
                                    cancelButton.style.cursor = 'pointer';
                                    cancelButton.style.backgroundColor = 'white';
                                    cancelButton.style.color = 'rgb(104, 112, 122)';
                                    cancelButton.style.border = 'none';
                                    cancelButton.style.borderRadius = '4px';
                                    cancelButton.style.zIndex = '10000000';

                                    cancelButton.onclick = function () {
                                        window.removeEventListener('message', onThreeDSMessage, false);
                                        document.body.removeChild(iframeContainer);

										const postDataWithPaymentIntentId = $.extend(Bucket.getBucketSendData(), {
											action: 'wfocu_front_handle_fkwcs_airwallex_payments',
											payment_intent_id: processPaymentResponse.payment_intent_id,
                                            is_3ds_cancelled: 'true'
										});
										let action = $.post(wfocu_vars.wc_ajax_url.toString().replace('%%endpoint%%', 'wfocu_front_handle_fkwcs_airwallex_payments'), postDataWithPaymentIntentId);
										action.done(function (processPaymentResponse) {
											var paid = processPaymentResponse.result !== 'error' && processPaymentResponse.payment_intent_status === 'SUCCEEDED';
											var cancelRedirectUrl = (processPaymentResponse && processPaymentResponse.data && processPaymentResponse.data.redirect_url) || wfocu_vars.order_received_url;
											Bucket.swal.show({
												'text': paid ? wfocu_vars.messages.offer_success_message_pop : wfocu_vars.messages.offer_msg_pop_failure,
												'type': paid ? 'success' : 'warning'
											});
											setTimeout(function () {
												window.location = cancelRedirectUrl;
											}, 1500);
										});
                                    }
                                    iframeContainer.appendChild(cancelButton);

                                    iframe = document.createElement('iframe');
                                    iframe.src = processPaymentResponse.next_action.url;
                                    iframe.style.width = '100%';
                                    iframe.style.height = '100%';
                                    iframe.style.border = 'none';
                                    iframe.style.flex = '1';

                                    iframeContainer.appendChild(iframe);
                                    document.body.appendChild(iframeContainer);
                                } else {
                                    Bucket.swal.show({
                                        'text': wfocu_vars.messages.offer_msg_pop_failure,
                                        'type': 'warning'
                                    });
                                    setTimeout(()=>{
                                        window.location = redirectUrl;
                                    }, 2500)
                                }

                                const onThreeDSMessage = function(event) {
                                    if (!iframe || event.origin !== window.location.origin || event.source !== iframe.contentWindow
                                        || !event.data || event.data.code !== '3DS-Success'
                                        || typeof event.data.payment_intent_id !== 'string' || !event.data.payment_intent_id
                                        || event.data.payment_intent_id !== processPaymentResponse.payment_intent_id) {
                                        return;
                                    }
                                    window.removeEventListener('message', onThreeDSMessage, false);
                                    if (event.data.code === '3DS-Success') {
                                        const postDataWithPaymentIntentId = $.extend(Bucket.getBucketSendData(), {
                                            action: 'wfocu_front_handle_fkwcs_airwallex_payments',
                                            payment_intent_id: event.data.payment_intent_id
                                        });
                                        let action = $.post(wfocu_vars.wc_ajax_url.toString().replace('%%endpoint%%', 'wfocu_front_handle_fkwcs_airwallex_payments'), postDataWithPaymentIntentId);
                                        action.done(function (processPaymentResponse) {
                                            var threeDSRedirectUrl = (processPaymentResponse && processPaymentResponse.data && processPaymentResponse.data.redirect_url) || wfocu_vars.order_received_url;
                                            if (processPaymentResponse.result === 'error' || processPaymentResponse.payment_intent_status !== 'SUCCEEDED') {
                                                Bucket.swal.show({
                                                    'text': wfocu_vars.messages.offer_msg_pop_failure,
                                                    'type': 'warning'
                                                });
                                                iframeContainer.remove();
                                                setTimeout(function () {
                                                    window.location = threeDSRedirectUrl;
                                                }, 1500);
                                                return;
                                            }
                                            Bucket.swal.show({
                                                'text': wfocu_vars.messages.offer_success_message_pop,
                                                'type': 'success'
                                            });
                                            iframeContainer.remove();

                                            setTimeout(function () {
                                                window.location = threeDSRedirectUrl;
                                            }, 1500);
                                        });
                                    }
                                };
                                window.addEventListener('message', onThreeDSMessage, false);
                            });
                        }
                    });
                })(jQuery);
            </script>
            <?php
        }
    }

    FunnelKitUpsell::get_instance();
}
