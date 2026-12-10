import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import {
    ArrowUpDown,
    Barcode,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronUp,
    Copy,
    ImageIcon,
    Pencil,
    Trash2,
} from "lucide-react";
import { money } from "@/lib/locale";

import { t } from "@/lib/i18n";
function SortHeader({ field, label, sort, direction, onSort, className = "" }) {
    const active = sort === field;
    return (
        <th scope="col" className={`px-4 py-3 text-left text-xs font-medium text-front-muted uppercase ${className}`}>
            <button
                type="button"
                onClick={() => onSort(field)}
                className={`flex items-center gap-1 transition-colors hover:text-front-ink ${
                    active ? "text-front-ink" : ""
                }`}
            >
                {label}
                {active ? (
                    direction === "asc" ? (
                        <ChevronUp size={12} />
                    ) : (
                        <ChevronDown size={12} />
                    )
                ) : (
                    <ArrowUpDown size={12} className="opacity-40" />
                )}
            </button>
        </th>
    );
}

function StatusPill({ status }) {
    return (
        <span
            className={`rounded-full px-2.5 py-1 text-xs font-medium ${
                status === "active"
                    ? "bg-front-green/10 text-front-green"
                    : "bg-front-line text-front-muted"
            }`}
        >
            {status === "active" ? t("Active") : t("Inactive")}
        </span>
    );
}

function StockCell({ product }) {
    if (product.is_out_of_stock) {
        return <span className="text-sm font-medium text-red-400">{t("Out of stock")}</span>;
    }
    if (product.is_low_stock) {
        return (
            <span className="text-sm font-medium text-front-accent">
               {t("{total_stock} low", { total_stock: product.total_stock })}
            </span>
        );
    }
    return <span className="text-sm text-front-ink/85 tabular-figures">{product.total_stock}</span>;
}

export default function ProductTable({
    products,
    categories,
    selectedIds,
    onToggleSelect,
    onToggleSelectAll,
    onEdit,
    onDuplicate,
    onDelete,
    onBulkDelete,
    onBulkCategoryChange,
    onPrintLabels,
    sort,
    direction,
    onSort,
    pagination,
    onPageChange,
}) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.fromTo(
                "[data-product-row]",
                { opacity: 0, y: 8 },
                { opacity: 1, y: 0, duration: 0.35, stagger: 0.03, ease: "power2.out" },
            );
        },
        { scope: rootRef, dependencies: [products], revertOnUpdate: true },
    );

    const allSelected = products.length > 0 && products.every((p) => selectedIds.has(p.id));

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface">
            {selectedIds.size > 0 && (
                <div className="flex flex-wrap items-center gap-3 border-b border-front-line bg-front-accent/[0.06] px-4 py-3">
                    <span className="text-sm font-medium text-front-ink">
                       {t("{size} selected", { size: selectedIds.size })}
                    </span>
                    <select
                        onChange={(e) => {
                            if (e.target.value !== "") onBulkCategoryChange(e.target.value);
                            e.target.value = "";
                        }}
                        defaultValue=""
                        className="rounded-lg border border-front-line bg-front-bg px-2.5 py-1.5 text-xs text-front-ink"
                    >
                        <option value="" disabled>
                           {t("Change category…")}
                        </option>
                        {categories.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        onClick={onPrintLabels}
                        className="ml-auto flex items-center gap-1.5 rounded-full border border-front-line px-3 py-1.5 text-xs font-medium text-front-ink hover:border-front-accent"
                    >
                        <Barcode size={13} />
                       {t("Print labels")}
                    </button>
                    <button
                        type="button"
                        onClick={onBulkDelete}
                        className="flex items-center gap-1.5 rounded-full border border-red-400/30 px-3 py-1.5 text-xs font-medium text-red-400 hover:bg-red-400/10"
                    >
                        <Trash2 size={13} />
                       {t("Delete selected")}
                    </button>
                </div>
            )}

            <div className="overflow-x-auto">
                <table className="w-full min-w-[900px] border-collapse">
                    <thead>
                        <tr className="border-b border-front-line">
                            <th scope="col" className="w-10 px-4 py-3">
                                <input
                                    type="checkbox"
                                    checked={allSelected}
                                    onChange={onToggleSelectAll}
                                    aria-label={t("Select all products on this page")}
                                    className="h-4 w-4 rounded border-front-line accent-front-accent"
                                />
                            </th>
                            <th scope="col" className="px-4 py-3" />
                            <SortHeader field="name" label={t("Product")} sort={sort} direction={direction} onSort={onSort} />
                            <SortHeader field="sku" label={t("SKU")} sort={sort} direction={direction} onSort={onSort} />
                            <th scope="col" className="px-4 py-3 text-left text-xs font-medium text-front-muted uppercase">
                               {t("Category")}
                            </th>
                            <th scope="col" className="px-4 py-3 text-left text-xs font-medium text-front-muted uppercase">
                               {t("Variants")}
                            </th>
                            <th scope="col" className="px-4 py-3 text-left text-xs font-medium text-front-muted uppercase">
                               {t("Stock")}
                            </th>
                            <SortHeader field="price" label={t("Price")} sort={sort} direction={direction} onSort={onSort} />
                            <th scope="col" className="px-4 py-3 text-left text-xs font-medium text-front-muted uppercase">
                               {t("Tax")}
                            </th>
                            <th scope="col" className="px-4 py-3 text-left text-xs font-medium text-front-muted uppercase">
                               {t("Status")}
                            </th>
                            <th scope="col" className="px-4 py-3" />
                        </tr>
                    </thead>
                    <tbody>
                        {products.map((product) => (
                            <tr
                                key={product.id}
                                data-product-row
                                className="border-b border-front-line last:border-b-0 hover:bg-front-bg/60"
                            >
                                <td className="px-4 py-3">
                                    <input
                                        type="checkbox"
                                        checked={selectedIds.has(product.id)}
                                        onChange={() => onToggleSelect(product.id)}
                                        aria-label={t("Select {name}", { name: product.name })}
                                        className="h-4 w-4 rounded border-front-line accent-front-accent"
                                    />
                                </td>
                                <td className="px-4 py-3">
                                    {product.images?.[0] ? (
                                        <img
                                            src={product.images[0].url}
                                            alt=""
                                            className="h-10 w-10 rounded-lg border border-front-line object-cover"
                                        />
                                    ) : (
                                        <span className="flex h-10 w-10 items-center justify-center rounded-lg border border-front-line bg-front-bg text-front-muted">
                                            <ImageIcon size={16} />
                                        </span>
                                    )}
                                </td>
                                <td className="px-4 py-3">
                                    <button
                                        type="button"
                                        onClick={() => onEdit(product)}
                                        className="text-left text-sm font-medium text-front-ink hover:text-front-accent"
                                    >
                                        {product.name}
                                    </button>
                                    {product.brand && (
                                        <p className="text-xs text-front-muted">{product.brand}</p>
                                    )}
                                </td>
                                <td className="px-4 py-3 text-sm text-front-muted tabular-figures">
                                    {product.sku}
                                </td>
                                <td className="px-4 py-3 text-sm text-front-muted">
                                    {product.category?.name ?? "—"}
                                </td>
                                <td className="px-4 py-3 text-sm text-front-muted tabular-figures">
                                    {product.variants.length || "—"}
                                </td>
                                <td className="px-4 py-3">
                                    <StockCell product={product} />
                                </td>
                                <td className="px-4 py-3 text-sm font-medium text-front-ink/90 tabular-figures">
                                    {money(product.price)}
                                </td>
                                <td className="px-4 py-3 text-sm text-front-muted capitalize">
                                    {t(product.tax_class)}
                                </td>
                                <td className="px-4 py-3">
                                    <StatusPill status={product.status} />
                                </td>
                                <td className="px-4 py-3">
                                    <div className="flex items-center justify-end gap-1">
                                        <button
                                            type="button"
                                            onClick={() => onEdit(product)}
                                            aria-label={t("Edit {name}", { name: product.name })}
                                            className="rounded-lg p-1.5 text-front-muted hover:bg-front-bg hover:text-front-ink"
                                        >
                                            <Pencil size={14} />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => onDuplicate(product)}
                                            aria-label={t("Duplicate {name}", { name: product.name })}
                                            className="rounded-lg p-1.5 text-front-muted hover:bg-front-bg hover:text-front-ink"
                                        >
                                            <Copy size={14} />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => onDelete(product)}
                                            aria-label={t("Delete {name}", { name: product.name })}
                                            className="rounded-lg p-1.5 text-front-muted hover:bg-red-400/10 hover:text-red-400"
                                        >
                                            <Trash2 size={14} />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {pagination.last_page > 1 && (
                <div className="flex items-center justify-between border-t border-front-line px-4 py-3">
                    <p className="text-xs text-front-muted">
                       {t("Page {current_page} of {last_page} · {total} products", { current_page: pagination.current_page, last_page: pagination.last_page, total: pagination.total })}
                    </p>
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            disabled={pagination.current_page <= 1}
                            onClick={() => onPageChange(pagination.current_page - 1)}
                            className="rounded-lg border border-front-line p-1.5 text-front-muted hover:text-front-ink disabled:opacity-30"
                        >
                            <ChevronLeft size={15} />
                        </button>
                        <button
                            type="button"
                            disabled={pagination.current_page >= pagination.last_page}
                            onClick={() => onPageChange(pagination.current_page + 1)}
                            className="rounded-lg border border-front-line p-1.5 text-front-muted hover:text-front-ink disabled:opacity-30"
                        >
                            <ChevronRight size={15} />
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
