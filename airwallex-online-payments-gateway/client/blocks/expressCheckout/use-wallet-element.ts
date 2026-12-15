import { useEffect, useRef, useState } from '@wordpress/element';
import { destroyElement } from 'airwallex-payment-elements';
import { WALLET_CONFIG, getAllowedCardNetworks, hasSupportedWalletNetworks, initializeExpressCheckout, removePageMask, type ExpressWallet, type WalletElement } from './utils';
import { trackRendered } from '../../../assets/js/checkout-funnel';
import type { AllowedCardNetworks } from '../../types/config';

export const useWalletElement = <T extends WalletElement>(
	wallet: ExpressWallet,
	elementRef: { current: T | null },
	create: (networks: AllowedCardNetworks) => T | null,
	rebuildKey: string,
	updateOptions: Record<string, unknown>,
	handlers: Record<string, (event: Event) => void>,
	onError: (message: string) => void,
): void => {
	const [networks, setNetworks] = useState<AllowedCardNetworks | null>(null);
	const readyRef = useRef(false);
	const updateKey = JSON.stringify(updateOptions);
	const lastUpdateKeyRef = useRef('');
	// Keep latest callbacks/options in a ref so SDK listeners never capture stale closures.
	const latestPropsRef = useRef({ create, updateOptions, updateKey, handlers, onError });
	latestPropsRef.current = { create, updateOptions, updateKey, handlers, onError };
	const { elementType, containerId } = WALLET_CONFIG[wallet];

	const setSlotUnavailable = (hidden: boolean) => {
		const slot = document.getElementById(containerId)?.closest<HTMLElement>('[id^="express-payment-method-airwallex_express_checkout_"]');
		if (!slot) return;
		slot.toggleAttribute('data-awx-unavailable', hidden);
		slot.style.display = hidden ? 'none' : '';
		const list = slot.closest<HTMLElement>('.wc-block-components-express-payment__event-buttons');
		const wrapper = slot.closest<HTMLElement>('.wc-block-components-express-payment');
		if (!list || !wrapper) return;
		const allUnavailable = list.children.length > 0 && Array.from(list.children).every(child => child.hasAttribute('data-awx-unavailable'));
		wrapper.style.display = allUnavailable ? 'none' : '';
		const continueRule = wrapper.nextElementSibling as HTMLElement | null;
		if (continueRule?.classList.contains('wc-block-components-express-payment-continue-rule')) {
			continueRule.style.display = allUnavailable ? 'none' : '';
		}
	};

	useEffect(() => {
		let cancelled = false;
		Promise.all([initializeExpressCheckout(), getAllowedCardNetworks()])
			.then(([, allowedNetworks]) => {
				if (cancelled) return;
				if (!hasSupportedWalletNetworks(wallet, allowedNetworks)) {
					setSlotUnavailable(true);
					return;
				}
				setNetworks(allowedNetworks ?? null);
			})
			.catch(() => {
				if (!cancelled) setSlotUnavailable(true);
				console.warn('Wallet initialization failed');
			});
		return () => { cancelled = true; };
	}, []);

	useEffect(() => {
		if (!networks) return;
		let isMounted = true;
		let isButtonVisible = false;
		readyRef.current = false;
		setSlotUnavailable(false);
		let visibilityTimer: ReturnType<typeof setTimeout> | undefined;
		let frameObserver: MutationObserver | undefined;

		const isFrameVisible = () => {
			const iframe = document.getElementById(containerId)?.querySelector('iframe');
			if (!iframe) return true;
			return Math.max(parseFloat(iframe.style.height) || 0, iframe.getBoundingClientRect().height) >= 24;
		};
		const markVisibleIfReady = () => {
			if (isMounted && readyRef.current && !isButtonVisible && isFrameVisible()) {
				isButtonVisible = true;
				clearTimeout(visibilityTimer);
				frameObserver?.disconnect();
				setSlotUnavailable(false);
				trackRendered(wallet);
			}
		};
		const cleanup = () => {
			isMounted = false;
			isButtonVisible = false;
			readyRef.current = false;
			clearTimeout(visibilityTimer);
			frameObserver?.disconnect();
			if (elementRef.current) destroyElement(elementType);
			elementRef.current = null;
		};

		try {
			const element = latestPropsRef.current.create(networks);
			if (!element) {
				setSlotUnavailable(true);
				return;
			}
			lastUpdateKeyRef.current = latestPropsRef.current.updateKey;
			elementRef.current = element;
			element.mount(containerId);
			const container = document.getElementById(containerId);
			if (container && typeof MutationObserver !== 'undefined') {
				frameObserver = new MutationObserver(markVisibleIfReady);
				frameObserver.observe(container, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'height', 'class'] });
			}
			visibilityTimer = setTimeout(() => {
				markVisibleIfReady();
				if (isMounted && !isButtonVisible) {
					cleanup();
					setSlotUnavailable(true);
				}
			}, 8000);
			element.on('ready', () => {
				if (!isMounted) return;
				readyRef.current = true;
				markVisibleIfReady();
				if (latestPropsRef.current.updateKey !== lastUpdateKeyRef.current) {
					lastUpdateKeyRef.current = latestPropsRef.current.updateKey;
					elementRef.current?.update(latestPropsRef.current.updateOptions);
				}
			});
			element.on('error', event => {
				if (!isMounted) return;
				const sdkError = (event as CustomEvent<{ error?: { code?: string; detail?: string; message?: string } }>).detail?.error;
				const message = sdkError?.detail ?? sdkError?.message ?? '';
				console.warn('Wallet error');
				if (!isButtonVisible || /unable to load script/i.test(message) || sdkError?.code === 'un_support') {
					cleanup();
					setSlotUnavailable(true);
				} else {
					removePageMask();
					latestPropsRef.current.onError(message);
				}
			});
			Object.keys(latestPropsRef.current.handlers).forEach(name => {
				element.on(name, event => { if (isMounted) latestPropsRef.current.handlers[name](event); });
			});
		} catch {
			console.warn('Wallet initialization failed');
			cleanup();
			setSlotUnavailable(true);
		}
		return cleanup;
	}, [networks, rebuildKey]);

	useEffect(() => {
		if (readyRef.current && updateKey !== lastUpdateKeyRef.current) {
			lastUpdateKeyRef.current = updateKey;
			elementRef.current?.update(latestPropsRef.current.updateOptions);
		}
	}, [updateKey]);
};
