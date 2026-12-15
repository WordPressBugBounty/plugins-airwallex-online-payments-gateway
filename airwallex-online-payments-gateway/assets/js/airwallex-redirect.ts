import {
    initAirwallex,
    getLocaleFromBrowserLanguage
} from "./utils";
import { RedirectUrl } from "./redirectUrl";
import { logBrowserConfirm, logFailure, trackRendered } from "./checkout-funnel";

interface RedirectDataResponse {
    success?: boolean;
    message?: string;
    data?: {
        elementType: string;
        elementOptions: Record<string, unknown>;
        containerId: string;
        orderId: string | number;
        paymentIntentId: string;
        sessionId?: string;
    };
}

/** global awxCommonData */
jQuery(function ($) {
    [].forEach.call(document.querySelectorAll('.elementor-menu-cart__container'), function (el) {
        (el as HTMLElement).style.visibility = 'hidden';
    });

    const isAPMPage = !!document.getElementById('airwallex-drop-in') || location.href.includes('airwallex_payment_method_all') || location.href.includes('airwallex_main');
    const isWechatPage = !!document.getElementById('airwallex-wechat') || location.href.includes('airwallex_payment_method_wechat') || location.href.includes('airwallex_wechat');
    const isCardPage = !!document.getElementById('airwallex-full-featured-card') || location.href.includes('airwallex_payment_method_card') || location.href.includes('airwallex_card');

    const createElement = async () => {
        let getRedirectDataUrl = '';
        let security = '';
        if (isAPMPage) {
            getRedirectDataUrl = awxCommonData.getApmRedirectData.url;
            security = awxCommonData.getApmRedirectData.nonce;
        } else if (isWechatPage) {
            getRedirectDataUrl = awxCommonData.getWechatRedirectData.url;
            security = awxCommonData.getWechatRedirectData.nonce;
        } else if (isCardPage) {
            getRedirectDataUrl = awxCommonData.getCardRedirectData.url;
            security = awxCommonData.getCardRedirectData.nonce;
        }

        const redirectUrl = RedirectUrl.from(window.location.search);
        const orderKey = redirectUrl.orderKey();

        const showRedirectLoadError = (message?: string) => {
            const errorEl = document.getElementById('airwallex-error-message');
            if (!errorEl) return;
            if (message) {
                errorEl.textContent = message;
            }
            errorEl.style.display = 'block';
        };

        let redirectData: RedirectDataResponse | undefined;
        try {
            redirectData = await $.ajax({
                url: getRedirectDataUrl + '&security=' + security + '&order_id=' + encodeURIComponent(redirectUrl.orderId()) + '&order_ref=' + encodeURIComponent(orderKey),
                method: 'GET',
                dataType: 'json',
            });
        } catch (err) {
            const xhr = err as { responseJSON?: { message?: string } };
            showRedirectLoadError(xhr?.responseJSON?.message);
            return;
        }

        if (redirectData?.success === false || !redirectData?.data) {
            showRedirectLoadError(redirectData?.message);
            return;
        }
        const {
            elementType,
            elementOptions,
            containerId,
            orderId,
            paymentIntentId,
            sessionId,
        } = redirectData.data;

        let { confirmationUrl } = awxCommonData;
        const paymentMethod = isWechatPage ? 'wechatpay' : (isCardPage ? 'card' : 'apm');
        const element = Airwallex!.createElement(elementType as Parameters<NonNullable<typeof Airwallex>['createElement']>[0], elementOptions);
        if (!element) return;
        let mountedContainer = document.getElementById(containerId);
        element.mount(containerId);
        trackRendered(paymentMethod, sessionId);
        const waitElementInterval = setInterval(function () {
            const container = document.getElementById(containerId);
            if (container && !document.querySelector(`#${containerId} iframe`)) {
                const containerReplaced = container !== mountedContainer;
                try {
                    element.mount(containerId);
                    mountedContainer = container;
                    if (containerReplaced) {
                        trackRendered(paymentMethod, sessionId);
                    }
                } catch(e) {
                    console.warn(e);
                }
            } else if (container && document.querySelector(`#${containerId} iframe`)) {
                clearInterval(waitElementInterval);
            }
        }, 1000);
        window.addEventListener('onSuccess', (event: Event) => {
            if ((event.target as HTMLElement | null)?.id !== containerId) {
                return;
            }
            (document.getElementById(containerId) as HTMLElement).style.display = 'none';
            (document.getElementById('airwallex-error-message') as HTMLElement).style.display = 'none';
            const successCheck = document.getElementById('success-check');
            if (successCheck) {
                successCheck.style.display = 'inline-block';
            }
            const successMessage = document.getElementById('success-message');
            if (successMessage) {
                successMessage.style.display = 'block';
            }
            confirmationUrl += confirmationUrl.indexOf('?') !== -1 ? '&' : '?';
            logBrowserConfirm(paymentIntentId, paymentMethod);
            const saveCardParam = elementOptions?.customer_id ? '&is_airwallex_save_checked=true' : '';
            location.href = `${confirmationUrl}order_id=${orderId}&intent_id=${paymentIntentId}&order_ref=${encodeURIComponent(orderKey)}${saveCardParam}`;
        });
        window.addEventListener('onClickConfirmButton', () => {
            logBrowserConfirm(paymentIntentId, paymentMethod);
        });

        window.addEventListener('onError', (event: Event) => {
            const detail = (event as CustomEvent<{ error?: { code?: string } }>).detail;
            const errorEl = document.getElementById('airwallex-error-message');
            if (errorEl && detail?.error?.code === 'no_payment_methods') {
                return;
            }
            logFailure(paymentMethod);
            $.ajax({
                url: awxCommonData.updateOrderStatusAfterPaymentDecline.url + '&security=' + awxCommonData.updateOrderStatusAfterPaymentDecline.nonce + "&order_id=" + orderId,
                method: 'GET',
                dataType: 'json',
            });
            if (!isAPMPage && errorEl) {
                errorEl.style.display = 'block';
            }
        });
    };

    if (awxCommonData) {
        const { env, locale } = awxCommonData;
        initAirwallex(env, locale || getLocaleFromBrowserLanguage(), createElement);
    }
});
