import { useEffect, useMemo, useState, useSyncExternalStore } from "react";
import axios from "axios";

import { openTillDb, reqResult, txDone } from "@/lib/tillDb";

/**
 * Sales the till rang up without a connection. They are kept on this device
 * (IndexedDB, see lib/tillDb) until the server has them, so closing the tab
 * or losing power doesn't lose a sale. Each one is sent once the connection
 * is back, in the order it was made, through /admin/pos/sync, which treats
 * the same sale sent twice as one.
 *
 * A sale stays here with status "problem" if the server refuses it (a total
 * that doesn't add up, a shift that isn't the cashier's); the cashier then
 * retries it or removes it and rings it up again.
 *
 * Before Phase 11 the queue lived in localStorage. Anything still there is
 * moved over on load, and localStorage stays the fallback when IndexedDB
 * can't be used or a write to it fails, so a sale is never only in memory.
 */
const KEY = "dokan.offlineSales.v1";
const EMPTY = [];
const listeners = new Set();
let cache = EMPTY;
let loaded = null;
let mode = "idb"; // or "local" when IndexedDB can't be used
let seq = 0;

const channel = typeof BroadcastChannel !== "undefined" ? new BroadcastChannel("dokan-offline-sales") : null;
const notify = () => listeners.forEach((fn) => fn());
const bySeq = (a, b) => (a.seq ?? 0) - (b.seq ?? 0);

function readLocal() {
    try {
        return JSON.parse(window.localStorage.getItem(KEY) || "[]");
    } catch {
        return [];
    }
}

function writeLocal(list) {
    try {
        if (list.length) window.localStorage.setItem(KEY, JSON.stringify(list));
        else window.localStorage.removeItem(KEY);
        return true;
    } catch {
        return false;
    }
}

async function loadAll() {
    const db = await openTillDb();
    const local = readLocal().map((s, i) => ({ seq: i + 1, ...s }));
    if (!db) {
        mode = "local";
        return local;
    }
    try {
        // Move what localStorage holds (older versions, or a failed write) into IndexedDB.
        if (local.length) {
            const tx = db.transaction("sales", "readwrite");
            const store = tx.objectStore("sales");
            const existing = new Set(await reqResult(store.getAllKeys()));
            local.filter((s) => !existing.has(s.client_ref)).forEach((s) => store.put(s));
            await txDone(tx);
            writeLocal([]);
        }
        mode = "idb";
        const rows = await reqResult(db.transaction("sales").objectStore("sales").getAll());
        return rows.sort(bySeq);
    } catch {
        mode = "local";
        return local;
    }
}

function load() {
    loaded ??= loadAll().then((list) => {
        cache = list;
        seq = list.reduce((max, s) => Math.max(max, s.seq ?? 0), 0);
        notify();
    });
    return loaded;
}

/** Read again after another tab changed the queue. */
function reload() {
    loaded = null;
    return load();
}

if (typeof window !== "undefined") {
    load();
    channel?.addEventListener("message", () => reload());
    window.addEventListener("storage", (e) => {
        if (e.key === KEY) reload();
    });
}

/** Save one sale (or delete it when sale is null). Falls back to localStorage if IndexedDB fails. */
async function persist(clientRef, sale) {
    if (mode === "idb") {
        try {
            const db = await openTillDb();
            const tx = db.transaction("sales", "readwrite");
            if (sale) tx.objectStore("sales").put(sale);
            else tx.objectStore("sales").delete(clientRef);
            await txDone(tx);
            channel?.postMessage("changed");
            return;
        } catch {
            // Fall through: keep the whole queue in localStorage until the next load moves it back.
            mode = "local";
        }
    }
    if (!writeLocal(cache)) throw new Error("This device has no room left to keep the sale.");
    channel?.postMessage("changed");
}

function set(list) {
    cache = list;
    notify();
}

const subscribe = (fn) => {
    listeners.add(fn);
    return () => listeners.delete(fn);
};
const read = () => cache;

/** Resolves once the queue has been read from the device. */
export const offlineSalesReady = () => load();

export const allOffline = () => read();

/** The queue for this person (or everyone on the device), oldest first. Re-renders when it changes. */
export function useOfflineSales(userId, { everyone = false } = {}) {
    const list = useSyncExternalStore(subscribe, read, () => EMPTY);
    return useMemo(() => (everyone ? list : list.filter((s) => s.user_id === userId)), [list, userId, everyone]);
}

/** Keep a sale on the device. Resolves once it is safely stored. */
export async function queueSale(sale) {
    await load();
    seq += 1;
    const entry = { ...sale, seq, status: "pending", error: null };
    set([...cache, entry]);
    await persist(entry.client_ref, entry);
}

export async function removeSale(clientRef) {
    await load();
    set(cache.filter((s) => s.client_ref !== clientRef));
    await persist(clientRef, null);
}

function update(clientRef, patch) {
    const sale = cache.find((s) => s.client_ref === clientRef);
    if (!sale) return Promise.resolve();
    const next = { ...sale, ...patch };
    set(cache.map((s) => (s.client_ref === clientRef ? next : s)));
    return persist(clientRef, next);
}

export const retrySale = (clientRef) => update(clientRef, { status: "pending", error: null });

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
        await load();
        const result = { sent: [], problems: 0, offline: false, signedOut: false };
        for (const sale of read().filter((s) => s.user_id === userId && s.status === "pending")) {
            try {
                const { data } = await axios.post(route("admin.pos.sync"), sale.payload);
                await removeSale(sale.client_ref);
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
                await update(sale.client_ref, { status: "problem", error: message });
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

/* ---------- Telling the server what this device holds ---------- */

const DEVICE_KEY = "dokan.deviceId";

/** A random id for this browser, kept across sign-ins. */
export function deviceId() {
    try {
        let id = window.localStorage.getItem(DEVICE_KEY);
        if (!id) {
            id = window.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
            window.localStorage.setItem(DEVICE_KEY, id);
        }
        return id;
    } catch {
        return null;
    }
}

/** "Chrome on Windows", so owners can tell their tills apart. */
export function deviceLabel() {
    const ua = navigator.userAgent;
    const browser = /Edg\//.test(ua) ? "Edge" : /OPR\//.test(ua) ? "Opera" : /Firefox\//.test(ua) ? "Firefox" : /Chrome\//.test(ua) ? "Chrome" : /Safari\//.test(ua) ? "Safari" : "Browser";
    const system = /Android/.test(ua) ? "Android" : /iPhone|iPad/.test(ua) ? "iOS" : /Windows/.test(ua) ? "Windows" : /Mac OS X/.test(ua) ? "Mac" : /Linux/.test(ua) ? "Linux" : "";
    return system ? `${browser} on ${system}` : browser;
}

/**
 * Report every offline sale on this device (whoever rang it up): how many
 * are waiting, how many were refused, their total and the oldest. Quietly
 * gives up without a connection; the next report catches up.
 */
export async function reportDevice(branchId) {
    await load();
    const id = deviceId();
    if (!id) return;
    const waiting = cache.filter((s) => s.status === "pending");
    const times = cache.map((s) => s.sold_at).filter(Boolean).sort();
    try {
        await axios.post(route("admin.pos.device"), {
            device_id: id,
            label: deviceLabel(),
            branch_id: branchId ?? null,
            waiting: waiting.length,
            problems: cache.length - waiting.length,
            waiting_total: Math.round(cache.reduce((sum, s) => sum + Number(s.total || 0), 0) * 100) / 100,
            oldest_waiting_at: times[0] ?? null,
        });
    } catch {
        // Offline or signed out: nothing to do until next time.
    }
}
