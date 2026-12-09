/**
 * Products for the inventory dialogs (adjust, transfer, request, count),
 * searched on the server as the user types, so the page never has to carry
 * the whole catalogue. Each product comes with its variants and its stock at
 * every branch the user can see (InventoryController::products).
 */
import axios from "axios";
import { useEffect, useState } from "react";

export async function searchProducts(params) {
    const { data } = await axios.get(route("admin.inventory.products"), { params });
    return data;
}

/** Products matching the search, fetched a moment after typing stops. */
export function useProductSearch(term, { enabled = true, limit = 20 } = {}) {
    const [state, setState] = useState({ results: [], loading: false });

    useEffect(() => {
        if (!enabled) return;
        let cancelled = false;
        setState((s) => ({ ...s, loading: true }));
        const timer = window.setTimeout(async () => {
            try {
                const results = await searchProducts({ search: term.trim(), limit });
                if (!cancelled) setState({ results, loading: false });
            } catch {
                if (!cancelled) setState({ results: [], loading: false });
            }
        }, term.trim() ? 250 : 0);
        return () => {
            cancelled = true;
            window.clearTimeout(timer);
        };
    }, [term, enabled, limit]);

    return state;
}

/** A product by id, for a dialog opened from a row of the stock table. */
export function useProduct(id, open) {
    const [product, setProduct] = useState(null);
    useEffect(() => {
        if (!open || !id) {
            setProduct(null);
            return;
        }
        let cancelled = false;
        searchProducts({ ids: [id] })
            .then((list) => !cancelled && setProduct(list[0] ?? null))
            .catch(() => {});
        return () => {
            cancelled = true;
        };
    }, [id, open]);
    return [product, setProduct];
}

/** Stock of a product (or one of its variants) at a branch. */
export function stockAt(product, variantId, branchId) {
    if (!product || !branchId) return 0;
    return product.stock
        .filter((l) => (l.variant_id ?? null) === (variantId ? Number(variantId) : null) && l.branch_id === Number(branchId))
        .reduce((sum, l) => sum + l.quantity, 0);
}
