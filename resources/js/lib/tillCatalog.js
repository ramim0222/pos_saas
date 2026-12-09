/**
 * The till's products, kept on the device in IndexedDB so the till opens
 * instantly (and offline) however big the catalogue is. The first visit
 * downloads everything; after that only what changed since the last copy
 * (GET /admin/pos/catalog?since=…, see app/Support/TillCatalog.php).
 *
 * One copy per store and branch. Rows are stored one per product, so a
 * change after a sale rewrites a handful of rows, not the whole catalogue.
 * Without IndexedDB (some private windows) the till still works, it just
 * downloads everything each time.
 */
import axios from "axios";
import { useCallback, useEffect, useRef, useState } from "react";

const DB_NAME = "dokan-till";
const DB_VERSION = 1;

let dbPromise = null;

function openDb() {
    if (typeof indexedDB === "undefined") return Promise.resolve(null);
    dbPromise ??= new Promise((resolve) => {
        const request = indexedDB.open(DB_NAME, DB_VERSION);
        request.onupgradeneeded = () => {
            const db = request.result;
            const products = db.createObjectStore("products", { keyPath: "key" });
            products.createIndex("catalog", "catalog");
            db.createObjectStore("meta", { keyPath: "catalog" });
        };
        request.onsuccess = () => resolve(request.result);
        // Private mode or storage blocked: run from memory.
        request.onerror = () => resolve(null);
        request.onblocked = () => resolve(null);
    });
    return dbPromise;
}

const done = (tx) =>
    new Promise((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error);
    });

const result = (request) =>
    new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });

async function readCopy(catalog) {
    const db = await openDb();
    if (!db) return null;
    try {
        const tx = db.transaction(["products", "meta"], "readonly");
        const [meta, rows] = await Promise.all([
            result(tx.objectStore("meta").get(catalog)),
            result(tx.objectStore("products").index("catalog").getAll(catalog)),
        ]);
        return meta ? { cursor: meta.cursor, products: rows.map((r) => r.product) } : null;
    } catch {
        return null;
    }
}

async function writeCopy(catalog, feed) {
    const db = await openDb();
    if (!db) return;
    try {
        const tx = db.transaction(["products", "meta"], "readwrite");
        const store = tx.objectStore("products");
        if (feed.full) {
            const keys = await result(store.index("catalog").getAllKeys(catalog));
            keys.forEach((key) => store.delete(key));
        }
        feed.removed.forEach((id) => store.delete(`${catalog}:${id}`));
        feed.products.forEach((product) => store.put({ key: `${catalog}:${product.id}`, catalog, product }));
        tx.objectStore("meta").put({ catalog, cursor: feed.cursor, saved_at: Date.now() });
        await done(tx);
    } catch {
        // A full disk or a closed database only costs a fuller download next time.
    }
}

/** Everything the till searches on, lower-cased once rather than on every keystroke. */
function prepare(product) {
    const words = [product.name, product.sku, product.barcode, ...product.variants.flatMap((v) => [v.name, v.sku])];
    return { ...product, search: words.filter(Boolean).join("\n").toLowerCase() };
}

const byName = (a, b) => {
    const x = a.name.toLowerCase();
    const y = b.name.toLowerCase();
    return x < y ? -1 : x > y ? 1 : a.id - b.id;
};

function merge(current, feed) {
    if (feed.full) return feed.products.map(prepare);
    if (!feed.products.length && !feed.removed.length) return current;
    const map = new Map(current.map((p) => [p.id, p]));
    feed.removed.forEach((id) => map.delete(id));
    feed.products.forEach((p) => map.set(p.id, prepare(p)));
    return [...map.values()].sort(byName);
}

/**
 * The catalogue for this store and branch: null until the device copy (or the
 * first download) is ready. refresh() asks the server for what changed.
 */
export function useTillCatalog({ storeId, branchId, online }) {
    const catalog = `${storeId}:${branchId}`;
    const [products, setProducts] = useState(null);
    const [error, setError] = useState(false);
    const state = useRef({ catalog, cursor: null, products: [], busy: null, fetchedAt: 0 });
    const ready = products !== null;

    /** Ask for what changed. Skipped if asked moments ago, unless after a sale (force). */
    const refresh = useCallback(async (force = false) => {
        const s = state.current;
        if (s.busy) return s.busy;
        if (!force && Date.now() - s.fetchedAt < 5000) return;
        s.fetchedAt = Date.now();
        s.busy = (async () => {
            try {
                const { data } = await axios.get(route("admin.pos.catalog"), { params: { since: s.cursor ?? undefined, branch: branchId } });
                // The shift moved to another branch meanwhile: this copy is stale.
                if (state.current.catalog !== catalog || data.branch_id !== branchId) return;
                s.products = merge(s.products, data);
                s.cursor = data.cursor;
                setProducts(s.products);
                setError(false);
                await writeCopy(catalog, data);
            } catch {
                setError(true);
                // Offline with no copy yet: show an empty till rather than a spinner forever.
                if (!s.products.length) setProducts((p) => p ?? []);
            } finally {
                s.busy = null;
            }
        })();
        return s.busy;
    }, [catalog, branchId]);

    useEffect(() => {
        let cancelled = false;
        state.current = { catalog, cursor: null, products: [], busy: null, fetchedAt: 0 };
        setProducts(null);
        (async () => {
            const copy = await readCopy(catalog);
            if (cancelled) return;
            if (copy) {
                state.current.cursor = copy.cursor;
                state.current.products = copy.products.map(prepare).sort(byName);
                setProducts(state.current.products);
            }
            if (navigator.onLine !== false) {
                await refresh(true);
            } else if (!copy) {
                setProducts([]);
            }
        })();
        return () => {
            cancelled = true;
        };
    }, [catalog, refresh]);

    // Stock moves at other tills too: catch up when the connection returns and every minute.
    useEffect(() => {
        if (!online || !ready) return;
        refresh();
        const timer = window.setInterval(refresh, 60000);
        return () => window.clearInterval(timer);
    }, [online, ready, refresh]);

    return { products, refresh, error };
}
