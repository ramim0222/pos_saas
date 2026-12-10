import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Loader2, Plus, X } from "lucide-react";

import StatusBadge from "@/Components/Admin/StatusBadge";
import { FrontButton } from "@/Components/Front/Button";
import { money } from "@/lib/locale";

import { t } from "@/lib/i18n";
export default function SupplierDetailPanel({ open, onClose, supplier, canRecordPayment = false }) {
    const rootRef = useRef(null);
    const panelRef = useRef(null);
    const [showPaymentForm, setShowPaymentForm] = useState(false);
    const [amount, setAmount] = useState("");
    const [method, setMethod] = useState("bank_transfer");
    const [paidAt, setPaidAt] = useState(() => new Date().toISOString().slice(0, 10));
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState({});
    // This supplier's orders and payments, loaded when the panel opens (PurchaseOrderController::history).
    const [records, setRecords] = useState(null);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        if (!open || !supplier) return;
        let cancelled = false;
        setRecords(null);
        axios
            .get(route("admin.purchases.suppliers.history", supplier.id))
            .then(({ data }) => !cancelled && setRecords(data))
            .catch(() => !cancelled && setRecords({ orders: [], payments: [], failed: true }));
        return () => {
            cancelled = true;
        };
    }, [open, supplier, reload]);

    useEffect(() => {
        if (!open) return;
        setShowPaymentForm(false);
        setAmount("");
        setMethod("bank_transfer");
        setPaidAt(new Date().toISOString().slice(0, 10));
        setErrors({});
    }, [open, supplier]);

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

    if (!supplier) return null;

    const history = records?.orders ?? [];
    const ledger = records?.payments ?? [];
    const placeholder = (
        <p className="flex items-center justify-center gap-2 rounded-lg border border-dashed border-front-line px-3 py-4 text-xs text-front-muted">
            {records?.failed ? (
                t("Couldn't load this. Close the panel and open it again.")
            ) : (
                <>
                    <Loader2 size={13} className="animate-spin" />
                    {t("Loading…")}
                </>
            )}
        </p>
    );

    const submitPayment = (e) => {
        e.preventDefault();
        setErrors({});
        setProcessing(true);

        router.post(
            route("admin.purchases.suppliers.payments.store", supplier.id),
            { amount, method, paid_at: paidAt },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onSuccess: () => {
                    setShowPaymentForm(false);
                    setAmount("");
                    setReload((n) => n + 1);
                },
                onError: (err) => setErrors(err),
            },
        );
    };

    return (
        <div ref={rootRef} className="fixed inset-0 z-50 hidden">
            <div data-backdrop className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className="relative ml-auto flex h-full w-full max-w-2xl flex-col bg-front-bg shadow-2xl">
                <div className="flex shrink-0 items-start justify-between border-b border-front-line px-6 py-5">
                    <div>
                        <div className="flex items-center gap-3">
                            <h2 className="font-display text-xl font-medium text-front-ink">{supplier.name}</h2>
                            <StatusBadge status={supplier.is_active ? "active" : "inactive"} />
                        </div>
                        <p className="mt-1 text-sm text-front-muted">
                            {supplier.contact_person ?? t("No contact set")} · {supplier.phone ?? supplier.email ?? "—"}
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
                    <div className="grid grid-cols-3 gap-4">
                        <div className="rounded-xl border border-front-line bg-front-surface px-4 py-3">
                            <p className="text-xs text-front-muted uppercase">{t("Total POs")}</p>
                            <p className="mt-1 font-display text-xl font-semibold text-front-ink tabular-figures">{supplier.total_pos}</p>
                        </div>
                        <div className="rounded-xl border border-front-line bg-front-surface px-4 py-3">
                            <p className="text-xs text-front-muted uppercase">{t("Total spend")}</p>
                            <p className="mt-1 font-display text-xl font-semibold text-front-ink tabular-figures">
                                {money(supplier.total_spend)}
                            </p>
                        </div>
                        <div className="rounded-xl border border-front-line bg-front-surface px-4 py-3">
                            <p className="text-xs text-front-muted uppercase">{t("Outstanding")}</p>
                            <p className="mt-1 font-display text-xl font-semibold text-front-accent tabular-figures">
                                {money(supplier.outstanding_balance)}
                            </p>
                        </div>
                    </div>

                    <div>
                        <p className="mb-3 text-xs font-medium tracking-wide text-front-muted uppercase">{t("Purchase history")}</p>
                        {records === null || records.failed ? (
                            placeholder
                        ) : history.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-front-line px-3 py-4 text-center text-xs text-front-muted">
                               {t("No purchase orders yet for this supplier.")}
                            </p>
                        ) : (
                            <div className="overflow-hidden rounded-xl border border-front-line">
                                <table className="w-full border-collapse text-sm">
                                    <thead>
                                        <tr className="border-b border-front-line bg-front-surface text-left text-xs font-medium text-front-muted uppercase">
                                            <th scope="col" className="px-3 py-2.5">{t("PO number")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Date")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Total")}</th>
                                            <th scope="col" className="px-3 py-2.5">{t("Status")}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {history.map((po) => (
                                            <tr key={po.id} className="border-b border-front-line last:border-b-0">
                                                <td className="px-3 py-2.5 text-front-ink/90">{po.po_number}</td>
                                                <td className="px-3 py-2.5 text-front-muted">{po.order_date}</td>
                                                <td className="px-3 py-2.5 font-medium tabular-figures text-front-ink/90">
                                                    {money(po.total_amount)}
                                                </td>
                                                <td className="px-3 py-2.5">
                                                    <StatusBadge status={po.status} />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    <div>
                        <div className="mb-3 flex items-center justify-between">
                            <p className="text-xs font-medium tracking-wide text-front-muted uppercase">{t("Payment ledger")}</p>
                            {canRecordPayment && <button
                                type="button"
                                onClick={() => setShowPaymentForm((v) => !v)}
                                className="flex items-center gap-1 text-xs font-medium text-front-accent hover:underline"
                            >
                                <Plus size={13} />
                               {t("Record payment")}
                            </button>}
                        </div>

                        {canRecordPayment && showPaymentForm && (
                            <form onSubmit={submitPayment} noValidate className="mb-4 grid grid-cols-1 gap-3 rounded-lg border border-front-line p-3 sm:grid-cols-4">
                                <input
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    value={amount}
                                    onChange={(e) => setAmount(e.target.value)}
                                    placeholder={t("Amount")}
                                    className="rounded-lg border border-front-line bg-front-bg px-2.5 py-2 text-xs text-front-ink outline-none focus:border-front-accent"
                                    required
                                />
                                <select
                                    value={method}
                                    onChange={(e) => setMethod(e.target.value)}
                                    className="rounded-lg border border-front-line bg-front-bg px-2.5 py-2 text-xs text-front-ink outline-none focus:border-front-accent"
                                >
                                    <option value="bank_transfer">{t("Bank transfer")}</option>
                                    <option value="cash">{t("Cash")}</option>
                                    <option value="bkash">{t("bKash")}</option>
                                    <option value="cheque">{t("Cheque")}</option>
                                </select>
                                <input
                                    type="date"
                                    value={paidAt}
                                    onChange={(e) => setPaidAt(e.target.value)}
                                    className="rounded-lg border border-front-line bg-front-bg px-2.5 py-2 text-xs text-front-ink outline-none focus:border-front-accent"
                                    required
                                />
                                <FrontButton type="submit" size="sm" disabled={processing || !amount}>
                                    {processing ? <Loader2 size={14} className="animate-spin" /> : t("Save")}
                                </FrontButton>
                                {errors.amount && <p className="col-span-full text-xs text-red-400">{errors.amount}</p>}
                            </form>
                        )}

                        {records === null || records.failed ? (
                            placeholder
                        ) : ledger.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-front-line px-3 py-4 text-center text-xs text-front-muted">
                               {t("No payments recorded yet.")}
                            </p>
                        ) : (
                            <div className="space-y-1">
                                {ledger.map((payment) => (
                                    <div key={payment.id} className="flex items-center justify-between rounded-lg px-2 py-2.5 hover:bg-front-surface">
                                        <div>
                                            <p className="text-sm text-front-ink/90">
                                                {payment.po_number ? t("Against {po_number}", { po_number: payment.po_number }) : t("General payment")}
                                            </p>
                                            <p className="text-xs text-front-muted capitalize">
                                                {payment.method?.replace("_", " ")} · {payment.paid_at}
                                            </p>
                                        </div>
                                        <span className="text-sm font-medium text-front-green tabular-figures">
                                            {money(payment.amount)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
