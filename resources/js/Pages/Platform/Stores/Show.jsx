import { useState } from "react";
import { Link, useForm } from "@inertiajs/react";
import { ArrowLeft, LogIn, Pencil } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Button, Dialog, Field, Panel, PaymentBadge, SubscriptionBadge, Table, cellClass, inputClass, money, rowClass } from "@/Components/Platform/ui";

function Row({ label, children }) {
    return (
        <div className="flex justify-between gap-4 py-1.5 text-sm">
            <dt className="text-front-muted">{label}</dt>
            <dd className="text-right text-front-ink/90">{children}</dd>
        </div>
    );
}

export default function StoreShow({ store, subscription, counts, users, payments, manualSubmissions, audit, planOptions, canManage, supportMinutes }) {
    const [editing, setEditing] = useState(false);
    const [impersonating, setImpersonating] = useState(false);

    return (
        <PlatformLayout title={store.name} topbarTitle={store.name} topbarSubtitle={`Store #${store.id} · joined ${store.created}`}>
            <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                <Link href={route("platform.stores.index")} className="inline-flex items-center gap-1.5 text-sm text-front-muted hover:text-front-ink">
                    <ArrowLeft size={15} /> All stores
                </Link>
                <div className="flex flex-wrap gap-2">
                    {canManage && (
                        <Button variant="ghost" onClick={() => setEditing(true)}>
                            <Pencil size={14} /> Change subscription
                        </Button>
                    )}
                    {store.owner?.can_impersonate && (
                        <Button onClick={() => setImpersonating(true)}>
                            <LogIn size={14} /> Sign in as owner
                        </Button>
                    )}
                </div>
            </div>

            <div className="grid gap-6 lg:grid-cols-3">
                <Panel title="Subscription">
                    {subscription ? (
                        <dl className="divide-y divide-front-line">
                            <Row label="Status">
                                <SubscriptionBadge status={subscription.status} />
                            </Row>
                            <Row label="Plan">
                                {subscription.plan} · {subscription.billing_cycle}
                            </Row>
                            <Row label="Price">{money(subscription.amount)}</Row>
                            <Row label="Period">
                                {subscription.period_start ?? "—"} → {subscription.period_end ?? "—"}
                            </Row>
                            {subscription.status === "grace" && <Row label="Read-only from">{subscription.grace_ends}</Row>}
                            {subscription.days_left !== null && <Row label="Days left">{subscription.days_left}</Row>}
                            {subscription.pending_plan || subscription.pending_billing_cycle ? (
                                <Row label="At renewal">
                                    {subscription.pending_plan ?? subscription.plan} · {subscription.pending_billing_cycle ?? subscription.billing_cycle}
                                </Row>
                            ) : null}
                            <Row label="Next renewal">{subscription.renewal_price === null ? "Price not set" : money(subscription.renewal_price)}</Row>
                        </dl>
                    ) : (
                        <p className="text-sm text-front-muted">No subscription yet. One starts the first time the owner opens the admin.</p>
                    )}
                </Panel>

                <Panel title="Owner">
                    {store.owner ? (
                        <dl className="divide-y divide-front-line">
                            <Row label="Name">{store.owner.name}</Row>
                            <Row label="Email">
                                <a href={`mailto:${store.owner.email}`} className="hover:text-front-accent">
                                    {store.owner.email}
                                </a>
                            </Row>
                            <Row label="Phone">{store.owner.phone || store.phone || "—"}</Row>
                            <Row label="Email verified">{store.owner.verified ? "Yes" : "No"}</Row>
                            <Row label="Last sign-in">{store.owner.last_login ?? "Never"}</Row>
                        </dl>
                    ) : (
                        <p className="text-sm text-front-muted">This store has no owner account.</p>
                    )}
                </Panel>

                <Panel title="Usage">
                    <dl className="divide-y divide-front-line">
                        <Row label="Branches">{counts.branches}</Row>
                        <Row label="Users">{counts.users}</Row>
                        <Row label="Products">{counts.products.toLocaleString("en-US")}</Row>
                        <Row label="Customers">{counts.customers.toLocaleString("en-US")}</Row>
                        <Row label="Sales, last 30 days">{counts.sales30.toLocaleString("en-US")}</Row>
                        <Row label="Sales value, last 30 days">{money(counts.revenue30)}</Row>
                    </dl>
                </Panel>
            </div>

            <div className="mt-6 space-y-6">
                <section>
                    <h2 className="mb-3 font-display text-lg font-medium text-front-ink">People</h2>
                    <Table head={["Name", "Email", "Role", "Status", "Last sign-in"]} minWidth={700}>
                        {users.map((u) => (
                            <tr key={u.id} className={rowClass}>
                                <td className={`${cellClass} text-front-ink`}>{u.name}</td>
                                <td className={`${cellClass} text-front-muted`}>{u.email}</td>
                                <td className={`${cellClass} text-front-muted capitalize`}>{u.role.replace("_", " ")}</td>
                                <td className={cellClass}>
                                    <Badge tone={u.status === "active" ? "green" : u.status === "suspended" ? "red" : "amber"}>{u.status}</Badge>
                                </td>
                                <td className={`${cellClass} text-front-muted`}>{u.last_login ?? "Never"}</td>
                            </tr>
                        ))}
                    </Table>
                </section>

                <section>
                    <h2 className="mb-3 font-display text-lg font-medium text-front-ink">Subscription payments</h2>
                    <Table
                        head={["Date", "Invoice", "For", "Method", "Transaction", { label: "Amount", align: "right" }, "Status"]}
                        empty={payments.length === 0 ? "No payments yet." : null}
                    >
                        {payments.map((p) => (
                            <tr key={p.id} className={rowClass}>
                                <td className={`${cellClass} text-front-muted`}>{p.date}</td>
                                <td className={`${cellClass} font-mono text-xs text-front-ink/90`}>{p.invoice ?? "—"}</td>
                                <td className={`${cellClass} text-front-muted`}>
                                    {p.plan} {p.cycle && `· ${p.cycle}`}
                                    {p.purpose === "upgrade" && <span className="block text-xs">Upgrade</span>}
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
                </section>

                {manualSubmissions.length > 0 && (
                    <section>
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="font-display text-lg font-medium text-front-ink">Manual payments</h2>
                            <Link href={route("platform.payments.index")} className="text-sm text-front-accent hover:underline">
                                Review queue
                            </Link>
                        </div>
                        <Table head={["Submitted", "Transaction", "For", { label: "Amount", align: "right" }, "Status", "Note"]} minWidth={700}>
                            {manualSubmissions.map((m) => (
                                <tr key={m.id} className={rowClass}>
                                    <td className={`${cellClass} text-front-muted`}>{m.submitted}</td>
                                    <td className={`${cellClass} font-mono text-xs text-front-ink/90`}>{m.transaction_id}</td>
                                    <td className={`${cellClass} text-front-muted`}>{[m.plan, m.cycle].filter(Boolean).join(" · ") || "—"}</td>
                                    <td className={`${cellClass} text-right tabular-nums text-front-ink`}>{money(m.amount)}</td>
                                    <td className={cellClass}>
                                        <PaymentBadge status={m.status} />
                                    </td>
                                    <td className={`${cellClass} text-front-muted`}>{m.review_note ?? "—"}</td>
                                </tr>
                            ))}
                        </Table>
                    </section>
                )}

                <section>
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-display text-lg font-medium text-front-ink">Platform activity on this store</h2>
                        <Link href={route("platform.activity.index", { store: store.id })} className="text-sm text-front-accent hover:underline">
                            Full log
                        </Link>
                    </div>
                    <Table head={["When", "Who", "What"]} empty={audit.length === 0 ? "Nothing yet." : null} minWidth={700}>
                        {audit.map((log) => (
                            <tr key={log.id} className={rowClass}>
                                <td className={`${cellClass} whitespace-nowrap text-front-muted`}>{log.time}</td>
                                <td className={`${cellClass} whitespace-nowrap text-front-ink/90`}>{log.admin}</td>
                                <td className={`${cellClass} text-front-muted`}>{log.description}</td>
                            </tr>
                        ))}
                    </Table>
                </section>
            </div>

            {canManage && <SubscriptionDialog show={editing} onClose={() => setEditing(false)} store={store} subscription={subscription} planOptions={planOptions} />}
            {store.owner?.can_impersonate && (
                <ImpersonateDialog show={impersonating} onClose={() => setImpersonating(false)} store={store} minutes={supportMinutes} />
            )}
        </PlatformLayout>
    );
}

function SubscriptionDialog({ show, onClose, store, subscription, planOptions }) {
    const nextMonth = new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10);
    const { data, setData, put, processing, errors, reset } = useForm({
        plan: subscription?.plan ?? planOptions[0]?.name ?? "",
        billing_cycle: subscription?.billing_cycle ?? "monthly",
        status: subscription && subscription.status !== "grace" ? subscription.status : "active",
        current_period_end: subscription?.period_end_iso && subscription.period_end_iso > new Date().toISOString().slice(0, 10) ? subscription.period_end_iso : nextMonth,
        amount: subscription?.amount ?? "",
        reason: "",
    });
    const plan = planOptions.find((p) => p.name === data.plan);
    const listPrice = plan?.self_serve ? (data.billing_cycle === "yearly" ? plan.yearly : plan.monthly) : null;

    const submit = (e) => {
        e.preventDefault();
        put(route("platform.stores.subscription", store.id), {
            preserveScroll: true,
            onSuccess: () => {
                reset("reason");
                onClose();
            },
        });
    };

    return (
        <Dialog
            show={show}
            onClose={onClose}
            title="Change subscription"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" form="subscription-form" processing={processing}>
                        Save
                    </Button>
                </>
            }
        >
            <form id="subscription-form" onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                <p className="text-sm text-front-muted sm:col-span-2">
                    Takes effect now and replaces any change the owner scheduled. No payment is recorded; use this to extend a trial, give free time, agree a custom price, or make the store
                    read-only.
                </p>
                <Field label="Plan" error={errors.plan}>
                    <select value={data.plan} onChange={(e) => setData("plan", e.target.value)} className={inputClass}>
                        {planOptions.map((p) => (
                            <option key={p.name} value={p.name}>
                                {p.name}
                                {!p.self_serve && " (custom price)"}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Billing cycle" error={errors.billing_cycle}>
                    <select value={data.billing_cycle} onChange={(e) => setData("billing_cycle", e.target.value)} className={inputClass}>
                        <option value="monthly">Monthly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </Field>
                <Field label="Status" error={errors.status}>
                    <select value={data.status} onChange={(e) => setData("status", e.target.value)} className={inputClass}>
                        <option value="trial">Trial</option>
                        <option value="active">Active (paid)</option>
                        <option value="suspended">Read-only now</option>
                    </select>
                </Field>
                {data.status !== "suspended" && (
                    <Field label="Renews on" error={errors.current_period_end} hint="Access is paid up to, not including, this day.">
                        <input type="date" value={data.current_period_end} onChange={(e) => setData("current_period_end", e.target.value)} className={inputClass} />
                    </Field>
                )}
                <Field
                    label="Price per cycle (৳)"
                    error={errors.amount}
                    hint={listPrice !== null ? "Self-serve plans always renew at the list price." : "The agreed price, charged at each renewal."}
                    className="sm:col-span-2"
                >
                    {listPrice !== null ? (
                        <input value={money(listPrice)} disabled className={inputClass} />
                    ) : (
                        <input type="number" min="1" value={data.amount} onChange={(e) => setData("amount", e.target.value)} className={inputClass} />
                    )}
                </Field>
                <Field label="Reason (for the audit log)" error={errors.reason} className="sm:col-span-2">
                    <textarea value={data.reason} onChange={(e) => setData("reason", e.target.value)} rows={2} className={inputClass} placeholder="e.g. Two free weeks after the outage on 3 Dec" />
                </Field>
            </form>
        </Dialog>
    );
}

function ImpersonateDialog({ show, onClose, store, minutes }) {
    const { data, setData, post, processing, errors } = useForm({ reason: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.stores.impersonate", store.id));
    };

    return (
        <Dialog
            show={show}
            onClose={onClose}
            title={`Sign in as ${store.owner.name}`}
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" form="impersonate-form" processing={processing}>
                        Sign in as owner
                    </Button>
                </>
            }
        >
            <form id="impersonate-form" onSubmit={submit} className="space-y-4">
                <ul className="list-disc space-y-1 pl-5 text-sm text-front-muted">
                    <li>You'll see {store.name} exactly as the owner does.</li>
                    <li>The session ends after {minutes} minutes, or when you click "End session".</li>
                    <li>The owner sees in their activity log that Dokan support signed in, and why.</li>
                    <li>You can't change their password or email, pay, change the plan, or manage staff.</li>
                </ul>
                <Field label="Reason" error={errors.reason || errors.status}>
                    <textarea value={data.reason} onChange={(e) => setData("reason", e.target.value)} rows={2} className={inputClass} placeholder="e.g. Owner asked for help setting up receipt printing (ticket by phone)" />
                </Field>
            </form>
        </Dialog>
    );
}
