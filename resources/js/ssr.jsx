import { createInertiaApp } from '@inertiajs/react';
import createServer from '@inertiajs/react/server';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import ReactDOMServer from 'react-dom/server';
import { route } from '../../vendor/tightenco/ziggy';
import { loadLanguage, setLanguage } from './lib/i18n';
import { setLocale } from './lib/locale';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// The server renders every language, so it loads them all up front.
const ready = loadLanguage('bn');

createServer(async (page) => {
    await ready;

    return createInertiaApp({
        page,
        render: ReactDOMServer.renderToString,
        title: (title) => `${title} - ${appName}`,
        resolve: (name) =>
            resolvePageComponent(
                `./Pages/${name}.jsx`,
                import.meta.glob('./Pages/**/*.jsx'),
            ),
        setup: ({ App, props }) => {
            global.route = (name, params, absolute) =>
                route(name, params, absolute, {
                    ...page.props.ziggy,
                    location: new URL(page.props.ziggy.location),
                });

            return (
                <App {...props}>
                    {({ Component, props: pageProps, key }) => {
                        setLocale(pageProps.locale);
                        setLanguage(pageProps.language);
                        return <Component key={key} {...pageProps} />;
                    }}
                </App>
            );
        },
    });
});
