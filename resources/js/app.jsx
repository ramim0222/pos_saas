import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { useEffect, useState } from 'react';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { isLoaded, languagesFor, loadLanguage, setLanguage } from './lib/i18n';
import { setLocale } from './lib/locale';
import { reportClientErrors } from './lib/errors';
import { registerServiceWorker } from './lib/pwa';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Draws the page again once a language it needs has downloaded (lib/i18n.js).
// Until then it shows in English, which only happens for a moment after
// switching language or opening a receipt in the other language.
function Localized({ codes, render }) {
    const [, redraw] = useState(0);
    const missing = codes.filter((code) => !isLoaded(code)).join();
    useEffect(() => {
        if (missing) Promise.all(missing.split(',').map(loadLanguage)).then(() => redraw((n) => n + 1));
    }, [missing]);
    return render();
}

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
                    return <Localized codes={languagesFor(pageProps)} render={() => <Component key={key} {...pageProps} />} />;
                }}
            </App>
        );

        // The first page's words are fetched before it is drawn, so the server's
        // Bangla HTML hydrates without a flash of English.
        Promise.all(languagesFor(props.initialPage.props).map(loadLanguage)).finally(() => {
            if (import.meta.env.SSR) {
                hydrateRoot(el, app);
                return;
            }

            createRoot(el).render(app);
        });
    },
    progress: {
        color: '#4B5563',
    },
});

registerServiceWorker();
reportClientErrors();
