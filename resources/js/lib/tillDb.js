/**
 * The till's database on this device (IndexedDB): the catalogue
 * (lib/tillCatalog), sales made offline and not yet sent (lib/offlineSales),
 * and the customers the till has looked up, for offline loyalty points.
 *
 * Resolves to null where IndexedDB can't be used (some private windows);
 * callers then fall back to memory or localStorage.
 */
const DB_NAME = "dokan-till";
const DB_VERSION = 2;

let dbPromise = null;

export function openTillDb() {
    if (typeof indexedDB === "undefined") return Promise.resolve(null);
    dbPromise ??= new Promise((resolve) => {
        let request;
        try {
            request = indexedDB.open(DB_NAME, DB_VERSION);
        } catch {
            resolve(null);
            return;
        }
        request.onupgradeneeded = (event) => {
            const db = request.result;
            if (event.oldVersion < 1) {
                const products = db.createObjectStore("products", { keyPath: "key" });
                products.createIndex("catalog", "catalog");
                db.createObjectStore("meta", { keyPath: "catalog" });
            }
            if (event.oldVersion < 2) {
                db.createObjectStore("sales", { keyPath: "client_ref" });
                const customers = db.createObjectStore("customers", { keyPath: "key" });
                customers.createIndex("store", "store_id");
            }
        };
        request.onsuccess = () => {
            const db = request.result;
            // A newer version of the app opened in another tab: let it upgrade.
            db.onversionchange = () => db.close();
            resolve(db);
        };
        // Private mode or storage blocked. (A blocked upgrade just waits: the
        // other tabs close their copy on versionchange.)
        request.onerror = () => resolve(null);
    });
    return dbPromise;
}

export const txDone = (tx) =>
    new Promise((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error ?? new Error("Transaction aborted"));
    });

export const reqResult = (request) =>
    new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });

/** Ask the browser not to clear the till's data when the disk runs short. Asked once per page. */
let persistAsked = false;
export function keepStorage() {
    if (persistAsked || typeof navigator === "undefined" || !navigator.storage?.persist) return;
    persistAsked = true;
    navigator.storage
        .persisted()
        .then((already) => already || navigator.storage.persist())
        .catch(() => {});
}
