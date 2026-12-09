import { useEffect, useMemo, useState } from "react";
import axios from "axios";
import { Loader2, Plus, X } from "lucide-react";

import PosDialog, { errorMessage, fieldClass, ghostButton, labelClass, primaryButton } from "@/Components/Pos/PosDialog";
import { t } from "@/lib/i18n";
import { formatMoney, METHOD_LABELS, toPaisa, toTaka } from "@/lib/money";

const METHODS = ["cash", "card", "bkash", "nagad", "due"];

let rowId = 0;
const row = (method = "cash", amount = "") => ({ id: ++rowId, method, amount });

/**
 * Take payment. Asks the server for the final price first, then lets the
 * cashier split it across cash, card, mobile wallets, points and the
 * customer's account. Only cash can be more than the bill (the rest is change).
 */
export default function PaymentDialog({ cartPayload, estimate, customer, settings, credit = 0, offline = false, localQuote, onPay, onClose }) {
    const [quote, setQuote] = useState(null);
    const [quoteError, setQuoteError] = useState("");
    const [rows, setRows] = useState([row()]);
    const [points, setPoints] = useState("");
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    const symbol = settings.currency_symbol;

    useEffect(() => {
        // Offline the till's own pricing stands (it mirrors the server's).
        if (offline) {
            setQuote(localQuote);
            return;
        }
        let live = true;
        axios
            .post(route("admin.pos.quote"), cartPayload)
            .then(({ data }) => live && setQuote(data))
            .catch((e) => {
                if (!live) return;
                if (!e.response && localQuote) setQuote(localQuote);
                else setQuoteError(errorMessage(e));
            });
        return () => {
            live = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cartPayload, offline]);

    const total = toPaisa(quote?.total ?? estimate);
    const creditPaisa = Math.min(toPaisa(credit), total);
    const pointValue = toPaisa(settings.loyalty_point_value);
    // An exchange is settled with its credit and money only; points aren't taken there.
    // Offline, points come off the balance last seen on this device; if it has changed
    // by the time the sale is sent, the sale is kept and flagged for a manager.
    const canUsePoints = settings.loyalty_enabled && customer && customer.points > 0 && pointValue > 0 && !(credit > 0);
    const maxPoints = canUsePoints ? Math.min(customer.points, Math.floor((total - creditPaisa) / pointValue)) : 0;
    const pointsUsed = Math.min(Number(points) || 0, maxPoints);
    const pointsPaisa = pointsUsed * pointValue;

    const { cash, exact } = useMemo(() => {
        let cashSum = 0;
        let other = 0;
        rows.forEach((r) => {
            const amount = toPaisa(r.amount);
            if (r.method === "cash") cashSum += amount;
            else other += amount;
        });
        return { cash: cashSum, exact: other + pointsPaisa + creditPaisa };
    }, [rows, pointsPaisa, creditPaisa]);

    const remaining = total - exact - cash;
    const change = remaining < 0 ? -remaining : 0;
    const overpaidExact = exact > total;
    const ready = quote && !overpaidExact && remaining <= 0 && change <= cash;

    const setRow = (id, patch) => setRows((list) => list.map((r) => (r.id === id ? { ...r, ...patch } : r)));
    const cashRow = rows.find((r) => r.method === "cash");
    const setCash = (amount) => {
        if (cashRow) setRow(cashRow.id, { amount: String(toTaka(amount)) });
        else setRows((list) => [...list, row("cash", String(toTaka(amount)))]);
    };
    // Amount still owed if the cash line were empty, for the quick-cash buttons.
    const dueBeforeCash = Math.max(0, total - exact);
    const quickCash = [...new Set([dueBeforeCash, ...[100, 500, 1000].map((step) => Math.ceil(dueBeforeCash / (step * 100)) * step * 100)])]
        .filter((v) => v > 0)
        .slice(0, 4);

    const pay = async () => {
        if (!ready || busy) return;
        setBusy(true);
        setError("");
        try {
            await onPay({
                payments: rows.filter((r) => toPaisa(r.amount) > 0).map((r) => ({ method: r.method, amount: r.amount })),
                redeem_points: pointsUsed || null,
            });
        } catch (e) {
            setError(errorMessage(e));
            setBusy(false);
        }
    };

    const onKeyDown = (e) => {
        if (e.key === "Enter" && ready) {
            e.preventDefault();
            pay();
        }
    };

    return (
        <PosDialog
            title={t("Take payment")}
            subtitle={(customer ? t("Customer: {name}", { name: customer.name }) : t("Walk-in customer")) + (offline ? ` · ${t("offline: saved on this device")}` : "")}
            onClose={busy ? () => {} : onClose}
            width="max-w-xl"
            footer={
                <>
                    <button type="button" onClick={onClose} disabled={busy} className={ghostButton}>
                        {t("Back")}
                    </button>
                    <button type="button" onClick={pay} disabled={!ready || busy} className={`${primaryButton} flex items-center gap-2 px-6 py-2.5`}>
                        {busy && <Loader2 size={15} className="animate-spin" />}
                        {change > 0 ? t("Complete · change {amount}", { amount: formatMoney(toTaka(change), symbol) }) : t("Complete sale")}
                    </button>
                </>
            }
        >
            <div className="space-y-5" onKeyDown={onKeyDown}>
                <div className="rounded-xl bg-front-surface px-4 py-3">
                    <div className="flex items-baseline justify-between">
                        <span className="text-sm text-front-muted">{t("Total")}</span>
                        <span className="font-display text-3xl font-semibold text-front-ink tabular-nums">
                            {quote ? formatMoney(toTaka(total), symbol) : <Loader2 size={20} className="inline animate-spin text-front-muted" />}
                        </span>
                    </div>
                    {quote && quote.discount_total > 0 && (
                        <p className="mt-1 text-right text-xs text-front-muted">
                            {t("Includes {amount} discount", { amount: formatMoney(quote.discount_total, symbol) })}
                            {quote.group_discount > 0 ? ` ${t("({percent}% group)", { percent: quote.group_discount })}` : ""}
                        </p>
                    )}
                    {creditPaisa > 0 && (
                        <p className="mt-1 text-right text-xs text-front-green">{t("Less {amount} from returned items", { amount: formatMoney(toTaka(creditPaisa), symbol) })}</p>
                    )}
                    {quoteError && <p className="mt-2 text-sm text-red-400">{quoteError}</p>}
                </div>

                <div>
                    <div className="mb-2 flex items-center justify-between">
                        <span className={labelClass}>{t("Payments")}</span>
                        {rows.length < 5 && (
                            <button
                                type="button"
                                onClick={() => setRows((list) => [...list, row("card", remaining > 0 ? String(toTaka(remaining)) : "")])}
                                className="flex items-center gap-1 text-xs font-medium text-front-accent hover:underline"
                            >
                                <Plus size={13} /> {t("Split payment")}
                            </button>
                        )}
                    </div>
                    <div className="space-y-2">
                        {rows.map((r, i) => (
                            <div key={r.id} className="flex gap-2">
                                <select
                                    value={r.method}
                                    onChange={(e) => setRow(r.id, { method: e.target.value })}
                                    aria-label={t("Payment method")}
                                    className={`${fieldClass} !w-36 shrink-0`}
                                >
                                    {METHODS.filter((m) => m !== "due" || customer).map((m) => (
                                        <option key={m} value={m}>
                                            {t(METHOD_LABELS[m])}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    inputMode="decimal"
                                    autoFocus={i === 0}
                                    data-autofocus={i === 0 ? true : undefined}
                                    value={r.amount}
                                    onChange={(e) => setRow(r.id, { amount: e.target.value })}
                                    placeholder={r.method === "cash" ? t("Cash received") : t("Amount")}
                                    aria-label={t("{method} amount", { method: t(METHOD_LABELS[r.method]) })}
                                    className={`${fieldClass} flex-1 text-right text-lg tabular-nums`}
                                />
                                {rows.length > 1 && (
                                    <button
                                        type="button"
                                        onClick={() => setRows((list) => list.filter((x) => x.id !== r.id))}
                                        aria-label={t("Remove payment")}
                                        className="shrink-0 rounded-lg px-2 text-front-muted hover:bg-red-400/10 hover:text-red-400"
                                    >
                                        <X size={15} />
                                    </button>
                                )}
                            </div>
                        ))}
                    </div>
                    {quickCash.length > 0 && (
                        <div className="mt-2 flex flex-wrap gap-2">
                            {quickCash.map((amount, i) => (
                                <button
                                    key={amount}
                                    type="button"
                                    onClick={() => setCash(amount)}
                                    className="rounded-lg border border-front-line px-3 py-1.5 text-sm text-front-ink tabular-nums hover:border-front-accent"
                                >
                                    {i === 0 ? `${t("Exact")} ` : ""}
                                    {formatMoney(toTaka(amount), symbol)}
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                {canUsePoints && (
                    <div>
                        <label className={labelClass} htmlFor="redeem-points">
                            {t("Use points ({count} available, {amount} each)", { count: customer.points, amount: formatMoney(settings.loyalty_point_value, symbol) })}
                        </label>
                        <div className="flex gap-2">
                            <input
                                id="redeem-points"
                                type="number"
                                min="0"
                                max={maxPoints}
                                value={points}
                                onChange={(e) => setPoints(e.target.value)}
                                placeholder="0"
                                className={`${fieldClass} flex-1 text-right tabular-nums`}
                            />
                            <button type="button" onClick={() => setPoints(String(maxPoints))} className={ghostButton}>
                                {t("Max")}
                            </button>
                        </div>
                        {pointsUsed > 0 && <p className="mt-1 text-xs text-front-muted">{t("Worth {amount}", { amount: formatMoney(toTaka(pointsPaisa), symbol) })}</p>}
                        {offline && <p className="mt-1 text-xs text-front-muted">{t("Offline: this is the balance last seen on this device.")}</p>}
                    </div>
                )}

                <div className="space-y-1 rounded-xl border border-front-line px-4 py-3 text-sm">
                    <div className="flex justify-between">
                        <span className="text-front-muted">{remaining > 0 ? t("Still to pay") : t("Paid in full")}</span>
                        <span className={`tabular-nums ${remaining > 0 ? "text-front-accent" : "text-front-green"}`}>
                            {formatMoney(toTaka(Math.max(remaining, 0)), symbol)}
                        </span>
                    </div>
                    {change > 0 && (
                        <div className="flex justify-between font-medium">
                            <span className="text-front-ink">{t("Change to give")}</span>
                            <span className="font-display text-xl text-front-ink tabular-nums">{formatMoney(toTaka(change), symbol)}</span>
                        </div>
                    )}
                    {overpaidExact && <p className="text-xs text-red-400">{t("Card, mobile, credit and points can't be more than the bill. Only cash gets change.")}</p>}
                    {change > cash && !overpaidExact && <p className="text-xs text-red-400">{t("Change can only come from cash.")}</p>}
                </div>

                {error && <p className="rounded-lg bg-red-400/10 px-3 py-2 text-sm text-red-400">{error}</p>}
            </div>
        </PosDialog>
    );
}
