import { getSetting } from '@woocommerce/settings';
import { loadAirwallex, type InitOptions } from 'airwallex-payment-elements';
import { createOrder, getExpressCheckoutData } from "./api";
import { getSupportedNetworksForApplePay, getSupportedNetworksForGooglePay } from '../utils';
import { isGooglePayReady, waitForScript } from '../../../assets/js/expressCheckout/google-pay-availability';
import { logBrowserConfirm, logFailure, track, EVENTS } from '../../../assets/js/checkout-funnel';
import type { PlaceOrderResponse } from '../../types/api';
import type { AllowedCardNetworks } from "../../types/config";

export type ExpressWallet = 'applepay' | 'googlepay';
export const WALLET_CONFIG = {
	applepay: { elementType: 'applePayButton', containerId: 'awxApplePayButton' },
	googlepay: { elementType: 'googlePayButton', containerId: 'awxGooglePayButton' },
} as const;
export interface WalletElement {
	mount(id: string): unknown;
	on(event: string, handler: (event: Event) => void): void;
	update(options: Record<string, unknown>): void;
}
export interface ConfirmableWalletElement extends WalletElement {
	confirmIntent(data: { client_secret: string; payment_consent?: Record<string, string> }): {
		then(cb: () => void): { catch(cb: (e: unknown) => void): unknown };
	};
}
export interface ExpressShippingDataShape { needsShipping: boolean }
export const getPaymentMode = (): 'recurring' | 'oneoff' => (
	awxCommonData.getExpressCheckoutData.hasSubscriptionProduct ? 'recurring' : 'oneoff'
);

export const APPLE_PAY_VERSION = 4;

export const maskPageWhileLoading = function (timeout = 5000): void {
	jQuery.blockUI({
		message: null,
		overlayCSS: {
			background: '#fff',
			opacity: 0.6
		}
	});
	setTimeout(function () {
		jQuery.unblockUI();
	}, timeout);
};

export const removePageMask = function (): void {
	jQuery.unblockUI();
};

export const deviceSupportApplePay = (): boolean | undefined => {
	try {
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		const aps = (window as any).ApplePaySession;
		return (
			'ApplePaySession' in window &&
			aps?.supportsVersion(APPLE_PAY_VERSION) &&
			aps?.canMakePayments()
		);
	} catch {
		console.error('ApplePaySession is not supported in iframe');
	}
};

export const applePayRequiredBillingContactFields: string[] = [
	'email',
	'name',
	'phone',
	'postalAddress',
];

export const applePayRequiredShippingContactFields = (requiresShipping: boolean): string[] => {
	return requiresShipping ? [
		'email',
		'name',
		'phone',
		'postalAddress',
	] : [
		'email',
		'phone',
	];
};

interface ShippingOption {
	id: string;
	label: string;
	description?: string;
	amount?: number;
}

interface LineItem {
	label: string;
	price: number;
}

export const getGoogleFormattedShippingOptions = (shippingOptions: ShippingOption[]) => {
	return shippingOptions.map((shippingOption) => {
		return {
			id: shippingOption.id,
			label: shippingOption.label,
			description: shippingOption.description,
		};
	});
};

export const getAppleFormattedShippingOptions = (shippingOptions: ShippingOption[]) => {
	return shippingOptions.map((shippingOption) => {
		return {
			identifier: shippingOption.id,
			label: shippingOption.label,
			detail: shippingOption.description,
			amount: shippingOption.amount,
		};
	});
};

export const getAppleFormattedLineItems = (lineItems: LineItem[]) => {
	return lineItems.map((lineItem) => {
		return {
			label: lineItem.label,
			amount: lineItem.price,
		};
	});
};

export const getFormattedValueFromBlockAmount = (amount: number | string, currencyMinorUnit: number): number => {
	// google pay only allow 2 digits
	return (parseInt( amount as string, 10 ) / 10 ** currencyMinorUnit);
};

export const displayLoginConfirmation = (loginConfirmation: { message?: string; redirect_url?: string } | null = null): void => {
	if (!loginConfirmation) {
		return;
	}

	let message = loginConfirmation.message ?? '';

	// Remove asterisks from string.
	message = message.replace(/\*\*/g, '');

	if (confirm(message)) {
		// Redirect to my account page.
		window.location.href = loginConfirmation.redirect_url ?? '';
	}
};

interface ProcessErrorData {
	order_id?: string | number;
	payload?: {
		orderId?: string | number;
	};
}

export const processError = (
	data: ProcessErrorData,
	err: { message?: string },
	removePageMask: () => void,
	onError: (msg: string) => void,
): void => {
	const orderId = data.order_id ?? data.payload?.orderId;
	jQuery.ajax({
		url: awxCommonData.updateOrderStatusAfterPaymentDecline.url + '&security=' + awxCommonData.updateOrderStatusAfterPaymentDecline.nonce + "&order_id=" + orderId,
		method: 'GET',
		dataType: 'json',
		success: function(response: { success?: boolean; message?: string }) {
			const errMessage = response.success ? (err.message || '') : response.message;
			removePageMask();
			onError(errMessage as string);
			console.warn(errMessage);
		},
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		error: function(xhr: any) {
			let errMessage: string = xhr.responseText;
			if (xhr.responseJSON && xhr.responseJSON.message) {
				errMessage = xhr.responseJSON.message;
			}
			removePageMask();
			onError(errMessage);
			console.warn(errMessage);
		}
	});
};

export const abortExpressCheckoutPayment = (
	element: {
		update?(options?: Record<string, unknown>): void;
	} | undefined | null,
	wallet: 'googlepay' | 'applepay' = 'googlepay',
): void => {
	if (wallet === 'googlepay' && element && typeof element.update === 'function') {
		element.update({
			error: {
				reason: 'PAYMENT_DATA_INVALID',
				message: 'Unable to place the order. Please try again.',
				intent: 'PAYMENT_AUTHORIZATION',
			},
		});
	}
};

/**
 * Response shape from the `wc_ajax_airwallex_get_express_checkout_data`
 * handler. Only the field this function reads
 * (`data.allowedCardNetworks`) is modelled; the runtime envelope is
 * the standard `wp_send_json_success`-style `{ success, data }`.
 */
interface ExpressCheckoutDataResponse {
	success?: boolean;
	data?: { allowedCardNetworks?: AllowedCardNetworks };
}

let allowedCardNetworksPromise: Promise<AllowedCardNetworks | null | undefined> | undefined;
let sdkPromise: Promise<void> | undefined;

export const initializeExpressCheckout = (): Promise<void> => (
	sdkPromise ??= (async () => {
		const options: InitOptions = {
			env: (awxCommonData.env === 'sandbox' ? 'demo' : awxCommonData.env) as InitOptions['env'],
			locale: awxCommonData.locale as InitOptions['locale'],
			origin: window.location.origin,
		};
		const existingScript = !window.Airwallex
			? document.querySelector<HTMLScriptElement>('script[src*="/assets/elements.bundle.min.js"]:not([data-awx-failed])')
			: null;
		if (existingScript) await waitForScript(existingScript, () => Boolean(window.Airwallex), 10000);
		const wasLoaded = !!window.Airwallex;
		const sdk = await loadAirwallex(options);
		if (!sdk) throw new Error('Unable to initialize Airwallex');
		if (wasLoaded) sdk.init(options);
	})().catch(error => {
		sdkPromise = undefined;
		throw error;
	})
);

export const getCachedAllowedCardNetworks = (): AllowedCardNetworks | undefined => {
	const cached = awxCommonData.getExpressCheckoutData.allowedCardNetworks
		?? getSetting<{ allowedCardNetworks?: AllowedCardNetworks }>('airwallex_express_checkout_data', {}).allowedCardNetworks;
	if (cached) awxCommonData.getExpressCheckoutData.allowedCardNetworks = cached;
	return cached;
};

export const hasSupportedWalletNetworks = (wallet: ExpressWallet, networks?: AllowedCardNetworks | null): boolean => {
	const list = networks?.[wallet]?.[getPaymentMode()] ?? [];
	return (wallet === 'googlepay' ? getSupportedNetworksForGooglePay(list) : getSupportedNetworksForApplePay(list)).length > 0;
};

export const canMakeWalletPayment = (wallet: ExpressWallet, enabled?: boolean): boolean | Promise<boolean> => {
	if (!enabled) return false;
	const cached = getCachedAllowedCardNetworks();
	if (cached && !hasSupportedWalletNetworks(wallet, cached)) return false;
	if (wallet === 'googlepay') {
		return (async () => {
			const networks = cached ?? await getAllowedCardNetworks();
			const supported = getSupportedNetworksForGooglePay(networks?.googlepay?.[getPaymentMode()] ?? []);
			const ready = await isGooglePayReady(supported, awxCommonData.env);
			if (ready) void initializeExpressCheckout().catch(() => undefined);
			return ready;
		})();
	}
	void initializeExpressCheckout().catch(() => undefined);
	return true;
};

export const getAllowedCardNetworks = async (): Promise<AllowedCardNetworks | null | undefined> => {
	const cached = getCachedAllowedCardNetworks();
	if (cached) return cached;
	return (allowedCardNetworksPromise ??= (async () => {
		try {
			const response = (await getExpressCheckoutData()) as unknown as ExpressCheckoutDataResponse;
			const networks = response?.data?.allowedCardNetworks;
			if (response.success === false || !networks) return null;
			awxCommonData.getExpressCheckoutData.allowedCardNetworks = networks;
			return networks;
		} catch {
			console.warn('Failed to get express checkout data');
			return null;
		} finally {
			allowedCardNetworksPromise = undefined;
		}
	})());
};

export const authorizeWalletOrder = async (
	wallet: ExpressWallet,
	elementRef: { current: ConfirmableWalletElement | null },
	paymentData: unknown,
	onError: (msg: string) => void,
): Promise<void> => {
	const element = elementRef.current;
	track(EVENTS.SUBMITTED, { payment_method: wallet });
	const failOrder = (messages?: string) => {
		abortExpressCheckoutPayment(elementRef.current, wallet);
		onError(messages ?? '');
		console.warn(messages);
		removePageMask();
	};
	try {
		const order = (await createOrder(paymentData, wallet)) as unknown as PlaceOrderResponse;
		if (elementRef.current !== element) return;
		if (order.redirect_url) {
			location.href = order.redirect_url;
			return;
		}
		maskPageWhileLoading(50000);
		if (order.result === 'success' && order.payload?.clientSecret) {
			const { createConsent, clientSecret, confirmationUrl, paymentIntentId } = order.payload;
			elementRef.current?.confirmIntent({
				client_secret: clientSecret,
				...(createConsent ? { payment_consent: { next_triggered_by: 'merchant', merchant_trigger_reason: 'scheduled' } } : {}),
			}).then(() => {
				logBrowserConfirm(paymentIntentId, wallet);
				location.href = confirmationUrl;
			}).catch((error: unknown) => {
				logFailure(wallet, (error as { message?: string })?.message);
				processError(order, error as { message?: string }, removePageMask, onError);
			});
		} else failOrder(order.messages);
	} catch (error) {
		if (elementRef.current === element) failOrder((error as PlaceOrderResponse)?.messages);
	}
};
