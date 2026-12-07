import { useEffect, useRef } from "react";
import { CheckCircle2, Play, Printer, Trash2 } from "lucide-react";

import PosDialog, { ghostButton, primaryButton } from "@/Components/Pos/PosDialog";
import { formatMoney } from "@/lib/money";

/** Pick which variant of a product to add. */
export function VariantDialog({ product, symbol, inCart, onPick, onClose }) {
    return (
        <PosDialog title={product.name} subtitle="Pick a variant" onClose={onClose}>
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
                                <span className={left <= 0 ? "text-red-400" : "text-front-muted"}>{left <= 0 ? "Out" : `${left} left`}</span>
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
        <PosDialog title="Held carts" subtitle="Resume a parked cart. The current cart must be empty or held first." onClose={onClose}>
            {held.length === 0 ? (
                <p className="py-6 text-center text-sm text-front-muted">No held carts.</p>
            ) : (
                <ul className="divide-y divide-front-line rounded-xl border border-front-line">
                    {held.map((h) => (
                        <li key={h.id} className="flex items-center justify-between gap-3 px-4 py-3">
                            <div>
                                <p className="text-sm text-front-ink">{h.label || h.customer || `Cart #${h.id}`}</p>
                                <p className="text-xs text-front-muted">
                                    {h.items} item{h.items === 1 ? "" : "s"} · {h.user} · {h.created_at}
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <button type="button" onClick={() => onDiscard(h)} aria-label="Discard held cart" className="rounded-lg p-2 text-front-muted hover:bg-red-400/10 hover:text-red-400">
                                    <Trash2 size={15} />
                                </button>
                                <button type="button" onClick={() => onResume(h)} className={`${primaryButton} flex items-center gap-1.5`}>
                                    <Play size={13} /> Resume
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
export function SaleDoneDialog({ sale, symbol, autoPrint, onAutoPrintChange, onNext }) {
    const nextRef = useRef(null);
    useEffect(() => {
        nextRef.current?.focus();
    }, []);

    return (
        <PosDialog
            title={`Sale ${sale.sale_number} complete`}
            onClose={onNext}
            footer={
                <>
                    <a href={`${sale.receipt_url}?print=1`} target="_blank" rel="noreferrer" className={`${ghostButton} flex items-center gap-1.5`}>
                        <Printer size={14} /> Print receipt
                    </a>
                    <button ref={nextRef} type="button" onClick={onNext} className={primaryButton}>
                        New sale (Enter)
                    </button>
                </>
            }
        >
            <div className="py-4 text-center">
                <CheckCircle2 size={40} className="mx-auto text-front-green" />
                <p className="mt-3 text-sm text-front-muted">Total {formatMoney(sale.total, symbol)}</p>
                {sale.change_due > 0 ? (
                    <>
                        <p className="mt-4 text-sm text-front-muted">Change to give</p>
                        <p className="font-display text-5xl font-semibold text-front-ink tabular-nums">{formatMoney(sale.change_due, symbol)}</p>
                    </>
                ) : (
                    <p className="mt-4 font-display text-2xl text-front-ink">No change due</p>
                )}
                {sale.points_earned > 0 && <p className="mt-3 text-sm text-front-green">Customer earned {sale.points_earned} points</p>}
                <label className="mt-6 inline-flex items-center gap-2 text-xs text-front-muted">
                    <input type="checkbox" checked={autoPrint} onChange={(e) => onAutoPrintChange(e.target.checked)} />
                    Open the receipt automatically after each sale
                </label>
            </div>
        </PosDialog>
    );
}
