import { useState } from "react";
import { Loader2, Search, X } from "lucide-react";

import { useProductSearch } from "@/lib/inventoryProducts";

import { t } from "@/lib/i18n";
/**
 * Pick a product by typing part of its name, SKU or barcode; the search runs
 * on the server (lib/inventoryProducts). A scanned barcode is the top match,
 * so Enter picks it.
 */
export default function ProductSearchSelect({ value, onChange, placeholder = "Search name, SKU or barcode", className = "", autoFocus = false }) {
    const [term, setTerm] = useState("");
    const [focused, setFocused] = useState(false);
    const { results, loading } = useProductSearch(term, { enabled: !value && focused });

    if (value) {
        return (
            <div className={`flex items-center justify-between gap-2 rounded-lg border border-front-line bg-front-bg px-3 py-2 text-sm ${className}`}>
                <span className="min-w-0 truncate text-front-ink">
                    {value.name}
                    {value.sku && <span className="text-front-muted"> ({value.sku})</span>}
                </span>
                <button
                    type="button"
                    onClick={() => {
                        onChange(null);
                        setTerm("");
                    }}
                    aria-label={t("Change product")}
                    className="shrink-0 rounded p-0.5 text-front-muted hover:text-front-ink"
                >
                    <X size={14} />
                </button>
            </div>
        );
    }

    const pick = (product) => {
        onChange(product);
        setTerm("");
    };

    return (
        <div className={`relative ${className}`}>
            <Search size={14} className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
            <input
                value={term}
                autoFocus={autoFocus}
                onChange={(e) => setTerm(e.target.value)}
                onFocus={() => setFocused(true)}
                // Delay so a click on a result lands before the list closes.
                onBlur={() => window.setTimeout(() => setFocused(false), 150)}
                onKeyDown={(e) => {
                    if (e.key === "Enter") {
                        e.preventDefault();
                        if (results[0] && !loading) pick(results[0]);
                    }
                }}
                placeholder={placeholder}
                role="combobox"
                aria-expanded={focused}
                aria-autocomplete="list"
                className="w-full rounded-lg border border-front-line bg-front-bg py-2 pr-8 pl-8 text-sm text-front-ink outline-none focus:border-front-accent"
            />
            {loading && <Loader2 size={14} className="absolute top-1/2 right-3 -translate-y-1/2 animate-spin text-front-muted" />}
            {focused && (
                <ul role="listbox" className="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-front-line bg-front-surface shadow-xl">
                    {results.map((p) => (
                        <li key={p.id} role="option" aria-selected="false">
                            <button
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => pick(p)}
                                className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-front-bg"
                            >
                                <span className="min-w-0 truncate text-front-ink">{p.name}</span>
                                <span className="shrink-0 text-xs text-front-muted">{p.sku}</span>
                            </button>
                        </li>
                    ))}
                    {!loading && results.length === 0 && <li className="px-3 py-2 text-sm text-front-muted">{t("No products match.")}</li>}
                </ul>
            )}
        </div>
    );
}
