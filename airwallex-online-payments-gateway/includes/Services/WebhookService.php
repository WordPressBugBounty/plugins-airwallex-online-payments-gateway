<?php

namespace Airwallex\Services;

use Airwallex\Account\AccountRepository;
use Airwallex\Account\ClientFactory;
use Airwallex\Account\ConnectedAccount;
use Exception;
use WC_Order;
use WC_Order_Refund;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\Refund as StructRefund;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Configuration\Webhook;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;

class WebhookService {

	/**
	 * Orders already resolved from a webhook payload, keyed by payload hash.
	 *
	 * Both the signature check and the account activation need the order, so
	 * without this the lookup — a direct, uncached SQL query — runs twice on
	 * every webhook, which is the hottest path the plugin has.
	 *
	 * @var array
	 */
	private array $resolvedOrders = array();

	/**
	 * Process webhook event
	 *
	 * @param $headers
	 * @param $msg
	 * @throws Exception
	 */
	public function process( $headers, $msg ) {
		$logService = LogService::getInstance();
		$orderService = $this->getOrderService();
		try {
			$this->verifySignature( $headers, $msg );
		} catch ( Exception $e ) {
			$logService->error(
				'Webhook signature verification failed.',
				array(
					'correlation_id' => $this->correlationIdFromPayload( $msg ),
					'error_code'     => RemoteLog::ERROR_CODE_WEBHOOK_SIGNATURE_INVALID,
				),
				'',
				RemoteLog::ON_PROCESS_WEBHOOK_ERROR
			);
			wp_send_json( array( 'success' => 0 ), 401 );
			die;
		}

		// Activate the account stored on the order so later retrieve/update
		// calls use its credentials. The account_id field on the webhook
		// envelope is not that connected-account id: it is not a UUID, and
		// must not be compared with the id stored on the order.
		$this->applyAccountFromWebhook( $msg );

		$messageData = json_decode( (string) $msg, true );
		if ( ! is_array( $messageData ) || empty( $messageData['name'] ) || empty( $messageData['data']['object'] ) || ! is_array( $messageData['data']['object'] ) ) {
			return;
		}
		$eventType       = (string) $messageData['name'];
		$eventObjectType = explode( '.', $eventType )[0];
		if ( 'payment_intent' === $eventObjectType ) {
			$paymentIntent = new StructPaymentIntent( $messageData['data']['object'] );
			if ( $this->isForeignMultisitePaymentIntent( $paymentIntent ) ) {
				return;
			}
			$logService->debug( 'Received payment_intent webhook', array( 'event_type' => $eventType, 'intent_id' => $paymentIntent->getId() ) );
			$orderId       = $this->getOrderIdForPaymentIntent( $paymentIntent );

			/**
			 * WC_Order object
			 *
			 * @var \WC_Order $order
			 */
			$order = wc_get_order( $orderId );

			if ( $order ) {
				$upsellPaymentIntentIds = [];
				if (class_exists('\WFOCU_Gateway')) {
					$upsellPaymentIntentIds = \Airwallex\Gateways\FunnelKitUpsell::getInstance()->getUpsellPaymentIntentIds($order);
				}
				if ( in_array( $paymentIntent->getId(), $upsellPaymentIntentIds, true ) ) {
					// An upsell intent must not complete the parent checkout order. When the
					// browser never recorded the offer, the trusted succeeded intent can.
					if ( Webhook::STATUS_PAYMENT_INTENT_SUCCEEDED === $eventType ) {
						try {
							$trustedPaymentIntent = $this->getTrustedPaymentIntent( $paymentIntent );
							\Airwallex\Gateways\FunnelKitUpsell::getInstance()->recordChargedUpsellFromWebhook( $order, $trustedPaymentIntent );
						} catch ( Exception $e ) {
							$logService->error(
								'Upsell webhook failed to record charged offer.',
								LogService::exceptionMetadata(
									$e,
									array(
										'order_id'          => $order->get_id(),
										'payment_intent_id' => $paymentIntent->getId(),
									)
								),
								'',
								RemoteLog::ON_PROCESS_WEBHOOK_ERROR
							);
							// 500 asks Airwallex to retry. The controller maps every other exception to 401.
							wp_send_json( array( 'success' => 0 ), 500 );
							die;
						}
					}
					return;
				}
				if (in_array($paymentIntent->getStatus(), [StructPaymentIntent::STATUS_CREATED, StructPaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD], true)) {
					if (method_exists($order, 'add_order_note')) {
						$order->add_order_note( 'Airwallex Webhook notification: ' . $eventType . "\n\n" . 'Amount: ' . $paymentIntent->getAmount() . $paymentIntent->getCurrency() );
					}
					return;
				}
				$this->verifyIntentFromOrder( $order, $paymentIntent, $eventType );
				switch ( $eventType ) {
					case Webhook::STATUS_PAYMENT_INTENT_CANCELLED:
						$logService->debug( 'skip cancelled webhook to avoid long pending orders being marked failed', $eventType );
						break;
					case Webhook::STATUS_PAYMENT_INTENT_PAYMENT_FAILED:
						if ( $this->isSubscriptionRenewalOrder( $order ) ) {
							$logService->debug( '🖧 payment failed webhook skipped for subscription renewal order', $eventType );
							break;
						}
						$logService->debug( '🖧 payment failed webhook, marking order declined', $eventType );
						$orderService->setTemporaryOrderStateAfterDecline( $order );
						break;
					case Webhook::STATUS_PAYMENT_INTENT_SUCCEEDED:
					case Webhook::STATUS_PAYMENT_INTENT_CAPTURE_REQUIRED:
					case Webhook::STATUS_PAYMENT_INTENT_REQUIRES_CAPTURE:
						if ($order instanceof WC_Order) {
							// Never complete an order from the webhook body alone. Re-fetch the
							// payment intent from the Airwallex API and complete the order based on
							// the trusted intent's status, amount and currency instead.
							$trustedPaymentIntent = $this->getTrustedPaymentIntent( $paymentIntent );
							$orderService->setPaymentSuccess( $order, $trustedPaymentIntent, __METHOD__ );
						}
						break;
					default:
						if ( $paymentIntent->getStatus() === StructPaymentIntent::STATUS_REQUIRES_CUSTOMER_ACTION ) {
							$logService->debug( '🖧 detected pending status from webhook', $eventType );
							$trustedPaymentIntent = $this->getTrustedPaymentIntent( $paymentIntent );
							$this->verifyIntentFromOrder( $order, $trustedPaymentIntent, $eventType );
							$orderService->setPaymentSuccess( $order, $trustedPaymentIntent, __METHOD__ );
							if ( StructPaymentIntent::STATUS_REQUIRES_CUSTOMER_ACTION === $trustedPaymentIntent->getStatus() ) {
								$orderService->setPendingStatus( $order, $trustedPaymentIntent );
							}
						}
				}

				if (method_exists($order, 'add_order_note')) {
					$order->add_order_note( 'Airwallex Webhook notification: ' . $eventType . "\n\n" . 'Amount: ' . $paymentIntent->getAmount() . $paymentIntent->getCurrency() . "\n\nCaptured amount: " . $paymentIntent->getCapturedAmount() );
				}
			}
			return;
		}
		if ( 'refund' === $eventObjectType ) {
			$refund = new StructRefund( $messageData['data']['object'] );
			// Per Airwallex Refund API docs, refund statuses are RECEIVED, ACCEPTED, SETTLED, and FAILED.
			// ACCEPTED means the refund has been accepted by the payment method provider and can be
			// considered completed, whereas SETTLED (reconciled for the settlement report) can take 2-3
			// business days. We process ACCEPTED (and legacy PROCESSING) immediately so merchants get
			// prompt feedback, while preserving the actual status in order meta so subsequent SETTLED or
			// FAILED webhooks are recorded accurately and out-of-order events cannot regress terminal states.
			if ( ! in_array( $refund->getStatus(), array( StructRefund::STATUS_ACCEPTED, StructRefund::STATUS_PROCESSING, StructRefund::STATUS_SETTLED, StructRefund::STATUS_FAILED ), true ) ) {
				return;
			}
			$refundMetaKey    = OrderService::getRefundOrderMetaKey( $refund->getId() );
			$incomingStatus   = $refund->getStatus();
			$terminalStatuses = array( StructRefund::STATUS_SETTLED, StructRefund::STATUS_FAILED );

			$logService->debug( '🖧 received refund webhook, refund id: ' . $refund->getId() );
			$order = $orderService->getOrderByAirwallexRefundId( $refund->getId() );
			if ( $order ) {
				$refundInfo    = $order->get_meta( $refundMetaKey, true );
				$refundInfo    = is_array( $refundInfo ) ? $refundInfo : array();
				$currentStatus = isset( $refundInfo['status'] ) ? (string) $refundInfo['status'] : '';

				if ( StructRefund::STATUS_FAILED === $incomingStatus ) {
					if ( StructRefund::STATUS_FAILED !== $currentStatus ) {
						$failureReason = $this->extractRefundFailureReason( $messageData );
						$order->add_order_note( $this->buildRefundFailureNote( $eventType, $refund, $failureReason ) );
						$refundInfo['status'] = StructRefund::STATUS_FAILED;
						if ( '' !== $failureReason ) {
							$refundInfo['failure_reason'] = $failureReason;
						}
						$order->update_meta_data( $refundMetaKey, $refundInfo );
						$order->save();
					}
				} elseif ( ! in_array( $currentStatus, $terminalStatuses, true ) ) {
					if ( ! in_array( $currentStatus, array( StructRefund::STATUS_ACCEPTED, StructRefund::STATUS_PROCESSING ), true ) ) {
						$order->add_order_note(
							sprintf(
								/* translators: 1: Webhook event name, 2: Refund amount. */
								__( "Airwallex Webhook notification: %1\$s \n\n Amount:  (%2\$s).", 'airwallex-online-payments-gateway' ),
								$eventType,
								$refund->getAmount()
							)
						);
					}
					if ( $currentStatus !== $incomingStatus ) {
						$refundInfo['status'] = $incomingStatus;
						$order->update_meta_data( $refundMetaKey, $refundInfo );
						$order->save();
					}
				}
				$logService->debug( __METHOD__ . " - Order {$order->get_id()}, refund id {$refund->getId()}, event type {$messageData['name']}, event id " . ( $messageData['id'] ?? '' ) );
			} else {
				$paymentIntentId = $refund->getPaymentIntentId();
				$order           = $orderService->getOrderByPaymentIntentId( $paymentIntentId );
				if ( empty( $order ) ) {
					$logService->debug( __METHOD__ . ' - no order found for refund', array( 'payment_intent_id' => $paymentIntentId ) );
					if ( function_exists( 'is_multisite' ) && is_multisite() ) {
						return;
					}
					throw new Exception( esc_html( 'no order found for refund on payment_intent ' . $paymentIntentId ) );
				}

				if ( StructRefund::STATUS_FAILED === $incomingStatus ) {
					$failureReason = $this->extractRefundFailureReason( $messageData );
					$order->add_order_note( $this->buildRefundFailureNote( $eventType, $refund, $failureReason ) );
					$refundMeta = array( 'status' => StructRefund::STATUS_FAILED );
					if ( '' !== $failureReason ) {
						$refundMeta['failure_reason'] = $failureReason;
					}
					$order->update_meta_data( $refundMetaKey, $refundMeta );
					$order->save();
					return;
				}

				$order->add_order_note(
					sprintf(
						/* translators: 1: Webhook event name, 2: Refund amount. */
						__( "Airwallex Webhook notification: %1\$s \n\n Amount:  (%2\$s).", 'airwallex-online-payments-gateway' ),
						$eventType,
						$refund->getAmount()
					)
				);

				/*
					Retain some of the old logic temporarily to account for any unprocessed refunds created prior to the release.
					The old logic should be removed at a later stage.
				*/
				if ( ! $orderService->getRefundIdByAirwallexRefundId( $refund->getId() ) ) {
					if ( $orderService->getRefundByAmountAndTime( $order->get_id(), $refund->getAmount() ) ) {
						$order->add_meta_data( $refundMetaKey, array( 'status' => $incomingStatus ) );
						$order->save();
					} else {
						$refundData = array(
							'amount'         => $refund->getAmount(),
							'reason'         => $refund->getReason(),
							'order_id'       => $order->get_id(),
							'refund_payment' => false,
							'restock_items'  => false,
						);
						$wcRefund = wc_create_refund($refundData);
						if ( $wcRefund instanceof WC_Order_Refund ) {
							$order->add_meta_data( $refundMetaKey, array( 'status' => $incomingStatus ) );
							$order->save();
						} else {
							$order->add_order_note(
								sprintf(
									/* translators: 1.Refund ID. */
									__( 'Failed to create WC refund from webhook notification for refund (%s).', 'airwallex-online-payments-gateway' ),
									$refund->getId()
								)
							);
							$logService->error(
								'Failed to create WooCommerce refund from webhook notification.',
								array(
									'order_id'          => $order->get_id(),
									'refund_id'         => $refund->getId(),
									'payment_intent_id' => $paymentIntentId,
									'error_code'        => RemoteLog::ERROR_CODE_INTERNAL_ERROR,
								),
								'',
								RemoteLog::ON_PROCESS_WEBHOOK_ERROR
							);
						}
					}
				}
			}
		}
	}

	/**
	 * Extract a human-readable failure reason from a refund.failed webhook payload.
	 *
	 * @param array $messageData
	 * @return string
	 */
	private function extractRefundFailureReason( array $messageData ): string {
		$object = isset( $messageData['data']['object'] ) && is_array( $messageData['data']['object'] ) ? $messageData['data']['object'] : array();
		$error  = isset( $messageData['data']['error'] ) && is_array( $messageData['data']['error'] ) ? $messageData['data']['error'] : array();

		$candidates = array();
		if ( isset( $object['failure_reason'] ) ) {
			if ( is_string( $object['failure_reason'] ) ) {
				$candidates[] = $object['failure_reason'];
			} elseif ( is_array( $object['failure_reason'] ) ) {
				$candidates[] = $object['failure_reason']['message'] ?? '';
				$candidates[] = $object['failure_reason']['code'] ?? '';
			}
		}
		$candidates[] = $object['error_message'] ?? '';
		$candidates[] = $object['error_code'] ?? '';
		$candidates[] = $error['message'] ?? '';
		$candidates[] = $error['code'] ?? '';
		$candidates[] = $object['reason'] ?? '';

		foreach ( $candidates as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				$text = trim( (string) $candidate );
				if ( '' !== $text ) {
					return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $text ) : $text;
				}
			}
		}

		return '';
	}

	/**
	 * Build the order note for a failed refund webhook.
	 *
	 * @param string       $eventType
	 * @param StructRefund $refund
	 * @param string       $failureReason
	 * @return string
	 */
	private function buildRefundFailureNote( $eventType, StructRefund $refund, string $failureReason = '' ): string {
		if ( '' !== $failureReason ) {
			return sprintf(
				/* translators: 1: Webhook event name, 2: Refund ID, 3: Refund amount, 4: Failure reason. */
				__( "Airwallex Webhook notification: %1\$s\n\nRefund ID: %2\$s\nAmount: (%3\$s)\nReason: %4\$s", 'airwallex-online-payments-gateway' ),
				$eventType,
				$refund->getId(),
				$refund->getAmount(),
				$failureReason
			);
		}

		return sprintf(
			/* translators: 1: Webhook event name, 2: Refund ID, 3: Refund amount. */
			__( "Airwallex Webhook notification: %1\$s\n\nRefund ID: %2\$s\nAmount: (%3\$s)", 'airwallex-online-payments-gateway' ),
			$eventType,
			$refund->getId(),
			$refund->getAmount()
		);
	}

	/**
	 * Get the OrderService instance.
	 *
	 * Wrapped in its own method so it can be overridden in tests.
	 *
	 * @return OrderService
	 */
	protected function getOrderService() {
		return new OrderService();
	}

	/**
	 * Retrieve the payment intent from the Airwallex API so an order is only ever completed
	 * from a trusted source, not from the (unauthenticated-reachable) webhook body.
	 *
	 * Wrapped in its own method so it can be overridden in tests.
	 *
	 * @param StructPaymentIntent $paymentIntentFromWebhook
	 * @return StructPaymentIntent
	 * @throws Exception when the intent cannot be retrieved.
	 */
	protected function getTrustedPaymentIntent( StructPaymentIntent $paymentIntentFromWebhook ) {
		return ( new RetrievePaymentIntent() )->setPaymentIntentId( $paymentIntentFromWebhook->getId() )->send();
	}

	public function verifyIntentFromOrder($order, StructPaymentIntent $paymentIntent, $eventType) {
		if ( empty( $order ) ) {
			throw new Exception( esc_html( 'No order found for the order id in webhook. Payment intent id: ' . $paymentIntent->getId() ) );
		}
		// A genuine payment_intent webhook always carries an intent id. Reject an empty id so it
		// cannot match an order that has no intent id yet (empty === empty), which would otherwise
		// let an attacker target any pending order.
		if ( '' === (string) $paymentIntent->getId() ) {
			throw new Exception( 'Missing payment intent id in webhook event ' . esc_html( $eventType ) );
		}
		$paymentIntentIdFromOrder = $order->get_meta( OrderService::META_KEY_INTENT_ID );
		if ( $paymentIntent->getId() !== $paymentIntentIdFromOrder ) {
			throw new Exception('Mismatch in payment intent ID from webhook and order. Debug info: ' . wp_json_encode([
				'payment_intent_id_from_order' => $paymentIntentIdFromOrder,
				'payment_intent_id_from_webhook' => $paymentIntent->getId(),
				'event_name' => $eventType,
			]));
		}
	}

	/**
	 * Verify webhook content and signature
	 *
	 * @param array $headers
	 * @param string $msg
	 * @throws Exception
	 */
	private function verifySignature( $headers, $msg ) {
		if ( $this->isForeignMultisitePayload( $msg ) ) {
			$repository = new AccountRepository();
			if ( $repository->registryExists() ) {
				foreach ( $repository->listAccounts() as $account ) {
					$candidate = trim( (string) $account->getWebhookSecret() );
					if ( '' === $candidate ) {
						continue;
					}
					try {
						Util::verifySignature( $headers, $msg, $candidate );
						return;
					} catch ( Exception $e ) {
						continue;
					}
				}
				throw new Exception( 'Webhook signature did not match any connected account.' );
			}
		}

		// Single-account stores keep the legacy secret. A registry uses the
		// secret of the account stored on the order from this webhook.
		$secret = $this->resolveWebhookSecret( $msg );
		$secret = is_string( $secret ) ? trim( $secret ) : '';

		// A webhook must never be accepted unless it is authenticated with a secret that is
		// actually configured. Refuse to verify when the secret, timestamp or signature is
		// empty rather than computing an HMAC with an empty key, which an attacker can
		// trivially reproduce on a store that never set a webhook secret.
		if ( '' === $secret ) {
			throw new Exception( 'Webhook secret is not configured; refusing to process the webhook.' );
		}

		Util::verifySignature( $headers, $msg, $secret );
	}

	/**
	 * @param string $msg
	 * @return string
	 */
	private function correlationIdFromPayload( $msg ): string {
		$decoded = json_decode( (string) $msg, true );
		$id      = is_array( $decoded ) && isset( $decoded['id'] ) ? $decoded['id'] : '';

		return Util::correlationId( $id );
	}

	private function resolveWebhookSecret( $msg ): string {
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return Util::getWebhookSecret();
		}

		$account = $this->registryAccountFromWebhook( $repository, $msg );
		if ( ! $account instanceof ConnectedAccount ) {
			throw new Exception(
				$this->orderFromWebhook( $msg )
					? 'Webhook order has no connected account.'
					: 'No order found for webhook under a multi-account configuration.'
			);
		}
		// Use this account's secret, including the default account when the
		// order has no account id. Do not read account_id / accountId from
		// the webhook body to choose or verify it. That field is not the
		// connected account id and is not a UUID.
		return $account->getWebhookSecret();
	}

	private function registryAccountFromWebhook( AccountRepository $repository, $msg ): ?ConnectedAccount {
		$order = $this->orderFromWebhook( $msg );
		if ( $order ) {
			return $this->accountForWebhookOrder( $repository, $order );
		}
		return 1 === count( $repository->listAccounts() )
			? $repository->getDefault()
			: null;
	}

	private function accountForWebhookOrder( AccountRepository $repository, $order ): ?ConnectedAccount {
		$accountId = '';
		if ( is_object( $order ) && is_callable( array( $order, 'get_meta' ) ) ) {
			$accountId = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
		}
		if ( '' !== $accountId ) {
			$account = $repository->getByAccountId( $accountId );
			if ( $account instanceof ConnectedAccount ) {
				return $account;
			}
			throw new Exception( 'Webhook order account ' . esc_html( $accountId ) . ' is not a connected account.' );
		}
		// Orders placed before account routing have no account id.
		return $repository->getDefault();
	}

	private function applyAccountFromWebhook( $msg ) {
		$repository = new AccountRepository();
		if ( ! $repository->registryExists() ) {
			return;
		}
		try {
			$account = $this->registryAccountFromWebhook( $repository, $msg );
		} catch ( Exception $e ) {
			return;
		}
		if ( $account instanceof ConnectedAccount ) {
			ClientFactory::forAccount( $account );
		}
	}

	/**
	 * Resolve the order a webhook payload refers to, once per payload.
	 *
	 * @param string $msg
	 * @return \WC_Order|null
	 */
	private function orderFromWebhook( $msg ) {
		$key = md5( (string) $msg );
		if ( ! array_key_exists( $key, $this->resolvedOrders ) ) {
			$this->resolvedOrders[ $key ] = $this->lookupOrderFromWebhook( $msg );
		}

		return $this->resolvedOrders[ $key ];
	}

	/**
	 * Read the order out of a webhook payload, without the memoisation.
	 *
	 * @param string $msg
	 * @return \WC_Order|null
	 */
	private function lookupOrderFromWebhook( $msg ) {
		$data = json_decode( (string) $msg, true );
		if ( ! is_array( $data ) || empty( $data['name'] ) || empty( $data['data']['object'] ) || ! is_array( $data['data']['object'] ) ) {
			return null;
		}
		$eventObjectType = explode( '.', (string) $data['name'] )[0];
		if ( 'payment_intent' === $eventObjectType ) {
			$paymentIntent = new StructPaymentIntent( $data['data']['object'] );
			if ( $this->isForeignMultisitePaymentIntent( $paymentIntent ) ) {
				return null;
			}
			$orderId       = $this->getOrderIdForPaymentIntent( $paymentIntent );
			if ( $orderId <= 0 ) {
				return null;
			}
			$order = wc_get_order( $orderId );
			return $order ? $order : null;
		}
		if ( 'refund' === $eventObjectType ) {
			$refund       = new StructRefund( $data['data']['object'] );
			$orderService = $this->getOrderService();
			if ( '' !== $refund->getId() ) {
				$order = $orderService->getOrderByAirwallexRefundId( $refund->getId() );
				if ( $order ) {
					return $order;
				}
			}
			if ( '' === $refund->getPaymentIntentId() ) {
				return null;
			}
			$order = $orderService->getOrderByPaymentIntentId( $refund->getPaymentIntentId() );
			return $order ? $order : null;
		}
		return null;
	}

	/**
	 * Whether the order is a WooCommerce Subscriptions renewal order.
	 *
	 * Renewal order failure status and retry scheduling are managed by
	 * WooCommerce Subscriptions and do_subscription_payment(), so the async
	 * payment_intent.payment_failed webhook must not overwrite the order status.
	 *
	 * @param mixed $order
	 * @return bool
	 */
	private function isSubscriptionRenewalOrder( $order ): bool {
		if ( ! is_object( $order ) ) {
			return false;
		}
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
			return true;
		}
		return is_callable( array( $order, 'get_meta' ) ) && '' !== (string) $order->get_meta( '_subscription_renewal' );
	}

	private function isForeignMultisitePayload( $msg ): bool {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ! function_exists( 'get_current_blog_id' ) ) {
			return false;
		}
		$data = json_decode( (string) $msg, true );
		if ( ! is_array( $data ) || empty( $data['name'] ) || empty( $data['data']['object'] ) || ! is_array( $data['data']['object'] ) ) {
			return false;
		}
		$eventObjectType = explode( '.', (string) $data['name'] )[0];
		if ( 'payment_intent' === $eventObjectType ) {
			return $this->isForeignMultisitePaymentIntent( new StructPaymentIntent( $data['data']['object'] ) );
		}
		return 'refund' === $eventObjectType && null === $this->orderFromWebhook( $msg );
	}

	private function isForeignMultisitePaymentIntent( StructPaymentIntent $paymentIntent ): bool {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() || ! function_exists( 'get_current_blog_id' ) ) {
			return false;
		}
		$metaData = $paymentIntent->getMetadata();
		return ! empty( $metaData['wp_blog_id'] ) && (int) $metaData['wp_blog_id'] !== (int) get_current_blog_id();
	}

	/**
	 * Get order id from payment intent
	 *
	 * @param StructPaymentIntent $paymentIntent
	 * @return int
	 */
	private function getOrderIdForPaymentIntent( StructPaymentIntent $paymentIntent ): int {
		$metaData = $paymentIntent->getMetadata();
		if ( ! empty( $metaData['wp_order_id'] ) ) {
			return (int) $metaData['wp_order_id'];
		}
		return (int) $paymentIntent->getMerchantOrderId();
	}
}
