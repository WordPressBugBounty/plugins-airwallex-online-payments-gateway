/**
 * Client checkout funnel telemetry (EPP-1214).
 */

export const EVENTS = {
	RENDERED: 'CHECKOUT_ELEMENT_RENDERED',
	METHOD_SELECTED: 'PAYMENT_METHOD_SELECTED',
	SUBMITTED: 'PAYMENT_SUBMITTED',
	CONFIRMED: 'PAYMENT_INTENT_CONFIRMED',
	SUCCEEDED: 'CHECKOUT_SUCCEEDED',
	FAILED: 'CHECKOUT_FAILED',
};

interface TrackOptions {
	payment_method?: string;
	is_default?: boolean;
	error_reason?: string;
	intent_id?: string;
}

let currentSessionId: string | null = null;
const sessionByMethod: Record<string, string> = {};
let methodSelectedOnce = false;
let confirmedIntentId: string | null = null;

function uuid(): string {
	try {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
	} catch (e) {
		// fall through
	}
	return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
		const r = Math.random() * 16 | 0;
		const v = c === 'x' ? r : (r & 0x3 | 0x8);
		return v.toString(16);
	});
}

export function getSessionId(paymentMethod?: string): string {
	if (paymentMethod) {
		if (sessionByMethod[paymentMethod]) {
			return sessionByMethod[paymentMethod];
		}
		if (Object.keys(sessionByMethod).length > 0) {
			return newSession(paymentMethod);
		}
	}
	if (!currentSessionId) {
		currentSessionId = uuid();
	}
	return currentSessionId;
}

export function newSession(paymentMethod?: string): string {
	currentSessionId = uuid();
	if (paymentMethod) {
		sessionByMethod[paymentMethod] = currentSessionId;
	}
	methodSelectedOnce = false;
	confirmedIntentId = null;
	return currentSessionId;
}

export function track(eventName: string, opts?: TrackOptions): void {
	try {
		const url = typeof awxCommonData !== 'undefined' ? awxCommonData?.checkoutFunnel?.url : '';
		const nonce = typeof awxCommonData !== 'undefined' ? awxCommonData?.checkoutFunnel?.nonce : '';
		if (!url || !nonce) {
			return;
		}
		const options = opts || {};
		const payload: Record<string, unknown> = {
			eventName: eventName,
			sessionId: getSessionId(options.payment_method),
			security: String(nonce),
		};
		if (options.payment_method) {
			payload.paymentMethod = String(options.payment_method);
		}
		if (options.is_default) {
			payload.isDefault = true;
		}
		if (options.error_reason) {
			payload.errorReason = String(options.error_reason).slice(0, 255);
		}
		if (options.intent_id) {
			payload.intentId = String(options.intent_id);
		}

		const body = JSON.stringify(payload);
		if (typeof navigator !== 'undefined' && typeof navigator.sendBeacon === 'function') {
			if (navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }))) {
				return;
			}
		}
		if (typeof window.fetch === 'function') {
			window.fetch(url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: body,
				keepalive: true,
				credentials: 'same-origin',
			}).catch(function () {
				// telemetry stays silent
			});
		}
	} catch (e) {
		// Never let telemetry break checkout.
	}
}

export function trackRendered(paymentMethod: string, sessionId?: string): void {
	const existing = sessionId ? String(sessionId).trim() : '';
	if (existing) {
		currentSessionId = existing.slice(0, 64);
	} else {
		newSession();
	}
	if (paymentMethod && currentSessionId) {
		sessionByMethod[paymentMethod] = currentSessionId;
	}
	track(EVENTS.RENDERED, { payment_method: paymentMethod });
}

export function trackMethodSelected(paymentMethod: string): void {
	const isDefault = !methodSelectedOnce;
	methodSelectedOnce = true;
	track(EVENTS.METHOD_SELECTED, { payment_method: paymentMethod, is_default: isDefault });
}

export function logBrowserConfirm(intentId: string | null | undefined, paymentMethod: string): void {
	if (!intentId || confirmedIntentId === intentId) {
		return;
	}
	confirmedIntentId = intentId;
	track(EVENTS.CONFIRMED, { payment_method: paymentMethod, intent_id: intentId });
}

export function logFailure(paymentMethod: string, errorReason?: string): void {
	track(EVENTS.FAILED, { payment_method: paymentMethod, error_reason: errorReason });
}

export function attachCheckoutSessionField(form: HTMLElement | Document | string | JQuery, paymentMethod?: string): void {
	try {
		const $form = jQuery(form as JQuery);
		if (!$form.length) {
			return;
		}
		let $input = $form.find('input[name="awx_session_id"]');
		if (!$input.length) {
			$input = jQuery('<input>', { type: 'hidden', name: 'awx_session_id' }).appendTo($form);
		}
		$input.val(getSessionId(paymentMethod));
	} catch (e) {
		// checkout must proceed without the field
	}
}

/**
 * Register a WooCommerce Block payment method's `onPaymentSetup` hook to
 * emit `PAYMENT_SUBMITTED` and pass `awx_session_id` to `process_payment()`.
 */
export function registerBlockCheckoutFunnel(
	paymentMethod: string,
	props?: {
		eventRegistration?: { onPaymentSetup?: (cb: () => unknown) => () => void };
		emitResponse?: { responseTypes: { SUCCESS: string } };
	},
	extraData?: Record<string, unknown>,
): (() => void) | undefined {
	const onPaymentSetup = props?.eventRegistration?.onPaymentSetup;
	const emitResponse = props?.emitResponse;
	if (!onPaymentSetup || !emitResponse) {
		return undefined;
	}
	trackRendered(paymentMethod);
	trackMethodSelected(paymentMethod);
	return onPaymentSetup(() => {
		track(EVENTS.SUBMITTED, { payment_method: paymentMethod });
		return {
			type: emitResponse.responseTypes.SUCCESS,
			meta: {
				paymentMethodData: {
					...extraData,
					awx_session_id: getSessionId(paymentMethod),
				},
			},
		};
	});
}
