import { Head, Link } from "@inertiajs/react";
import { ArrowLeft, Printer } from "lucide-react";

import { t } from "@/lib/i18n";
const money = (n) => Number(n || 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** An A4 invoice for one subscription payment. */
export default function Invoice({ invoice, customer, seller }) {
    const description =
        invoice.purpose === "upgrade"
            ? `Upgrade to ${invoice.plan} for the rest of the current period`
            : `${invoice.plan} plan, billed ${invoice.billing_cycle ?? "monthly"}`;

    return (
        <div className="min-h-screen bg-neutral-200 py-8 print:bg-white print:py-0">
            <Head title={t("Invoice {number}", { number: invoice.number })} />
            <style>{`@page { size: A4; margin: 16mm; } @media print { body { background: #fff; } }`}</style>

            <div className="mx-auto mb-4 flex max-w-3xl justify-between gap-2 px-4 print:hidden">
                <Link
                    href={route("admin.billing.index")}
                    className="flex items-center gap-1.5 rounded-full border border-neutral-400 px-4 py-2 text-sm text-neutral-800"
                >
                    <ArrowLeft size={14} /> {t("Billing")}
                </Link>
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="flex items-center gap-1.5 rounded-full bg-neutral-900 px-4 py-2 text-sm font-medium text-white"
                >
                    <Printer size={14} /> {t("Print or save as PDF")}
                </button>
            </div>

            <article className="mx-auto max-w-3xl bg-white p-10 text-sm text-neutral-900 shadow print:max-w-none print:p-0 print:shadow-none">
                <header className="flex flex-wrap items-start justify-between gap-6">
                    <div>
                        <p className="text-2xl font-bold">{seller.name}</p>
                        <p className="text-neutral-500">{t("Point of sale for shops")}</p>
                    </div>
                    <div className="text-right">
                        <p className="text-xl font-semibold tracking-wide">{t("INVOICE")}</p>
                        <p className="mt-1 font-mono">{invoice.number}</p>
                        <p className="text-neutral-500">{t("Paid {paid_at}", { paid_at: invoice.paid_at })}</p>
                    </div>
                </header>

                <section className="mt-10">
                    <p className="text-xs font-semibold tracking-wide text-neutral-500 uppercase">{t("Billed to")}</p>
                    <p className="mt-1 font-medium">{customer.name}</p>
                    {customer.address && <p className="whitespace-pre-line">{customer.address}</p>}
                    {customer.phone && <p>{customer.phone}</p>}
                    {customer.email && <p>{customer.email}</p>}
                </section>

                <table className="mt-10 w-full border-collapse">
                    <thead>
                        <tr className="border-b-2 border-neutral-900 text-left text-xs tracking-wide uppercase">
                            <th className="py-2">{t("Description")}</th>
                            <th className="py-2">{t("Period")}</th>
                            <th className="py-2 text-right">{t("Amount (BDT)")}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr className="border-b border-neutral-200">
                            <td className="py-3">{description}</td>
                            <td className="py-3">{invoice.period ?? "—"}</td>
                            <td className="py-3 text-right tabular-nums">{money(invoice.amount)}</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td />
                            <td className="pt-4 font-semibold">{t("Total paid")}</td>
                            <td className="pt-4 text-right text-base font-semibold tabular-nums">৳ {money(invoice.amount)}</td>
                        </tr>
                    </tfoot>
                </table>

                <section className="mt-10 grid grid-cols-2 gap-4 rounded border border-neutral-200 p-4">
                    <div>
                        <p className="text-xs text-neutral-500 uppercase">{t("Payment method")}</p>
                        <p className="mt-0.5">{t(invoice.method)}</p>
                    </div>
                    <div>
                        <p className="text-xs text-neutral-500 uppercase">{t("Transaction ID")}</p>
                        <p className="mt-0.5 font-mono">{invoice.transaction_id ?? "—"}</p>
                    </div>
                </section>

                <p className="mt-10 text-xs text-neutral-500">{t("Thank you for your payment. This invoice was generated electronically and is valid without a signature.")}</p>
            </article>
        </div>
    );
}
