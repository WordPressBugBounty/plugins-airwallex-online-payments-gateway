const GOOGLE_PAY_SCRIPT_URL = 'https://pay.google.com/gp/p/js/pay.js';
const AVAILABILITY_TIMEOUT_MS = 5000;
const TRANSIENT_FAILURE_TTL_MS = 30000;

let scriptPromise: Promise<void> | undefined;
let paymentsClient: google.payments.api.PaymentsClient | undefined;
let paymentsClientEnv: string | undefined;
const pendingChecks = new Map<string, Promise<boolean>>();
const settledResults = new Map<string, { result: boolean; expiresAt?: number }>();

export const waitForScript = (
	script: HTMLScriptElement,
	isReady: () => boolean,
	timeoutMs: number,
	removeOnFail = false,
): Promise<boolean> => new Promise(resolve => {
	let finished = false;
	const finish = (ok: boolean) => {
		if (finished) return;
		finished = true;
		clearTimeout(timer);
		script.removeEventListener('load', onLoad);
		script.removeEventListener('error', onError);
		if (!ok) {
			if (removeOnFail) script.remove();
			else script.dataset.awxFailed = '1';
		}
		resolve(ok);
	};
	const onLoad = () => finish(isReady());
	const onError = () => finish(false);
	const timer = setTimeout(onError, timeoutMs);
	script.addEventListener('load', onLoad);
	script.addEventListener('error', onError);
});

const loadGooglePayScript = (): Promise<void> => {
	if (window.google?.payments?.api?.PaymentsClient) return Promise.resolve();
	return (scriptPromise ??= (async () => {
		const existing = document.querySelector<HTMLScriptElement>(`script[src="${GOOGLE_PAY_SCRIPT_URL}"]:not([data-awx-failed])`);
		const script = existing ?? Object.assign(document.createElement('script'), { src: GOOGLE_PAY_SCRIPT_URL, async: true });
		const pending = waitForScript(script, () => Boolean(window.google?.payments?.api?.PaymentsClient), AVAILABILITY_TIMEOUT_MS, !existing);
		if (!existing) document.head.appendChild(script);
		if (!await pending) throw new Error('Google Pay unavailable');
	})().catch(error => {
		scriptPromise = undefined;
		throw error;
	}));
};

export const isGooglePayReady = (
	allowedCardNetworks: string[],
	env?: string,
): Promise<boolean> => {
	if (!allowedCardNetworks.length) return Promise.resolve(false);
	const environment = env === 'prod' ? 'PRODUCTION' : 'TEST';
	const key = `${environment}:${allowedCardNetworks.join(',')}`;
	const cached = settledResults.get(key);
	if (cached) {
		if (cached.expiresAt === undefined || Date.now() < cached.expiresAt) return Promise.resolve(cached.result);
		settledResults.delete(key);
	}
	const inFlight = pendingChecks.get(key);
	if (inFlight) return inFlight;

	const check = new Promise<boolean>(resolve => {
		let timedOut = false;
		const timer = setTimeout(() => {
			timedOut = true;
			if (!settledResults.has(key)) settledResults.set(key, { result: false, expiresAt: Date.now() + TRANSIENT_FAILURE_TTL_MS });
			if (pendingChecks.get(key) === check) pendingChecks.delete(key);
			console.warn('Google Pay availability check timed out');
			resolve(false);
		}, AVAILABILITY_TIMEOUT_MS);
		(async (): Promise<boolean | undefined> => {
			try {
				await loadGooglePayScript();
				if (!paymentsClient || paymentsClientEnv !== environment) {
					paymentsClient = new google.payments.api.PaymentsClient({ environment });
					paymentsClientEnv = environment;
				}
				const { result } = await paymentsClient.isReadyToPay({
					apiVersion: 2,
					apiVersionMinor: 0,
					allowedPaymentMethods: [{
						type: 'CARD',
						parameters: {
							allowedAuthMethods: ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
							allowedCardNetworks: allowedCardNetworks as google.payments.api.CardNetwork[],
						},
					}],
				});
				return Boolean(result);
			} catch {
				if (!timedOut) console.warn('Google Pay unavailable');
				return undefined;
			}
		})().then(result => {
			clearTimeout(timer);
			if (result !== undefined) settledResults.set(key, { result });
			else settledResults.set(key, { result: false, expiresAt: Date.now() + TRANSIENT_FAILURE_TTL_MS });
			if (pendingChecks.get(key) === check) pendingChecks.delete(key);
			resolve(result ?? false);
		});
	});
	pendingChecks.set(key, check);
	return check;
};
