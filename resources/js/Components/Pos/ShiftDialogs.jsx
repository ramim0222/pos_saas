import { useState } from "react";
import { router } from "@inertiajs/react";

import PosDialog, { fieldClass, ghostButton, labelClass, primaryButton } from "@/Components/Pos/PosDialog";
import { plural, t } from "@/lib/i18n";
import { formatMoney, METHOD_LABELS } from "@/lib/money";

/** Put cash into the drawer or take it out (change float top-up, paying a delivery, banking). */
export function CashDialog({ symbol, expected, onClose }) {
    const [type, setType] = useState("out");
    const [amount, setAmount] = useState("");
    const [reason, setReason] = useState("");
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        router.post(
            route("admin.pos.shift.cash"),
            { type, amount, reason },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: onClose,
                onError: setErrors,
            },
        );
    };

    return (
        <PosDialog
            title={t("Cash in / out")}
            subtitle={t("The drawer should hold {amount} right now.", { amount: formatMoney(expected, symbol) })}
            onClose={onClose}
            footer={
                <>
                    <button type="button" onClick={onClose} className={ghostButton}>
                        {t("Cancel")}
                    </button>
                    <button type="submit" form="cash-form" disabled={busy || !amount || !reason.trim()} className={primaryButton}>
                        {type === "in" ? t("Add cash") : t("Take cash out")}
                    </button>
                </>
            }
        >
            <form id="cash-form" onSubmit={submit} className="space-y-4">
                <div className="inline-flex rounded-full border border-front-line p-1">
                    {[
                        ["out", t("Take out")],
                        ["in", t("Put in")],
                    ].map(([value, label]) => (
                        <button
                            key={value}
                            type="button"
                            onClick={() => setType(value)}
                            className={`rounded-full px-4 py-1.5 text-sm font-medium ${type === value ? "bg-front-accent text-front-accent-ink" : "text-front-muted"}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <div>
                    <label className={labelClass} htmlFor="cash-amount">
                        {t("Amount")}
                    </label>
                    <input
                        id="cash-amount"
                        data-autofocus
                        type="number"
                        min="0.01"
                        step="0.01"
                        inputMode="decimal"
                        value={amount}
                        onChange={(e) => setAmount(e.target.value)}
                        className={`${fieldClass} text-lg`}
                    />
                    {errors.amount && <p className="mt-1.5 text-xs text-red-400">{errors.amount}</p>}
                </div>
                <div>
                    <label className={labelClass} htmlFor="cash-reason">
                        {t("Reason")}
                    </label>
                    <input
                        id="cash-reason"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        placeholder={type === "in" ? t("e.g. Change from the safe") : t("e.g. Paid the delivery man")}
                        className={fieldClass}
                    />
                    {errors.reason && <p className="mt-1.5 text-xs text-red-400">{errors.reason}</p>}
                </div>
            </form>
        </PosDialog>
    );
}

/** End the shift: show what came in, then record what's actually in the drawer. */
export function CloseShiftDialog({ shift, symbol, cartHasItems, offlineWaiting = 0, onClose }) {
    const [counted, setCounted] = useState("");
    const [notes, setNotes] = useState("");
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const s = shift.summary;
    const difference = counted === "" ? null : Math.round((Number(counted) - s.expected_cash) * 100) / 100;

    const submit = (e) => {
        e.preventDefault();
        router.post(
            route("admin.pos.shift.close"),
            { counted_cash: counted, notes },
            { onStart: () => setBusy(true), onFinish: () => setBusy(false), onError: setErrors },
        );
    };

    return (
        <PosDialog
            title={t("Close shift")}
            subtitle={`${shift.branch} · ${t("opened {time}", { time: shift.opened_at })}`}
            onClose={onClose}
            width="max-w-xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={ghostButton}>
                        {t("Keep selling")}
                    </button>
                    <button type="submit" form="close-form" disabled={busy || counted === "" || offlineWaiting > 0} className={primaryButton}>
                        {t("Close shift")}
                    </button>
                </>
            }
        >
            <form id="close-form" onSubmit={submit} className="space-y-4">
                {offlineWaiting > 0 && (
                    <p className="rounded-lg bg-red-400/10 px-3 py-2 text-sm text-red-300">
                        {plural(
                            offlineWaiting,
                            "{count} sale from this shift is still on this device. Send it (or deal with it) before closing, so the cash count is right.",
                            "{count} sales from this shift are still on this device. Send them (or deal with them) before closing, so the cash count is right.",
                        )}
                    </p>
                )}
                {cartHasItems && <p className="rounded-lg bg-front-accent/10 px-3 py-2 text-sm text-front-accent">{t("The cart still has items. Hold or clear it first if you need it later.")}</p>}

                <div className="grid grid-cols-3 gap-3 text-center">
                    <div className="rounded-xl bg-front-surface p-3">
                        <p className="text-xs text-front-muted">{t("Sales")}</p>
                        <p className="font-display text-lg text-front-ink">{s.sales_count}</p>
                    </div>
                    <div className="rounded-xl bg-front-surface p-3">
                        <p className="text-xs text-front-muted">{t("Sold")}</p>
                        <p className="font-display text-lg text-front-ink tabular-nums">{formatMoney(s.sales_total, symbol)}</p>
                    </div>
                    <div className="rounded-xl bg-front-surface p-3">
                        <p className="text-xs text-front-muted">{t("Refunds")}</p>
                        <p className="font-display text-lg text-front-ink tabular-nums">{formatMoney(s.refunds_total, symbol)}</p>
                    </div>
                </div>

                <table className="w-full text-sm">
                    <thead className="text-xs text-front-muted uppercase">
                        <tr>
                            <th className="py-1 text-left font-medium">{t("Method")}</th>
                            <th className="py-1 text-right font-medium">{t("Taken")}</th>
                            <th className="py-1 text-right font-medium">{t("Paid back")}</th>
                            <th className="py-1 text-right font-medium">{t("Dues in")}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-front-line">
                        {s.methods.map((m) => (
                            <tr key={m.method}>
                                <td className="py-1.5 text-front-ink">{t(METHOD_LABELS[m.method] ?? m.method)}</td>
                                <td className="py-1.5 text-right tabular-nums">{formatMoney(m.taken, symbol)}</td>
                                <td className="py-1.5 text-right tabular-nums">{formatMoney(m.paid_back, symbol)}</td>
                                <td className="py-1.5 text-right tabular-nums">{formatMoney(m.collected, symbol)}</td>
                            </tr>
                        ))}
                        {s.methods.length === 0 && (
                            <tr>
                                <td colSpan={4} className="py-3 text-center text-front-muted">
                                    {t("No payments this shift.")}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>

                <div className="space-y-1 rounded-xl border border-front-line px-4 py-3 text-sm">
                    <Row label={t("Opening float")} value={formatMoney(s.opening_float, symbol)} />
                    <Row label={t("Cash put in")} value={formatMoney(s.cash_in, symbol)} />
                    <Row label={t("Cash taken out")} value={formatMoney(-s.cash_out, symbol)} />
                    <Row label={t("Cash that should be in the drawer")} value={formatMoney(s.expected_cash, symbol)} strong />
                </div>

                <div>
                    <label className={labelClass} htmlFor="counted-cash">
                        {t("Cash counted in the drawer")}
                    </label>
                    <input
                        id="counted-cash"
                        data-autofocus
                        type="number"
                        min="0"
                        step="0.01"
                        inputMode="decimal"
                        value={counted}
                        onChange={(e) => setCounted(e.target.value)}
                        className={`${fieldClass} text-lg`}
                    />
                    {difference !== null && (
                        <p className={`mt-1.5 text-sm ${difference === 0 ? "text-front-green" : "text-front-accent"}`}>
                            {difference === 0 ? t("Drawer balances.") : difference > 0 ? t("{amount} over", { amount: formatMoney(difference, symbol) }) : t("{amount} short", { amount: formatMoney(-difference, symbol) })}
                        </p>
                    )}
                    {errors.counted_cash && <p className="mt-1.5 text-xs text-red-400">{errors.counted_cash}</p>}
                </div>
                <div>
                    <label className={labelClass} htmlFor="close-notes">
                        {t("Notes (optional)")}
                    </label>
                    <input id="close-notes" value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t("e.g. Short by 20, gave wrong change")} className={fieldClass} />
                </div>
            </form>
        </PosDialog>
    );
}

function Row({ label, value, strong = false }) {
    return (
        <div className={`flex justify-between ${strong ? "border-t border-front-line pt-1.5 font-medium text-front-ink" : "text-front-muted"}`}>
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );
}
