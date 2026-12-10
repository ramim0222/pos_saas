import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { PackageCheck, Pencil, Send, X, XCircle } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";
import { money } from "@/lib/locale";

import { t } from "@/lib/i18n";
export default function PurchaseOrderDetailPanel({ open, onClose, order, onEdit, onSend, onReceive, onCancel }) {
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

    if (!order) return null;

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 hidden">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-2xl flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-start justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <div className="flex items-center gap-3">
                            <h2 className="font-display text-xl font-medium text-front-ink">{order.po_number}</h2>
                            <StatusBadge status={order.status} />
                        </div>
                        <p className="mt-1 text-sm text-front-muted">
                            {order.supplier} · {order.branch}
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
                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <div>
                            <p className="text-xs text-front-muted uppercase">{t("Order date")}</p>
                            <p className="mt-1 text-sm font-medium text-front-ink">{order.order_date}</p>
                        </div>
                        <div>
                            <p className="text-xs text-front-muted uppercase">{t("Expected delivery")}</p>
                            <p className="mt-1 text-sm font-medium text-front-ink">{order.expected_delivery ?? "—"}</p>
                        </div>
                        <div>
                            <p className="text-xs text-front-muted uppercase">{t("Total")}</p>
                            <p className="mt-1 text-sm font-medium text-front-ink tabular-figures">
                                {money(order.total_amount)}
                            </p>
                        </div>
                        <div>
                            <p className="text-xs text-front-muted uppercase">{t("Received")}</p>
                            <p className="mt-1 text-sm font-medium text-front-ink tabular-figures">{order.receiving_progress}</p>
                        </div>
                    </div>

                    {order.notes && (
                        <div className="rounded-xl border border-front-line bg-front-surface px-4 py-3">
                            <p className="text-xs text-front-muted uppercase">{t("Notes")}</p>
                            <p className="mt-1 text-sm text-front-ink/85">{order.notes}</p>
                        </div>
                    )}

                    <div>
                        <p className="mb-3 text-xs font-medium tracking-wide text-front-muted uppercase">
                           {t("Line items & receiving history")}
                        </p>
                        <div className="overflow-hidden rounded-xl border border-front-line">
                            <table className="w-full border-collapse text-sm">
                                <thead>
                                    <tr className="border-b border-front-line bg-front-surface text-left text-xs font-medium text-front-muted uppercase">
                                        <th scope="col" className="px-3 py-2.5">{t("Product")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Ordered")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Received")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Unit cost")}</th>
                                        <th scope="col" className="px-3 py-2.5">{t("Line total")}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {order.items.map((item) => (
                                        <tr key={item.id} className="border-b border-front-line last:border-b-0">
                                            <td className="px-3 py-2.5 text-front-ink/90">
                                                {item.product}
                                                {item.variant && <span className="text-front-muted"> — {item.variant}</span>}
                                            </td>
                                            <td className="px-3 py-2.5 tabular-figures text-front-muted">{item.quantity}</td>
                                            <td className="px-3 py-2.5 tabular-figures">
                                                <span
                                                    className={
                                                        item.received_quantity >= item.quantity
                                                            ? "font-medium text-front-green"
                                                            : item.received_quantity > 0
                                                              ? "font-medium text-front-accent"
                                                              : "text-front-muted"
                                                    }
                                                >
                                                    {item.received_quantity}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 tabular-figures text-front-muted">
                                                {money(item.unit_cost)}
                                            </td>
                                            <td className="px-3 py-2.5 font-medium tabular-figures text-front-ink/90">
                                                {money(item.line_total)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div className="flex shrink-0 flex-wrap items-center justify-end gap-3 border-t border-front-line px-6 py-4">
                    {order.status === "draft" && (
                        <>
                            {onEdit && <button
                                type="button"
                                onClick={() => onEdit(order)}
                                className="flex items-center gap-1.5 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                            >
                                <Pencil size={14} />
                               {t("Edit")}
                            </button>}
                            {onSend && <button
                                type="button"
                                onClick={() => onSend(order)}
                                className="flex items-center gap-1.5 rounded-full bg-front-accent px-4 py-2 text-sm font-medium text-front-accent-ink"
                            >
                                <Send size={14} />
                               {t("Send to supplier")}
                            </button>}
                        </>
                    )}
                    {(order.status === "sent" || order.status === "partially_received") && (
                        <>
                            {onCancel && <button
                                type="button"
                                onClick={() => onCancel(order)}
                                className="flex items-center gap-1.5 rounded-full border border-red-400/30 px-4 py-2 text-sm font-medium text-red-400 hover:bg-red-400/10"
                            >
                                <XCircle size={14} />
                               {t("Cancel order")}
                            </button>}
                            <button
                                type="button"
                                onClick={() => onReceive(order)}
                                className="flex items-center gap-1.5 rounded-full bg-front-accent px-4 py-2 text-sm font-medium text-front-accent-ink"
                            >
                                <PackageCheck size={14} />
                               {t("Receive stock")}
                            </button>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
