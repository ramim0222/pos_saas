import { useState } from "react";
import { router } from "@inertiajs/react";
import { Check, Pencil, Plus, Trash2, X } from "lucide-react";

import AdminLayout from "@/Layouts/AdminLayout";

const inputClass =
    "w-full rounded-lg border border-front-line bg-front-bg px-3 py-2 text-sm text-front-ink placeholder:text-front-muted focus:border-front-accent focus:outline-none";

function ListCard({ type, title, hint, items, categories = null }) {
    const [name, setName] = useState("");
    const [parentId, setParentId] = useState("");
    const [editing, setEditing] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const isCategories = type === "categories";
    const options = (onSuccess) => ({
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onSuccess: () => {
            setErrors({});
            onSuccess?.();
        },
        onError: (err) => setErrors(err),
    });

    const add = (e) => {
        e.preventDefault();
        router.post(
            route("admin.catalog.store", type),
            isCategories ? { name, parent_id: parentId || null } : { name },
            options(() => {
                setName("");
                setParentId("");
            }),
        );
    };

    const save = (e) => {
        e.preventDefault();
        router.put(
            route("admin.catalog.update", [type, editing.id]),
            isCategories ? { name: editing.name, parent_id: editing.parent_id || null } : { name: editing.name },
            options(() => setEditing(null)),
        );
    };

    const remove = (item) => {
        const warning = isCategories
            ? `Delete "${item.name}"? Its ${item.products} product(s) become uncategorised.`
            : `Delete "${item.name}"?`;
        if (!confirm(warning)) return;
        router.delete(route("admin.catalog.destroy", [type, item.id]), options());
    };

    return (
        <section className="flex flex-col rounded-2xl border border-front-line bg-front-surface">
            <div className="border-b border-front-line px-5 py-4">
                <h2 className="font-display text-lg font-medium text-front-ink">{title}</h2>
                <p className="mt-0.5 text-xs text-front-muted">{hint}</p>
            </div>

            <form onSubmit={add} className="space-y-2 border-b border-front-line px-5 py-4">
                <div className="flex gap-2">
                    <input
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder={`New ${title.toLowerCase().replace(/s$/, "")}`}
                        aria-label={`New ${title.toLowerCase()} name`}
                        className={inputClass}
                    />
                    <button
                        type="submit"
                        disabled={busy || name.trim() === ""}
                        className="flex shrink-0 items-center gap-1 rounded-full bg-front-accent px-3 text-sm font-medium text-front-accent-ink disabled:opacity-40"
                    >
                        <Plus size={14} />
                        Add
                    </button>
                </div>
                {isCategories && (
                    <select value={parentId} onChange={(e) => setParentId(e.target.value)} className={inputClass} aria-label="Parent category">
                        <option value="">Top level</option>
                        {categories.map((c) => (
                            <option key={c.id} value={c.id}>
                                Inside {c.name}
                            </option>
                        ))}
                    </select>
                )}
                {(errors.name || errors.parent_id) && <p className="text-xs text-red-400">{errors.name || errors.parent_id}</p>}
            </form>

            <ul className="flex-1 divide-y divide-front-line">
                {items.length === 0 && <li className="px-5 py-6 text-center text-sm text-front-muted">Nothing here yet.</li>}
                {items.map((item) =>
                    editing?.id === item.id ? (
                        <li key={item.id} className="px-5 py-3">
                            <form onSubmit={save} className="space-y-2">
                                <div className="flex gap-2">
                                    <input
                                        autoFocus
                                        value={editing.name}
                                        onChange={(e) => setEditing({ ...editing, name: e.target.value })}
                                        aria-label="Name"
                                        className={inputClass}
                                    />
                                    <button type="submit" disabled={busy} aria-label="Save" className="rounded-lg p-2 text-front-green hover:bg-front-green/10">
                                        <Check size={15} />
                                    </button>
                                    <button type="button" onClick={() => setEditing(null)} aria-label="Cancel" className="rounded-lg p-2 text-front-muted hover:bg-front-bg">
                                        <X size={15} />
                                    </button>
                                </div>
                                {isCategories && (
                                    <select
                                        value={editing.parent_id ?? ""}
                                        onChange={(e) => setEditing({ ...editing, parent_id: e.target.value })}
                                        className={inputClass}
                                        aria-label="Parent category"
                                    >
                                        <option value="">Top level</option>
                                        {categories
                                            .filter((c) => c.id !== item.id)
                                            .map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    Inside {c.name}
                                                </option>
                                            ))}
                                    </select>
                                )}
                            </form>
                        </li>
                    ) : (
                        <li key={item.id} className="flex items-center gap-3 px-5 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm text-front-ink">{item.name}</p>
                                <p className="text-xs text-front-muted">
                                    {item.parent ? `In ${item.parent} · ` : ""}
                                    {item.products} product{item.products === 1 ? "" : "s"}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setEditing({ ...item })}
                                aria-label={`Rename ${item.name}`}
                                className="rounded-lg p-1.5 text-front-muted hover:bg-front-bg hover:text-front-ink"
                            >
                                <Pencil size={14} />
                            </button>
                            <button
                                type="button"
                                onClick={() => remove(item)}
                                aria-label={`Delete ${item.name}`}
                                className="rounded-lg p-1.5 text-front-muted hover:bg-red-400/10 hover:text-red-400"
                            >
                                <Trash2 size={14} />
                            </button>
                        </li>
                    ),
                )}
            </ul>
        </section>
    );
}

export default function Index({ categories, brands, units }) {
    return (
        <AdminLayout title="Catalog" topbarTitle="Catalog" topbarSubtitle="Categories, brands and units used on your products">
            <div className="grid gap-6 lg:grid-cols-3">
                <ListCard
                    type="categories"
                    title="Categories"
                    hint="Group products for filters and reports. Deleting one leaves its products uncategorised."
                    items={categories}
                    categories={categories}
                />
                <ListCard
                    type="brands"
                    title="Brands"
                    hint="Renaming a brand renames it on every product. A brand in use can't be deleted."
                    items={brands}
                />
                <ListCard
                    type="units"
                    title="Units"
                    hint="How products are sold: pcs, kg, box… Quantities are whole numbers for now."
                    items={units}
                />
            </div>
        </AdminLayout>
    );
}
