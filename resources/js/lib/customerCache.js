/**
 * Customers the till has looked up, kept on this device so a customer can be
 * picked offline and use their points against the balance last seen (Phase
 * 11). Only customers already shown at this till are kept, at most
 * MAX_KEPT per store, and the copy is wiped when anyone signs out.
 */
import { openTillDb, reqResult, txDone } from "@/lib/tillDb";

const MAX_KEPT = 2000;

export async function rememberCustomers(storeId, customers) {
    if (!storeId || !customers?.length) return;
    const db = await openTillDb();
    if (!db) return;
    try {
        const tx = db.transaction("customers", "readwrite");
        const store = tx.objectStore("customers");
        const seenAt = Date.now();
        customers.forEach((c) => store.put({ key: `${storeId}:${c.id}`, store_id: storeId, seen_at: seenAt, customer: c }));
        await txDone(tx);
        trim(db, storeId);
    } catch {
        // A full disk only means fewer customers offline.
    }
}

async function trim(db, storeId) {
    const rows = await reqResult(db.transaction("customers").objectStore("customers").index("store").getAll(storeId));
    if (rows.length <= MAX_KEPT) return;
    const tx = db.transaction("customers", "readwrite");
    rows.sort((a, b) => b.seen_at - a.seen_at)
        .slice(MAX_KEPT)
        .forEach((r) => tx.objectStore("customers").delete(r.key));
    await txDone(tx);
}

/** Search the kept customers by name or phone, like the server does. */
export async function searchKeptCustomers(storeId, term) {
    const db = await openTillDb();
    if (!db || !storeId) return [];
    try {
        const rows = await reqResult(db.transaction("customers").objectStore("customers").index("store").getAll(storeId));
        const q = term.trim().toLowerCase();
        return rows
            .map((r) => r.customer)
            .filter((c) => !q || c.name.toLowerCase().includes(q) || (c.phone ?? "").toLowerCase().includes(q))
            .sort((a, b) => a.name.localeCompare(b.name))
            .slice(0, 20);
    } catch {
        return [];
    }
}

/** Signing out: customers' names, phones and balances don't stay behind. */
export async function forgetCustomers() {
    const db = await openTillDb();
    if (!db) return;
    try {
        const tx = db.transaction("customers", "readwrite");
        tx.objectStore("customers").clear();
        await txDone(tx);
    } catch {
        // Nothing kept, or nothing to do.
    }
}
