import { useEffect } from "react";
import { Head } from "@inertiajs/react";
import { Printer } from "lucide-react";

import { METHOD_LABELS } from "@/lib/money";

/**
 * A till receipt sized for 58 mm or 80 mm thermal paper (Settings → Receipt).
 * Lines show the full price; discounts and VAT come after, so the column adds up:
 * items − discounts (+ VAT when it is added on top) = total.
 */
export default function Receipt({ sale, store, autoPrint }) {
    const narrow = store.paper === "58";
    const money = (value) => Number(value || 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const itemsTotal = sale.items.reduce((sum, i) => sum + i.gross, 0);
    const vatRates = [...new Set(sale.items.filter((i) => i.tax > 0).map((i) => i.tax_rate))];

    useEffect(() => {
        if (!autoPrint) return;
        const timer = window.setTimeout(() => window.print(), 300);
        return () => window.clearTimeout(timer);
    }, [autoPrint]);

    return (
        <div className="min-h-screen bg-neutral-200 py-8 print:bg-white print:py-0">
            <Head title={`Receipt ${sale.sale_number}`} />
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
                    <Printer size={14} /> Print
                </button>
                <button type="button" onClick={() => window.close()} className="rounded-full border border-neutral-400 px-4 py-2 text-sm text-neutral-800">
                    Close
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
                    {(sale.branch?.phone || store.phone) && <p>Tel {sale.branch?.phone || store.phone}</p>}
                    {store.header && <p className="mt-1 whitespace-pre-line">{store.header}</p>}
                </header>

                <Rule />
                <Pair left={sale.sale_number} right={sale.sold_at} />
                {sale.cashier && <p>Cashier: {sale.cashier}</p>}
                {sale.customer && (
                    <p>
                        Customer: {sale.customer.name}
                        {sale.customer.phone && ` (${sale.customer.phone})`}
                    </p>
                )}
                {sale.status !== "completed" && <p className="mt-1 text-center font-bold uppercase">*** {sale.status} ***</p>}
                <Rule />

                {sale.items.map((item, i) => (
                    <div key={i} className="mb-1">
                        <p className="break-words">{item.name}</p>
                        <Pair left={`  ${item.quantity} x ${money(item.unit_price)}`} right={money(item.gross)} />
                        {item.refunded_quantity > 0 && <p className="pl-2">  returned {item.refunded_quantity}</p>}
                    </div>
                ))}

                <Rule />
                <Pair left="Items" right={money(itemsTotal)} />
                {sale.discount_total > 0 && <Pair left="Discount" right={`-${money(sale.discount_total)}`} />}
                {sale.tax_total > 0 && !store.tax_inclusive && <Pair left={`VAT${vatRates.length === 1 ? ` ${vatRates[0]}%` : ""}`} right={money(sale.tax_total)} />}
                <div className="mt-1 text-[1.2em] font-bold">
                    <Pair left={`TOTAL ${store.currency}`} right={money(sale.total)} />
                </div>
                {sale.tax_total > 0 && store.tax_inclusive && (
                    <p>
                        Includes VAT{vatRates.length === 1 ? ` ${vatRates[0]}%` : ""} of {money(sale.tax_total)}
                    </p>
                )}

                <Rule />
                {sale.payments.map((p, i) => (
                    <Pair key={i} left={METHOD_LABELS[p.method] ?? p.method} right={money(p.method === "cash" && sale.amount_tendered ? sale.amount_tendered : p.amount)} />
                ))}
                {sale.change_due > 0 && <Pair left="Change" right={money(sale.change_due)} />}
                {sale.refunded_total > 0 && <Pair left="Refunded" right={`-${money(sale.refunded_total)}`} />}

                {sale.customer && (sale.points_earned > 0 || sale.points_redeemed > 0 || sale.customer.due > 0) && (
                    <>
                        <Rule />
                        {sale.points_redeemed > 0 && <Pair left="Points used" right={sale.points_redeemed} />}
                        {sale.points_earned > 0 && <Pair left="Points earned" right={sale.points_earned} />}
                        <Pair left="Points balance" right={sale.customer.points} />
                        {sale.customer.due > 0 && <Pair left="Amount owed" right={money(sale.customer.due)} />}
                    </>
                )}

                <Rule />
                <p className="text-center whitespace-pre-line">{store.footer || "Thank you for shopping with us."}</p>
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
