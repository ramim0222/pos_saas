import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { setLanguage } from './lib/i18n';
import { setLocale } from './lib/locale';
import { reportClientErrors } from './lib/errors';
import { registerServiceWorker } from './lib/pwa';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Signing out wipes the customers the till kept for offline use (lib/customerCache).
if (typeof window !== 'undefined') {
    router.on('before', (event) => {
        const visit = event.detail.visit;
        if (visit.method === 'post' && new URL(visit.url, window.location.origin).pathname.endsWith('/logout')) {
            import('./lib/customerCache').then((m) => m.forgetCustomers());
        }
    });
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        // Set the store's currency before each page renders (lib/locale.js).
        const app = (
            <App {...props}>
                {({ Component, props: pageProps, key }) => {
                    setLocale(pageProps.locale);
                    setLanguage(pageProps.language);
                    return <Component key={key} {...pageProps} />;
                }}
            </App>
        );

        if (import.meta.env.SSR) {
            hydrateRoot(el, app);
            return;
        }

        createRoot(el).render(app);
    },
    progress: {
        color: '#4B5563',
    },
});

registerServiceWorker();
reportClientErrors();
