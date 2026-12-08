import { useState } from "react";
import { Link, router } from "@inertiajs/react";
import { Search } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Pagination, SubscriptionBadge, Table, cellClass, inputClass, money, rowClass } from "@/Components/Platform/ui";

const STATUSES = [
    ["", "All statuses"],
    ["trial", "Trial"],
    ["active", "Active"],
    ["grace", "Grace period"],
    ["suspended", "Read-only"],
];

export default function StoresIndex({ stores, filters, plans }) {
    const [search, setSearch] = useState(filters.search);

    const apply = (changes) => {
        router.get(route("platform.stores.index"), { ...filters, ...changes }, { preserveState: true, replace: true });
    };

    return (
        <PlatformLayout title="Stores" topbarTitle="Stores" topbarSubtitle="Every shop on Dokan and where its subscription stands">
            <div className="mb-4 flex flex-wrap items-end gap-3">
                <form
                    className="relative min-w-64 flex-1"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({ search });
                    }}
                >
                    <Search size={16} className="pointer-events-none absolute top-1/2 left-3 mt-1 -translate-y-1/2 text-front-muted" />
                    <input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Store, phone, owner name or email, or store #"
                        className={`${inputClass} pl-9`}
                        aria-label="Search stores"
                    />
                </form>
                <select value={filters.status} onChange={(e) => apply({ status: e.target.value })} className={`${inputClass} !w-auto`} aria-label="Status">
                    {STATUSES.map(([value, label]) => (
                        <option key={value} value={value}>
                            {label}
                        </option>
                    ))}
                </select>
                <select value={filters.plan} onChange={(e) => apply({ plan: e.target.value })} className={`${inputClass} !w-auto`} aria-label="Plan">
                    <option value="">All plans</option>
                    {plans.map((plan) => (
                        <option key={plan} value={plan}>
                            {plan}
                        </option>
                    ))}
                </select>
            </div>

            <Table
                head={["Store", "Owner", "Plan", "Status", "Renews", { label: "Per month", align: "right" }, { label: "Branches", align: "right" }, { label: "Users", align: "right" }, "Joined"]}
                empty={stores.data.length === 0 ? "No stores match." : null}
                minWidth={1000}
            >
                {stores.data.map((store) => (
                    <tr key={store.id} className={rowClass}>
                        <td className={cellClass}>
                            <Link href={route("platform.stores.show", store.id)} className="font-medium text-front-ink hover:text-front-accent">
                                {store.name}
                            </Link>
                            <span className="block text-xs text-front-muted">
                                #{store.id}
                                {store.phone && ` · ${store.phone}`}
                            </span>
                        </td>
                        <td className={`${cellClass} text-front-muted`}>
                            {store.owner ? (
                                <>
                                    <span className="text-front-ink/90">{store.owner.name}</span>
                                    <span className="block text-xs">{store.owner.email}</span>
                                    {store.last_login && <span className="block text-xs">Seen {store.last_login}</span>}
                                </>
                            ) : (
                                "—"
                            )}
                        </td>
                        <td className={`${cellClass} text-front-ink/90`}>{store.plan ?? "—"}</td>
                        <td className={cellClass}>
                            <SubscriptionBadge status={store.status} />
                        </td>
                        <td className={`${cellClass} text-front-muted`}>{store.renews ?? "—"}</td>
                        <td className={`${cellClass} text-right tabular-nums text-front-ink/90`}>{store.monthly === null ? "—" : money(store.monthly)}</td>
                        <td className={`${cellClass} text-right tabular-nums text-front-muted`}>{store.branches}</td>
                        <td className={`${cellClass} text-right tabular-nums text-front-muted`}>{store.users}</td>
                        <td className={`${cellClass} text-front-muted`}>{store.created}</td>
                    </tr>
                ))}
            </Table>

            <Pagination paginator={stores} />
        </PlatformLayout>
    );
}
