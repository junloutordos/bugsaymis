import axios from 'axios';
import { isGloballyShown } from './Utils/errors/normalizeError';
import { useErrorHandler } from './Composables/useErrorHandler';
import { reportNetworkFailure } from './Composables/useConnectionStatus';
import { notifyInfo } from './Composables/useConfirm';
import { installStepUpInterceptor } from './Composables/useStepUp';
window.axios = axios;

// An XHR aborted by navigation/unload reaches the interceptor as status 0 — not a real outage.
let pageUnloading = false;
window.addEventListener('beforeunload', () => { pageUnloading = true; });
window.addEventListener('pageshow', () => { pageUnloading = false; });

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Sensitive actions answer 428 when a fresh code is needed: ask for it, then replay the request. Registered first so
// the generic error interceptors below never see (or toast) the 428 that we are about to resolve.
installStepUpInterceptor(window.axios);

// ── Laravel Echo + Soketi (Pusher-compatible WebSocket) ───────────────────
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

window.Echo = new Echo({
    broadcaster:       'pusher',
    key:               import.meta.env.VITE_PUSHER_APP_KEY || 'bugsaymis-app-key',
    wsHost:            import.meta.env.VITE_PUSHER_HOST       ?? 'localhost',
    wsPort:            Number(import.meta.env.VITE_PUSHER_PORT ?? 9601),
    wssPort:           Number(import.meta.env.VITE_PUSHER_PORT ?? 9601),
    httpHost:          import.meta.env.VITE_PUSHER_HOST       ?? 'localhost',
    httpPort:          Number(import.meta.env.VITE_PUSHER_PORT ?? 9601),
    cluster:           import.meta.env.VITE_PUSHER_APP_CLUSTER ?? 'mt1',
    forceTLS:          (import.meta.env.VITE_PUSHER_SCHEME ?? 'http') === 'https',
    // WebSocket only — Soketi does not implement the Pusher HTTP fallback
    // transports (xhr_streaming/xhr_polling); enabling them makes clients that
    // fail the ws upgrade loop forever on /pusher/* endpoints that 502.
    enabledTransports: ['ws', 'wss'],
    disableStats:      true,
});

// Interceptor: capture server error responses for vehicle-requests and show raw body in console
window.axios.interceptors.response.use(
	response => {
		// An Administrator viewing as someone else signed/approved in Rehearsal: the server rolled it all back.
		if (response?.headers?.['x-impersonation-rehearsal']) {
			notifyInfo('The request ran for real, but nothing was saved or signed.', 'Rehearsal only');
		}
		return response;
	},
	error => {
		try {
			const req = error.config?.url || '';
			if (req.includes('/vehicle-requests')) {
				console.error('Server response for', req, error.response?.status, error.response?.data);
				// expose lastVehicleRequestError globally for UI to read if necessary
				window.lastVehicleRequestError = {
					status: error.response?.status,
					data: error.response?.data,
				};
			}
		} catch (e) {
			console.error('Error in axios interceptor', e);
		}
		// Global error panel (Phase 1: offline + server errors on mutations only).
		// - Inertia visits have their own events (router.on 'error'/'invalid') and error pages.
		// - GETs include pollers/heartbeats; page navigations are handled by Inertia.
		// - Callers with their own error UI opt out via { skipGlobalError: true }.
		const cfg = error.config ?? {};
		const status = error.response?.status ?? 0;
		const isInertia = !!(cfg.headers?.['X-Inertia'] ?? cfg.headers?.get?.('X-Inertia'));
		const isMutation = ['post', 'put', 'patch', 'delete'].includes(String(cfg.method ?? 'get').toLowerCase());
		const leavingPage = status === 0 && (pageUnloading || document.visibilityState === 'hidden');
		if (status === 0 && !axios.isCancel(error) && !leavingPage) reportNetworkFailure();
		if (cfg.skipGlobalError !== true && !axios.isCancel(error) && !isInertia && isMutation && !leavingPage && isGloballyShown(status)) {
			useErrorHandler().showError(error);
		}
		return Promise.reject(error);
	}
);
