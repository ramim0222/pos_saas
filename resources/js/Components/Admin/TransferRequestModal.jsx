import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Loader2, X } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import FrontSelect from "@/Components/Front/FrontSelect";
import FrontTextarea from "@/Components/Front/FrontTextarea";
import { FrontButton } from "@/Components/Front/Button";

const labelClass = "!text-xs !font-medium !tracking-wide !text-front-muted uppercase";

/**
 * Ask another branch for stock. `branches` are the branches the user works at
 * (where the stock goes); `allBranches` are every active branch it can come from.
 * The sending side approves it on the Branches page.
 */
export default function TransferRequestModal({ open, onClose, products, branches, allBranches, presetProduct }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);

    const [productId, setProductId] = useState("");
    const [variantId, setVariantId] = useState("");
    const [toBranchId, setToBranchId] = useState("");
    const [fromBranchId, setFromBranchId] = useState("");
    const [quantity, setQuantity] = useState("");
    const [notes, setNotes] = useState("");
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState({});

    useEffect(() => {
        if (!open) return;
        const to = String(branches[0]?.id ?? "");
        setProductId(presetProduct?.id ? String(presetProduct.id) : "");
        setVariantId("");
        setToBranchId(to);
        setFromBranchId(String(allBranches.find((b) => String(b.id) !== to)?.id ?? ""));
        setQuantity("");
        setNotes("");
        setErrors({});
    }, [open, presetProduct, branches, allBranches]);

    useGSAP(
        () => {
            if (!open) return;
            gsap.fromTo("[data-backdrop]", { opacity: 0 }, { opacity: 1, duration: 0.3, ease: "power1.out" });
            gsap.fromTo(panelRef.current, { xPercent: 100 }, { xPercent: 0, duration: 0.4, ease: "power3.out" });
        },
        { scope: rootRef, dependencies: [open] },
    );

    if (!open) return null;

    const product = products.find((p) => p.id === Number(productId));
    const sources = allBranches.filter((b) => String(b.id) !== toBranchId);

    const submit = (e) => {
        e.preventDefault();
        setErrors({});
        setProcessing(true);

        router.post(
            route("admin.inventory.transfer-requests.store"),
            {
                product_id: productId,
                variant_id: variantId || null,
                from_branch_id: fromBranchId,
                to_branch_id: toBranchId,
                quantity,
                notes,
            },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onSuccess: () => onClose(),
                onError: (err) => setErrors(err),
            },
        );
    };

    const error = (key) => errors[key] && <p className="mt-2 text-sm text-red-400">{errors[key]}</p>;

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 flex">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-lg flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-center justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <h2 className="font-display text-xl font-medium text-front-ink">Request stock</h2>
                        <p className="mt-0.5 text-xs text-front-muted">
                            The other branch approves it on the Branches page; stock moves only then.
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

                <form id="transfer-request-form" onSubmit={submit} noValidate className="flex-1 space-y-5 overflow-y-auto px-6 py-6">
                    <div>
                        <InputLabel value="Product" className={labelClass} />
                        <FrontSelect
                            value={productId}
                            onChange={(e) => {
                                setProductId(e.target.value);
                                setVariantId("");
                            }}
                            className="mt-2"
                        >
                            <option value="">Select a product</option>
                            {products.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.name} ({p.sku})
                                </option>
                            ))}
                        </FrontSelect>
                        {error("product_id")}
                    </div>

                    {product?.variants?.length > 0 && (
                        <div>
                            <InputLabel value="Variant" className={labelClass} />
                            <FrontSelect value={variantId} onChange={(e) => setVariantId(e.target.value)} className="mt-2">
                                <option value="">Select a variant</option>
                                {product.variants.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name} ({v.sku})
                                    </option>
                                ))}
                            </FrontSelect>
                            {error("variant_id")}
                        </div>
                    )}

                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <InputLabel value="Send to" className={labelClass} />
                            <FrontSelect
                                value={toBranchId}
                                onChange={(e) => {
                                    setToBranchId(e.target.value);
                                    if (fromBranchId === e.target.value) setFromBranchId("");
                                }}
                                className="mt-2"
                            >
                                {branches.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </FrontSelect>
                            {error("to_branch_id")}
                        </div>
                        <div>
                            <InputLabel value="Ask from" className={labelClass} />
                            <FrontSelect value={fromBranchId} onChange={(e) => setFromBranchId(e.target.value)} className="mt-2">
                                <option value="">Select a branch</option>
                                {sources.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </FrontSelect>
                            {error("from_branch_id")}
                        </div>
                    </div>

                    <div>
                        <InputLabel value="Quantity" className={labelClass} />
                        <input
                            type="number"
                            min="1"
                            value={quantity}
                            onChange={(e) => setQuantity(e.target.value)}
                            className="mt-2 w-full rounded-lg border border-front-line bg-front-bg px-3 py-2.5 text-sm text-front-ink outline-none focus:border-front-accent"
                        />
                        {error("quantity")}
                    </div>

                    <div>
                        <InputLabel value="Notes (optional)" className={labelClass} />
                        <FrontTextarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={3} className="mt-2" />
                    </div>
                </form>

                <div className="flex shrink-0 items-center justify-end gap-3 border-t border-front-line px-6 py-4">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                        Cancel
                    </button>
                    <FrontButton type="submit" form="transfer-request-form" disabled={processing || sources.length === 0}>
                        {processing ? (
                            <>
                                <Loader2 size={15} className="animate-spin" />
                                Sending
                            </>
                        ) : (
                            "Send request"
                        )}
                    </FrontButton>
                </div>
            </div>
        </div>
    );
}
