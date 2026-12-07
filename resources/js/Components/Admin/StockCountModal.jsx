import { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Loader2, Search, X } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import FrontSelect from "@/Components/Front/FrontSelect";
import FrontTextarea from "@/Components/Front/FrontTextarea";
import { FrontButton } from "@/Components/Front/Button";

const SHOWN_LIMIT = 150;

// One line per sellable item: the product itself, or each of its variants.
function countLines(products) {
    return products.flatMap((p) =>
        p.variants?.length
            ? p.variants.map((v) => ({
                  key: `${p.id}:${v.id}`,
                  productId: p.id,
                  variantId: v.id,
                  label: `${p.name} — ${v.name}`,
                  sku: v.sku,
              }))
            : [{ key: `${p.id}:0`, productId: p.id, variantId: null, label: p.name, sku: p.sku }],
    );
}

export default function StockCountModal({ open, onClose, products, branches, stockLevels, defaultBranch }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);

    const [branchId, setBranchId] = useState("");
    const [notes, setNotes] = useState("");
    const [search, setSearch] = useState("");
    const [counts, setCounts] = useState({});
    const [sentKeys, setSentKeys] = useState([]);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState({});

    useEffect(() => {
        if (!open) return;
        const preferred = branches.find((b) => String(b.id) === String(defaultBranch));
        setBranchId(String(preferred?.id ?? branches[0]?.id ?? ""));
        setNotes("");
        setSearch("");
        setCounts({});
        setSentKeys([]);
        setErrors({});
    }, [open, branches, defaultBranch]);

    useGSAP(
        () => {
            if (!open) return;
            gsap.fromTo("[data-backdrop]", { opacity: 0 }, { opacity: 1, duration: 0.3, ease: "power1.out" });
            gsap.fromTo(panelRef.current, { xPercent: 100 }, { xPercent: 0, duration: 0.4, ease: "power3.out" });
        },
        { scope: rootRef, dependencies: [open] },
    );

    const lines = useMemo(() => countLines(products), [products]);

    const systemQty = useMemo(() => {
        const map = {};
        stockLevels
            .filter((l) => String(l.branch_id) === String(branchId))
            .forEach((l) => {
                map[`${l.product_id}:${l.variant_id ?? 0}`] = l.quantity;
            });
        return map;
    }, [stockLevels, branchId]);

    if (!open) return null;

    const term = search.trim().toLowerCase();
    const matching = term
        ? lines.filter((l) => l.label.toLowerCase().includes(term) || (l.sku ?? "").toLowerCase().includes(term))
        : lines;
    const shown = matching.slice(0, SHOWN_LIMIT);
    const entered = lines.filter((l) => counts[l.key] !== undefined && counts[l.key] !== "");
    const changed = entered.filter((l) => Number(counts[l.key]) !== (systemQty[l.key] ?? 0));

    const changeBranch = (value) => {
        // System quantities differ per branch, so counts typed for another branch don't carry over.
        if (entered.length && !confirm("Switching branch clears the counts you've entered. Continue?")) return;
        setBranchId(value);
        setCounts({});
    };

    const submit = (e) => {
        e.preventDefault();
        setErrors({});
        setProcessing(true);
        setSentKeys(entered.map((l) => l.key));

        router.post(
            route("admin.inventory.counts.store"),
            {
                branch_id: branchId,
                notes,
                lines: entered.map((l) => ({
                    product_id: l.productId,
                    variant_id: l.variantId,
                    counted: counts[l.key],
                })),
            },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onSuccess: () => onClose(),
                onError: (err) => setErrors(err),
            },
        );
    };

    const lineError = (key) => {
        const i = sentKeys.indexOf(key);
        if (i === -1) return null;
        return errors[`lines.${i}.counted`] || errors[`lines.${i}.variant_id`] || errors[`lines.${i}.product_id`] || null;
    };

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 flex">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-xl flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-center justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <h2 className="font-display text-xl font-medium text-front-ink">Count stock</h2>
                        <p className="mt-0.5 text-xs text-front-muted">
                            Enter what's on the shelf. Only the lines you fill in are counted; differences are recorded as stock movements.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close panel"
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <X size={18} />
                    </button>
                </div>

                <form id="count-form" onSubmit={submit} noValidate className="flex flex-1 flex-col gap-4 overflow-hidden px-6 py-5">
                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <InputLabel value="Branch" className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
                            <FrontSelect value={branchId} onChange={(e) => changeBranch(e.target.value)} className="mt-2">
                                {branches.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </FrontSelect>
                        </div>
                        <div>
                            <InputLabel value="Find item" className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
                            <div className="relative mt-2">
                                <Search size={14} className="absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
                                <input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Name or SKU"
                                    className="w-full rounded-lg border border-front-line bg-front-bg py-2 pr-3 pl-8 text-sm text-front-ink outline-none focus:border-front-accent"
                                />
                            </div>
                        </div>
                    </div>
                    {(errors.branch_id || errors.lines) && <p className="text-sm text-red-400">{errors.branch_id || errors.lines}</p>}

                    <div className="min-h-0 flex-1 overflow-y-auto rounded-xl border border-front-line">
                        <table className="w-full text-sm">
                            <thead className="sticky top-0 bg-front-surface text-xs text-front-muted uppercase">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium">Item</th>
                                    <th className="px-3 py-2 text-right font-medium">System</th>
                                    <th className="w-24 px-3 py-2 text-right font-medium">Counted</th>
                                    <th className="w-16 px-3 py-2 text-right font-medium">Diff</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-front-line">
                                {shown.map((l) => {
                                    const system = systemQty[l.key] ?? 0;
                                    const value = counts[l.key] ?? "";
                                    const diff = value === "" ? null : Number(value) - system;
                                    const error = lineError(l.key);
                                    return (
                                        <tr key={l.key}>
                                            <td className="px-3 py-2">
                                                <p className="text-front-ink">{l.label}</p>
                                                <p className="text-xs text-front-muted">{l.sku}</p>
                                                {error && <p className="text-xs text-red-400">{error}</p>}
                                            </td>
                                            <td className="px-3 py-2 text-right text-front-muted tabular-nums">{system}</td>
                                            <td className="px-3 py-2 text-right">
                                                <input
                                                    type="number"
                                                    min="0"
                                                    value={value}
                                                    onChange={(e) => setCounts((prev) => ({ ...prev, [l.key]: e.target.value }))}
                                                    aria-label={`Counted quantity of ${l.label}`}
                                                    className="w-20 rounded-lg border border-front-line bg-front-bg px-2 py-1 text-right text-sm text-front-ink outline-none focus:border-front-accent"
                                                />
                                            </td>
                                            <td
                                                className={`px-3 py-2 text-right tabular-nums ${
                                                    diff > 0 ? "text-front-green" : diff < 0 ? "text-red-400" : "text-front-muted"
                                                }`}
                                            >
                                                {diff === null ? "" : diff > 0 ? `+${diff}` : diff}
                                            </td>
                                        </tr>
                                    );
                                })}
                                {shown.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className="px-3 py-6 text-center text-front-muted">
                                            No items match.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                        {matching.length > SHOWN_LIMIT && (
                            <p className="px-3 py-2 text-center text-xs text-front-muted">
                                Showing {SHOWN_LIMIT} of {matching.length}. Search to find the rest; counts you've entered are kept.
                            </p>
                        )}
                    </div>

                    <div>
                        <InputLabel value="Notes (optional)" className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
                        <FrontTextarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={2} className="mt-2" />
                    </div>
                </form>

                <div className="flex shrink-0 items-center justify-between gap-3 border-t border-front-line px-6 py-4">
                    <p className="text-xs text-front-muted">
                        {entered.length} counted · {changed.length} differ
                    </p>
                    <div className="flex items-center gap-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                        >
                            Cancel
                        </button>
                        <FrontButton type="submit" form="count-form" disabled={processing || entered.length === 0}>
                            {processing ? (
                                <>
                                    <Loader2 size={15} className="animate-spin" />
                                    Saving
                                </>
                            ) : (
                                "Save count"
                            )}
                        </FrontButton>
                    </div>
                </div>
            </div>
        </div>
    );
}
