import type { ApmDataResponse } from '../../client/types/api';
import { attachCheckoutSessionField, track, trackRendered, EVENTS } from './checkout-funnel';

type ApmDataPayload = NonNullable<ApmDataResponse['data']>;

jQuery(function ($) {
    let cacheApmData: ApmDataPayload | null = null;

    const renderApmLogos = (apmData: ApmDataPayload, $apmLogoElement: JQuery): void => {
        const logos = apmData?.active_logos || {};
        const maxNumberOfLogos = apmData?.max_number_of_logos || 5;
        const keys = Object.keys(logos);

        if (!keys.length) return;

        const logoElements = keys.map(key =>
            $('<img class="airwallex-card-icon">')
                .attr('src', logos[key])
                .attr('title', key)
                .get(0)!
        );

        if (keys.length <= maxNumberOfLogos) {
            $apmLogoElement.replaceWith(logoElements);
        } else {
            const $logoList = $('<div class="airwallex-logo-list"></div>').append(logoElements);
            $("#awx-apm-logos-in-content").empty().append($logoList);
        }
    };

    const showApmLogos = (): void => {
        const $apmLogoElement = $('#awx-apm-logos-classic');
        if (!$apmLogoElement.length) return;

        if (cacheApmData) {
            return renderApmLogos(cacheApmData, $apmLogoElement);
        }

        $.ajax({
            url: `${awxCommonData.getApmData.url}&security=${awxCommonData.getApmData.nonce}`,
            method: 'GET',
            dataType: 'json',
            success(response: ApmDataResponse) {
                const apmData = response?.data;
                if (!apmData) return;

                cacheApmData = apmData;
                renderApmLogos(apmData, $apmLogoElement);
            }
        });
    };

    $(document).on('updated_checkout', showApmLogos);
    $('form.checkout').on('checkout_place_order_airwallex_main', function (this: HTMLFormElement) {
        attachCheckoutSessionField(this, 'apm');
        track(EVENTS.SUBMITTED, { payment_method: 'apm' });
    });
    if ($('#awx-apm-logos-classic').length) {
        trackRendered('apm');
    }
});
