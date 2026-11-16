import { getSetting } from '@woocommerce/settings';
import $ from 'jquery';
import { getOrderAttributionData } from '../../../assets/js/utils';
import { getSessionId } from '../../../assets/js/checkout-funnel';

interface EcSettings {
	ajaxUrl?: string;
	nonce?: {
		startPaymentSession?: string;
		payment?: string;
		shipping?: string;
		updateShipping?: string;
		checkout?: string;
	};
}

const settings: EcSettings = getSetting<EcSettings>('airwallex_express_checkout_data', {});

const getAjaxURL = (endpoint: string): string => {
	return (settings.ajaxUrl as string)
		.toString()
		.replace('%%endpoint%%', 'airwallex_' + endpoint);
};

interface PaymentAddress {
	countryCode?: string;
	administrativeArea?: string;
	postalCode?: string;
	locality?: string;
}

export const startPaymentSession = (validationURL: string) => {
	const data                   = {
		security: settings.nonce?.startPaymentSession,
		validationURL: validationURL,
		origin: window.location.host,
	}

	return $.ajax({
		type: 'POST',
		data: data,
		url: getAjaxURL('start_payment_session'),
	}).done((response) => {
		return response;
	}).fail((error) => {
		return {
			success: false,
			message: error,
		}
	});
};

export const getCartDetails = () => {
	const data              = {
		security: settings.nonce?.payment
	};

	return $.ajax({
		type: 'POST',
		data: data,
		url: getAjaxURL('get_cart_details'),
	}).done(function (response) {
		return response;
	}).fail(function (error) {
		return {
			success: false,
			message: error,
		}
	});
};

export const updateShippingOptions = (address: PaymentAddress) => {
	const data                     = {
		security: settings.nonce?.shipping,
		country: address.countryCode ?? '',
		state: address.administrativeArea ?? '',
		postcode: address.postalCode ?? '',
		city: address.locality ?? '',
	};

	return $.ajax({
		type: 'POST',
		data: data,
		url: getAjaxURL('get_shipping_options')
	}).done(function (response) {
		return response;
	}).fail(function (error) {
		return {
			success: false,
			message: error,
		};
	});;
};

export const updateShippingDetails = (selectedShippingMethodId: string, shippingMethods: string[]) => {
	// for subscription product there could be multiple shipping methods
	// sync the selected shipping method id to all shipping methods
	for (const idx in shippingMethods) {
		shippingMethods[idx] = selectedShippingMethodId;
	}

	const data = {
		security: settings.nonce?.updateShipping,
		shippingMethods: shippingMethods,
	};

	return $.ajax({
		type: 'POST',
		data: data,
		url: getAjaxURL('update_shipping_method')
	}).done(function (response) {
		return response;
	}).fail(function (error) {
		return {
			success: false,
			message: error,
		};
	});
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export const createOrder = (paymentData: any, paymentMethodType: 'googlepay' | 'applepay') => {
	const data           = 'googlepay' === paymentMethodType ? getOrderDataForGooglePay(paymentData) : getOrderDataForApplePay(paymentData);

	return $.ajax({
		type: 'POST',
		data: data,
		url: getAjaxURL('create_order'),
	}).done(function (response) {
		return response;
	}).fail(function (error) {
		return error;
	});
};

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const getOrderDataForGooglePay = (paymentData: any) => {
	const billing              = paymentData.paymentMethodData.info.billingAddress;
	const shipping             = paymentData.shippingAddress;
	const formattedBilling     = {
		billing_first_name:        billing ? billing.name.split( ' ' ).slice( 0, 1 ).join( ' ' ) : '',
		billing_last_name:         billing ? billing.name.split( ' ' ).slice( 1 ).join( ' ' ) : '',
		billing_company:           '',
		billing_email:             paymentData.email ? paymentData.email : '',
		billing_phone:             billing?.phoneNumber || shipping?.phoneNumber || '',
		billing_country:           billing ? billing.countryCode : '',
		billing_address_1:         billing ? billing.address1 : '',
		billing_address_2:         billing ? billing.address2.concat(' ', billing.address3).trim() : '',
		billing_city:              billing ? billing.locality : '',
		billing_state:             billing ? billing.administrativeArea : '',
		billing_postcode:          billing ? billing.postalCode : '',
	}
	const formattedShipping    = {
		shipping_first_name:       shipping ? shipping.name.split( ' ' ).slice( 0, 1 ).join( ' ' ) : '',
		shipping_last_name:        shipping ? shipping.name.split( ' ' ).slice( 1 ).join( ' ' ) : '',
		shipping_company:          shipping && shipping.organization ? shipping.organization : '',
		shipping_country:          shipping ? shipping.countryCode : '',
		shipping_address_1:        shipping ? shipping.address1 : '',
		shipping_address_2:        shipping ? shipping.address2.concat(' ', shipping.address3).trim() : '',
		shipping_city:             shipping ? shipping.locality : '',
		shipping_state:            shipping ? shipping.administrativeArea : '',
		shipping_postcode:         shipping ? shipping.postalCode : '',
		shipping_phone:            shipping?.phoneNumber || billing?.phoneNumber || '',
		shipping_method:           [ paymentData.shippingOptionData ? paymentData.shippingOptionData.id : null ],
	};

	const data = Object.assign(
		{
			security: settings.nonce?.payment,
			_wpnonce: settings.nonce?.checkout,
			order_comments:            '',
			payment_method:            'airwallex_express_checkout',
			ship_to_different_address: 1,
			terms:                     1,
			payment_method_type:      'googlepay',
			awx_session_id:           getSessionId('googlepay'),
		},
		formattedBilling,
		formattedShipping,
		getOrderAttributionData()
	);

	return data;
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const getOrderDataForApplePay = (paymentData: any) => {
	const billing               = paymentData.billingContact;
	const shipping            = paymentData.shippingContact;
	const formattedBilling    = {
		billing_first_name:        billing ? billing.givenName : '',
		billing_last_name:         billing ? billing.familyName : '',
		billing_company:           '',
		billing_email:             billing && billing.emailAddress ? billing.emailAddress : (shipping ? shipping.emailAddress : ''),
		billing_phone:             billing?.phoneNumber || shipping?.phoneNumber || '',
		billing_country:           billing ? billing.countryCode : '',
		billing_address_1:         billing && billing.addressLines && billing.addressLines.length > 0 ? billing.addressLines.shift() : '',
		billing_address_2:         billing && billing.addressLines ? billing.addressLines.join(' ') : '',
		billing_city:              billing ? (billing.locality ? billing.locality : billing.administrativeArea) : '',
		billing_state:             billing ? billing.administrativeArea : '',
		billing_postcode:          billing ? billing.postalCode : '',
	};
	const formattedShipping   = {
		shipping_first_name:       shipping ? shipping.givenName : '',
		shipping_last_name:        shipping ? shipping.familyName : '',
		shipping_company:          '',
		shipping_country:          shipping ? shipping.countryCode : '',
		shipping_address_1:        shipping && shipping.addressLines && shipping.addressLines.length > 0 ? shipping.addressLines.shift() : '',
		shipping_address_2:        shipping && shipping.addressLines ? shipping.addressLines.join(' ') : '',
		shipping_city:             shipping ? (shipping.locality ? shipping.locality : shipping.administrativeArea ) : '',
		shipping_state:            shipping ? shipping.administrativeArea : '',
		shipping_postcode:         shipping ? shipping.postalCode : '',
		shipping_phone:            shipping?.phoneNumber || billing?.phoneNumber || '',
		shipping_method:           paymentData.shippingMethods ? paymentData.shippingMethods : [ null ],
	};

	const data = Object.assign(
		{
			security: settings.nonce?.payment,
			_wpnonce: settings.nonce?.checkout,
			order_comments:            '',
			payment_method:            'airwallex_express_checkout',
			ship_to_different_address: 1,
			terms:                     1,
			payment_method_type:      'applepay',
			awx_session_id:           getSessionId('applepay'),
		},
		formattedBilling,
		formattedShipping,
		getOrderAttributionData()
	);

	return data;
}

export const getExpressCheckoutData = () => {
	return $.ajax({
		url: awxCommonData.getExpressCheckoutData.url + '&security=' + awxCommonData.getExpressCheckoutData.nonce,
		method: 'GET',
		dataType: 'json',
	}).done(function (response) {
		return response;
	}).fail(function (error) {
		return error;
	});
};
