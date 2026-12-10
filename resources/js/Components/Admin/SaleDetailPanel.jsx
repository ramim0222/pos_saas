import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { CloudOff, Printer, RotateCcw, X, XCircle } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";
import { formatMoney, METHOD_LABELS } from "@/lib/money";

import { t } from "@/lib/i18n";
export default function SaleDetailPanel({ open, onClose, sale, onRefund, onVoid }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);

    useGSAP(
        () => {
            if (open) {
                gsap.set(rootRef.current, { display: "flex" });
                gsap.fromTo("[data-backdrop]", { opacity: 0 }, { opacity: 1, duration: 0.3, ease: "power1.out" });
                gsap.fromTo(panelRef.current, { xPercent: 100 }, { xPercent: 0, duration: 0.4, ease: "power3.out" });
            } else if (rootRef.current) {
                gsap.to(panelRef.current, { xPercent: 100, duration: 0.32, ease: "power2.in" });
                gsap.to("[data-backdrop]", {
                    opacity: 0,
                    duration: 0.25,
                    onComplete: () => gsap.set(rootRef.current, { display: "none" }),
                });
            }
        },
        { scope: rootRef, dependencies: [open] },
    );

    if (!sale) return null;

    // Lines show the full price; discounts then VAT follow, so the column adds up to the total.
    const itemsTotal = Math.round(sale.items.reduce((sum, i) => sum + i.unit_price * i.quantity, 0) * 100) / 100;
    const taxIncluded = sale.tax_total > 0 && Math.abs(itemsTotal - sale.discount_total - sale.total) < 0.01;
    const canRefund = sale.status === "completed" && sale.items.some((i) => i.returnable > 0);
    const canVoid = sale.status === "completed" && !sale.partly_refunded;

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 hidden">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-2xl flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-start justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <div className="flex items-center gap-3">
                            <h2 className="font-display text-xl font-medium text-front-ink">{sale.sale_number}</h2>
                            <StatusBadge status={sale.status} />
                            {sale.partly_refunded && (
                                <span className="rounded-full bg-front-accent/15 px-2.5 py-0.5 text-xs font-medium text-front-accent">{t("Partly refunded")}</span>
                            )}
                            {sale.offline && (
                                <span className="flex items-center gap-1 rounded-full bg-amber-400/15 px-2.5 py-0.5 text-xs font-medium text-amber-300">
                                    <CloudOff size={12} /> {t("Offline sale")}
                                </span>
                            )}
                        </div>
                        <p className="mt-1 text-sm text-front-muted">
                            {sale.sold_at} · {sale.branch} · {sale.cashier}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={t("Close panel")}
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <X size={18} />
                    </button>
                </div>

                <div className="flex-1 space-y-6 overflow-y-auto px-6 py-6">
                    {sale.offline && (
                        <div className={`rounded-xl border px-4 py-3 ${sale.sync_issues.length ? "border-amber-400/40 bg-amber-400/[0.06]" : "border-front-line"}`}>
                            <p className="text-sm font-medium text-front-ink">
                               {t("Sold offline at {sold_at}, received {synced_at}", { sold_at: sale.sold_at, synced_at: sale.synced_at })}
                            </p>
                            {sale.sync_issues.length > 0 ? (
                                <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-amber-200">
                                    {sale.sync_issues.map((issue) => (
                                        <li key={issue}>{issue}</li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-1 text-xs text-front-muted">{t("It matched the catalogue when it arrived.")}</p>
                            )}
                        </div>
                    )}
                    {(sale.status === "refunded" || sale.status === "voided") && (
                        <div className="rounded-xl border border-red-400/30 bg-red-400/[0.06] px-4 py-3">
                            <p className="text-sm font-medium text-red-400">
                                {sale.status === "refunded" ? t("Refunded") : t("Voided")} — {sale.refunded_at ?? sale.voided_at}
                            </p>
                            <p className="mt-1 text-sm text-front-ink/80">{sale.refund_reason ?? sale.void_reason}</p>
                        </div>
                    )}
                    {sale.partly_refunded && (
                        <div className="rounded-xl border border-front-accent/30 bg-front-accent/[0.06] px-4 py-3 text-sm text-front-ink/85">
                           {t("{refunded_total} of this sale has been refunded. Kept: {money}.", { refunded_total: formatMoney(sale.refunded_total), money: formatMoney(sale.total - sale.refunded_total) })}
                        </div>
                    )}

                    <div>
                        <p className="text-xs text-front-muted uppercase">{t("Customer")}</p>
                        {sale.customer ? (
                            <p className="mt-1 text-sm font-medium text-front-ink">
                                {sale.customer.name}
                                {sale.customer.phone && <span className="text-front-muted"> · {sale.customer.phone}</span>}
                            </p>
                        ) : (
                            <p className="mt-1 text-sm text-front-muted">{t("Walk-in customer")}</p>
                        )}
                    </div>

                    <div>
                        <p className="mb-3 text-xs font-medium tracking-wide text-front-muted uppercase">{t("Line items")}</p>
                        <div className="overflow-hidden rounded-xl border border-front-line">
                            <table className="w-full border-collapse text-sm">
                                <thead>
                                    <tr className="border-b border-front-line bg-front-surface text-left text-xs font-medium text-front-muted uppercase">
                                        <th scope="col" className="px-3 py-2.5">{t("Product")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Qty")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Unit price")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Discount")}</th>
                                        <th scope="col" className="px-3 py-2.5 text-right">{t("Amount")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {sale.items.map((item) => (
                                        <tr key={item.id} className="border-b border-front-line last:border-b-0">
                                            <td className="px-3 py-2.5 text-front-ink/90">
                                                {item.product}
                                                {item.variant && <span className="text-front-muted"> — {item.variant}</span>}
                                            </td>
                                            <td className="px-3 py-2.5 tabular-figures text-front-muted">
                                                {item.quantity}
                                                {item.refunded_quantity > 0 && (
                                                    <span className="block text-xs text-front-accent">{t("{refunded_quantity} returned", { refunded_quantity: item.refunded_quantity })}</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 tabular-figures text-front-muted">{formatMoney(item.unit_price)}</td>
                                            <td className="px-3 py-2.5 tabular-figures text-front-muted">
                                                {item.discount > 0 ? formatMoney(-item.discount) : "—"}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-medium tabular-figures text-front-ink/90">
                                                {formatMoney(item.amount)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="space-y-2 rounded-xl border border-front-line bg-front-surface px-4 py-4">
                        <div className="flex items-center justify-between text-sm">
                            <span className="text-front-muted">{t("Items")}</span>
                            <span className="tabular-figures text-front-ink/85">{formatMoney(itemsTotal)}</span>
                        </div>
                        {sale.discount_total > 0 && (
                            <div className="flex items-center justify-between text-sm">
                                <span className="text-front-muted">{t("Discount")}</span>
                                <span className="tabular-figures text-front-ink/85">{formatMoney(-sale.discount_total)}</span>
                            </div>
                        )}
                        {!taxIncluded && (
                            <div className="flex items-center justify-between text-sm">
                                <span className="text-front-muted">{t("VAT")}</span>
                                <span className="tabular-figures text-front-ink/85">{formatMoney(sale.tax_total)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between border-t border-front-line pt-2 text-sm font-medium">
                            <span className="text-front-ink">{t("Total")}</span>
                            <span className="font-display text-lg tabular-figures text-front-ink">{formatMoney(sale.total)}</span>
                        </div>
                        {taxIncluded && <p className="text-right text-xs text-front-muted">{t("Includes VAT of {tax_total}", { tax_total: formatMoney(sale.tax_total) })}</p>}
                        {sale.refunded_total > 0 && (
                            <div className="flex items-center justify-between text-sm">
                                <span className="text-front-muted">{t("Refunded")}</span>
                                <span className="tabular-figures text-red-400">{formatMoney(-sale.refunded_total)}</span>
                            </div>
                        )}
                    </div>

                    <div>
                        <p className="mb-2 text-xs font-medium tracking-wide text-front-muted uppercase">{t("Payment")}</p>
                        <div className="space-y-1.5">
                            {sale.payments.map((payment, idx) => (
                                <div key={idx} className="flex items-center justify-between rounded-lg border border-front-line px-3 py-2 text-sm">
                                    <span className="text-front-ink/85">{METHOD_LABELS[payment.method] ?? payment.method}</span>
                                    <span className="tabular-figures text-front-ink/85">{formatMoney(payment.amount)}</span>
                                </div>
                            ))}
                            {sale.change_due > 0 && <p className="text-xs text-front-muted">{t("Change given: {change_due}", { change_due: formatMoney(sale.change_due) })}</p>}
                            {(sale.points_earned > 0 || sale.points_redeemed > 0) && (
                                <p className="text-xs text-front-muted">
                                    {sale.points_redeemed > 0 && t("{points_redeemed} points used. ", { points_redeemed: sale.points_redeemed })}
                                    {sale.points_earned > 0 && t("{points_earned} points earned.", { points_earned: sale.points_earned })}
                                </p>
                            )}
                            {sale.payments.length === 0 && <p className="text-sm text-front-muted">{t("No payment recorded.")}</p>}
                        </div>
                    </div>
                </div>

                <div className="flex shrink-0 flex-wrap items-center justify-end gap-3 border-t border-front-line px-6 py-4">
                    <a
                        href={`${sale.receipt_url}?print=1`}
                        target="_blank"
                        rel="noreferrer"
                        className="flex items-center gap-1.5 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                        <Printer size={14} />
                       {t("Print receipt")}
                    </a>
                    {(canVoid || canRefund) && (
                        <>
                            {onVoid && canVoid && <button
                                type="button"
                                onClick={() => onVoid(sale)}
                                className="flex items-center gap-1.5 rounded-full border border-red-400/30 px-4 py-2 text-sm font-medium text-red-400 hover:bg-red-400/10"
                            >
                                <XCircle size={14} />
                               {t("Void")}
                            </button>}
                            {onRefund && canRefund && <button
                                type="button"
                                onClick={() => onRefund(sale)}
                                className="flex items-center gap-1.5 rounded-full border border-red-400/30 px-4 py-2 text-sm font-medium text-red-400 hover:bg-red-400/10"
                            >
                                <RotateCcw size={14} />
                               {t("Refund")}
                            </button>}
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
