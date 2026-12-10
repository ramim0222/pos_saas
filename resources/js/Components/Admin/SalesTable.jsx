import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Eye } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";
import { METHOD_LABELS } from "@/lib/money";
import { money } from "@/lib/locale";


import { t } from "@/lib/i18n";
export default function SalesTable({ sales, onView }) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.fromTo(
                "[data-sale-row]",
                { opacity: 0, y: 8 },
                { opacity: 1, y: 0, duration: 0.35, stagger: 0.03, ease: "power2.out" },
            );
        },
        { scope: rootRef, dependencies: [sales], revertOnUpdate: true },
    );

    if (sales.length === 0) {
        return (
            <div className="rounded-2xl border border-dashed border-front-line p-12 text-center">
                <p className="text-sm text-front-muted">{t("No transactions match these filters.")}</p>
            </div>
        );
    }

    return (
        <div ref={rootRef} className="overflow-x-auto rounded-2xl border border-front-line bg-front-surface">
            <table className="w-full min-w-[960px] border-collapse">
                <thead>
                    <tr className="border-b border-front-line text-left text-xs font-medium text-front-muted uppercase">
                        <th scope="col" className="px-4 py-3">{t("Sale #")}</th>
                        <th scope="col" className="px-4 py-3">{t("Date/time")}</th>
                        <th scope="col" className="px-4 py-3">{t("Branch")}</th>
                        <th scope="col" className="px-4 py-3">{t("Cashier")}</th>
                        <th scope="col" className="px-4 py-3">{t("Customer")}</th>
                        <th scope="col" className="px-4 py-3">{t("Items")}</th>
                        <th scope="col" className="px-4 py-3">{t("Total")}</th>
                        <th scope="col" className="px-4 py-3">{t("Payment")}</th>
                        <th scope="col" className="px-4 py-3">{t("Status")}</th>
                        <th scope="col" className="px-4 py-3" />
                    </tr>
                </thead>
                <tbody>
                    {sales.map((sale) => (
                        <tr key={sale.id} data-sale-row className="border-b border-front-line last:border-b-0 hover:bg-front-bg/60">
                            <td className="px-4 py-3">
                                <button
                                    type="button"
                                    onClick={() => onView(sale)}
                                    className="text-sm font-medium text-front-ink hover:text-front-accent"
                                >
                                    {sale.sale_number}
                                </button>
                                {sale.offline && (
                                    <span
                                        title={sale.sync_issues.length ? t("Sold offline; needs a look") : t("Sold offline")}
                                        className={`ml-2 rounded-full px-2 py-0.5 text-[10px] font-medium ${sale.sync_issues.length ? "bg-amber-400/20 text-amber-300" : "bg-front-surface-2 text-front-muted"}`}
                                    >
                                        {sale.sync_issues.length ? t("Offline · check") : t("Offline")}
                                    </span>
                                )}
                            </td>
                            <td className="px-4 py-3 text-sm text-front-muted">{sale.sold_at}</td>
                            <td className="px-4 py-3 text-sm text-front-muted">{sale.branch}</td>
                            <td className="px-4 py-3 text-sm text-front-muted">{sale.cashier}</td>
                            <td className="px-4 py-3 text-sm text-front-muted">{sale.customer?.name ?? t("Walk-in")}</td>
                            <td className="px-4 py-3 text-sm text-front-ink/85 tabular-figures">{sale.items_count}</td>
                            <td className="px-4 py-3 text-sm font-medium text-front-ink/90 tabular-figures">
                                {money(sale.total)}
                            </td>
                            <td className="px-4 py-3 text-sm text-front-muted">
                                {sale.payment_methods.map((m) => t(METHOD_LABELS[m] ?? m)).join(" + ") || "—"}
                            </td>
                            <td className="px-4 py-3">
                                <StatusBadge status={sale.status} />
                            </td>
                            <td className="px-4 py-3">
                                <button
                                    type="button"
                                    onClick={() => onView(sale)}
                                    aria-label={t("View {sale_number}", { sale_number: sale.sale_number })}
                                    className="rounded-lg p-1.5 text-front-muted hover:bg-front-bg hover:text-front-ink"
                                >
                                    <Eye size={14} />
                                </button>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
