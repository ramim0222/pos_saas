import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ArrowDownCircle, ArrowUpCircle, Pencil, Sliders, X } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";
import LoyaltyRing from "@/Components/Admin/LoyaltyRing";
import { formatMoney, METHOD_LABELS } from "@/lib/money";
import { money } from "@/lib/locale";

import { t } from "@/lib/i18n";
const LEDGER_META = {
    earned: { icon: ArrowUpCircle, className: "text-front-green" },
    redeemed: { icon: ArrowDownCircle, className: "text-red-400" },
    adjusted: { icon: Sliders, className: "text-front-accent" },
};

export default function CustomerDetailPanel({ open, onClose, customer, groups, onEdit, onAdjustPoints, canCollectDue = false }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);
    const ledgerRef = useRef(null);

    useGSAP(
        () => {
            if (open) {
                gsap.set(rootRef.current, { display: "flex" });
                gsap.fromTo("[data-backdrop]", { opacity: 0 }, { opacity: 1, duration: 0.3, ease: "power1.out" });
                gsap.fromTo(panelRef.current, { xPercent: 100 }, { xPercent: 0, duration: 0.4, ease: "power3.out" });
            } else if (rootRef.current) {
                gsap.to(panelRef.current, { xPercent: 100, duration: 0.32, ease: "power2.in" });
                gsap.to("[data-backdrop]", {
                    opacity: 0,
                    duration: 0.25,
                    onComplete: () => gsap.set(rootRef.current, { display: "none" }),
                });
            }
        },
        { scope: rootRef, dependencies: [open] },
    );

    useGSAP(
        () => {
            if (!open || !ledgerRef.current) return;
            gsap.fromTo(
                "[data-ledger-row]",
                { opacity: 0, x: 12 },
                { opacity: 1, x: 0, duration: 0.35, stagger: 0.05, ease: "power2.out", delay: 0.2 },
            );
        },
        { scope: rootRef, dependencies: [open, customer?.id] },
    );

    if (!customer) return null;

    const changeGroup = (groupId) => {
        router.put(
            route("admin.customers.update", customer.id),
            {
                name: customer.name,
                phone: customer.phone,
                email: customer.email,
                address: customer.address,
                notes: customer.notes,
                customer_group_id: groupId || null,
            },
            { preserveScroll: true },
        );
    };

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 hidden">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-2xl flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-start justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <h2 className="font-display text-xl font-medium text-front-ink">{customer.name}</h2>
                        <p className="mt-1 text-sm text-front-muted">
                            {customer.phone ?? t("No phone")} {customer.email && `· ${customer.email}`}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={t("Close panel")}
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <X size={18} />
                    </button>
                </div>

                <div className="flex-1 space-y-6 overflow-y-auto px-6 py-6">
                    <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-front-line bg-front-surface px-5 py-5">
                        <LoyaltyRing points={customer.loyalty_points} />
                        <div className="flex flex-col items-start gap-2 sm:items-end">
                            <select
                                value={customer.group?.id ?? ""}
                                onChange={(e) => changeGroup(e.target.value)}
                                aria-label={t("Change customer group")}
                                className="rounded-full border border-front-line bg-front-bg px-3 py-1.5 text-xs text-front-ink outline-none focus:border-front-accent"
                            >
                                <option value="">{t("No group")}</option>
                                {groups.map((g) => (
                                    <option key={g.id} value={g.id}>
                                       {t("{name} ({discount_percent}% off)", { name: g.name, discount_percent: g.discount_percent })}
                                    </option>
                                ))}
                            </select>
                            {onAdjustPoints && <button
                                type="button"
                                onClick={() => onAdjustPoints(customer)}
                                className="flex items-center gap-1.5 rounded-full border border-front-line px-3 py-1.5 text-xs font-medium text-front-ink hover:border-front-accent"
                            >
                                <Sliders size={12} />
                               {t("Adjust points")}
                            </button>}
                        </div>
                    </div>

                    {customer.due_balance > 0 && <DueBlock key={customer.id} customer={customer} canCollect={canCollectDue} />}

                    <div>
                        <p className="mb-3 text-xs font-medium tracking-wide text-front-muted uppercase">
                           {t("Purchase history")}{customer.purchase_history.length >= 20 ? t(" (latest 20)") : ""}
                        </p>
                        {customer.purchase_history.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-front-line px-3 py-4 text-center text-xs text-front-muted">
                               {t("No purchases yet.")}
                            </p>
                        ) : (
                            <div className="overflow-hidden rounded-xl border border-front-line">
                                <table className="w-full border-collapse text-sm">
                                    <thead>
                                        <tr className="border-b border-front-line bg-front-surface text-left text-xs font-medium text-front-muted uppercase">
                                            <th scope="col" className="px-3 py-2.5">{t("Sale #")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Date")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Total")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Status")}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {customer.purchase_history.map((sale) => (
                                            <tr key={sale.id} className="border-b border-front-line last:border-b-0">
                                                <td className="px-3 py-2.5 text-front-ink/90">{sale.sale_number}</td>
                                                <td className="px-3 py-2.5 text-front-muted">{sale.sold_at}</td>
                                                <td className="px-3 py-2.5 font-medium tabular-figures text-front-ink/90">
                                                    {money(sale.total)}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <StatusBadge status={sale.status} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    <div ref={ledgerRef}>
                        <p className="mb-3 text-xs font-medium tracking-wide text-front-muted uppercase">{t("Loyalty points ledger")}</p>
                        {customer.ledger.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-front-line px-3 py-4 text-center text-xs text-front-muted">
                               {t("No points activity yet.")}
                            </p>
                        ) : (
                            <div className="space-y-1">
                                {customer.ledger.map((entry) => {
                                    const meta = LEDGER_META[entry.type] ?? LEDGER_META.adjusted;
                                    const Icon = meta.icon;
                                    const positive = entry.points >= 0;
                                    return (
                                        <div key={entry.id} data-ledger-row className="flex items-center justify-between rounded-lg px-2 py-2.5 hover:bg-front-surface">
                                            <div className="flex items-center gap-2.5">
                                                <Icon size={16} className={meta.className} />
                                                <div>
                                                    <p className="text-sm text-front-ink/90 capitalize">{t(entry.type)}</p>
                                                    <p className="text-xs text-front-muted">{entry.reason} · {entry.created_at}</p>
                                                </div>
                                            </div>
                                            <span className={`text-sm font-medium tabular-figures ${positive ? "text-front-green" : "text-red-400"}`}>
                                                {positive ? "+" : ""}
                                                {entry.points}
                                            </span>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>

                <div className="flex shrink-0 items-center justify-end gap-3 border-t border-front-line px-6 py-4">
                    <button
                        type="button"
                        onClick={() => onEdit(customer)}
                        className="flex items-center gap-1.5 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                        <Pencil size={14} />
                       {t("Edit customer")}
                    </button>
                </div>
            </div>
        </div>
    );
}

/** What the customer owes from sales put on their account, and a form to record a payment. */
function DueBlock({ customer, canCollect }) {
    const [amount, setAmount] = useState("");
    const [method, setMethod] = useState("cash");
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        setError(null);
        router.post(
            route("admin.customers.due", customer.id),
            { amount, method },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setAmount(""),
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );
    };

    return (
        <div className="rounded-xl border border-front-accent/30 bg-front-accent/[0.06] px-5 py-4">
            <div className="flex items-baseline justify-between gap-3">
                <p className="text-sm text-front-ink">{t("Owes on account")}</p>
                <p className="font-display text-xl font-medium text-front-accent tabular-nums">{formatMoney(customer.due_balance)}</p>
            </div>
            {canCollect && (
                <form onSubmit={submit} className="mt-3 flex flex-wrap items-center gap-2">
                    <input
                        type="number"
                        min="0.01"
                        step="0.01"
                        max={customer.due_balance}
                        value={amount}
                        onChange={(e) => setAmount(e.target.value)}
                        placeholder={t("Amount paid")}
                        aria-label={t("Amount paid")}
                        className="w-36 rounded-lg border border-front-line bg-front-bg px-3 py-1.5 text-sm text-front-ink outline-none focus:border-front-accent"
                    />
                    <select
                        value={method}
                        onChange={(e) => setMethod(e.target.value)}
                        aria-label={t("Paid by")}
                        className="rounded-lg border border-front-line bg-front-bg px-3 py-1.5 text-sm text-front-ink outline-none"
                    >
                        {["cash", "card", "bkash", "nagad"].map((m) => (
                            <option key={m} value={m}>
                                {METHOD_LABELS[m]}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        onClick={() => setAmount(String(customer.due_balance))}
                        className="text-xs text-front-muted underline hover:text-front-ink"
                    >
                       {t("All of it")}
                    </button>
                    <button
                        type="submit"
                        disabled={busy || !amount}
                        className="ml-auto rounded-full bg-front-accent px-4 py-1.5 text-sm font-semibold text-front-accent-ink disabled:opacity-40"
                    >
                       {t("Record payment")}
                    </button>
                    {error && <p className="w-full text-xs text-red-400">{error}</p>}
                </form>
            )}
        </div>
    );
}
