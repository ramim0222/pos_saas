import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { AlertTriangle, Loader2, X } from "lucide-react";

import { FrontButton } from "@/Components/Front/Button";
import { formatMoney, METHOD_LABELS } from "@/lib/money";

import { t } from "@/lib/i18n";
const REFUND_METHODS = ["cash", "card", "bkash", "nagad"];

export default function RefundVoidModal({ open, onClose, sale, mode }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);
    const [reason, setReason] = useState("");
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState(null);
    const [quantities, setQuantities] = useState({});
    const [method, setMethod] = useState("cash");
    const [restock, setRestock] = useState(true);

    const isRefund = mode === "refund";

    useEffect(() => {
        if (!open) return;
        setReason("");
        setError(null);
        setMethod("cash");
        setRestock(true);
        // Start with everything still returnable; the user lowers what isn't coming back.
        setQuantities(Object.fromEntries((sale?.items ?? []).map((i) => [i.id, i.returnable])));
    }, [open, sale]);

    useGSAP(
        () => {
            if (open) {
                gsap.set(rootRef.current, { display: "flex" });
                gsap.fromTo("[data-backdrop]", { opacity: 0 }, { opacity: 1, duration: 0.45, ease: "power1.out" });
                gsap.fromTo(
                    panelRef.current,
                    { scale: 0.92, opacity: 0, y: 12 },
                    { scale: 1, opacity: 1, y: 0, duration: 0.55, ease: "power3.out" },
                );
            } else if (rootRef.current) {
                gsap.to(panelRef.current, { scale: 0.94, opacity: 0, y: 8, duration: 0.3, ease: "power2.in" });
                gsap.to("[data-backdrop]", {
                    opacity: 0,
                    duration: 0.3,
                    onComplete: () => gsap.set(rootRef.current, { display: "none" }),
                });
            }
        },
        { scope: rootRef, dependencies: [open] },
    );

    if (!sale) return null;

    const qty = (item) => Math.min(Math.max(Math.floor(Number(quantities[item.id]) || 0), 0), item.returnable);
    const lines = sale.items.filter((i) => qty(i) > 0).map((i) => ({ sale_item_id: i.id, quantity: qty(i) }));
    const estimate = sale.items.reduce((sum, i) => sum + (qty(i) > 0 ? (i.amount * qty(i)) / i.quantity : 0), 0);
    const unitsLeft = sale.items.reduce((sum, i) => sum + i.returnable, 0);
    const unitsBack = lines.reduce((sum, l) => sum + l.quantity, 0);

    const submit = (e) => {
        e.preventDefault();
        setError(null);
        setProcessing(true);

        const url = isRefund ? route("admin.sales.refund", sale.id) : route("admin.sales.void", sale.id);

        router.post(
            url,
            isRefund ? { reason, lines, method, restock } : { reason },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onSuccess: () => onClose(),
                onError: (err) => setError(Object.values(err)[0] ?? "Something went wrong."),
            },
        );
    };

    return (
        <div ref={rootRef} className="fixed inset-0 z-[60] hidden items-center justify-center p-4">
            <div data-backdrop className="absolute inset-0 bg-black/70" onClick={onClose} aria-hidden="true" />
            <div
                ref={panelRef}
                className="relative flex max-h-[90vh] w-full max-w-lg flex-col rounded-2xl border border-red-400/30 bg-front-bg shadow-2xl"
            >
                <div className="flex items-start justify-between border-b border-red-400/20 px-6 py-5">
                    <div className="flex items-start gap-3">
                        <span className="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-red-400/10 text-red-400">
                            <AlertTriangle size={18} />
                        </span>
                        <div>
                            <h2 className="font-display text-lg font-medium text-front-ink">
                                {isRefund ? t("Refund transaction") : t("Void transaction")}
                            </h2>
                            <p className="mt-0.5 text-sm text-front-muted">{sale.sale_number}</p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={t("Close")}
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <X size={18} />
                    </button>
                </div>

                <form onSubmit={submit} noValidate className="min-h-0 space-y-4 overflow-y-auto px-6 py-5">
                    {isRefund ? (
                        <>
                            <div>
                                <p className="text-xs font-medium tracking-wide text-front-muted uppercase">{t("Items coming back")}</p>
                                <ul className="mt-2 divide-y divide-front-line rounded-lg border border-front-line">
                                    {sale.items.map((item) => (
                                        <li key={item.id} className="flex items-center gap-3 px-3 py-2 text-sm">
                                            <span className="min-w-0 flex-1 text-front-ink/90">
                                                {item.product}
                                                {item.variant && <span className="text-front-muted"> — {item.variant}</span>}
                                                <span className="block text-xs text-front-muted">
                                                   {t("{returnable} of {quantity} returnable · {money} each", { returnable: item.returnable, quantity: item.quantity, money: formatMoney(item.amount / item.quantity) })}
                                                </span>
                                            </span>
                                            <input
                                                type="number"
                                                min="0"
                                                max={item.returnable}
                                                disabled={item.returnable === 0}
                                                value={quantities[item.id] ?? 0}
                                                onChange={(e) => setQuantities((q) => ({ ...q, [item.id]: e.target.value }))}
                                                aria-label={t("Quantity of {product} to refund", { product: item.product })}
                                                className="w-16 rounded-md border border-front-line bg-front-surface px-2 py-1 text-right text-sm text-front-ink tabular-nums outline-none focus:border-red-400/50 disabled:opacity-40"
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <label className="text-xs font-medium tracking-wide text-front-muted uppercase">
                                   {t("Pay back by")}
                                    <select
                                        value={method}
                                        onChange={(e) => setMethod(e.target.value)}
                                        className="mt-2 block w-full rounded-lg border border-front-line bg-front-surface px-3 py-2 text-sm text-front-ink normal-case outline-none"
                                    >
                                        {REFUND_METHODS.map((m) => (
                                            <option key={m} value={m}>
                                                {METHOD_LABELS[m]}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label className="mt-6 flex items-center gap-2 text-sm text-front-ink/85">
                                    <input type="checkbox" checked={restock} onChange={(e) => setRestock(e.target.checked)} />
                                   {t("Put items back in stock")}
                                </label>
                            </div>
                            <p className="rounded-lg border border-red-400/20 bg-red-400/[0.05] px-4 py-3 text-sm text-front-ink/80">
                                {unitsBack === 0
                                    ? t("Pick at least one item.")
                                    : `About ${formatMoney(estimate)} goes back${unitsBack === unitsLeft ? ", and the sale is marked refunded" : ""}. Any part paid with points or on account goes back to the customer's points or account. This can't be undone.`}
                            </p>
                        </>
                    ) : (
                        <div className="rounded-lg border border-red-400/20 bg-red-400/[0.05] px-4 py-3 text-sm text-front-ink/80">
                            <p className="font-medium text-red-400">{t("This cancels the whole sale:")}</p>
                            <ul className="mt-1.5 list-inside list-disc space-y-0.5 text-front-ink/70">
                                <li>{t("Every item goes back into stock at {branch}", { branch: sale.branch })}</li>
                                <li>{t("{total} is paid back the way it was taken; points and dues are reversed", { total: formatMoney(sale.total) })}</li>
                                <li>{t("This can't be undone")}</li>
                            </ul>
                        </div>
                    )}

                    <div>
                        <label htmlFor="reason" className="text-xs font-medium tracking-wide text-front-muted uppercase">
                           {t("Reason")} {isRefund ? t("for refund") : t("for void")}
                        </label>
                        <textarea
                            id="reason"
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                            rows={3}
                            required
                            placeholder={isRefund ? t("e.g. Customer returned item, unopened") : t("e.g. Cashier entry error")}
                            className="mt-2 w-full rounded-lg border border-front-line bg-front-surface px-3 py-2.5 text-sm text-front-ink outline-none placeholder:text-front-muted focus:border-red-400/50"
                        />
                        {error && <p className="mt-2 text-sm text-red-400">{error}</p>}
                    </div>

                    <div className="flex items-center justify-end gap-3 pt-1">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                        >
                           {t("Cancel")}
                        </button>
                        <FrontButton
                            type="submit"
                            disabled={processing || !reason.trim() || (isRefund && unitsBack === 0)}
                            className="!bg-red-400 !text-front-bg hover:!brightness-110"
                        >
                            {processing ? (
                                <>
                                    <Loader2 size={15} className="animate-spin" />
                                   {t("Processing")}
                                </>
                            ) : isRefund ? (
                                t("Confirm refund")
                            ) : (
                                t("Confirm void")
                            )}
                        </FrontButton>
                    </div>
                </form>
            </div>
        </div>
    );
}
