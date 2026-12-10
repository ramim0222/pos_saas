import { useEffect, useRef } from "react";
import { CheckCircle2, Play, Printer, Trash2 } from "lucide-react";

import PosDialog, { ghostButton, primaryButton } from "@/Components/Pos/PosDialog";
import { plural, t } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";

/** Pick which variant of a product to add. */
export function VariantDialog({ product, symbol, inCart, onPick, onClose }) {
    return (
        <PosDialog title={product.name} subtitle={t("Pick a variant")} onClose={onClose}>
            <div className="grid grid-cols-2 gap-2">
                {product.variants.map((v) => {
                    const left = v.stock - (inCart[`${product.id}:${v.id}`] ?? 0);
                    return (
                        <button
                            key={v.id}
                            type="button"
                            disabled={left <= 0}
                            onClick={() => onPick(v)}
                            className="rounded-xl border border-front-line p-3 text-left hover:border-front-accent disabled:opacity-40"
                        >
                            <span className="block text-sm font-medium text-front-ink">{v.name}</span>
                            <span className="block text-xs text-front-muted">{v.sku}</span>
                            <span className="mt-1 flex justify-between text-sm">
                                <span className="text-front-ink tabular-nums">{formatMoney(v.price, symbol)}</span>
                                <span className={left <= 0 ? "text-red-400" : "text-front-muted"}>{left <= 0 ? t("Out") : t("{left} left", { left: left })}</span>
                            </span>
                        </button>
                    );
                })}
            </div>
        </PosDialog>
    );
}

/** Carts parked for later at this branch. */
export function HeldDialog({ held, onResume, onDiscard, onClose }) {
    return (
        <PosDialog title={t("Held carts")} subtitle={t("Resume a parked cart. The current cart must be empty or held first.")} onClose={onClose}>
            {held.length === 0 ? (
                <p className="py-6 text-center text-sm text-front-muted">{t("No held carts.")}</p>
            ) : (
                <ul className="divide-y divide-front-line rounded-xl border border-front-line">
                    {held.map((h) => (
                        <li key={h.id} className="flex items-center justify-between gap-3 px-4 py-3">
                            <div>
                                <p className="text-sm text-front-ink">{h.label || h.customer || t("Cart #{id}", { id: h.id })}</p>
                                <p className="text-xs text-front-muted">
                                    {plural(h.items, "{count} item", "{count} items")} · {h.user} · {h.created_at}
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <button type="button" onClick={() => onDiscard(h)} aria-label={t("Discard held cart")} className="rounded-lg p-2 text-front-muted hover:bg-red-400/10 hover:text-red-400">
                                    <Trash2 size={15} />
                                </button>
                                <button type="button" onClick={() => onResume(h)} className={`${primaryButton} flex items-center gap-1.5`}>
                                    <Play size={13} /> {t("Resume")}
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </PosDialog>
    );
}

/** Sale done: show the change in big type, print, then start the next sale. */
export function SaleDoneDialog({ sale, symbol, autoPrint, onAutoPrintChange, onNext, onPrintOffline }) {
    const nextRef = useRef(null);
    useEffect(() => {
        nextRef.current?.focus();
    }, []);

    return (
        <PosDialog
            title={sale.offline ? t("Sale saved offline") : t("Sale {number} complete", { number: sale.sale_number })}
            onClose={onNext}
            footer={
                <>
                    {sale.offline ? (
                        <button type="button" onClick={onPrintOffline} className={`${ghostButton} flex items-center gap-1.5`}>
                            <Printer size={14} /> {t("Print receipt")}
                        </button>
                    ) : (
                        <a href={`${sale.receipt_url}?print=1`} target="_blank" rel="noreferrer" className={`${ghostButton} flex items-center gap-1.5`}>
                            <Printer size={14} /> {t("Print receipt")}
                        </a>
                    )}
                    <button ref={nextRef} type="button" onClick={onNext} className={primaryButton}>
                        {t("New sale (Enter)")}
                    </button>
                </>
            }
        >
            <div className="py-4 text-center">
                <CheckCircle2 size={40} className="mx-auto text-front-green" />
                {sale.offline && (
                    <p className="mx-auto mt-3 max-w-sm rounded-lg bg-amber-400/10 px-3 py-2 text-xs text-amber-300">
                        {t("Saved on this device. It will be sent and given an invoice number when the connection is back.")}
                    </p>
                )}
                <p className="mt-3 text-sm text-front-muted">{t("Total {amount}", { amount: formatMoney(sale.total, symbol) })}</p>
                {sale.change_due > 0 ? (
                    <>
                        <p className="mt-4 text-sm text-front-muted">{t("Change to give")}</p>
                        <p className="font-display text-5xl font-semibold text-front-ink tabular-nums">{formatMoney(sale.change_due, symbol)}</p>
                    </>
                ) : (
                    <p className="mt-4 font-display text-2xl text-front-ink">{t("No change due")}</p>
                )}
                {sale.points_earned > 0 && <p className="mt-3 text-sm text-front-green">{t("Customer earned {count} points", { count: sale.points_earned })}</p>}
                <label className="mt-6 inline-flex items-center gap-2 text-xs text-front-muted">
                    <input type="checkbox" checked={autoPrint} onChange={(e) => onAutoPrintChange(e.target.checked)} />
                    {t("Open the receipt automatically after each sale")}
                </label>
            </div>
        </PosDialog>
    );
}
