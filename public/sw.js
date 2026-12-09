/*
 * Dokan service worker: lets the till open and sell without internet.
 *
 * - Built assets (/build/*) are cached when installed and on each visit, so
 *   every page's code is on the device. Their names change with each build.
 * - The till page (/admin/pos) is fetched from the network first and the copy
 *   kept, so it can open offline. Its products are kept separately, in
 *   IndexedDB (resources/js/lib/tillCatalog.js). No other page is stored:
 *   they may hold reports or customer data.
 * - Offline, other store pages fall back to the till, and anything else to
 *   /offline.html.
 * - Signing out deletes the stored till page.
 *
 * Sales made offline are kept by the page itself (localStorage) and sent to
 * /admin/pos/sync when the connection is back; this file never touches them.
 */

const ASSETS = "dokan-assets-v1";
const PAGES = "dokan-pages-v1";
const TILL = "/admin/pos";
const SHELL = ["/offline.html", "/manifest.webmanifest", "/icons/icon-192.png", "/icons/icon-512.png"];

self.addEventListener("install", (event) => {
    event.waitUntil(
        (async () => {
            const cache = await caches.open(ASSETS);
            await cache.addAll(SHELL);
            await precacheBuild();
            await self.skipWaiting();
        })(),
    );
});

self.addEventListener("activate", (event) => {
    event.waitUntil(
        (async () => {
            const keep = [ASSETS, PAGES];
            for (const key of await caches.keys()) {
                if (!keep.includes(key)) await caches.delete(key);
            }
            await self.clients.claim();
        })(),
    );
});

// A page asks after each load, so a new deploy's files are fetched while online.
self.addEventListener("message", (event) => {
    if (event.data === "precache") event.waitUntil(precacheBuild());
    if (event.data === "forget-pages") event.waitUntil(caches.delete(PAGES));
    // The till was opened inside the app (not a full page load): store a copy of it too.
    if (event.data === "cache-till") event.waitUntil(storeTill());
});

async function storeTill() {
    try {
        const response = await fetch(TILL, { credentials: "same-origin", headers: { Accept: "text/html" } });
        if (response.ok && !response.redirected) await (await caches.open(PAGES)).put(TILL, response);
    } catch {
        // Offline: keep the copy we have.
    }
}

/** Cache every file in the Vite manifest that isn't cached yet, and drop old builds. */
async function precacheBuild() {
    let manifest;
    try {
        const response = await fetch("/build/manifest.json", { cache: "no-store" });
        if (!response.ok) return;
        manifest = await response.json();
    } catch {
        return;
    }

    const files = new Set();
    for (const entry of Object.values(manifest)) {
        files.add(`/build/${entry.file}`);
        (entry.css ?? []).forEach((f) => files.add(`/build/${f}`));
        (entry.assets ?? []).forEach((f) => files.add(`/build/${f}`));
    }

    const cache = await caches.open(ASSETS);
    for (const request of await cache.keys()) {
        const path = new URL(request.url).pathname;
        if (path.startsWith("/build/") && !files.has(path)) await cache.delete(request);
    }
    for (const file of files) {
        if (!(await cache.match(file))) {
            try {
                await cache.add(file);
            } catch {
                // One missing file shouldn't stop the rest; it's fetched again next time.
            }
        }
    }
}

self.addEventListener("fetch", (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Signing out: forget the stored till page (it shows the last user's shift).
    if (request.method === "POST" && url.pathname === "/logout") {
        event.waitUntil(caches.delete(PAGES));
        return;
    }
    if (request.method !== "GET") return;

    if (url.pathname.startsWith("/build/") || SHELL.includes(url.pathname)) {
        event.respondWith(cacheFirst(request));
        return;
    }

    if (request.mode === "navigate") {
        event.respondWith(navigate(request, url));
    }
});

async function cacheFirst(request) {
    const cached = await caches.match(request);
    if (cached) return cached;
    const response = await fetch(request);
    if (response.ok) (await caches.open(ASSETS)).put(request, response.clone());
    return response;
}

async function navigate(request, url) {
    const isTill = url.pathname === TILL;
    try {
        const response = await fetch(request);
        // Keep the till only when it really is the till (not a redirect to sign in).
        if (isTill && response.ok && !response.redirected) {
            (await caches.open(PAGES)).put(TILL, response.clone());
        }
        return response;
    } catch {
        const till = await (await caches.open(PAGES)).match(TILL);
        if (till && (isTill || url.pathname.startsWith("/admin"))) return till;
        return (await caches.match("/offline.html")) ?? Response.error();
    }
}
