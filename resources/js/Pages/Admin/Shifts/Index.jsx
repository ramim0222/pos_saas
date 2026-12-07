import { Link } from "@inertiajs/react";
import { FileText } from "lucide-react";

import AdminLayout from "@/Layouts/AdminLayout";
import { formatMoney } from "@/lib/money";

/** Every till shift in the branches this user can see, newest first. */
export default function ShiftsIndex({ shifts }) {
    return (
        <AdminLayout title="Shifts" topbarTitle="Shifts" topbarSubtitle="Opening floats, cash counts and drawer differences">
            {shifts.length === 0 ? (
                <div className="rounded-2xl border border-dashed border-front-line p-12 text-center">
                    <p className="text-sm text-front-muted">No shifts yet. Cashiers open one at the till before their first sale.</p>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-2xl border border-front-line bg-front-surface">
                    <table className="w-full min-w-[900px] border-collapse">
                        <thead>
                            <tr className="border-b border-front-line text-left text-xs font-medium text-front-muted uppercase">
                                <th scope="col" className="px-4 py-3">Shift</th>
                                <th scope="col" className="px-4 py-3">Cashier</th>
                                <th scope="col" className="px-4 py-3">Branch</th>
                                <th scope="col" className="px-4 py-3">Opened</th>
                                <th scope="col" className="px-4 py-3">Closed</th>
                                <th scope="col" className="px-4 py-3 text-right">Float</th>
                                <th scope="col" className="px-4 py-3 text-right">Expected</th>
                                <th scope="col" className="px-4 py-3 text-right">Counted</th>
                                <th scope="col" className="px-4 py-3 text-right">Difference</th>
                                <th scope="col" className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody>
                            {shifts.map((s) => (
                                <tr key={s.id} className="border-b border-front-line text-sm last:border-b-0 hover:bg-front-bg/60">
                                    <td className="px-4 py-3 font-medium text-front-ink">#{s.id}</td>
                                    <td className="px-4 py-3 text-front-muted">{s.user}</td>
                                    <td className="px-4 py-3 text-front-muted">{s.branch}</td>
                                    <td className="px-4 py-3 text-front-muted">{s.opened_at}</td>
                                    <td className="px-4 py-3 text-front-muted">
                                        {s.closed_at ? (
                                            <>
                                                {s.closed_at}
                                                {s.closed_by && s.closed_by !== s.user && <span className="block text-xs">by {s.closed_by}</span>}
                                            </>
                                        ) : (
                                            <span className="rounded-full bg-front-green/15 px-2 py-0.5 text-xs text-front-green">Open</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-right text-front-muted tabular-nums">{formatMoney(s.opening_float)}</td>
                                    <td className="px-4 py-3 text-right text-front-ink tabular-nums">{formatMoney(s.expected_cash)}</td>
                                    <td className="px-4 py-3 text-right text-front-ink tabular-nums">{s.counted_cash === null ? "—" : formatMoney(s.counted_cash)}</td>
                                    <td className="px-4 py-3 text-right tabular-nums">
                                        <Difference value={s.difference} />
                                    </td>
                                    <td className="px-4 py-3 text-right">
                                        <Link
                                            href={route("admin.shifts.report", s.id)}
                                            className="inline-flex items-center gap-1.5 rounded-lg px-2 py-1.5 text-xs text-front-muted hover:bg-front-bg hover:text-front-ink"
                                        >
                                            <FileText size={14} /> Report
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AdminLayout>
    );
}

export function Difference({ value, symbol }) {
    if (value === null || value === undefined) return <span className="text-front-muted">—</span>;
    if (value === 0) return <span className="text-front-green">Balanced</span>;
    return <span className={value > 0 ? "text-front-accent" : "text-red-400"}>{value > 0 ? `${formatMoney(value, symbol)} over` : `${formatMoney(-value, symbol)} short`}</span>;
}
