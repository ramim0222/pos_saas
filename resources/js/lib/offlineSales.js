import { useEffect, useState, useSyncExternalStore } from "react";
import axios from "axios";

/**
 * Sales the till rang up without a connection. They live in this browser's
 * localStorage until the server has them, so closing the tab or losing power
 * doesn't lose a sale. Each one is sent once the connection is back, in the
 * order it was made, through /admin/pos/sync, which treats the same sale sent
 * twice as one.
 *
 * A sale stays here with status "problem" if the server refuses it (points
 * already spent, totals that don't add up); the cashier then retries it or
 * removes it and rings it up again.
 */
const KEY = "dokan.offlineSales.v1";
const listeners = new Set();
let cache = null;

function read() {
    if (cache) return cache;
    try {
        cache = JSON.parse(window.localStorage.getItem(KEY) || "[]");
    } catch {
        cache = [];
    }
    return cache;
}

function write(list) {
    cache = list;
    window.localStorage.setItem(KEY, JSON.stringify(list));
    listeners.forEach((fn) => fn());
}

// Another tab of the till changed the queue.
if (typeof window !== "undefined") {
    window.addEventListener("storage", (e) => {
        if (e.key === KEY) {
            cache = null;
            listeners.forEach((fn) => fn());
        }
    });
}

const subscribe = (fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
};

export const allOffline = () => read();

/** The queue for this person, newest last. Re-renders when it changes. */
export function useOfflineSales(userId) {
    const list = useSyncExternalStore(subscribe, read, () => []);
    return list.filter((s) => s.user_id === userId);
}

export function queueSale(sale) {
    write([...read(), { ...sale, status: "pending", error: null }]);
}

export function removeSale(clientRef) {
    write(read().filter((s) => s.client_ref !== clientRef));
}

export function retrySale(clientRef) {
    write(read().map((s) => (s.client_ref === clientRef ? { ...s, status: "pending", error: null } : s)));
}

function update(clientRef, patch) {
    write(read().map((s) => (s.client_ref === clientRef ? { ...s, ...patch } : s)));
}

/** True when a request failed for lack of a connection, not because the server said no. */
export const isNetworkError = (error) => Boolean(error) && !error.response;

let syncing = null;

/**
 * Send this person's waiting sales, oldest first. Stops at the first sign of
 * no connection or an expired sign-in, leaving the rest for next time.
 *
 * @returns {Promise<{sent: Array, problems: number, offline: boolean, signedOut: boolean}>}
 */
export function syncOfflineSales(userId) {
    if (syncing) return syncing;
    syncing = (async () => {
        const result = { sent: [], problems: 0, offline: false, signedOut: false };
        for (const sale of read().filter((s) => s.user_id === userId && s.status === "pending")) {
            try {
                const { data } = await axios.post(route("admin.pos.sync"), sale.payload);
                removeSale(sale.client_ref);
                result.sent.push({ ...data.sale, local_number: sale.local_number, issues: data.issues ?? [] });
            } catch (error) {
                if (isNetworkError(error)) {
                    result.offline = true;
                    break;
                }
                const status = error.response.status;
                if (status === 401 || status === 419) {
                    result.signedOut = true;
                    break;
                }
                const errors = error.response.data?.errors;
                const message = errors ? Object.values(errors).flat()[0] : (error.response.data?.message ?? "The server refused this sale.");
                update(sale.client_ref, { status: "problem", error: message });
                result.problems++;
            }
        }
        return result;
    })().finally(() => {
        syncing = null;
    });
    return syncing;
}

/**
 * Whether the server can be reached. The browser's own online flag only
 * knows about the local network, so a failed request also counts as offline,
 * and while offline the till checks /up every 15 seconds.
 */
let online = typeof navigator === "undefined" ? true : navigator.onLine;
const onlineListeners = new Set();
const setOnline = (value) => {
    if (online === value) return;
    online = value;
    onlineListeners.forEach((fn) => fn(value));
};
export const markOffline = () => setOnline(false);
export const markOnline = () => setOnline(true);
export const isOnline = () => online;

export function useOnline() {
    const [value, setValue] = useState(online);
    useEffect(() => {
        onlineListeners.add(setValue);
        const up = () => probe();
        const down = () => setOnline(false);
        window.addEventListener("online", up);
        window.addEventListener("offline", down);
        const timer = window.setInterval(() => {
            if (!online) probe();
        }, 15000);
        return () => {
            onlineListeners.delete(setValue);
            window.removeEventListener("online", up);
            window.removeEventListener("offline", down);
            window.clearInterval(timer);
        };
    }, []);
    return value;
}

async function probe() {
    try {
        const response = await fetch(`/up?t=${Date.now()}`, { cache: "no-store" });
        setOnline(response.ok);
    } catch {
        setOnline(false);
    }
}
