import type { Payment } from '@airwallex/components-sdk';

import {
	addToCart,
	getCartDetails,
	updateShippingOptions,
	updateShippingDetails,
	createOrder,
	startPaymentSession,
	getEstimatedCartDetails,
} from './api';
import { logBrowserConfirm, logFailure, track, trackRendered, EVENTS } from '../checkout-funnel';
import { isGooglePayReady } from './google-pay-availability';
import {
	applePayRequiredBillingContactFields,
	applePayRequiredShippingContactFields,
	getAppleFormattedShippingOptions,
	getAppleFormattedLineItems,
	getGoogleFormattedShippingOptions,
	getSupportedNetworksForApplePay,
	getSupportedNetworksForGooglePay,
	maskPageWhileLoading,
	removePageMask,
} from './utils';

interface CartDetailsResponse {
	success?: boolean;
	requiresShipping?: boolean;
	countryCode?: string;
	currencyCode?: string;
	orderInfo?: {
		total?: { amount?: number };
		displayItems?: Array<{ label: string; price: number }>;
	};
	message?: string;
}

interface ShippingResponse {
	success?: boolean;
	shipping?: {
		shippingMethods: string[];
		shippingOptions: Array<{ id: string; label: string; description?: string; amount?: number }>;
	};
	cart?: CartDetailsResponse;
	message?: string;
}

interface OrderResponse {
	result?: 'success' | 'failure' | string;
	redirect_url?: string;
	messages?: string;
	message?: string;
	order_id?: string | number;
		payload?: {
		orderId?: string | number;
		createConsent?: boolean;
		clientSecret?: string;
		confirmationUrl?: string;
		paymentIntentId?: string;
	};
	responseJSON?: {
		messages?: string;
		message?: string;
	};
}

type ExpressCheckoutWallet = 'googlepay' | 'applepay';

type ExpressCheckoutPaymentElement = {
	update?(options?: Record<string, unknown>): void;
};

const abortExpressCheckoutPayment = (
	element: ExpressCheckoutPaymentElement | undefined,
	wallet: ExpressCheckoutWallet,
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

/* global awxExpressCheckoutSettings, Airwallex, awxMiniCartEnabled */
jQuery(function ($) {
	'use strict';

	const paymentMode = awxCommonData.getExpressCheckoutData.hasSubscriptionProduct ? 'recurring' : 'oneoff';
	// eslint-disable-next-line @typescript-eslint/no-explicit-any
	let awxShippingOptions: any = [];
	let shippingMethods: string[] = [];
	let globalCartDetails: CartDetailsResponse = {};

	// SDK Element instances, typed via `@airwallex/components-sdk`'s
	// `Payment.*ButtonElementType` (type-only import; runtime comes
	// from the CDN-loaded `elements.bundle.min.js`). Pattern C: keep
	// methods inline; never detach into a `const m = el.method` — see
	// `.cursor/rules/javascript-this-binding.mdc`.
	//
	// The published `Payment.ApplePayButtonElementType` omits the
	// runtime `fail(error?)` method that the CDN exposes for surfacing
	// validation / shipping errors back to Apple Pay. Widen the slot
	// via intersection so the verbatim `.fail(...)` calls below stay
	// intact without introducing a runtime alias.
	type ApplePayElement = Payment.ApplePayButtonElementType & {
		fail(error?: unknown): void;
	};
	type ClassicWallet = Payment.GooglePayButtonElementType | ApplePayElement;
	const wallets: Partial<Record<ExpressCheckoutWallet, { el: ClassicWallet; ready: boolean }>> = {};
	const unsupportedWallets = new Set<ExpressCheckoutWallet>();
	let isExpressCheckoutRendering = false;
	let pendingRenderForce: boolean | null = null;
	let lastRenderedTotalKey = '';
	let lastRenderedStructureKey = '';

	const getCartTotalKey = (cartDetails: CartDetailsResponse): string => {
		const raw = cartDetails?.orderInfo?.total?.amount;
		const amount = Number.isFinite(Number(raw)) ? String(Number(raw)) : '';
		const items = JSON.stringify(cartDetails?.orderInfo?.displayItems ?? []);
		return `${amount}::${cartDetails?.currencyCode || ''}::${cartDetails?.countryCode || ''}::${items}`;
	};

	const getCartStructureKey = (cartDetails: CartDetailsResponse): string => (
		`${cartDetails?.currencyCode || ''}::${Boolean(cartDetails?.requiresShipping)}`
	);

	const renderExpressCheckoutByEvent = function (force = false): void {
		if (isExpressCheckoutRendering) {
			pendingRenderForce = (pendingRenderForce ?? false) || force;
			return;
		}
		isExpressCheckoutRendering = true;
		void airwallexExpressCheckout.init(force)
			.catch(() => console.warn('Failed to initialize express checkout'))
			.finally(() => {
				isExpressCheckoutRendering = false;
				if (pendingRenderForce !== null) {
					const nextForce = pendingRenderForce;
					pendingRenderForce = null;
					renderExpressCheckoutByEvent(nextForce);
				}
			});
	};

	const showExpressCheckoutError = (rawMsg: string | undefined | null): void => {
		const raw = String(rawMsg ?? '');
		const $target = $('.awx-express-checkout-error').empty();
		if (/<[a-z][\s\S]*>/i.test(raw) && typeof DOMParser !== 'undefined') {
			const parsed = new DOMParser().parseFromString(raw, 'text/html');
			const items = Array.from(
				parsed.querySelectorAll('li, .wc-block-components-notice-banner__content')
			);
			const $list = $('<ul class="woocommerce-error" role="alert"></ul>');
			items.forEach(item => {
				const text = (item.textContent || '').trim();
				if (text) {
					$list.append($('<li></li>').text(text));
				}
			});
			if ($list.children().length) {
				$target.append($list).show();
				return;
			}
			$target.text((parsed.body.textContent || '').trim()).show();
			return;
		}
		$target.text(raw).show();
	};

	const ensureProductInCart = async (): Promise<CartDetailsResponse> => (
		awxCommonData.getExpressCheckoutData.isProductPage && awxExpressCheckoutSettings.isShowButtonOnProductPage
			? await addToCart() as CartDetailsResponse
			: { success: true }
	);

	const syncWrapperVisibility = (): void => {
		const anyReady = Boolean(wallets.applepay?.ready || wallets.googlepay?.ready);
		$('#awx-express-checkout-wrapper').toggle(anyReady);
		if (awxExpressCheckoutSettings.isShowButtonOnProductPage) {
			$('#awx-express-checkout-button-separator').toggle(anyReady);
		}
	};

	const destroyWallet = (wallet: ExpressCheckoutWallet): void => {
		const prev = wallets[wallet];
		delete wallets[wallet];
		prev?.el.destroy();
	};

	const mountWallet = <T extends ClassicWallet>(
		wallet: ExpressCheckoutWallet,
		current: T,
		containerId: string,
		btnSelector: string,
		getUpdate: () => Record<string, unknown>,
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		getOrderPayload: (event: any) => unknown,
	): () => boolean => {
		const mountedTotalKey = lastRenderedTotalKey;
		wallets[wallet] = { el: current, ready: false };
		const isCurrent = () => wallets[wallet]?.el === current;
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		const listen = (current as unknown as { on(event: string, cb: (ev: any) => void): void });
		current.mount(containerId);
		listen.on('ready', () => {
			if (!isCurrent()) return;
			wallets[wallet]!.ready = true;
			trackRendered(wallet);
			$('#awx-express-checkout-wrapper').show();
			$(btnSelector).show();
			if (awxExpressCheckoutSettings.isShowButtonOnProductPage) $('#awx-express-checkout-button-separator').show();
			if (wallet === 'googlepay') $('.awx-express-checkout-error').html('').hide();
			if (lastRenderedTotalKey !== mountedTotalKey) (current as ExpressCheckoutPaymentElement).update?.(getUpdate());
		});
		listen.on('click', () => { $('.awx-express-checkout-error').html('').hide(); });
		listen.on('authorized', async (event) => {
			track(EVENTS.SUBMITTED, { payment_method: wallet });
			try {
				if (wallet === 'googlepay') {
					const added = await ensureProductInCart();
					if (!isCurrent()) return;
					if (!added?.success) throw { messages: added?.message || '' };
				}
				const order = await createOrder(getOrderPayload(event), wallet) as OrderResponse;
				if (!isCurrent()) return;
				if (order.redirect_url) { location.href = order.redirect_url; return; }
				airwallexExpressCheckout.processPayment(current, order, wallet);
			} catch (error) {
				if (!isCurrent()) return;
				removePageMask();
				abortExpressCheckoutPayment(current, wallet);
				showExpressCheckoutError((error as OrderResponse)?.messages);
				console.warn('Wallet order failed', { code: 'order_request_failed', wallet });
			}
		});
		listen.on('error', (event) => {
			const err = event?.detail?.error;
			const message = err?.detail ?? err?.message ?? '';
			const isScriptLoadError = /unable to load script/i.test(message);
			const isPreReadyOrUnsupported = !wallets[wallet]?.ready || isScriptLoadError || err?.code === 'un_support';
			if (isPreReadyOrUnsupported) {
				(event as unknown as Event)?.stopPropagation?.();
			}
			if (isScriptLoadError) {
				console.warn('Wallet error', message);
			} else {
				console.error('Wallet error');
			}
			if (isCurrent() && isPreReadyOrUnsupported) {
				if (err?.code === 'un_support') unsupportedWallets.add(wallet);
				destroyWallet(wallet);
				$(btnSelector).hide();
				syncWrapperVisibility();
			}
		});
		return isCurrent;
	};

	const airwallexExpressCheckout = {
		init: async function (force = false): Promise<void> {
			// if settings are not available, do not proceed
			if (!('awxExpressCheckoutSettings' in window) || Object.keys(awxExpressCheckoutSettings).length === 0) {
				return;
			}

			// get cart details
			const cartDetails = awxCommonData.getExpressCheckoutData.isVirtualProductPage ? await getEstimatedCartDetails() : await getCartDetails();
			if (!cartDetails?.success) {
				return;
			}
			globalCartDetails = cartDetails;

			const totalKey = getCartTotalKey(globalCartDetails);
			const structureKey = getCartStructureKey(globalCartDetails);
			const preserveElements = !force && structureKey === lastRenderedStructureKey;
			if (preserveElements && totalKey !== lastRenderedTotalKey) {
				if (wallets.applepay?.ready) (wallets.applepay.el as ExpressCheckoutPaymentElement).update?.(airwallexExpressCheckout.getApplePayUpdateOptions(globalCartDetails) as Record<string, unknown>);
				if (wallets.googlepay?.ready) (wallets.googlepay.el as ExpressCheckoutPaymentElement).update?.(airwallexExpressCheckout.getGoogleTransactionInfo(globalCartDetails) as Record<string, unknown>);
			}
			lastRenderedTotalKey = totalKey;
			lastRenderedStructureKey = structureKey;

			const { checkout } = awxExpressCheckoutSettings;
			const getWalletNetworks = (wallet: ExpressCheckoutWallet): string[] => {
				const raw = checkout?.allowedCardNetworks?.[wallet]?.[paymentMode] ?? [];
				return wallet === 'googlepay' ? getSupportedNetworksForGooglePay(raw) : getSupportedNetworksForApplePay(raw);
			};
			const initWallet = (wallet: ExpressCheckoutWallet, enabled: boolean, initFn: () => void) => {
				if ((preserveElements && wallets[wallet])
					|| !enabled
					|| unsupportedWallets.has(wallet)
					|| getWalletNetworks(wallet).length === 0) {
					return;
				}
				try {
					destroyWallet(wallet);
					initFn();
				} catch {
					destroyWallet(wallet);
					syncWrapperVisibility();
					console.warn(`Failed to initialize ${wallet}`);
				}
			};
			initWallet('applepay', awxExpressCheckoutSettings.applePayEnabled, () => airwallexExpressCheckout.initApplePayButton());
			const googlePayNetworks = getWalletNetworks('googlepay');
			const googlePayEnabled = awxExpressCheckoutSettings.googlePayEnabled
				&& !unsupportedWallets.has('googlepay')
				&& await isGooglePayReady(googlePayNetworks, awxExpressCheckoutSettings.env);
			if (!googlePayEnabled) {
				destroyWallet('googlepay');
				$('.awx-google-pay-btn').hide();
				syncWrapperVisibility();
			} else {
				initWallet('googlepay', true, () => airwallexExpressCheckout.initGooglePayButton());
			}
		},

		initGooglePayButton: function (): void {
			const googlePayRequestOptions = airwallexExpressCheckout.getGooglePayRequestOptions(globalCartDetails);
			const current = Airwallex!.createElement('googlePayButton', googlePayRequestOptions as Payment.GooglePayButtonOptions)!;
			const isCurrent = mountWallet(
				'googlepay', current, 'awx-ec-google-pay-btn', '.awx-google-pay-btn',
				() => airwallexExpressCheckout.getGoogleTransactionInfo(globalCartDetails) as Record<string, unknown>,
				event => event.detail.paymentData,
			);

			current.on('shippingAddressChange', async (event) => {
				const { callbackTrigger, shippingAddress } = event.detail.intermediatePaymentData;

				// add product to the cart which is required for shipping calculation
				if (callbackTrigger == 'INITIALIZE') {
					const added = await ensureProductInCart();
					if (!isCurrent()) return;
					if (!added?.success) {
						current.update({ error: { reason: 'OTHER_ERROR', message: added?.message || '', intent: 'SHIPPING_ADDRESS' } as google.payments.api.PaymentDataError });
						return;
					}
				}

				let paymentDataRequestUpdate: Partial<Payment.GooglePayButtonOptions> = {};
				// `IntermediatePaymentData.shippingAddress` is typed as
				// optional, but the CDN always emits it for the
				// `shippingAddressChange` event. Non-null assert here so
				// the verbatim call stays intact.
				const response = await updateShippingOptions(shippingAddress!) as ShippingResponse;
				if (!isCurrent()) return;
				if (response && response.success && response.shipping) {
					awxShippingOptions = {
						shippingMethods: response.shipping.shippingMethods,
						shippingOptions: getGoogleFormattedShippingOptions(response.shipping.shippingOptions),
					};
					paymentDataRequestUpdate.shippingOptionParameters = {
						defaultSelectedOptionId: awxShippingOptions.shippingMethods[0],
						shippingOptions: awxShippingOptions.shippingOptions
					};
					paymentDataRequestUpdate = Object.assign(paymentDataRequestUpdate, airwallexExpressCheckout.getGoogleTransactionInfo(response['cart']!))
				} else {
					awxShippingOptions = [];
					// `google.payments.api.PaymentDataError.message` is
					// declared as a required `string`, but `ShippingResponse.message`
					// is `string | undefined`. The CDN tolerates the
					// optional value verbatim; lift to a typed local.
					const shippingAddressError = {
						reason: 'SHIPPING_ADDRESS_UNSERVICEABLE',
						message: response.message,
						intent: 'SHIPPING_ADDRESS'
					} as google.payments.api.PaymentDataError;
					paymentDataRequestUpdate.error = shippingAddressError;
				}
				current.update(paymentDataRequestUpdate);
			});

			current.on('shippingMethodChange', async (event) => {
				const { shippingOptionData } = event.detail.intermediatePaymentData;

				let paymentDataRequestUpdate: Partial<Payment.GooglePayButtonOptions> = {};
				// `IntermediatePaymentData.shippingOptionData` is typed
				// as optional but the CDN always emits it for the
				// `shippingMethodChange` event.
				const response = await updateShippingDetails(shippingOptionData!.id, awxShippingOptions.shippingMethods) as ShippingResponse;
				if (!isCurrent()) return;
				if (response && response.success && response.cart) {
					paymentDataRequestUpdate = airwallexExpressCheckout.getGoogleTransactionInfo(response['cart']);
				} else {
					// See `shippingAddressChange` for why this is cast.
					const shippingOptionError = {
						reason: 'SHIPPING_OPTION_INVALID',
						message: response.message,
						intent: 'SHIPPING_OPTION'
					} as google.payments.api.PaymentDataError;
					paymentDataRequestUpdate.error = shippingOptionError;
				}

				current.update(paymentDataRequestUpdate);
			});
		},

		getGooglePayRequestOptions: function (cartDetails: CartDetailsResponse): Partial<Payment.GooglePayButtonOptions> {
			const { button, checkout, merchantInfo } = awxExpressCheckoutSettings;

			if (!cartDetails.success) {
				console.warn('Failed to get cart details');
				return {};
			}

			// PHP-sourced strings narrow to the SDK's literal unions.
			// Runtime validation already happens on the PHP side; cast
			// here is purely type-level.
			const mode = paymentMode as Payment.Mode;
			const buttonColor = button.theme as Payment.GooglePayButtonOptions['buttonColor'];
			const buttonType = button.buttonType as Payment.GooglePayButtonOptions['buttonType'];
			const allowedCardNetworks = getSupportedNetworksForGooglePay(checkout.allowedCardNetworks.googlepay[paymentMode]) as Payment.GoogleSupportedCardNetWork[];
			const callbackIntents: google.payments.api.CallbackIntent[] = ['PAYMENT_AUTHORIZATION'];

			let paymentDataRequest: Partial<Payment.GooglePayButtonOptions> = {
				mode: mode,
				buttonColor: buttonColor,
				buttonType: buttonType,
				appearance: {
					rules: {
						'.GooglePayButton': { height: button.height },
					},
				},
				emailRequired: true,
				billingAddressRequired: !(checkout.isVirtualPurchase && checkout.isSkipBillingForVirtual),
				billingAddressParameters: {
					format: 'FULL',
					phoneNumberRequired: checkout.requiresPhone
				},
				merchantInfo: {
					merchantName: merchantInfo.businessName,
				},
				autoCapture: checkout.autoCapture,
				allowedCardNetworks: allowedCardNetworks
			};

			if (cartDetails.requiresShipping) {
				callbackIntents.push('SHIPPING_ADDRESS', 'SHIPPING_OPTION');
				paymentDataRequest.shippingAddressRequired = true;
				paymentDataRequest.shippingOptionRequired = true;
				paymentDataRequest.shippingAddressParameters = {
					phoneNumberRequired: checkout.requiresPhone,
				};
			}
			paymentDataRequest.callbackIntents = callbackIntents;
			const transactionInfo = airwallexExpressCheckout.getGoogleTransactionInfo(cartDetails);
			paymentDataRequest = Object.assign(paymentDataRequest, transactionInfo);

			return paymentDataRequest;
		},

		getGoogleTransactionInfo: function (cartDetails: CartDetailsResponse): Partial<Payment.GooglePayButtonOptions> {
			const { checkout, transactionId } = awxExpressCheckoutSettings;

			// `cartDetails.orderInfo.displayItems` is the woocommerce
			// shape `{label, price}[]` while the SDK expects
			// `google.payments.api.DisplayItem[]`. The CDN runtime
			// accepts the loose shape verbatim; cast at the boundary so
			// the local helper return stays accurate without reshaping
			// the upstream `CartDetailsResponse` contract.
			const displayItems = cartDetails.orderInfo?.displayItems as unknown as google.payments.api.DisplayItem[] | undefined;

			return {
				amount: {
					value: cartDetails.orderInfo?.total?.amount || 0,
					currency: cartDetails.currencyCode || checkout.currencyCode,
				},
				transactionId: transactionId,
				totalPriceLabel: checkout.totalPriceLabel,
				countryCode: cartDetails.countryCode || checkout.countryCode,
				displayItems: displayItems,
			};
		},

		getApplePayUpdateOptions: function (
			cartDetails: CartDetailsResponse,
			shippingOptions?: Array<{ id: string; label: string; description?: string; amount?: number }>,
		): Partial<Payment.ApplePayButtonUpdateOptions> {
			const { checkout } = awxExpressCheckoutSettings;
			return {
				amount: {
					value: cartDetails?.orderInfo?.total?.amount || 0,
					currency: airwallexExpressCheckout.getApplePayCurrency(cartDetails),
				},
				lineItems: getAppleFormattedLineItems(cartDetails.orderInfo?.displayItems ?? []),
				...(shippingOptions ? { shippingMethods: getAppleFormattedShippingOptions(shippingOptions) } : {}),
				totalPriceLabel: checkout.totalPriceLabel,
			} as unknown as Partial<Payment.ApplePayButtonUpdateOptions>;
		},

		initApplePayButton: () => {
			const applePayRequestOptions = airwallexExpressCheckout.getApplePayRequestOptions(globalCartDetails);
			const current = Airwallex!.createElement('applePayButton', applePayRequestOptions as Payment.ApplePayButtonOptions) as ApplePayElement;
			const isCurrent = mountWallet(
				'applepay', current, 'awx-ec-apple-pay-btn', '.awx-apple-pay-btn',
				() => airwallexExpressCheckout.getApplePayUpdateOptions(globalCartDetails) as Record<string, unknown>,
				event => {
					const payment = (event.detail.paymentData ?? {}) as Record<string, unknown>;
					payment['shippingMethods'] = shippingMethods;
					return payment;
				},
			);

			current.on('validateMerchant', async (event) => {
				const added = await ensureProductInCart();
				if (!isCurrent()) return;
				if (!added?.success) {
					current.fail({ message: added?.message });
					return;
				}
				const merchantSession = await startPaymentSession(event.detail.validationURL) as { paymentSession?: unknown; error?: unknown };
				if (!isCurrent()) return;
				const { paymentSession, error } = merchantSession;

				if (paymentSession) {
					current.completeValidation(paymentSession);
				} else {
					current.fail(error);
				}
			});

			current.on('shippingAddressChange', async (event) => {
				const cartDetails = await getCartDetails() as CartDetailsResponse;
				if (!isCurrent()) return;
				if (cartDetails.success) {
					if (cartDetails.requiresShipping) {
						const response = await updateShippingOptions(event.detail.shippingAddress) as ShippingResponse;
						if (!isCurrent()) return;
						if (response && response.success && response.shipping && response.cart) {
							const { shipping, cart } = response;
							shippingMethods = shipping.shippingMethods;
							current.update(airwallexExpressCheckout.getApplePayUpdateOptions(cart, shipping.shippingOptions));
						} else {
							shippingMethods = [];
							console.warn(response?.message);
							current.fail({
								message: response?.message,
							});
						}
					} else {
						current.update(airwallexExpressCheckout.getApplePayUpdateOptions(cartDetails));
					}
				} else {
					console.warn(cartDetails.message);
					current.fail({
						message: cartDetails.message,
					});
				}
			});

			current.on('shippingMethodChange', async (event) => {
				const response = await updateShippingDetails(event.detail.shippingMethod.identifier, shippingMethods) as ShippingResponse;
				if (!isCurrent()) return;
				if (response && response.success && response.cart) {
					current.update(airwallexExpressCheckout.getApplePayUpdateOptions(response.cart));
				} else {
					console.warn(response.message);
					current.fail({
						message: response?.message,
					});
				}
			});
		},

		// The CDN accepts an additional `origin` field on the Apple Pay
		// element options that the published `Payment.ApplePayButtonOptions`
		// type omits. Widen the return via intersection so the verbatim
		// `origin: window.location.origin` field stays without a cast.
		getApplePayCurrency: function (cartDetails?: CartDetailsResponse): string {
			const { checkout } = awxExpressCheckoutSettings;
			return cartDetails?.currencyCode || globalCartDetails.currencyCode || checkout.currencyCode || '';
		},

		getApplePayRequestOptions: (cartDetails: CartDetailsResponse): Partial<Payment.ApplePayButtonOptions> & { origin?: string } => {
			const {
				button,
				checkout,
			} = awxExpressCheckoutSettings;
			const {
				countryCode,
				orderInfo,
				requiresShipping
			} = cartDetails;

			// PHP-sourced strings narrow to the SDK's literal unions.
			const mode = paymentMode as Payment.Mode;
			const buttonColor = button.theme as Payment.ApplePayButtonOptions['buttonColor'];
			const buttonType = button.buttonType as Payment.ApplePayButtonOptions['buttonType'];
			const requiredBillingContactFields = ((checkout.isVirtualPurchase && checkout.isSkipBillingForVirtual)
				? applePayRequiredBillingContactFields.filter(item => item !== 'postalAddress')
				: applePayRequiredBillingContactFields) as Payment.ApplePayBillingContactField[];
			const requiredShippingContactFields = applePayRequiredShippingContactFields(requiresShipping) as ApplePayJS.ApplePayContactField[];
			// `getAppleFormattedLineItems` returns the loose
			// `{label, amount}` shape the CDN accepts; cast at the
			// boundary to the SDK's stricter `ApplePayLineItem`.
			const lineItems = getAppleFormattedLineItems(orderInfo?.displayItems ?? []) as unknown as ApplePayJS.ApplePayLineItem[];
			const supportedNetworks = getSupportedNetworksForApplePay(checkout.allowedCardNetworks.applepay[paymentMode]);

			return {
				mode: mode,
				buttonColor: buttonColor,
				buttonType: buttonType,
				appearance: {
					rules: {
						'.ApplePayButton': { height: button.height },
					},
				},
				style: {
					height: button.height,
				},
				origin: window.location.origin,
				totalPriceLabel: checkout.totalPriceLabel,
				countryCode: countryCode ? countryCode : checkout.countryCode,
				requiredBillingContactFields: requiredBillingContactFields,
				requiredShippingContactFields: requiredShippingContactFields,
				amount: {
					value: (orderInfo ? orderInfo.total?.amount : checkout.subTotal) ?? 0,
					currency: airwallexExpressCheckout.getApplePayCurrency(cartDetails),
				},
				lineItems: lineItems,
				autoCapture: checkout.autoCapture,
				supportedNetworks: supportedNetworks,
			};
		},

		processError(data: OrderResponse, err: { message?: string }): void {
			const orderId = data.order_id ?? data.payload?.orderId;
			$.ajax({
				url: awxCommonData.updateOrderStatusAfterPaymentDecline.url + '&security=' + awxCommonData.updateOrderStatusAfterPaymentDecline.nonce + "&order_id=" + orderId,
				method: 'GET',
				dataType: 'json',
				success: function (response: { success?: boolean; message?: string }) {
					const errMessage = response.success ? (err.message || '') : response.message;
					removePageMask();
					showExpressCheckoutError(errMessage as string);
					console.warn(errMessage);
				},
				// eslint-disable-next-line @typescript-eslint/no-explicit-any
				error: function (xhr: any) {
					let errMessage: string = xhr.responseText;
					if (xhr.responseJSON && xhr.responseJSON.message) {
						errMessage = xhr.responseJSON.message;
					}
					removePageMask();
					showExpressCheckoutError(errMessage);
					console.warn(errMessage);
				}
			});
		},

		// eslint-disable-next-line @typescript-eslint/no-explicit-any
		processPayment: (element: any, data: OrderResponse, wallet: ExpressCheckoutWallet): void => {
			maskPageWhileLoading(50000);
			if (data.result === 'success' && data.payload?.clientSecret) {
				const { createConsent, clientSecret, confirmationUrl, paymentIntentId } = data.payload;
				const confirmPayload: { client_secret: string; payment_consent?: Record<string, string> } = {
					client_secret: clientSecret,
				};
				if (createConsent) {
					confirmPayload.payment_consent = {
						next_triggered_by: 'merchant',
						merchant_trigger_reason: 'scheduled',
					};
				}
				element.confirmIntent(confirmPayload).then(() => {
					logBrowserConfirm(paymentIntentId, wallet);
					location.href = confirmationUrl as string;
				}).catch((error: { message?: string }) => {
					logFailure(wallet, error?.message);
					airwallexExpressCheckout.processError(data, error);
				});
			} else {
				abortExpressCheckoutPayment(element, wallet);
				removePageMask();
				showExpressCheckoutError(data?.messages as string);
				console.warn(data);
			}
		},
	};

	// hide the express checkout gateway in the payment options
	$(document.body).on('updated_checkout', function () {
		$('.payment_method_airwallex_express_checkout').hide();
	});

	$.ajax({
		url: awxCommonData.getExpressCheckoutData.url + '&security=' + awxCommonData.getExpressCheckoutData.nonce,
		method: 'GET',
		dataType: 'json'
		// eslint-disable-next-line @typescript-eslint/no-explicit-any
	}).done(function (expressCheckoutData: any) {
		if (!expressCheckoutData?.data || typeof Airwallex === 'undefined') {
			return;
		}
		window.awxExpressCheckoutSettings = expressCheckoutData.data;
		window.awxExpressCheckoutSettings.checkout = awxCommonData.getExpressCheckoutData.checkout!;
		window.awxExpressCheckoutSettings.checkout.allowedCardNetworks = expressCheckoutData?.data?.allowedCardNetworks;

		if (expressCheckoutData?.data.isShowButtonOnProductPage && awxCommonData.getExpressCheckoutData.isProductPage) {
			$('.awx-ec-mini-cart-container').remove();
		}
		Airwallex!.init({
			env: awxExpressCheckoutSettings.env,
			origin: window.location.origin,
			locale: awxExpressCheckoutSettings.locale,
		} as Parameters<NonNullable<typeof Airwallex>['init']>[0]);

		renderExpressCheckoutByEvent();

		// refresh payment data when total is updated.
		$(document.body).on('updated_cart_totals', function () {
			renderExpressCheckoutByEvent(true);
		});

		// Checkout page only: skip rebuild when the order total is unchanged.
		$(document.body).on('updated_checkout', function () {
			renderExpressCheckoutByEvent();
		});

		$(document.body).on('change', '[name="quantity"]', function () {
			renderExpressCheckoutByEvent(true);
		});

		if (typeof window.awxMiniCartEnabled !== "undefined" && awxMiniCartEnabled === true) {
			const renderExpressCheckoutInBlockMiniCart = function (): void {
				const $footerActions = $('.wc-block-mini-cart__footer-actions');

				if ($footerActions.length === 0) {
					return;
				}

				if (typeof awxMiniCartConfig === 'undefined') {
					return;
				}

				const $existingButtonsRow = $footerActions.find('.awx-mini-cart-buttons-row');

				let $buttons: JQuery;
				if ($existingButtonsRow.length > 0) {
					$buttons = $existingButtonsRow.children();
					$existingButtonsRow.remove();
				} else {
					$buttons = $footerActions.children();
				}

				$.get(awxMiniCartConfig.templateUrl).then(html => {
					const $template = $(html);

					$footerActions.empty();
					$footerActions.append($template);
					$footerActions.find('.awx-mini-cart-buttons-row').append($buttons);

					renderExpressCheckoutByEvent(true);
				});
			};

			$(document.body).on('wc_fragments_refreshed added_to_cart removed_from_cart wc-blocks_removed_from_cart wc-blocks_added_to_cart', function () {
				renderExpressCheckoutByEvent(true);
			});
			renderExpressCheckoutInBlockMiniCart();
		}
	});
});
