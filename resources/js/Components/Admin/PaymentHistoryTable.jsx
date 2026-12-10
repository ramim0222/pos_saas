import { useRef } from "react";
import { Link } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { FileText } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";

import { t } from "@/lib/i18n";
export default function PaymentHistoryTable({ payments }) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            if (payments.length <= 8) {
                gsap.fromTo(
                    "[data-payment-row]",
                    { opacity: 0, y: 8 },
                    { opacity: 1, y: 0, duration: 0.35, stagger: 0.05, ease: "power2.out" },
                );
            } else {
                gsap.from(rootRef.current, { opacity: 0, duration: 0.4, ease: "power2.out" });
            }
        },
        { scope: rootRef },
    );

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6">
            <p className="font-display text-lg font-medium text-front-ink">{t("Payment history")}</p>
            <p className="mb-5 text-xs text-front-muted">{t("Every payment towards your subscription. Paid ones have an invoice.")}</p>

            {payments.length === 0 ? (
                <p className="py-8 text-center text-sm text-front-muted">{t("No payments yet.")}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] border-collapse">
                        <thead>
                            <tr className="border-b border-front-line text-left text-xs font-medium text-front-muted uppercase">
                                <th scope="col" className="px-4 py-3">{t("Date")}</th>
                                <th scope="col" className="px-4 py-3">{t("For")}</th>
                                <th scope="col" className="px-4 py-3">{t("Amount")}</th>
                                <th scope="col" className="px-4 py-3">{t("Period")}</th>
                                <th scope="col" className="px-4 py-3">{t("Transaction ID")}</th>
                                <th scope="col" className="px-4 py-3">{t("Status")}</th>
                                <th scope="col" className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody>
                            {payments.map((payment) => (
                                <tr key={payment.id} data-payment-row className="border-b border-front-line last:border-b-0">
                                    <td className="px-4 py-3 text-sm text-front-ink/90">{payment.date}</td>
                                    <td className="px-4 py-3 text-sm text-front-ink/90">
                                        {payment.plan}
                                        {payment.purpose === "upgrade" && <span className="text-front-muted"> {t("(upgrade)")}</span>}
                                        <span className="block text-xs text-front-muted">{t(payment.method)}</span>
                                    </td>
                                    <td className="px-4 py-3 text-sm font-medium tabular-figures text-front-ink/90">
                                        ৳ {payment.amount.toLocaleString("en-US")}
                                    </td>
                                    <td className="px-4 py-3 text-sm text-front-muted">{payment.period ?? "—"}</td>
                                    <td className="px-4 py-3 text-sm tabular-figures text-front-muted">{payment.transaction_id ?? "—"}</td>
                                    <td className="px-4 py-3">
                                        <StatusBadge status={payment.status} />
                                        {payment.status === "failed" && payment.failure_reason && (
                                            <span className="mt-1 block max-w-[14rem] text-xs text-front-muted">{payment.failure_reason}</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3">
                                        {payment.status === "paid" && (
                                            <Link
                                                href={route("admin.billing.invoice", payment.id)}
                                                aria-label={t("Invoice {invoice_number}", { invoice_number: payment.invoice_number })}
                                                className="flex w-fit items-center gap-1.5 rounded-full border border-front-line px-3 py-1.5 text-xs font-medium text-front-ink hover:border-front-accent"
                                            >
                                                <FileText size={12} />
                                               {t("Invoice")}
                                            </Link>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
