import { useEffect } from "react";
import { Head } from "@inertiajs/react";
import { Printer } from "lucide-react";

import { METHOD_LABELS } from "@/lib/money";
import { banglaDigits } from "@/lib/locale";

import { t, tIn } from "@/lib/i18n";
/**
 * A till receipt sized for 58 mm or 80 mm thermal paper (Settings → Receipt).
 * Lines show the full price; discounts and VAT come after, so the column adds up:
 * items − discounts (+ VAT when it is added on top) = total.
 */
export default function Receipt({ sale, store, autoPrint }) {
    // The receipt is printed in the store's receipt language; the buttons around it in yours.
    // Numbers in Bangla digits when the store asks for them (Settings → Receipt);
    // the invoice number stays in Latin digits so it can be looked up.
    const d = (value) => (store.bangla_digits ? banglaDigits(value) : value);
    const r = (text, vars) => d(tIn(store.locale, text, vars));
    const narrow = store.paper === "58";
    const money = (value) => d(Number(value || 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    const itemsTotal = sale.items.reduce((sum, i) => sum + i.gross, 0);
    const vatRates = [...new Set(sale.items.filter((i) => i.tax > 0).map((i) => i.tax_rate))];

    useEffect(() => {
        if (!autoPrint) return;
        const timer = window.setTimeout(() => window.print(), 300);
        return () => window.clearTimeout(timer);
    }, [autoPrint]);

    return (
        <div className="min-h-screen bg-neutral-200 py-8 print:bg-white print:py-0">
            <Head title={t("Receipt {sale_number}", { sale_number: sale.sale_number })} />
            <style>{`
                @page { size: ${narrow ? "58mm" : "80mm"} auto; margin: 0; }
                @media print { body { background: #fff; } }
            `}</style>

            <div className="mx-auto mb-4 flex justify-center gap-2 print:hidden" style={{ width: narrow ? "58mm" : "80mm" }}>
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="flex items-center gap-1.5 rounded-full bg-neutral-900 px-4 py-2 text-sm font-medium text-white"
                >
                    <Printer size={14} /> {t("Print")}
                </button>
                <button type="button" onClick={() => window.close()} className="rounded-full border border-neutral-400 px-4 py-2 text-sm text-neutral-800">
                   {t("Close")}
                </button>
            </div>

            <article
                className="mx-auto bg-white font-mono text-black shadow print:shadow-none"
                style={{ width: narrow ? "58mm" : "80mm", padding: narrow ? "3mm" : "4mm", fontSize: narrow ? "10px" : "11.5px", lineHeight: 1.35 }}
            >
                <header className="text-center">
                    {store.logo_url && <img src={store.logo_url} alt="" className="mx-auto mb-1 max-h-14 object-contain grayscale" />}
                    <p className="text-[1.25em] font-bold">{store.name}</p>
                    {sale.branch?.name && <p>{sale.branch.name}</p>}
                    {(sale.branch?.address || store.address) && <p>{sale.branch?.address || store.address}</p>}
                    {(sale.branch?.phone || store.phone) && <p>{r("Tel")} {d(sale.branch?.phone || store.phone)}</p>}
                    {store.header && <p className="mt-1 whitespace-pre-line">{store.header}</p>}
                </header>

                <Rule />
                <Pair left={sale.sale_number} right={d(sale.sold_at)} />
                {sale.cashier && <p>{r("Cashier: {cashier}", { cashier: sale.cashier })}</p>}
                {sale.customer && (
                    <p>
                       {r("Customer:")} {sale.customer.name}
                        {sale.customer.phone && ` (${d(sale.customer.phone)})`}
                    </p>
                )}
                {sale.status !== "completed" && <p className="mt-1 text-center font-bold uppercase">*** {sale.status} ***</p>}
                <Rule />

                {sale.items.map((item, i) => (
                    <div key={i} className="mb-1">
                        <p className="break-words">{item.name}</p>
                        <Pair left={`  ${d(item.quantity)} x ${money(item.unit_price)}`} right={money(item.gross)} />
                        {item.refunded_quantity > 0 && <p className="pl-2">  {r("returned {refunded_quantity}", { refunded_quantity: item.refunded_quantity })}</p>}
                    </div>
                ))}

                <Rule />
                <Pair left={r("Items")} right={money(itemsTotal)} />
                {sale.discount_total > 0 && <Pair left={r("Discount")} right={`-${money(sale.discount_total)}`} />}
                {sale.tax_total > 0 && !store.tax_inclusive && <Pair left={`${r("VAT")}${vatRates.length === 1 ? ` ${d(vatRates[0])}%` : ""}`} right={money(sale.tax_total)} />}
                <div className="mt-1 text-[1.2em] font-bold">
                    <Pair left={`${r("TOTAL")} ${store.currency}`} right={money(sale.total)} />
                </div>
                {sale.tax_total > 0 && store.tax_inclusive && (
                    <p>
                       {vatRates.length === 1 ? r("Includes VAT {rate}% of {amount}", { rate: vatRates[0], amount: money(sale.tax_total) }) : r("Includes VAT of {amount}", { amount: money(sale.tax_total) })}
                    </p>
                )}

                <Rule />
                {sale.payments.map((p, i) => (
                    <Pair key={i} left={r(METHOD_LABELS[p.method] ?? p.method)} right={money(p.method === "cash" && sale.amount_tendered ? sale.amount_tendered : p.amount)} />
                ))}
                {sale.change_due > 0 && <Pair left={r("Change")} right={money(sale.change_due)} />}
                {sale.refunded_total > 0 && <Pair left={r("Refunded")} right={`-${money(sale.refunded_total)}`} />}

                {sale.customer && (sale.points_earned > 0 || sale.points_redeemed > 0 || sale.customer.due > 0) && (
                    <>
                        <Rule />
                        {sale.points_redeemed > 0 && <Pair left={r("Points used")} right={d(sale.points_redeemed)} />}
                        {sale.points_earned > 0 && <Pair left={r("Points earned")} right={d(sale.points_earned)} />}
                        <Pair left={r("Points balance")} right={d(sale.customer.points)} />
                        {sale.customer.due > 0 && <Pair left={r("Amount owed")} right={money(sale.customer.due)} />}
                    </>
                )}

                <Rule />
                <p className="text-center whitespace-pre-line">{store.footer || r("Thank you for shopping with us.")}</p>
            </article>
        </div>
    );
}

function Pair({ left, right }) {
    return (
        <div className="flex justify-between gap-2">
            <span className="min-w-0 break-words">{left}</span>
            <span className="shrink-0 text-right tabular-nums">{right}</span>
        </div>
    );
}

function Rule() {
    return <div className="my-1.5 border-t border-dashed border-black" />;
}
