import $ from 'jquery';

import type {
	ApmDataResponse,
	CardDataResponse,
	QuoteResponse,
	StoreCurrencyResponse,
	UpdateOrderStatusResponse,
} from '../types/api';

interface SettingsForApi {
	ajaxUrl?: string;
	nonce?: {
		getStoreCurrency?: string;
		createQuoteCurrencySwitcher?: string;
	};
}

const getAjaxURL = (endpoint: string, settings: SettingsForApi): string => {
	return (settings.ajaxUrl as string)
		.toString()
		.replace('%%endpoint%%', 'airwallex_' + endpoint);
};

export const getStoreCurrency = (settings: SettingsForApi): JQuery.jqXHR<StoreCurrencyResponse> => {
    return $.ajax({
        type: 'GET',
        data: {
            security: settings?.nonce?.getStoreCurrency,
        },
        url: getAjaxURL('get_store_currency', settings),
    }) as JQuery.jqXHR<StoreCurrencyResponse>;
};

export const createQuote = (
    originalCurrency: string,
    requiredCurrency: string,
    settings: SettingsForApi,
): JQuery.jqXHR<QuoteResponse> => {
    return $.ajax({
        type: 'POST',
        data: {
            payment_currency: originalCurrency,
            target_currency: requiredCurrency,
            security: settings?.nonce?.createQuoteCurrencySwitcher,
        },
        url: getAjaxURL('currency_switcher_create_quote', settings),
    }) as JQuery.jqXHR<QuoteResponse>;
};

const commonAjax = <T>(key: 'updateOrderStatusAfterPaymentDecline' | 'getCardData' | 'getApmData', fallback: unknown, extraQuery = ''): JQuery.jqXHR<T> => {
	const cfg = typeof awxCommonData !== 'undefined' ? awxCommonData?.[key] : undefined;
	if (!cfg?.url) return $.Deferred().resolve(fallback).promise() as unknown as JQuery.jqXHR<T>;
	return $.ajax({ url: cfg.url + '&security=' + cfg.nonce + extraQuery, method: 'GET', dataType: 'json' }) as JQuery.jqXHR<T>;
};

export const updateOrderStatusAfterPaymentDecline = (orderId: string | number): JQuery.jqXHR<UpdateOrderStatusResponse> =>
	commonAjax('updateOrderStatusAfterPaymentDecline', { success: false }, '&order_id=' + orderId);

export const getCardData = (): JQuery.jqXHR<CardDataResponse> => commonAjax('getCardData', { data: {} });

export const getApmData = (): JQuery.jqXHR<ApmDataResponse> => commonAjax('getApmData', { data: {} });
