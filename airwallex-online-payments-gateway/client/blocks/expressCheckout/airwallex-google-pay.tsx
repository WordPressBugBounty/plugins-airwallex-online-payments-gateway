import { useRef } from '@wordpress/element';
import { useWalletElement } from './use-wallet-element';
import type { GooglePayButtonOptions } from 'airwallex-payment-elements';
import { getSetting } from '@woocommerce/settings';
import GooglePayButton from '@google-pay/button-react';
import { AIRWALLEX_MERCHANT_ID } from './constants';
import {
	updateShippingOptions,
	updateShippingDetails,
} from './api'
import {
	WALLET_CONFIG,
	authorizeWalletOrder,
	canMakeWalletPayment,
	getFormattedValueFromBlockAmount,
	getGoogleFormattedShippingOptions,
	getPaymentMode,
	type ConfirmableWalletElement,
	type ExpressShippingDataShape,
} from './utils';
import {
	getSupportedNetworksForGooglePay,
} from '../utils';
import {
	createElement as airwallexCreateElement,
} from 'airwallex-payment-elements';

import type {
	ShippingResponse,
} from '../../types/api';
import type { AllowedCardNetworks } from '../../types/config';

type GooglePayElementLike = ConfirmableWalletElement;

/**
 * `CustomEvent.detail` payloads dispatched by the Google Pay SDK
 * element for the four events this file subscribes to. The runtime
 * wraps Google's native `IntermediatePaymentData` /
 * `PaymentData` payloads.
 */
interface GoogleShippingAddressChangeDetail {
	intermediatePaymentData: google.payments.api.IntermediatePaymentData;
}
interface GoogleShippingMethodChangeDetail {
	intermediatePaymentData: google.payments.api.IntermediatePaymentData;
}
interface GoogleAuthorizedDetail {
	paymentData: google.payments.api.PaymentData;
}

/**
 * Locally cached shipping options after a successful
 * `updateShippingOptions(...)` round-trip. Keyed by the Google Pay
 * SDK's expected shape for `update()`.
 */
interface AwxGoogleShippingOptions {
	shippingMethods: string[];
	shippingOptions: ReturnType<typeof getGoogleFormattedShippingOptions>;
}

interface GooglePaySettings {
	checkout?: {
		totalPriceLabel?: string;
		countryCode?: string;
		currencyCode?: string;
		isVirtualPurchase?: boolean;
		isSkipBillingForVirtual?: boolean;
		autoCapture?: boolean;
		requiresPhone?: boolean;
		[extra: string]: unknown;
	};
	button?: { theme?: string; buttonType?: string; height?: string };
	merchantInfo?: { businessName?: string; accountId?: string };
	transactionId?: string;
	locale?: string;
	env?: string;
	googlePayEnabled?: boolean;
	isCheckout?: boolean;
	supports?: string[];
	[extra: string]: unknown;
}

const settings: GooglePaySettings = getSetting<GooglePaySettings>('airwallex_express_checkout_data', {});
const commonCheckout = typeof awxCommonData !== 'undefined' ? awxCommonData?.getExpressCheckoutData?.checkout : undefined;
if (commonCheckout) {
	settings.checkout = commonCheckout as unknown as GooglePaySettings['checkout'];
}

interface CartDetails {
	orderInfo: {
		total: { amount?: number };
		displayItems: google.payments.api.DisplayItem[] | unknown;
	};
	currencyCode?: string;
	countryCode?: string;
}

const getGoogleTransactionInfo = (cartDetails: CartDetails) => {
	const { checkout, transactionId } = settings;

	return {
		amount: {
			value: cartDetails.orderInfo.total.amount || 0,
			currency: cartDetails.currencyCode || checkout!.currencyCode,
		},
		transactionId: transactionId,
		totalPriceLabel: checkout!.totalPriceLabel,
		countryCode: cartDetails.countryCode || checkout!.countryCode,
		displayItems: cartDetails.orderInfo.displayItems,
	};
};

interface BillingShape {
	cartTotal: { value: number };
	currency: { code: string; minorUnit: number };
}

const getFormattedCartDetails = (billing: BillingShape) => {
	const { checkout, transactionId } = settings;

	return {
		amount: {
			value: getFormattedValueFromBlockAmount(billing.cartTotal.value, billing.currency.minorUnit) || 0,
			currency: billing.currency.code || checkout!.currencyCode,
		},
		transactionId: transactionId,
		totalPriceLabel: checkout!.totalPriceLabel,
		countryCode: checkout!.countryCode,
		displayItems: [],
	};
};

const getGooglePayRequestOptions = (
	billing: BillingShape,
	shippingData: ExpressShippingDataShape,
	allowedCardNetworks: AllowedCardNetworks,
) => {
	const paymentMode = getPaymentMode();
	const { button, checkout, merchantInfo } = settings;
	let paymentDataRequest: Record<string, unknown> = {
		mode: paymentMode,
		buttonColor: button!.theme,
		buttonType: button!.buttonType,
		appearance: {
			rules: {
				'.GooglePayButton': { height: button!.height },
			},
		},
		emailRequired: true,
		billingAddressRequired: !(checkout!.isVirtualPurchase && checkout!.isSkipBillingForVirtual),
		billingAddressParameters: {
			format: 'FULL',
			phoneNumberRequired: checkout!.requiresPhone
		},
		merchantInfo: {
			merchantName: merchantInfo!.businessName,
		},
		autoCapture: checkout!.autoCapture,
		allowedCardNetworks: getSupportedNetworksForGooglePay(allowedCardNetworks.googlepay[paymentMode])
	};

	const callbackIntents = ['PAYMENT_AUTHORIZATION'];
	if (shippingData.needsShipping) {
		callbackIntents.push('SHIPPING_ADDRESS', 'SHIPPING_OPTION');
		paymentDataRequest.shippingAddressRequired = true;
		paymentDataRequest.shippingOptionRequired = true;
		paymentDataRequest.shippingAddressParameters = {
			phoneNumberRequired: checkout!.requiresPhone,
		};
	}
	paymentDataRequest.callbackIntents = callbackIntents;
	const transactionInfo = getFormattedCartDetails(billing);
	paymentDataRequest = Object.assign(paymentDataRequest, transactionInfo);

	return paymentDataRequest;
};

// `billing`, `shippingData`, and `onError` are injected by WC blocks at
// runtime via cloneElement; the JSX site (`<AWXGooglePayButton />`) has
// no props, so all fields are optional at compile time.
interface GooglePayProps {
	billing?: BillingShape;
	shippingData?: ExpressShippingDataShape;
	onError?: (msg: string) => void;
	setExpressPaymentError?: (msg: string) => void;
}

const AWXGooglePayButton = (props: GooglePayProps) => {
	const {
		shippingData,
		billing,
		onError,
	} = props as Required<GooglePayProps>;

	const shippingOptionsRef = useRef<AwxGoogleShippingOptions | null>(null);
	const elementRef = useRef<GooglePayElementLike | null>(null);

	const onShippingAddressChanged = async (event: Event) => {
		const element = elementRef.current;
		const { intermediatePaymentData } = (event as CustomEvent<GoogleShippingAddressChangeDetail>).detail;
		const { shippingAddress } = intermediatePaymentData;

		let paymentDataRequestUpdate: Record<string, unknown> = {};
		const response = (await updateShippingOptions({
			countryCode: shippingAddress?.countryCode,
			administrativeArea: shippingAddress?.administrativeArea,
			postalCode: shippingAddress?.postalCode,
			locality: shippingAddress?.locality,
		})) as unknown as ShippingResponse;
		if (elementRef.current !== element) return;
		if (response && response.success && response.shipping) {
			shippingOptionsRef.current = {
				shippingMethods: response.shipping.shippingMethods,
				shippingOptions: getGoogleFormattedShippingOptions(response.shipping.shippingOptions),
			};
			paymentDataRequestUpdate.shippingOptionParameters = {
				defaultSelectedOptionId: shippingOptionsRef.current.shippingMethods[0],
				shippingOptions: shippingOptionsRef.current.shippingOptions
			};
			paymentDataRequestUpdate = Object.assign(paymentDataRequestUpdate, getGoogleTransactionInfo(response.cart as unknown as CartDetails))
		} else {
			shippingOptionsRef.current = null;
			paymentDataRequestUpdate.error = {
				reason: 'SHIPPING_ADDRESS_UNSERVICEABLE',
				message: response.message,
				intent: 'SHIPPING_ADDRESS'
			};
		}
		elementRef.current?.update(paymentDataRequestUpdate);
	};

	const onShippingMethodChanged = async (event: Event) => {
		const element = elementRef.current;
		const { intermediatePaymentData } = (event as CustomEvent<GoogleShippingMethodChangeDetail>).detail;
		const { shippingOptionData } = intermediatePaymentData;

		let paymentDataRequestUpdate: Record<string, unknown> = {};
		const shippingMethods = shippingOptionsRef.current?.shippingMethods ?? [];
		const response = (await updateShippingDetails(shippingOptionData!.id, shippingMethods)) as unknown as ShippingResponse;
		if (elementRef.current !== element) return;
		if (response && response.success) {
			paymentDataRequestUpdate = getGoogleTransactionInfo(response.cart as unknown as CartDetails);
		} else {
			paymentDataRequestUpdate.error = {
				reason: 'SHIPPING_OPTION_INVALID',
				message: response.message,
				intent: 'SHIPPING_OPTION'
			};
		}
		elementRef.current?.update(paymentDataRequestUpdate);
	};

	const onAuthorized = (event: Event) => {
		const { paymentData } = (event as CustomEvent<GoogleAuthorizedDetail>).detail;
		return authorizeWalletOrder('googlepay', elementRef, paymentData, onError);
	};

	useWalletElement(
		'googlepay', elementRef,
		allowedCardNetworks => {
			shippingOptionsRef.current = null;
			return airwallexCreateElement(
				WALLET_CONFIG.googlepay.elementType,
				getGooglePayRequestOptions(billing, shippingData, allowedCardNetworks) as unknown as GooglePayButtonOptions,
			) as unknown as GooglePayElementLike | null;
		},
		`${billing.currency.code}::${shippingData.needsShipping}`,
		getFormattedCartDetails(billing),
		{ shippingAddressChange: onShippingAddressChanged, shippingMethodChange: onShippingMethodChanged, authorized: onAuthorized },
		onError,
	);
	return <div id={WALLET_CONFIG.googlepay.containerId} />;
};

const AWXGooglePayButtonPreview = () => {
	const {
		checkout,
		locale,
		button,
		merchantInfo,
	} = settings;

	const paymentDataRequest = {
		apiVersion: 2,
		apiVersionMinor: 0,
		allowedPaymentMethods: [{
			type: 'CARD',
			parameters: {
				allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
				allowedCardNetworks: ["MASTERCARD", "VISA"],
			},
			tokenizationSpecification: {
				type: 'PAYMENT_GATEWAY',
				parameters: {
					gateway: 'airwallex',
					gatewayMerchantId: merchantInfo!.accountId || '',
				},
			}
		}],
		merchantInfo: {
			merchantId: AIRWALLEX_MERCHANT_ID,
			merchantName: merchantInfo!.businessName,
		},
		transactionInfo: {
			totalPriceStatus: 'FINAL',
			totalPriceLabel: checkout!.totalPriceLabel,
			totalPrice: '0.00',
			currencyCode: checkout!.currencyCode,
			countryCode: checkout!.countryCode,
			displayItems: [],
		},
	};

	const gPayBtnProps = {
		buttonLocale: locale,
		environment: 'TEST',
		buttonSizeMode: 'fill',
		buttonColor: button!.theme,
		buttonType: button!.buttonType,
		style: {
			width: '100%',
			height: button!.height
		},
		paymentRequest: paymentDataRequest,
		onClick: (e: React.MouseEvent) => { e.preventDefault() },
	};
	return (
		<>
			<GooglePayButton
				// The literal above mixes loose `string | undefined`
				// values with `GooglePayButton`'s strict
				// `Environment` / `ButtonColor` / `ButtonType` unions,
				// and the SDK option `gateway: 'airwallex'` is broader
				// than Google's recognised gateways. Cast through
				// `unknown` so the runtime payload stays verbatim.
				{...(gPayBtnProps as unknown as React.ComponentProps<typeof GooglePayButton>)}
			/>
		</>
	);
};

export const airwallexGooglePayOption = {
	name: 'airwallex_express_checkout_google_pay',
	content: <AWXGooglePayButton />,
	edit: <AWXGooglePayButtonPreview />,
	canMakePayment: () => canMakeWalletPayment('googlepay', settings?.googlePayEnabled),
	paymentMethodId: 'airwallex_express_checkout',
	supports: {
		features: settings?.supports ?? [],
	}
};
