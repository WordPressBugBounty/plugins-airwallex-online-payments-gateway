import { useEffect, useRef } from 'react';
import { useSelect, dispatch, select } from '@wordpress/data';
import { getSetting } from '@woocommerce/settings';
import { CART_STORE_KEY, CHECKOUT_STORE_KEY, PAYMENT_STORE_KEY } from '@woocommerce/block-data';
import { savedCardsCheckoutField, type SavedCardRouting } from './saved-card-routing';

const SAVED_TOKEN_RADIO_NAME = 'radio-control-wc-payment-method-saved-tokens';
const PAYMENT_METHOD_RADIO_NAME = 'radio-control-wc-payment-method-options';
const CARD_GATEWAY_ID = 'airwallex_card';

interface AddressLike {
	country?: string;
}

interface CartLike {
	billingAddress?: AddressLike;
	shippingAddress?: AddressLike;
	totals?: { currency_code?: string };
}

interface CheckoutSelectors {
	getEditingBillingAddress?: () => AddressLike;
	getEditingShippingAddress?: () => AddressLike;
	getUseShippingAsBilling?: () => boolean;
}

interface CartSelectors {
	getCartData?: () => CartLike;
}

interface PaymentMethodData {
	token?: string | number;
	isSavedToken?: boolean;
	[key: string]: unknown;
}

interface PaymentSelectors {
	getPaymentMethodData?: () => PaymentMethodData;
}

interface PaymentDispatch {
	__internalSetActivePaymentMethod?: (method: string) => void;
	__internalSetPaymentMethodData?: (data: PaymentMethodData) => void;
}

interface CardBlockSettings {
	tokens?: Record<string, unknown>;
	routing?: SavedCardRouting;
	currency?: string;
	getTokensAjaxUrl?: string;
	getTokensNonce?: string;
}

interface SavedCardRequest {
	billingCountry: string;
	shippingCountry: string;
	currency: string;
	tokenSignal: string;
}

const settings = getSetting<CardBlockSettings>('airwallex_card_data', {});

function savedTokenOptionRow(savedTokenRadio: HTMLInputElement): HTMLElement | null {
	return savedTokenRadio.closest('.wc-block-components-radio-control__option');
}

function clearSavedTokenSelection(): void {
	const paymentSelect = select(PAYMENT_STORE_KEY) as unknown as PaymentSelectors;
	const paymentDispatch = dispatch(PAYMENT_STORE_KEY) as unknown as PaymentDispatch;
	const paymentMethodData = paymentSelect.getPaymentMethodData?.() ?? {};
	if (paymentMethodData.isSavedToken || paymentMethodData.token) {
		const paymentMethodDataWithoutSavedToken: PaymentMethodData = { ...paymentMethodData, isSavedToken: false };
		delete paymentMethodDataWithoutSavedToken.token;
		delete paymentMethodDataWithoutSavedToken[`wc-${CARD_GATEWAY_ID}-payment-token`];
		paymentDispatch.__internalSetPaymentMethodData?.(paymentMethodDataWithoutSavedToken);
	}
	paymentDispatch.__internalSetActivePaymentMethod?.(CARD_GATEWAY_ID);
	const cardPaymentMethodRadio = document.querySelector<HTMLInputElement>(
		`input[name="${PAYMENT_METHOD_RADIO_NAME}"][value="${CARD_GATEWAY_ID}"]`,
	);
	if (cardPaymentMethodRadio && !cardPaymentMethodRadio.checked) {
		cardPaymentMethodRadio.click();
	}
}

let switchedSelectionKey = '';

export function applySavedCardVisibility(visibleTokenIds: Set<string> | null, airwallexTokenIds: string[]): void {
	const airwallexTokenIdSet = new Set(airwallexTokenIds);
	const savedTokenRadios = Array.from(document.querySelectorAll<HTMLInputElement>(`input[name="${SAVED_TOKEN_RADIO_NAME}"]`));
	let checkedHiddenSavedToken: HTMLInputElement | null = null;
	for (const savedTokenRadio of savedTokenRadios) {
		if (!airwallexTokenIdSet.has(savedTokenRadio.value)) {
			continue;
		}
		const savedTokenOption = savedTokenOptionRow(savedTokenRadio);
		if (!savedTokenOption) {
			continue;
		}
		const hideSavedToken = visibleTokenIds !== null && !visibleTokenIds.has(savedTokenRadio.value);
		savedTokenOption.style.display = hideSavedToken ? 'none' : '';
		if (hideSavedToken && savedTokenRadio.checked) {
			checkedHiddenSavedToken = savedTokenRadio;
		}
	}
	if (!checkedHiddenSavedToken) {
		switchedSelectionKey = '';
		return;
	}
	const autoSwitchKey = `${Array.from(visibleTokenIds || []).sort().join(',')}:${checkedHiddenSavedToken.value}`;
	if (switchedSelectionKey === autoSwitchKey) {
		return;
	}
	switchedSelectionKey = autoSwitchKey;
	const visibleSavedTokenRadio = savedTokenRadios.find((savedTokenRadio) => {
		const savedTokenOption = savedTokenOptionRow(savedTokenRadio);
		return airwallexTokenIdSet.has(savedTokenRadio.value) && !!savedTokenOption && savedTokenOption.style.display !== 'none';
	});
	if (visibleSavedTokenRadio) {
		visibleSavedTokenRadio.click();
		return;
	}
	clearSavedTokenSelection();
}

function checkoutRequest(selectStore: (key: string) => unknown): SavedCardRequest {
	const routing = settings.routing;
	const routingCountryField = savedCardsCheckoutField(routing);
	const cartStore = selectStore(CART_STORE_KEY) as unknown as CartSelectors;
	const cart = cartStore.getCartData?.() ?? {};
	const currency = routing?.basis === 'currency'
		? (cart.totals?.currency_code || settings.currency || (getSetting('currency', {}) as { code?: string }).code || '')
		: '';
	if (routingCountryField === null) {
		return {
			billingCountry: '',
			shippingCountry: '',
			currency,
			tokenSignal: routing?.basis === 'currency' ? `currency:${currency}` : 'static',
		};
	}
	const checkout = selectStore(CHECKOUT_STORE_KEY) as unknown as CheckoutSelectors;
	const editingBilling = checkout.getEditingBillingAddress?.() ?? {};
	const billingCountry = editingBilling.country || cart.billingAddress?.country || '';
	if (routingCountryField === 'billing_country') {
		return {
			billingCountry,
			shippingCountry: '',
			currency: '',
			tokenSignal: `billing:${billingCountry}`,
		};
	}
	const useShippingAsBilling = checkout.getUseShippingAsBilling?.() ?? true;
	const editingShipping = checkout.getEditingShippingAddress?.() ?? {};
	const shippingCountry = useShippingAsBilling
		? billingCountry
		: (editingShipping.country || cart.shippingAddress?.country || '');
	return {
		billingCountry: '',
		shippingCountry,
		currency: '',
		tokenSignal: `shipping:${shippingCountry}`,
	};
}

const SavedCardRoutingFilter = () => {
	const requestKey = useSelect((selectStore) => JSON.stringify(checkoutRequest(selectStore)));
	const visibleTokenIdsRef = useRef<Set<string> | null>(null);

	useEffect(() => {
		const savedCardRequest = JSON.parse(requestKey) as SavedCardRequest;
		const airwallexTokenIds = Object.keys(settings.tokens || {});
		if (!airwallexTokenIds.length) {
			return undefined;
		}
		if (!settings.getTokensAjaxUrl) {
			visibleTokenIdsRef.current = null;
			applySavedCardVisibility(null, airwallexTokenIds);
			return undefined;
		}

		let responseIsStale = false;
		const savedTokensQuery = new URLSearchParams({
			security: settings.getTokensNonce || '',
			billing_country: savedCardRequest.billingCountry,
			shipping_country: savedCardRequest.shippingCountry,
			currency: savedCardRequest.currency,
		});
		const querySeparator = settings.getTokensAjaxUrl.includes('?') ? '&' : '?';
		fetch(`${settings.getTokensAjaxUrl}${querySeparator}${savedTokensQuery.toString()}`, { credentials: 'same-origin' })
			.then((response) => response.json())
			.then((savedTokensResponse: { success?: boolean; tokens?: Record<string, unknown> }) => {
				if (responseIsStale || savedTokensResponse?.success === false) {
					return;
				}
				const visibleTokenIds = new Set(Object.keys(savedTokensResponse?.tokens || {}));
				visibleTokenIdsRef.current = visibleTokenIds;
				applySavedCardVisibility(visibleTokenIds, airwallexTokenIds);
			})
			.catch(() => undefined);

		const reapplySavedCardVisibility = () => applySavedCardVisibility(visibleTokenIdsRef.current, airwallexTokenIds);
		const checkoutElement = document.querySelector('.wc-block-checkout') || document.body;
		const checkoutMutationObserver = new MutationObserver(reapplySavedCardVisibility);
		checkoutMutationObserver.observe(checkoutElement, { childList: true, subtree: true });
		return () => {
			responseIsStale = true;
			checkoutMutationObserver.disconnect();
		};
	}, [requestKey]);

	return null;
};

export default SavedCardRoutingFilter;
