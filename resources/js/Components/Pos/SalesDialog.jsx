import { useState } from "react";
import axios from "axios";
import { Printer, Repeat, RotateCcw, Search } from "lucide-react";

import PosDialog, { errorMessage, fieldClass, ghostButton, labelClass, primaryButton } from "@/Components/Pos/PosDialog";
import { t } from "@/lib/i18n";
import { formatMoney, METHOD_LABELS, toPaisa, toTaka } from "@/lib/money";

/**
 * Look up a sale to reprint its receipt, refund items from it, or swap them
 * for something else (an exchange, finished at the till with a new cart).
 */
export default function SalesDialog({ recentSales, canRefund, symbol, onRefunded, onStartExchange, onClose }) {
    const [number, setNumber] = useState("");
    const [sale, setSale] = useState(null);
    const [quantities, setQuantities] = useState({});
    const [reason, setReason] = useState("");
    const [method, setMethod] = useState("cash");
    const [restock, setRestock] = useState(true);
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);

    const find = async (value) => {
        setError("");
        setSale(null);
        try {
            const { data } = await axios.get(route("admin.pos.sales.find"), { params: { number: value } });
            setSale(data.sale);
            setQuantities({});
        } catch (e) {
            setError(errorMessage(e));
        }
    };

    const lines = sale
        ? sale.items.filter((i) => Number(quantities[i.id]) > 0).map((i) => ({ sale_item_id: i.id, quantity: Number(quantities[i.id]) }))
        : [];
    const back = sale ? returnSplit(sale, quantities) : null;
    const credit = back ? back.money : 0;
    const canReturn = canRefund && sale?.status === "completed";

    const refund = async () => {
        setBusy(true);
        setError("");
        try {
            const { data } = await axios.post(route("admin.pos.sales.return", sale.id), { lines, reason, method, restock });
            const paid = data.refund.payments.map((p) => `${formatMoney(p.amount, symbol)} ${t(METHOD_LABELS[p.method] ?? p.method)}`).join(" + ");
            onRefunded(t("Refunded {amount} on {number}: {paid}.", { amount: formatMoney(data.refund.amount, symbol), number: sale.sale_number, paid }));
        } catch (e) {
            setError(errorMessage(e));
            setBusy(false);
        }
    };

    return (
        <PosDialog title={t("Sales & returns")} subtitle={t("Reprint a receipt, refund items, or exchange them.")} onClose={onClose} width="max-w-2xl">
            <div className="space-y-4">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (number.trim()) find(number.trim());
                    }}
                    className="flex gap-2"
                >
                    <div className="relative flex-1">
                        <Search size={15} className="absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
                        <input
                            data-autofocus
                            value={number}
                            onChange={(e) => setNumber(e.target.value)}
                            placeholder={t("Sale number, e.g. INV-8123")}
                            aria-label={t("Sale number")}
                            className={`${fieldClass} pl-9`}
                        />
                    </div>
                    <button type="submit" className={primaryButton}>
                        {t("Find")}
                    </button>
                </form>

                {!sale && recentSales.length > 0 && (
                    <div>
                        <p className={labelClass}>{t("This shift")}</p>
                        <ul className="divide-y divide-front-line rounded-xl border border-front-line">
                            {recentSales.map((s) => (
                                <li key={s.id} className="flex items-center justify-between gap-3 px-4 py-2.5">
                                    <button type="button" onClick={() => find(s.sale_number)} className="text-left">
                                        <span className="block text-sm text-front-ink">{s.sale_number}</span>
                                        <span className="block text-xs text-front-muted">
                                            {s.sold_at}
                                            {s.status !== "completed" ? ` · ${t(s.status)}` : ""}
                                        </span>
                                    </button>
                                    <span className="flex items-center gap-3">
                                        <span className="text-sm text-front-ink tabular-nums">{formatMoney(s.total, symbol)}</span>
                                        <a
                                            href={`${s.receipt_url}?print=1`}
                                            target="_blank"
                                            rel="noreferrer"
                                            aria-label={t("Reprint {number}", { number: s.sale_number })}
                                            className="rounded-lg p-1.5 text-front-muted hover:bg-front-surface hover:text-front-ink"
                                        >
                                            <Printer size={15} />
                                        </a>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {sale && (
                    <div className="space-y-4">
                        <div className="flex items-center justify-between rounded-xl bg-front-surface px-4 py-3">
                            <div>
                                <p className="font-medium text-front-ink">{sale.sale_number}</p>
                                <p className="text-xs text-front-muted">
                                    {sale.sold_at} · {formatMoney(sale.total, symbol)}
                                    {sale.customer ? ` · ${sale.customer.name}` : ""}
                                    {sale.status !== "completed" ? ` · ${t(sale.status)}` : ""}
                                </p>
                            </div>
                            <a href={`${sale.receipt_url}?print=1`} target="_blank" rel="noreferrer" className={`${ghostButton} flex items-center gap-1.5`}>
                                <Printer size={14} /> {t("Reprint")}
                            </a>
                        </div>

                        {canReturn ? (
                            <>
                                <table className="w-full text-sm">
                                    <thead className="text-xs text-front-muted uppercase">
                                        <tr>
                                            <th className="py-1 text-left font-medium">{t("Item")}</th>
                                            <th className="py-1 text-right font-medium">{t("Bought")}</th>
                                            <th className="w-28 py-1 text-right font-medium">{t("Return")}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-front-line">
                                        {sale.items.map((item) => (
                                            <tr key={item.id}>
                                                <td className="py-2 text-front-ink">
                                                    {item.name}
                                                    <span className="block text-xs text-front-muted">{formatMoney(item.amount, symbol)}</span>
                                                </td>
                                                <td className="py-2 text-right text-front-muted tabular-nums">
                                                    {item.quantity}
                                                    {item.returnable < item.quantity && <span className="block text-xs">{t("{count} returned", { count: item.quantity - item.returnable })}</span>}
                                                </td>
                                                <td className="py-2 text-right">
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        max={item.returnable}
                                                        disabled={item.returnable === 0}
                                                        value={quantities[item.id] ?? ""}
                                                        onChange={(e) =>
                                                            setQuantities({ ...quantities, [item.id]: Math.min(item.returnable, Math.max(0, Number(e.target.value))) || "" })
                                                        }
                                                        aria-label={t("Quantity of {name} to return", { name: item.name })}
                                                        className="w-20 rounded-lg border border-front-line bg-front-surface px-2 py-1.5 text-right text-front-ink outline-none focus:border-front-accent disabled:opacity-40"
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>

                                <div className="grid grid-cols-2 gap-3">
                                    <div className="col-span-2">
                                        <label className={labelClass} htmlFor="return-reason">
                                            {t("Reason")}
                                        </label>
                                        <input id="return-reason" value={reason} onChange={(e) => setReason(e.target.value)} placeholder={t("e.g. Wrong size")} className={fieldClass} />
                                    </div>
                                    <div>
                                        <label className={labelClass} htmlFor="return-method">
                                            {t("Refund money by")}
                                        </label>
                                        <select id="return-method" value={method} onChange={(e) => setMethod(e.target.value)} className={fieldClass}>
                                            {["cash", "card", "bkash", "nagad"].map((m) => (
                                                <option key={m} value={m}>
                                                    {t(METHOD_LABELS[m])}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <label className="flex items-center gap-2 self-end pb-2.5 text-sm text-front-ink">
                                        <input type="checkbox" checked={restock} onChange={(e) => setRestock(e.target.checked)} />
                                        {t("Put items back in stock")}
                                    </label>
                                </div>
                                <p className="text-xs text-front-muted">
                                    {t("Points paid with come back as points, and any unpaid (due) part comes off their account. Points earned on returned items are taken back.")}
                                </p>
                            </>
                        ) : (
                            <p className="text-sm text-front-muted">
                                {sale.status !== "completed" ? t("This sale is {status}.", { status: t(sale.status) }) : t("Ask a manager to refund or exchange items.")}
                            </p>
                        )}
                    </div>
                )}

                {error && <p className="rounded-lg bg-red-400/10 px-3 py-2 text-sm text-red-400">{error}</p>}

                {canReturn && (
                    <div className="flex flex-wrap items-center justify-end gap-2 border-t border-front-line pt-4">
                        <span className="mr-auto text-sm text-front-muted">
                            {t("Returning")} <span className="text-front-ink tabular-nums">{formatMoney(back?.amount ?? 0, symbol)}</span>
                            {back && (back.points > 0 || back.due > 0) && (
                                <span className="block text-xs">
                                    {[
                                        back.points > 0 && t("{amount} as points", { amount: formatMoney(back.points, symbol) }),
                                        back.due > 0 && t("{amount} off their account", { amount: formatMoney(back.due, symbol) }),
                                        t("{amount} as money or exchange credit", { amount: formatMoney(back.money, symbol) }),
                                    ]
                                        .filter(Boolean)
                                        .join(" · ")}
                                </span>
                            )}
                        </span>
                        <button
                            type="button"
                            disabled={busy || lines.length === 0 || !reason.trim()}
                            onClick={() => onStartExchange({ sale, lines, reason, credit })}
                            className={`${ghostButton} flex items-center gap-1.5`}
                        >
                            <Repeat size={14} /> {t("Exchange")}
                        </button>
                        <button
                            type="button"
                            disabled={busy || lines.length === 0 || !reason.trim()}
                            onClick={refund}
                            className={`${primaryButton} flex items-center gap-1.5`}
                        >
                            <RotateCcw size={14} /> {t("Refund")}
                        </button>
                    </div>
                )}
            </div>
        </PosDialog>
    );
}

/**
 * How a return comes back, worked out the way SaleService::refund does: each
 * line's share of what it cost (the last units take the exact rest), then the
 * same share of anything paid with points or on account goes back that way.
 * Only the "money" part is paid out, or used as credit in an exchange.
 */
function returnSplit(sale, quantities) {
    let amount = 0;
    sale.items.forEach((item) => {
        const q = Number(quantities[item.id]) || 0;
        if (q <= 0) return;
        const remaining = toPaisa(item.remaining);
        amount += q >= item.returnable ? remaining : Math.min(remaining, Math.round((toPaisa(item.amount) * q) / item.quantity));
    });

    const basis = sale.refund_basis;
    const outstanding = toPaisa(basis.outstanding);
    const final = amount >= outstanding;
    const share = (left) => (final ? left : outstanding > 0 ? Math.round((left * amount) / outstanding) : 0);
    const points = Math.min(share(toPaisa(basis.points_value_left)), amount);
    const due = Math.max(0, Math.min(share(toPaisa(basis.due_left)), amount - points, toPaisa(sale.customer?.due ?? 0)));

    return { amount: toTaka(amount), points: toTaka(points), due: toTaka(due), money: toTaka(amount - points - due) };
}
