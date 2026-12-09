import { useEffect, useState } from "react";
import axios from "axios";
import { Search, UserPlus, Wallet } from "lucide-react";

import PosDialog, { errorMessage, fieldClass, ghostButton, labelClass, primaryButton } from "@/Components/Pos/PosDialog";
import { rememberCustomers, searchKeptCustomers } from "@/lib/customerCache";
import { t } from "@/lib/i18n";
import { isNetworkError, isOnline } from "@/lib/offlineSales";
import { formatMoney, METHOD_LABELS } from "@/lib/money";

/** Find or add the customer for this sale, and take payments against what they owe. */
export default function CustomerDialog({ current, symbol, canAdd, storeId, offline = false, onSelect, onUpdated, onClose }) {
    const [term, setTerm] = useState("");
    const [results, setResults] = useState([]);
    const [loading, setLoading] = useState(false);
    const [adding, setAdding] = useState(false);
    const [draft, setDraft] = useState({ name: "", phone: "" });
    const [due, setDue] = useState({ amount: "", method: "cash" });
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    // Offline: searching the customers this till has looked up before.
    const [fromDevice, setFromDevice] = useState(false);

    useEffect(() => {
        let cancelled = false;
        const searchDevice = async () => {
            const kept = await searchKeptCustomers(storeId, term);
            if (cancelled) return;
            setResults(kept);
            setFromDevice(true);
            setError("");
        };
        const timer = setTimeout(async () => {
            setLoading(true);
            try {
                if (!isOnline()) {
                    await searchDevice();
                    return;
                }
                const { data } = await axios.get(route("admin.pos.customers"), { params: { q: term } });
                if (cancelled) return;
                setResults(data.customers);
                setFromDevice(false);
                rememberCustomers(storeId, data.customers);
            } catch (e) {
                if (isNetworkError(e)) await searchDevice();
                else if (!cancelled) setError(errorMessage(e));
            } finally {
                if (!cancelled) setLoading(false);
            }
        }, 200);
        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [term, storeId]);

    const add = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError("");
        try {
            const { data } = await axios.post(route("admin.pos.customers.store"), draft);
            onSelect(data.customer);
        } catch (err) {
            setError(errorMessage(err));
        } finally {
            setBusy(false);
        }
    };

    const collect = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError("");
        try {
            const { data } = await axios.post(route("admin.pos.customers.due", current.id), due);
            onUpdated(data.customer, t("Collected {amount} from {name}.", { amount: formatMoney(due.amount, symbol), name: current.name }));
            setDue({ amount: "", method: "cash" });
        } catch (err) {
            setError(errorMessage(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <PosDialog title={t("Customer")} subtitle={t("Search by name or phone. Loyalty points and group discounts apply automatically.")} onClose={onClose} width="max-w-xl">
            <div className="space-y-4">
                {current && (
                    <div className="rounded-xl border border-front-accent/40 bg-front-accent/5 p-4">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <p className="font-medium text-front-ink">{current.name}</p>
                                <p className="text-xs text-front-muted">
                                    {current.phone} · {t("{count} points", { count: current.points })}
                                    {current.group ? ` · ${current.group} (${t("{percent}% off", { percent: current.group_discount })})` : ""}
                                </p>
                                {current.due > 0 && <p className="mt-1 text-sm text-front-accent">{t("Owes {amount}", { amount: formatMoney(current.due, symbol) })}</p>}
                            </div>
                            <button type="button" onClick={() => onSelect(null)} className={ghostButton}>
                                {t("Remove")}
                            </button>
                        </div>
                        {current.due > 0 && !offline && (
                            <form onSubmit={collect} className="mt-3 flex gap-2 border-t border-front-line pt-3">
                                <Wallet size={16} className="mt-2.5 shrink-0 text-front-muted" />
                                <input
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    max={current.due}
                                    value={due.amount}
                                    onChange={(e) => setDue({ ...due, amount: e.target.value })}
                                    placeholder={t("Amount paid")}
                                    aria-label={t("Amount paid against due")}
                                    className={fieldClass}
                                />
                                <select value={due.method} onChange={(e) => setDue({ ...due, method: e.target.value })} aria-label={t("Paid by")} className={`${fieldClass} !w-32 shrink-0`}>
                                    {["cash", "card", "bkash", "nagad"].map((m) => (
                                        <option key={m} value={m}>
                                            {t(METHOD_LABELS[m])}
                                        </option>
                                    ))}
                                </select>
                                <button type="submit" disabled={busy || !due.amount} className={primaryButton}>
                                    {t("Collect")}
                                </button>
                            </form>
                        )}
                    </div>
                )}

                <div className="relative">
                    <Search size={15} className="absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
                    <input
                        data-autofocus
                        value={term}
                        onChange={(e) => setTerm(e.target.value)}
                        placeholder={t("Name or phone")}
                        aria-label={t("Search customers")}
                        className={`${fieldClass} pl-9`}
                    />
                </div>

                {fromDevice && (
                    <p className="text-xs text-front-muted">{t("Offline: showing customers looked up on this till before, with the points they had then.")}</p>
                )}

                <ul className="divide-y divide-front-line rounded-xl border border-front-line">
                    {results.map((c) => (
                        <li key={c.id}>
                            <button
                                type="button"
                                onClick={() => onSelect(c)}
                                className="flex w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-front-surface"
                            >
                                <span>
                                    <span className="block text-sm text-front-ink">{c.name}</span>
                                    <span className="block text-xs text-front-muted">
                                        {c.phone}
                                        {c.group ? ` · ${c.group}` : ""}
                                    </span>
                                </span>
                                <span className="text-right text-xs text-front-muted">
                                    {t("{count} pts", { count: c.points })}
                                    {c.due > 0 && <span className="block text-front-accent">{t("owes {amount}", { amount: formatMoney(c.due, symbol) })}</span>}
                                </span>
                            </button>
                        </li>
                    ))}
                    {!loading && results.length === 0 && <li className="px-4 py-6 text-center text-sm text-front-muted">{t("No customers found.")}</li>}
                </ul>

                {canAdd &&
                    (adding ? (
                        <form onSubmit={add} className="space-y-3 rounded-xl border border-front-line p-4">
                            <p className={labelClass}>{t("New customer")}</p>
                            <div className="grid grid-cols-2 gap-2">
                                <input
                                    value={draft.name}
                                    onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                                    placeholder={t("Name")}
                                    aria-label={t("New customer name")}
                                    className={fieldClass}
                                />
                                <input
                                    value={draft.phone}
                                    onChange={(e) => setDraft({ ...draft, phone: e.target.value })}
                                    placeholder={t("Phone")}
                                    aria-label={t("New customer phone")}
                                    inputMode="tel"
                                    className={fieldClass}
                                />
                            </div>
                            <div className="flex justify-end gap-2">
                                <button type="button" onClick={() => setAdding(false)} className={ghostButton}>
                                    {t("Cancel")}
                                </button>
                                <button type="submit" disabled={busy || !draft.name || !draft.phone} className={primaryButton}>
                                    {t("Add and use")}
                                </button>
                            </div>
                        </form>
                    ) : (
                        <button
                            type="button"
                            onClick={() => {
                                setAdding(true);
                                setDraft({ name: /\d/.test(term) ? "" : term, phone: /\d/.test(term) ? term : "" });
                            }}
                            className="flex items-center gap-2 text-sm font-medium text-front-accent hover:underline"
                        >
                            <UserPlus size={15} /> {t("Add a new customer")}
                        </button>
                    ))}

                {error && <p className="rounded-lg bg-red-400/10 px-3 py-2 text-sm text-red-400">{error}</p>}
            </div>
        </PosDialog>
    );
}
