import { useState } from "react";
import { Link, router, useForm, usePage } from "@inertiajs/react";
import { Check, ExternalLink, Search, X } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Button, Dialog, Field, Pagination, PaymentBadge, Table, Tabs, cellClass, inputClass, money, rowClass } from "@/Components/Platform/ui";

export default function PaymentsIndex({ tab, filters, submissions, payments }) {
    const pending = usePage().props.platform?.pendingPayments ?? 0;
    const [search, setSearch] = useState(filters.search);
    const [approving, setApproving] = useState(null);
    const [rejecting, setRejecting] = useState(null);

    const apply = (changes) => router.get(route("platform.payments.index"), { tab, ...filters, ...changes }, { preserveState: true, replace: true });

    return (
        <PlatformLayout title="Payments" topbarTitle="Payments" topbarSubtitle="Manual bKash payments to check, and every subscription payment">
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <Tabs
                    current={tab}
                    tabs={[
                        { key: "review", label: "Manual review", href: route("platform.payments.index", { tab: "review" }), count: pending },
                        { key: "history", label: "All payments", href: route("platform.payments.index", { tab: "history" }) },
                    ]}
                />
                <div className="flex flex-wrap gap-2">
                    {tab === "review" ? (
                        <select value={filters.review} onChange={(e) => apply({ review: e.target.value })} className={`${inputClass} !mt-0 !w-auto`} aria-label="Review status">
                            <option value="pending">Waiting</option>
                            <option value="approved">Approved</option>
                            <option value="rejected">Rejected</option>
                        </select>
                    ) : (
                        <select value={filters.status} onChange={(e) => apply({ status: e.target.value })} className={`${inputClass} !mt-0 !w-auto`} aria-label="Payment status">
                            <option value="">All statuses</option>
                            <option value="paid">Paid</option>
                            <option value="pending">Pending</option>
                            <option value="failed">Failed</option>
                        </select>
                    )}
                    <form
                        className="relative"
                        onSubmit={(e) => {
                            e.preventDefault();
                            apply({ search });
                        }}
                    >
                        <Search size={15} className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
                        <input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={tab === "review" ? "Transaction ID" : "Invoice or transaction ID"}
                            className={`${inputClass} !mt-0 w-60 pl-9`}
                            aria-label="Search payments"
                        />
                    </form>
                </div>
            </div>

            {tab === "review" ? (
                <>
                    {filters.review === "pending" && (
                        <p className="mb-4 text-sm text-front-muted">
                            Check each transaction ID and amount in the bKash merchant statement before approving. Approving renews the store at once.
                        </p>
                    )}
                    <Table
                        head={["Submitted", "Store", "Transaction", "For", { label: "Paid", align: "right" }, { label: "Due", align: "right" }, "Screenshot", filters.review === "pending" ? "" : "Review"]}
                        empty={submissions.data.length === 0 ? (filters.review === "pending" ? "Nothing is waiting for review." : "None.") : null}
                        minWidth={1000}
                    >
                        {submissions.data.map((m) => {
                            const short = m.due !== null && m.amount < m.due;
                            return (
                                <tr key={m.id} className={rowClass}>
                                    <td className={`${cellClass} whitespace-nowrap text-front-muted`}>{m.submitted}</td>
                                    <td className={cellClass}>
                                        <Link href={route("platform.stores.show", m.store.id)} className="text-front-ink hover:text-front-accent">
                                            {m.store.name ?? `Store #${m.store.id}`}
                                        </Link>
                                    </td>
                                    <td className={`${cellClass} font-mono text-xs text-front-ink`}>{m.transaction_id}</td>
                                    <td className={`${cellClass} text-front-muted`}>{[m.plan, m.cycle].filter(Boolean).join(" · ") || "Renewal"}</td>
                                    <td className={`${cellClass} text-right tabular-nums text-front-ink`}>{money(m.amount)}</td>
                                    <td className={`${cellClass} text-right tabular-nums`}>
                                        {m.due === null ? (
                                            <span className="text-front-muted">—</span>
                                        ) : (
                                            <span className={short ? "text-red-400" : "text-front-muted"}>{money(m.due)}</span>
                                        )}
                                    </td>
                                    <td className={cellClass}>
                                        {m.screenshot ? (
                                            <a href={m.screenshot} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-front-accent hover:underline">
                                                View <ExternalLink size={12} />
                                            </a>
                                        ) : (
                                            <span className="text-front-muted">None</span>
                                        )}
                                    </td>
                                    <td className={cellClass}>
                                        {m.status === "pending" ? (
                                            <div className="flex justify-end gap-2">
                                                <Button variant="danger" className="!px-3 !py-1.5 !text-xs" onClick={() => setRejecting(m)}>
                                                    <X size={13} /> Reject
                                                </Button>
                                                <Button className="!px-3 !py-1.5 !text-xs" onClick={() => setApproving({ ...m, short })}>
                                                    <Check size={13} /> Approve
                                                </Button>
                                            </div>
                                        ) : (
                                            <div className="text-xs text-front-muted">
                                                <PaymentBadge status={m.status} /> {m.reviewed}
                                                {m.review_note && <span className="mt-1 block">{m.review_note}</span>}
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </Table>
                    <Pagination paginator={submissions} />
                </>
            ) : (
                <>
                    <Table
                        head={["Date", "Store", "Invoice", "For", "Method", "Transaction", { label: "Amount", align: "right" }, "Status"]}
                        empty={payments.data.length === 0 ? "No payments." : null}
                        minWidth={1000}
                    >
                        {payments.data.map((p) => (
                            <tr key={p.id} className={rowClass}>
                                <td className={`${cellClass} whitespace-nowrap text-front-muted`}>{p.date}</td>
                                <td className={cellClass}>
                                    <Link href={route("platform.stores.show", p.store.id)} className="text-front-ink hover:text-front-accent">
                                        {p.store.name ?? `Store #${p.store.id}`}
                                    </Link>
                                </td>
                                <td className={`${cellClass} font-mono text-xs text-front-ink/90`}>{p.invoice ?? "—"}</td>
                                <td className={`${cellClass} text-front-muted`}>
                                    {p.plan} {p.cycle && `· ${p.cycle}`}
                                    {p.purpose === "upgrade" && (
                                        <span className="ml-1">
                                            <Badge tone="accent">Upgrade</Badge>
                                        </span>
                                    )}
                                </td>
                                <td className={`${cellClass} text-front-muted`}>{p.method}</td>
                                <td className={`${cellClass} font-mono text-xs text-front-muted`}>{p.transaction_id ?? "—"}</td>
                                <td className={`${cellClass} text-right tabular-nums text-front-ink`}>{money(p.amount)}</td>
                                <td className={cellClass}>
                                    <PaymentBadge status={p.status} />
                                    {p.failure_reason && <span className="mt-1 block text-xs text-front-muted">{p.failure_reason}</span>}
                                </td>
                            </tr>
                        ))}
                    </Table>
                    <Pagination paginator={payments} />
                </>
            )}

            {approving && <ApproveDialog submission={approving} onClose={() => setApproving(null)} />}
            {rejecting && <RejectDialog submission={rejecting} onClose={() => setRejecting(null)} />}
        </PlatformLayout>
    );
}

function ApproveDialog({ submission, onClose }) {
    const { data, setData, post, processing } = useForm({ allow_short: false });

    const submit = () => post(route("platform.payments.manual.approve", submission.id), { preserveScroll: true, onFinish: onClose });

    return (
        <Dialog
            show
            onClose={onClose}
            title="Approve payment"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button onClick={submit} processing={processing} disabled={submission.short && !data.allow_short}>
                        Approve and renew
                    </Button>
                </>
            }
        >
            <p className="text-sm text-front-muted">
                <span className="text-front-ink">{submission.store.name}</span> paid <span className="text-front-ink">{money(submission.amount)}</span> with bKash transaction{" "}
                <span className="font-mono text-front-ink">{submission.transaction_id}</span>. Approving renews the subscription{submission.plan ? ` on ${submission.plan}` : ""} and makes an invoice.
            </p>
            {submission.short && (
                <label className="flex items-start gap-2.5 rounded-lg border border-red-400/40 bg-red-400/5 px-3 py-2.5 text-sm text-front-ink">
                    <input type="checkbox" checked={data.allow_short} onChange={(e) => setData("allow_short", e.target.checked)} className="mt-0.5 h-4 w-4 accent-front-accent" />
                    <span>
                        This is less than the {money(submission.due)} due. Approve anyway (for example, an agreed discount).
                    </span>
                </label>
            )}
        </Dialog>
    );
}

function RejectDialog({ submission, onClose }) {
    const { data, setData, post, processing, errors } = useForm({ reason: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.payments.manual.reject", submission.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog
            show
            onClose={onClose}
            title="Reject payment"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button variant="danger" type="submit" form="reject-form" processing={processing}>
                        Reject
                    </Button>
                </>
            }
        >
            <form id="reject-form" onSubmit={submit}>
                <Field label="Reason (the owner sees this)" error={errors.reason}>
                    <textarea
                        value={data.reason}
                        onChange={(e) => setData("reason", e.target.value)}
                        rows={3}
                        className={inputClass}
                        placeholder="e.g. We couldn't find this transaction ID in our bKash statement."
                    />
                </Field>
            </form>
        </Dialog>
    );
}
