import axios from "axios";

/**
 * Sends errors from the browser to the server log (POST /client-errors), so
 * a page that breaks for a shop is noticed without them having to report it.
 * Production builds only; at most five different errors per page load, and
 * only errors from our own scripts (not browser extensions).
 */
export function reportClientErrors() {
    if (!import.meta.env.PROD || typeof window === "undefined") return;

    const sent = new Set();
    const send = (message, details = {}) => {
        if (!message || sent.size >= 5 || sent.has(message)) return;
        if (details.source && !details.source.startsWith(window.location.origin)) return;
        // Harmless browser noise.
        if (/ResizeObserver loop|Script error\.?$/i.test(message)) return;
        sent.add(message);
        axios
            .post("/client-errors", { message: String(message).slice(0, 500), page: window.location.pathname, ...details })
            .catch(() => {});
    };

    window.addEventListener("error", (event) => {
        send(event.message, {
            source: event.filename || null,
            line: event.lineno || null,
            column: event.colno || null,
            stack: event.error?.stack?.slice(0, 3000) ?? null,
        });
    });

    window.addEventListener("unhandledrejection", (event) => {
        const reason = event.reason;
        // A request that failed is handled where it was made (and is expected offline).
        if (reason?.isAxiosError || reason?.name === "AxiosError") return;
        send(reason?.message ?? String(reason), { stack: reason?.stack?.slice(0, 3000) ?? null });
    });
}
