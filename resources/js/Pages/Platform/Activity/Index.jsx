import { Link, router } from "@inertiajs/react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Pagination, Table, cellClass, inputClass, rowClass } from "@/Components/Platform/ui";

const TONES = {
    impersonation: "amber",
    payment: "green",
    subscription: "accent",
    plan: "accent",
    team: "muted",
    two_factor: "muted",
    password: "muted",
    login: "muted",
    logout: "muted",
};

export default function ActivityIndex({ logs, filters, admins, actions }) {
    const apply = (changes) => router.get(route("platform.activity.index"), { ...filters, ...changes }, { preserveState: true, replace: true });

    return (
        <PlatformLayout title="Audit log" topbarTitle="Audit log" topbarSubtitle="Everything the platform team has done. Entries can't be edited or removed.">
            <div className="mb-4 flex flex-wrap gap-3">
                <select value={filters.admin} onChange={(e) => apply({ admin: e.target.value })} className={`${inputClass} !mt-0 !w-auto`} aria-label="Team member">
                    <option value="">Everyone</option>
                    {admins.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.name}
                        </option>
                    ))}
                </select>
                <select value={filters.action} onChange={(e) => apply({ action: e.target.value })} className={`${inputClass} !mt-0 !w-auto`} aria-label="Kind of action">
                    <option value="">All actions</option>
                    {Object.entries(actions).map(([key, label]) => (
                        <option key={key} value={key}>
                            {label}
                        </option>
                    ))}
                </select>
                {filters.store && (
                    <button type="button" onClick={() => apply({ store: "" })} className="rounded-full border border-front-line px-3 text-sm text-front-muted hover:text-front-ink">
                        Store #{filters.store} ×
                    </button>
                )}
            </div>

            <Table head={["When", "Who", "Action", "Store", "Details", "IP"]} empty={logs.data.length === 0 ? "Nothing recorded yet." : null} minWidth={1000}>
                {logs.data.map((log) => (
                    <tr key={log.id} className={rowClass}>
                        <td className={`${cellClass} whitespace-nowrap text-front-muted`} title={log.ago}>
                            {log.time}
                        </td>
                        <td className={`${cellClass} whitespace-nowrap text-front-ink/90`}>{log.admin}</td>
                        <td className={cellClass}>
                            <Badge tone={TONES[log.action.split(".")[0]] ?? "muted"}>{log.action}</Badge>
                        </td>
                        <td className={cellClass}>
                            {log.store ? (
                                <Link href={route("platform.stores.show", log.store.id)} className="text-front-ink/90 hover:text-front-accent">
                                    {log.store.name ?? `#${log.store.id}`}
                                </Link>
                            ) : (
                                <span className="text-front-muted">—</span>
                            )}
                        </td>
                        <td className={`${cellClass} text-front-muted`}>{log.description}</td>
                        <td className={`${cellClass} font-mono text-xs text-front-muted`}>{log.ip ?? "—"}</td>
                    </tr>
                ))}
            </Table>

            <Pagination paginator={logs} />
        </PlatformLayout>
    );
}
