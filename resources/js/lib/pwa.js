/**
 * The service worker (public/sw.js) that lets the till open offline. Only in
 * production builds: in development Vite serves files that change all the time.
 */
const supported = () => typeof window !== "undefined" && "serviceWorker" in navigator && window.isSecureContext && import.meta.env.PROD;

export function registerServiceWorker() {
    if (!supported()) return;
    window.addEventListener("load", () => {
        navigator.serviceWorker
            .register("/sw.js")
            .then(() => navigator.serviceWorker.ready)
            // Fetch this build's files while we're online, so every page works offline.
            .then((reg) => reg.active?.postMessage("precache"))
            .catch(() => {});
    });
}

/** Keep a copy of the till page for opening it offline. */
export function cacheTill() {
    if (!supported()) return;
    navigator.serviceWorker.ready.then((reg) => reg.active?.postMessage("cache-till")).catch(() => {});
}
