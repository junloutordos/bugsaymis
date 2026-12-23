import '../css/app.css';
import './bootstrap';
import './Composables/usePwaInstall'; // early: catches the browser's one-time install event
import '@fontsource/inter/index.css'


import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h, Fragment } from 'vue';
import { vStackTable } from '@/Utils/stackTable';
import { vTip } from '@/Utils/tooltip';
import { syncTheme, watchDevice } from '@/Utils/theme.mjs';
import Swal from 'sweetalert2';
import { installPlainDialogs } from '@/Utils/plainDialogs';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import PaginationControl from './Components/PaginationControl.vue';

installPlainDialogs(Swal);

const appName = import.meta.env.VITE_APP_NAME || 'Atlas';
const appUrl   = import.meta.env.VITE_APP_URL;

// If the page loaded on the wrong origin (e.g. 8443 instead of 8080),
// redirect to the correct URL immediately before mounting anything.
if (appUrl && window.location.origin !== appUrl) {
    window.location.replace(appUrl + window.location.pathname + window.location.search + window.location.hash);
}

import { router, usePage } from '@inertiajs/vue3';
import { sessionExpired } from './Composables/useSession';
import { useErrorHandler } from './Composables/useErrorHandler';
import { useActivityRecorder } from './Composables/useActivityRecorder';
import ErrorPanel from './Components/Errors/ErrorPanel.vue';
import ConnectionBanner from './Components/Layout/ConnectionBanner.vue';
import HelpHost from './Components/Help/HelpHost.vue';
import ReportDrawer from './Components/Support/ReportDrawer.vue';
import { installNavigationLoading } from './Composables/navigationLoading';

const { showError } = useErrorHandler();
const activity = useActivityRecorder();
activity.start();

// Server-flashed payload (failed Inertia mutations). The flash is consumed server-side, so it shows once.
router.on('success', (event) => {
    const payload = event.detail.page.props.flash?.error_payload;
    if (payload) showError(payload);
});

// Inertia errors. A server failure on a mutation arrives as a flashed payload plus an `_error`
// bag entry (so onError runs, never onSuccess); otherwise it is a plain validation failure.
router.on('error', (event) => {
    const errors = event.detail.errors ?? {};
    const flashed = usePage().props.flash?.error_payload;
    if (flashed) showError(flashed);
    else if (errors._error) showError({ response: { status: 500, data: { message: errors._error } } });
    else showError({ errors });
});

// 419 = CSRF/session expired; 405 = stale POST URL reloaded as GET after a 419 reload.
// Both mean the session is no longer valid — show the expired overlay instead of
// letting Inertia render the raw error body or doing a blind window.location.reload()
// (which resubmits the last POST and produces the 405 in the first place).
router.on('invalid', (event) => {
    const status = event.detail.response.status;
    if (status === 419 || status === 405) {
        event.preventDefault();
        sessionExpired.value = true;
        return;
    }
    // A 403 that is not an Inertia response did not come from Laravel (its own 403s render the error screen):
    // nginx or the Cloudflare WAF refused the request before it reached the app, e.g. a multipart upload.
    // Say so, instead of letting Inertia dump a bare "Forbidden" page into a modal.
    if (status === 403) {
        event.preventDefault();
        showError({ response: { status: 403, data: { message: 'Your request was blocked before it reached the server. If you were attaching a file, try again without it and tell MIS so we can fix it.' } } });
    }
});

// Guests are served a trimmed Ziggy route map (config/ziggy.php). Inertia signs the user in
// without a full page load, so reload once to pick up the full map.
let startedAsGuest = false;
router.on('success', (event) => {
    if (startedAsGuest && event.detail.page.props.auth?.user) window.location.reload();
});

// Night mode: re-check on every page, when the device switches theme and around printing.
router.on('navigate', (event) => syncTheme(event.detail.page));
watchDevice();

// Once, outside the layouts: see Composables/navigationLoading.js
installNavigationLoading(router);

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        startedAsGuest = !props.initialPage.props.auth?.user;
        syncTheme(props.initialPage);
        const vueApp = createApp({ render: () => h(Fragment, null, [h(App, props), h(ErrorPanel), h(ConnectionBanner), h(HelpHost), h(ReportDrawer)]) });

        vueApp.component('PaginationControl', PaginationControl);
        vueApp.directive('stack-table', vStackTable);
        vueApp.directive('tip', vTip);

        // Keep Vue's default behaviour (log it) and remember it for any bug report the user files next.
        vueApp.config.errorHandler = (err) => { activity.recordVueError(err); console.error(err); };

        return vueApp
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#0088F0',
    },
});
