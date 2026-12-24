import '@/polyfills';
import { createApp, h } from 'vue';
import * as Sentry from '@sentry/vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { installBasePath } from '@/lib/basePath';
import { initializeFlashToast } from '@/lib/flashToast';
import { needsFullLoad, pageTitle } from '@/lib/guestPage';

// Must run before the first request so every path gets the folder prefix when served from a folder.
installBasePath();

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Inertia gives the title callback only the title. The layout callback runs first for every page, so it
// remembers which page the title belongs to.
let titleComponent = '';
let currentComponent = '';

router.on('navigate', (event) => {
    const next = event.detail.page.component;

    if (currentComponent && needsFullLoad(currentComponent, next)) {
        window.location.reload();
    }

    currentComponent = next;
});

createInertiaApp({
    title: (title) => pageTitle(title, titleComponent, appName),
    layout: (name) => {
        titleComponent = name;

        switch (true) {
            case name === 'Welcome':
            case name === 'Error':
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            case name.startsWith('ClientPayment/'):
            case name.startsWith('theme-preview/'):
                return null;  // Each ClientPayment page imports PaymentLayout directly and passes brand props
            default:
                return AppLayout;
        }
    },
    progress: {
        color: '#FF6700',
    },
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) }).use(plugin);

        if (import.meta.env.VITE_SENTRY_DSN) {
            Sentry.init({
                app,
                dsn: import.meta.env.VITE_SENTRY_DSN as string,
                environment: import.meta.env.MODE,
                integrations: [
                    Sentry.browserTracingIntegration(),
                    Sentry.replayIntegration({ maskAllText: false, blockAllMedia: false }),
                ],
                tracesSampleRate: 0.2,
                replaysSessionSampleRate: 0.1,
                replaysOnErrorSampleRate: 1.0,
                sendDefaultPii: false,
            });
        }

        app.mount(el!);
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();
