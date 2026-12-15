import { useEffect, useRef } from '@wordpress/element';
import { useWalletElement } from './use-wallet-element';
import type { ApplePayButtonOptions } from 'airwallex-payment-elements';
import {
	startPaymentSession,
	updateShippingOptions,
	updateShippingDetails,
} from './api';
import {
	WALLET_CONFIG,
	authorizeWalletOrder,
	canMakeWalletPayment,
	getPaymentMode,
	applePayRequiredBillingContactFields,
	applePayRequiredShippingContactFields,
	getAppleFormattedShippingOptions,
	getAppleFormattedLineItems,
	getFormattedValueFromBlockAmount,
	type ConfirmableWalletElement,
	type ExpressShippingDataShape,
} from './utils';
import {
	getSupportedNetworksForApplePay,
} from '../utils';
import {
	createElement as airwallexCreateElement,
} from 'airwallex-payment-elements';

import { getSetting } from '@woocommerce/settings';
import type {
	MerchantSession,
	ShippingResponse,
} from '../../types/api';
import type { AllowedCardNetworks } from '../../types/config';

interface ApplePaySettings {
	checkout?: {
		totalPriceLabel?: string;
		countryCode?: string;
		currencyCode?: string;
		isVirtualPurchase?: boolean;
		isSkipBillingForVirtual?: boolean;
		autoCapture?: boolean;
		[extra: string]: unknown;
	};
	button?: { theme?: string; buttonType?: string; height?: string };
	isProductPage?: boolean;
	isCheckout?: boolean;
	applePayEnabled?: boolean;
	supports?: string[];
	[extra: string]: unknown;
}

interface ApplePayElementLike extends ConfirmableWalletElement {
	completeValidation(session: unknown): void;
	fail(error: unknown): void;
}

/**
 * `CustomEvent.detail` payloads dispatched by the Apple Pay SDK
 * element for the five events this file subscribes to.
 */
interface ValidateMerchantDetail { validationURL?: string }
interface ShippingAddressChangeDetail {
	shippingAddress?: {
		countryCode?: string;
		administrativeArea?: string;
		postalCode?: string;
		locality?: string;
	};
}
interface ShippingMethodChangeDetail { shippingMethod: { identifier: string } }
interface AuthorizedDetail {
	paymentData?: ApplePayJS.ApplePayPayment & { shippingMethods?: unknown };
}

const settings: ApplePaySettings = getSetting<ApplePaySettings>('airwallex_express_checkout_data', {});
const commonCheckout = typeof awxCommonData !== 'undefined' ? awxCommonData?.getExpressCheckoutData?.checkout : undefined;
if (commonCheckout) {
	settings.checkout = commonCheckout as unknown as ApplePaySettings['checkout'];
}

interface CartTotalItem { label: string; value: number }

const getAppleFormattedLineItemsFromCart = (cartTotalItems: CartTotalItem[], currencyMinorUnit: number) => {
	return cartTotalItems.map((item) => {
		return {
			label: item.label,
			amount: getFormattedValueFromBlockAmount(item.value, currencyMinorUnit),
		};
	});
}

interface BillingShape {
	cartTotal: { value: number };
	currency: { code: string; minorUnit: number };
	cartTotalItems: CartTotalItem[];
}

const getApplePayCurrency = (
	cart?: { currencyCode?: string },
	billingOverride?: BillingShape,
) => cart?.currencyCode || billingOverride?.currency?.code || settings.checkout?.currencyCode || '';

const getApplePayRequestOptions = (
	billing: BillingShape,
	shippingData: ExpressShippingDataShape,
	allowedCardNetworks: AllowedCardNetworks,
) => {
	const paymentMode = getPaymentMode();
	const {
		cartTotal,
		currency,
		cartTotalItems,
	} = billing;

	const {
		button,
		checkout
	} = settings;

	const {
		needsShipping,
	} = shippingData;

	return {
		mode: paymentMode,
		buttonColor: button!.theme,
		buttonType: button!.buttonType,
		appearance: {
			rules: {
				'.ApplePayButton': { height: button!.height },
			},
		},
		style: {
			height: button!.height,
		},
		origin: window.location.origin,
		totalPriceLabel: checkout!.totalPriceLabel,
		countryCode: checkout!.countryCode,
		requiredBillingContactFields: (checkout!.isVirtualPurchase && checkout!.isSkipBillingForVirtual) ? applePayRequiredBillingContactFields.filter(item => item !== 'postalAddress') : applePayRequiredBillingContactFields,
		requiredShippingContactFields: applePayRequiredShippingContactFields(needsShipping),
		amount: {
			value: cartTotal.value ? getFormattedValueFromBlockAmount(cartTotal.value, currency.minorUnit) : 0,
			currency: getApplePayCurrency(undefined, billing),
		},
		lineItems: getAppleFormattedLineItemsFromCart(cartTotalItems, currency.minorUnit),
		autoCapture: checkout!.autoCapture,
		supportedNetworks: getSupportedNetworksForApplePay(allowedCardNetworks.applepay[paymentMode])
	};
};

// `billing`, `shippingData`, and `onError` are injected by WC blocks at
// runtime via cloneElement; the JSX site (`<AWXApplePayButton />`) has
// no props, so all fields are optional at compile time.
interface ApplePayProps {
	billing?: BillingShape;
	shippingData?: ExpressShippingDataShape;
	onError?: (msg: string) => void;
}

const AWXApplePayButton = (props: ApplePayProps) => {
	const {
		checkout,
	} = settings;
	const {
		shippingData,
		billing,
		onError,
	} = props as Required<ApplePayProps>;

	const shippingMethodsRef = useRef<string[]>([]);
	const elementRef = useRef<ApplePayElementLike | null>(null);

	const onValidateMerchant = async (event: Event) => {
		const element = elementRef.current;
		const detail = (event as CustomEvent<ValidateMerchantDetail>).detail;
		const merchantSession = (await startPaymentSession(detail?.validationURL ?? '')) as unknown as MerchantSession;
		if (elementRef.current !== element) return;
		const { paymentSession, error } = merchantSession;

		if (paymentSession) {
			elementRef.current?.completeValidation(paymentSession);
		} else {
			elementRef.current?.fail(error);
		}
	};

	const onShippingAddressChanged = async (event: Event) => {
		const element = elementRef.current;
		const detail = (event as CustomEvent<ShippingAddressChangeDetail>).detail;
		if (shippingData.needsShipping) {
			const response = (await updateShippingOptions(detail?.shippingAddress ?? {})) as unknown as ShippingResponse;
			if (elementRef.current !== element) return;
			if (response && response.success) {
				const { shipping, cart } = response;
				shippingMethodsRef.current = shipping?.shippingMethods ?? [];
				elementRef.current?.update({
					amount: {
						value: cart?.orderInfo?.total?.amount || 0,
						currency: getApplePayCurrency(cart, billing),
					},
					totalPriceLabel: checkout!.totalPriceLabel,
					lineItems: getAppleFormattedLineItems(cart?.orderInfo?.displayItems ?? []),
					shippingMethods: getAppleFormattedShippingOptions(shipping?.shippingOptions ?? []),
				});
			} else {
				shippingMethodsRef.current = [];
				console.warn(response.message);
				elementRef.current?.fail({
					message: response.message,
				});
			}
		} else {
			elementRef.current?.update({
				amount: {
					value: billing?.cartTotal?.value ? getFormattedValueFromBlockAmount(billing?.cartTotal?.value, billing.currency.minorUnit) : 0,
					currency: getApplePayCurrency(undefined, billing),
				},
				totalPriceLabel: checkout!.totalPriceLabel,
				lineItems: getAppleFormattedLineItemsFromCart(billing.cartTotalItems, billing.currency.minorUnit),
			});
		}

	}

	const onShippingMethodChanged = async (event: Event) => {
		const element = elementRef.current;
		const detail = (event as CustomEvent<ShippingMethodChangeDetail>).detail;
		const response = (await updateShippingDetails(detail.shippingMethod.identifier, shippingMethodsRef.current)) as unknown as ShippingResponse;
		if (elementRef.current !== element) return;
		if (response && response.success) {
			const { cart } = response;
			elementRef.current?.update({
				amount: {
					value: cart?.orderInfo?.total?.amount || 0,
					currency: getApplePayCurrency(cart, billing),
				},
				totalPriceLabel: checkout!.totalPriceLabel,
				lineItems: getAppleFormattedLineItems(cart?.orderInfo?.displayItems ?? []),
			});
		} else {
			console.warn(response.message);
			elementRef.current?.fail({
				message: response.message,
			});
		}
	};

	const onAuthorized = (event: Event) => {
		const detail = (event as CustomEvent<AuthorizedDetail>).detail;
		const payment = (detail?.paymentData || {}) as ApplePayJS.ApplePayPayment & {
			shippingMethods?: string[];
		};
		payment.shippingMethods = shippingMethodsRef.current;
		return authorizeWalletOrder('applepay', elementRef, payment, onError);
	};

	useWalletElement(
		'applepay', elementRef,
		allowedCardNetworks => {
			shippingMethodsRef.current = [];
			return airwallexCreateElement(
				WALLET_CONFIG.applepay.elementType,
				getApplePayRequestOptions(billing, shippingData, allowedCardNetworks) as unknown as ApplePayButtonOptions,
			) as unknown as ApplePayElementLike | null;
		},
		`${billing.currency.code}::${shippingData.needsShipping}`,
		{
			amount: {
				value: billing.cartTotal?.value ? getFormattedValueFromBlockAmount(billing.cartTotal.value, billing.currency.minorUnit) : 0,
				currency: getApplePayCurrency(undefined, billing),
			},
			totalPriceLabel: checkout!.totalPriceLabel,
			lineItems: getAppleFormattedLineItemsFromCart(billing.cartTotalItems, billing.currency.minorUnit),
		},
		{ validateMerchant: onValidateMerchant, shippingAddressChange: onShippingAddressChanged, shippingMethodChange: onShippingMethodChanged, authorized: onAuthorized },
		onError,
	);
	return <div id={WALLET_CONFIG.applepay.containerId} />;
};

const AWXApplePayButtonPreview = () => {
	const {
		checkout,
		button,
	} = settings;

	useEffect(() => {
		if ('Airwallex' in window) {
			// Same SDK gaps as `createApplePayButton` above: `origin` is not
			// on `ApplePayButtonOptions`, and the contact-field helpers
			// produce wider `string[]` than `ApplePayJS.ApplePayContactField[]`.
			const element = airwallexCreateElement(WALLET_CONFIG.applepay.elementType, {
				mode: getPaymentMode(),
				buttonColor: button!.theme,
				buttonType: button!.buttonType,
				appearance: {
					rules: {
						'.ApplePayButton': { height: button!.height },
					},
				},
				style: {
					height: button!.height,
				},
				origin: window.location.origin,
				totalPriceLabel: checkout!.totalPriceLabel,
				countryCode: checkout!.countryCode,
				requiredBillingContactFields: applePayRequiredBillingContactFields,
				requiredShippingContactFields: applePayRequiredShippingContactFields(false),
				amount: {
					value: 0,
					currency: checkout!.currencyCode,
				},
			} as unknown as ApplePayButtonOptions);
			element?.mount('awxApplePayButtonPreview');
		}
	}, []);

	return (<div id='awxApplePayButtonPreview' />);
};

export const airwallexApplePayOption = {
	name: 'airwallex_express_checkout_apple_pay',
	content: <AWXApplePayButton />,
	edit: <AWXApplePayButtonPreview />,
	canMakePayment: () => canMakeWalletPayment('applepay', settings?.applePayEnabled),
	paymentMethodId: 'airwallex_express_checkout',
	supports: {
		features: settings?.supports ?? [],
	}
};
