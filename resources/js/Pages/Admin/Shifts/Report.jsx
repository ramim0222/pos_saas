import { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowLeft, Printer } from "lucide-react";

import Toaster from "@/Components/Admin/Toaster";
import { formatMoney, METHOD_LABELS } from "@/lib/money";
import useCan from "@/lib/useCan";

import { t } from "@/lib/i18n";
/**
 * The shift (Z) report: what the till took by method, what went back, the
 * cash movements, and how the counted drawer compares with what should be in it.
 */
export default function ShiftReport({ shift, store, canClose }) {
    const can = useCan();
    const s = shift.summary;
    const money = (v) => formatMoney(v, store.currency);
    const open = !shift.closed_at;

    return (
        <div className="min-h-screen bg-front-bg px-4 py-8 font-sans text-front-ink print:bg-white print:p-0 print:text-black">
            <Head title={t("Shift #{id}", { id: shift.id })} />

            <div className="mx-auto mb-4 flex max-w-2xl flex-wrap items-center gap-2 print:hidden">
                {can("pos.use") && (
                    <Link href={route("admin.pos.index")} className="flex items-center gap-1.5 rounded-full border border-front-line px-4 py-2 text-sm hover:border-front-accent">
                        <ArrowLeft size={14} /> {t("Till")}
                    </Link>
                )}
                {can("shifts.view") && (
                    <Link href={route("admin.shifts.index")} className="rounded-full border border-front-line px-4 py-2 text-sm hover:border-front-accent">
                       {t("All shifts")}
                    </Link>
                )}
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="ml-auto flex items-center gap-1.5 rounded-full bg-front-accent px-4 py-2 text-sm font-semibold text-front-accent-ink"
                >
                    <Printer size={14} /> {t("Print")}
                </button>
            </div>

            <article className="mx-auto max-w-2xl space-y-6 rounded-2xl border border-front-line bg-front-surface p-6 print:max-w-none print:border-0 print:bg-white print:p-0">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p className="text-xs tracking-wide text-front-muted uppercase print:text-black">{store.name}</p>
                        <h1 className="font-display text-2xl font-medium">{t("Shift #{id} report", { id: shift.id })}</h1>
                        <p className="text-sm text-front-muted print:text-black">
                            {shift.user} · {shift.branch}
                        </p>
                    </div>
                    <div className="text-right text-sm text-front-muted print:text-black">
                        <p>{t("Opened {opened_at}", { opened_at: shift.opened_at })}</p>
                        <p>{open ? t("Still open") : `Closed ${shift.closed_at}${shift.closed_by && shift.closed_by !== shift.user ? ` by ${shift.closed_by}` : ""}`}</p>
                    </div>
                </header>

                <section className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <Stat label={t("Sales")} value={s.sales_count} />
                    <Stat label={t("Sold")} value={money(s.sales_total)} />
                    <Stat label={t("Refunds")} value={`${s.refunds_count} · ${money(s.refunds_total)}`} />
                    <Stat label={t("Voided")} value={s.voided_count} />
                </section>

                <section>
                    <h2 className="mb-2 text-sm font-medium">{t("By payment method")}</h2>
                    <table className="w-full text-sm">
                        <thead className="text-xs text-front-muted uppercase print:text-black">
                            <tr className="border-b border-front-line">
                                <th className="py-1.5 text-left font-medium">{t("Method")}</th>
                                <th className="py-1.5 text-right font-medium">{t("Taken")}</th>
                                <th className="py-1.5 text-right font-medium">{t("Paid back")}</th>
                                <th className="py-1.5 text-right font-medium">{t("Dues collected")}</th>
                                <th className="py-1.5 text-right font-medium">{t("Net")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {s.methods.map((m) => (
                                <tr key={m.method} className="border-b border-front-line/60">
                                    <td className="py-1.5">{METHOD_LABELS[m.method] ?? m.method}</td>
                                    <td className="py-1.5 text-right tabular-nums">{money(m.taken)}</td>
                                    <td className="py-1.5 text-right tabular-nums">{money(m.paid_back)}</td>
                                    <td className="py-1.5 text-right tabular-nums">{money(m.collected)}</td>
                                    <td className="py-1.5 text-right font-medium tabular-nums">{money(m.taken - m.paid_back + m.collected)}</td>
                                </tr>
                            ))}
                            {s.methods.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="py-4 text-center text-front-muted">
                                       {t("No payments this shift.")}
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </section>

                {shift.movements.length > 0 && (
                    <section>
                        <h2 className="mb-2 text-sm font-medium">{t("Cash in and out")}</h2>
                        <ul className="divide-y divide-front-line/60 text-sm">
                            {shift.movements.map((m, i) => (
                                <li key={i} className="flex justify-between gap-4 py-1.5">
                                    <span>
                                        {m.at} · {m.reason} <span className="text-front-muted print:text-black">({m.user})</span>
                                    </span>
                                    <span className="tabular-nums">{money(m.type === "in" ? m.amount : -m.amount)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="space-y-1 rounded-xl border border-front-line p-4 text-sm">
                    <Line label={t("Opening float")} value={money(s.opening_float)} />
                    <Line label={t("Cash sales, less cash refunds and change")} value={money(cashNet(s))} />
                    <Line label={t("Cash put in")} value={money(s.cash_in)} />
                    <Line label={t("Cash taken out")} value={money(-s.cash_out)} />
                    <Line label={t("Expected in drawer")} value={money(s.expected_cash)} strong />
                    {shift.counted_cash !== null && (
                        <>
                            <Line label={t("Counted")} value={money(shift.counted_cash)} strong />
                            <div className="flex justify-between pt-1">
                                <span>{t("Difference")}</span>
                                <span className={`font-medium ${shift.difference === 0 ? "text-front-green" : shift.difference > 0 ? "text-front-accent" : "text-red-400"} print:text-black`}>
                                    {shift.difference === 0 ? t("Balanced") : shift.difference > 0 ? t("{value} over", { value: money(shift.difference) }) : t("{value} short", { value: money(-shift.difference) })}
                                </span>
                            </div>
                        </>
                    )}
                    {shift.notes && <p className="pt-2 text-front-muted print:text-black">{t("Notes: {notes}", { notes: shift.notes })}</p>}
                </section>

                {canClose && <ManagerClose shift={shift} expected={s.expected_cash} money={money} />}
            </article>

            <Toaster />
        </div>
    );
}

/** Net cash from selling: what the methods table shows for cash. */
function cashNet(s) {
    const cash = s.methods.find((m) => m.method === "cash");
    return cash ? cash.taken - cash.paid_back + cash.collected : 0;
}

function ManagerClose({ shift, expected, money }) {
    const { data, setData, post, processing, errors } = useForm({ counted_cash: "", notes: "" });
    const [confirming, setConfirming] = useState(false);

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(route("admin.shifts.close", shift.id), { preserveScroll: true });
            }}
            className="space-y-3 rounded-xl border border-front-accent/40 p-4 print:hidden"
        >
            <div>
                <h2 className="text-sm font-medium">{t("Close this shift for {user}", { user: shift.user })}</h2>
                <p className="text-xs text-front-muted">{t("Count the drawer and enter what's there. Expected: {expected}.", { expected: money(expected) })}</p>
            </div>
            {!confirming ? (
                <button type="button" onClick={() => setConfirming(true)} className="rounded-full border border-front-line px-4 py-2 text-sm hover:border-front-accent">
                   {t("Close shift…")}
                </button>
            ) : (
                <div className="flex flex-wrap items-end gap-3">
                    <label className="text-xs text-front-muted">
                       {t("Counted cash")}
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            value={data.counted_cash}
                            onChange={(e) => setData("counted_cash", e.target.value)}
                            className="mt-1 block w-40 rounded-lg border border-front-line bg-front-bg px-3 py-2 text-sm text-front-ink outline-none focus:border-front-accent"
                        />
                    </label>
                    <label className="flex-1 text-xs text-front-muted">
                       {t("Notes")}
                        <input
                            value={data.notes}
                            onChange={(e) => setData("notes", e.target.value)}
                            className="mt-1 block w-full rounded-lg border border-front-line bg-front-bg px-3 py-2 text-sm text-front-ink outline-none focus:border-front-accent"
                        />
                    </label>
                    <button
                        type="submit"
                        disabled={processing || data.counted_cash === ""}
                        className="rounded-full bg-front-accent px-5 py-2 text-sm font-semibold text-front-accent-ink disabled:opacity-40"
                    >
                       {t("Close shift")}
                    </button>
                </div>
            )}
            {(errors.counted_cash || errors.shift) && <p className="text-xs text-red-400">{errors.counted_cash || errors.shift}</p>}
        </form>
    );
}

function Stat({ label, value }) {
    return (
        <div className="rounded-xl bg-front-bg p-3 print:border print:border-neutral-300 print:bg-white">
            <p className="text-xs text-front-muted print:text-black">{label}</p>
            <p className="mt-0.5 font-medium tabular-nums">{value}</p>
        </div>
    );
}

function Line({ label, value, strong = false }) {
    return (
        <div className={`flex justify-between gap-4 ${strong ? "border-t border-front-line pt-1.5 font-medium" : "text-front-muted print:text-black"}`}>
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );
}
