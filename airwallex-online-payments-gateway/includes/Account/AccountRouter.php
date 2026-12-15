<?php

namespace Airwallex\Account;

use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Cancel as CancelPaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Retrieve as RetrievePaymentIntent;
use Airwallex\PayappsPlugin\CommonLibrary\Gateway\PluginService\Log as RemoteLog;
use Airwallex\PayappsPlugin\CommonLibrary\Struct\PaymentIntent as StructPaymentIntent;
use Airwallex\Services\LogService;
use Airwallex\Services\OrderService;
use Exception;

class AccountRouter {

	private AccountRepository $repository;

	public function __construct( ?AccountRepository $repository = null ) {
		$this->repository = $repository ? $repository : new AccountRepository();
	}

	public function resolveForOrder( $order, string $env = '' ): ConnectedAccount {
		$stored = $this->storedAccount( $order, $env );
		// A paid order keeps the account that took the payment. An unpaid order
		// is resolved again so a billing-country change is not stuck on the
		// account chosen by an earlier checkout attempt.
		if ( $stored && ! $this->canReroute( $order ) ) {
			return $stored;
		}

		$routed = $this->matchRoutedAccount( $order, $env );
		if ( $routed ) {
			return $routed;
		}

		return $this->repository->getDefault( $env );
	}

	private function storedAccount( $order, string $env ): ?ConnectedAccount {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_meta' ) ) ) {
			return null;
		}
		$existing = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
		if ( '' === $existing ) {
			return null;
		}
		return $this->repository->getByAccountId( $existing, $env );
	}

	private function canReroute( $order ): bool {
		if ( ! is_object( $order ) ) {
			return false;
		}
		if ( is_callable( array( $order, 'is_paid' ) ) && $order->is_paid() ) {
			return false;
		}
		if ( is_callable( array( $order, 'needs_payment' ) ) ) {
			return (bool) $order->needs_payment();
		}
		return false;
	}

	private function matchRoutedAccount( $order, string $env ): ?ConnectedAccount {
		if ( ! $this->repository->registryExists() ) {
			return null;
		}
		$rules = RoutingRules::load( $env );
		if ( ! $rules->isEnabled() ) {
			return null;
		}
		$accountId = $rules->matchAccountId( $rules->resolveSignal( $order ) );
		if ( '' === $accountId ) {
			return null;
		}
		$account = $this->repository->getByAccountId( $accountId, $env );
		if ( $account && $account->isEnabled() ) {
			return $account;
		}
		return null;
	}

	public function savedCardRoutingPayload(): array {
		$rules   = RoutingRules::load();
		$enabled = $rules->isEnabled() && $this->repository->registryExists();
		return array(
			'enabled'               => $enabled,
			'basis'                 => $rules->getBasis(),
			'has_rules'             => $enabled && $this->hasEnabledAccountRule( $rules ),
			'enabled_account_count' => $this->enabledAccountCount(),
		);
	}

	public function accountIdForSavedCards( $billingCountry, $shippingCountry, $currency ): ?string {
		$rules = RoutingRules::load();
		if ( ! $rules->isEnabled() || ! $this->repository->registryExists() ) {
			return $this->enabledDefaultAccountId();
		}
		$signal = $this->checkoutDisplaySignal( $rules, $billingCountry, $shippingCountry, $currency );
		$accountId = $rules->matchAccountId( $signal );
		if ( '' !== $accountId ) {
			$account = $this->repository->getByAccountId( $accountId );
			if ( $account && $account->isEnabled() ) {
				return $account->getAccountId();
			}
		}
		return $this->enabledDefaultAccountId();
	}

	private function hasEnabledAccountRule( RoutingRules $rules ): bool {
		foreach ( $rules->getRules() as $rule ) {
			if ( empty( $rule['account_id'] ) || empty( $rule['match'] ) || ! is_array( $rule['match'] ) ) {
				continue;
			}
			$account = $this->repository->getByAccountId( (string) $rule['account_id'] );
			if ( $account && $account->isEnabled() ) {
				return true;
			}
		}
		return false;
	}

	private function enabledDefaultAccountId(): ?string {
		$default = $this->repository->getDefault();
		if ( $default && $default->isEnabled() && '' !== $default->getAccountId() ) {
			return $default->getAccountId();
		}
		return null;
	}

	private function enabledAccountCount(): int {
		$count = 0;
		foreach ( $this->repository->listAccounts() as $account ) {
			if ( $account->isEnabled() && '' !== $account->getAccountId() ) {
				$count++;
			}
		}
		return $count;
	}

	private function checkoutDisplaySignal( RoutingRules $rules, $billingCountry, $shippingCountry, $currency ): string {
		$basis    = $rules->getBasis();
		$billing  = strtoupper( trim( (string) $billingCountry ) );
		$shipping = strtoupper( trim( (string) $shippingCountry ) );
		$currency = strtoupper( trim( (string) $currency ) );
		if ( RoutingRules::BASIS_BILLING_COUNTRY === $basis ) {
			return $billing;
		}
		if ( RoutingRules::BASIS_CURRENCY === $basis ) {
			// An omitted currency is a missing signal. Callers that know the
			// checkout currency pass it in; do not substitute the store currency.
			return $currency;
		}
		return $shipping;
	}

	public function resolveForPreview( string $env = '' ): ConnectedAccount {
		if ( ! $this->repository->registryExists() ) {
			return $this->repository->getDefault( $env );
		}
		$rules = RoutingRules::load( $env );
		if ( ! $rules->isEnabled() ) {
			return $this->repository->getDefault( $env );
		}
		$accountId = $rules->matchAccountId( $rules->resolvePreviewSignal() );
		if ( '' !== $accountId ) {
			$account = $this->repository->getByAccountId( $accountId, $env );
			if ( $account && $account->isEnabled() ) {
				return $account;
			}
		}
		return $this->repository->getDefault( $env );
	}

	public function assignToOrder( $order, string $env = '' ): ConnectedAccount {
		$account = $this->resolveForOrder( $order, $env );
		return $this->assignAccountToOrder( $order, $account, $env );
	}

	public function assignAccountToOrder( $order, ConnectedAccount $account, string $env = '' ): ConnectedAccount {
		$stored = $this->storedAccount( $order, $env );
		if ( $stored && ! $this->canReroute( $order ) ) {
			return $stored;
		}
		if ( $account instanceof ConnectedAccount
			&& '' !== $account->getAccountId()
			&& is_object( $order )
			&& is_callable( array( $order, 'get_meta' ) ) ) {
			$current = (string) $order->get_meta( ConnectedAccount::ORDER_META_ACCOUNT_ID );
			if ( $current !== $account->getAccountId() ) {
				// Cancel the intent on the account that created it before the order
				// moves. A later success webhook for that intent would otherwise be
				// rejected, while the shopper could still pay it.
				$leaving = $this->accountIdOwningOrderIntent( $order, $current, $env );
				if ( '' !== $leaving
					&& $leaving !== $account->getAccountId()
					&& ! $this->releasePreviousAccountIntent( $order, $leaving, $env ) ) {
					$previous = $this->repository->getByAccountId( $leaving, $env );
					if ( $previous instanceof ConnectedAccount ) {
						return $previous;
					}
					throw new Exception( 'Unable to cancel the payment intent on the previous account.' );
				}
				$order->update_meta_data( ConnectedAccount::ORDER_META_ACCOUNT_ID, $account->getAccountId() );
				if ( is_callable( array( $order, 'save' ) ) ) {
					$order->save();
				}
			}
		}
		return $account;
	}

	/**
	 * The account the order's open Payment Intent was created on, or ''.
	 *
	 * Orders that predate account routing - and those whose first checkout
	 * attempt ran before the registry existed - carry an intent but no account
	 * marker. Treating a missing marker as "nothing to cancel" would leave that
	 * intent live and payable on the default account while the order moves
	 * elsewhere and creates a second one, so the shopper can be charged twice
	 * and the first intent's webhook no longer reconciles. Those orders were
	 * served by the default account, which is also what getForOrder() and the
	 * webhook account lookup assume for them.
	 *
	 * @param object $order
	 * @param string $storedAccountId
	 * @param string $env
	 * @return string
	 */
	private function accountIdOwningOrderIntent( $order, string $storedAccountId, string $env ): string {
		if ( '' !== $storedAccountId ) {
			return $storedAccountId;
		}
		if ( ! is_callable( array( $order, 'get_meta' ) )
			|| '' === (string) $order->get_meta( OrderService::META_KEY_INTENT_ID ) ) {
			return '';
		}
		return (string) $this->repository->getDefaultAccountId( $env );
	}

	/**
	 * Drop the open Payment Intent that belongs to the account we are leaving.
	 * Returns false when that intent has already taken payment, or when it
	 * cannot be cancelled, so the order stays on the account that owns it.
	 * An unpaid order whose previous account is no longer connected cannot
	 * cancel that intent; the local intent id is dropped so checkout can move.
	 *
	 * @param object $order
	 * @param string $previousAccountId
	 * @param string $env
	 * @return bool
	 */
	private function releasePreviousAccountIntent( $order, string $previousAccountId, string $env ): bool {
		$intentId = (string) $order->get_meta( OrderService::META_KEY_INTENT_ID );
		if ( '' === $intentId ) {
			return true;
		}
		$previous = $this->repository->getByAccountId( $previousAccountId, $env );
		if ( ! $previous instanceof ConnectedAccount || '' === $previous->getAccountId() ) {
			if ( $this->canReroute( $order ) ) {
				LogService::getInstance()->error( 'Cannot cancel payment intent ' . $intentId . ' on missing account ' . $previousAccountId . '. The unpaid order will move to a new account.' );
				if ( is_callable( array( $order, 'add_order_note' ) ) ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: payment intent id, 2: Airwallex account id. */
							__( 'Airwallex could not cancel payment intent %1$s because account %2$s is no longer connected. This unpaid order will be charged on the newly selected account.', 'airwallex-online-payments-gateway' ),
							$intentId,
							$previousAccountId
						)
					);
				}
				if ( is_callable( array( $order, 'delete_meta_data' ) ) ) {
					$order->delete_meta_data( OrderService::META_KEY_INTENT_ID );
				}
				$this->clearSessionIntent( $intentId );
				return true;
			}
			LogService::getInstance()->error( 'Cannot cancel payment intent on missing account ' . $previousAccountId );
			return false;
		}
		try {
			$released = ClientFactory::withAccount(
				$previous,
				function () use ( $intentId ) {
					$paymentIntent = ( new RetrievePaymentIntent() )->setPaymentIntentId( $intentId )->send();
					if ( $paymentIntent->isAuthorized() || $paymentIntent->isCaptured() ) {
						return false;
					}
					if ( StructPaymentIntent::STATUS_CANCELLED !== $paymentIntent->getStatus() ) {
						( new CancelPaymentIntent() )
							->setPaymentIntentId( $intentId )
							->setCancellationReason( 'abandoned' )
							->send();
					}
					return true;
				},
				$env
			);
		} catch ( Exception $e ) {
			LogService::getInstance()->error(
				'Cancel payment intent before account change failed.',
				LogService::exceptionMetadata( $e, array( 'payment_intent_id' => $intentId ) ),
				'',
				RemoteLog::ON_REFUND_ERROR
			);
			return false;
		}
		if ( ! $released ) {
			return false;
		}
		if ( is_callable( array( $order, 'delete_meta_data' ) ) ) {
			$order->delete_meta_data( OrderService::META_KEY_INTENT_ID );
		}
		$this->clearSessionIntent( $intentId );
		return true;
	}

	private function clearSessionIntent( string $intentId ): void {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session || ! is_callable( array( WC()->session, 'get' ) ) ) {
			return;
		}
		if ( (string) WC()->session->get( 'airwallex_payment_intent_id' ) === $intentId ) {
			WC()->session->set( 'airwallex_payment_intent_id', '' );
		}
	}
}
