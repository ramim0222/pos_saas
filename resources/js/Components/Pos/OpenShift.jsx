import { useState } from "react";
import { Link, router } from "@inertiajs/react";
import { ArrowLeft, LockOpen, LogOut } from "lucide-react";

import { fieldClass, labelClass, primaryButton } from "@/Components/Pos/PosDialog";
import { t } from "@/lib/i18n";

/** Shown when the cashier has no open shift: pick the branch and count the float. */
export default function OpenShift({ branches, adminHref }) {
    const [branchId, setBranchId] = useState(String(branches[0]?.id ?? ""));
    const [float, setFloat] = useState("");
    const [notes, setNotes] = useState("");
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        router.post(
            route("admin.pos.shift.open"),
            { branch_id: branchId, opening_float: float || 0, notes },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: setErrors,
            },
        );
    };

    return (
        <div className="flex min-h-screen items-center justify-center bg-front-bg p-6">
            <form onSubmit={submit} className="w-full max-w-md rounded-2xl border border-front-line bg-front-surface p-8">
                <div className="mb-6 flex items-center gap-3">
                    <span className="rounded-full bg-front-accent/15 p-2.5 text-front-accent">
                        <LockOpen size={20} />
                    </span>
                    <div>
                        <h1 className="font-display text-xl font-medium text-front-ink">{t("Open a shift")}</h1>
                        <p className="text-sm text-front-muted">{t("Count the cash in the drawer before your first sale.")}</p>
                    </div>
                </div>

                {branches.length === 0 ? (
                    <p className="text-sm text-red-400">{t("You aren't assigned to an active branch. Ask your manager to add you to one.")}</p>
                ) : (
                    <div className="space-y-4">
                        <div>
                            <label className={labelClass} htmlFor="shift-branch">
                                {t("Branch")}
                            </label>
                            <select id="shift-branch" value={branchId} onChange={(e) => setBranchId(e.target.value)} className={fieldClass}>
                                {branches.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </select>
                            {errors.branch_id && <p className="mt-1.5 text-xs text-red-400">{errors.branch_id}</p>}
                        </div>
                        <div>
                            <label className={labelClass} htmlFor="shift-float">
                                {t("Opening float (cash in drawer)")}
                            </label>
                            <input
                                id="shift-float"
                                data-autofocus
                                autoFocus
                                type="number"
                                min="0"
                                step="0.01"
                                inputMode="decimal"
                                value={float}
                                onChange={(e) => setFloat(e.target.value)}
                                placeholder="0.00"
                                className={`${fieldClass} text-lg`}
                            />
                            {errors.opening_float && <p className="mt-1.5 text-xs text-red-400">{errors.opening_float}</p>}
                        </div>
                        <div>
                            <label className={labelClass} htmlFor="shift-notes">
                                {t("Notes (optional)")}
                            </label>
                            <input id="shift-notes" value={notes} onChange={(e) => setNotes(e.target.value)} className={fieldClass} maxLength={500} />
                        </div>
                        <button type="submit" disabled={busy || !branchId} className={`${primaryButton} w-full py-3 text-base`}>
                            {busy ? t("Opening…") : t("Open shift")}
                        </button>
                    </div>
                )}

                <div className="mt-6 flex items-center justify-center gap-6 text-sm text-front-muted">
                    {adminHref && (
                        <Link href={adminHref} className="flex items-center gap-1.5 hover:text-front-ink">
                            <ArrowLeft size={14} /> {t("Back to admin")}
                        </Link>
                    )}
                    <Link href={route("logout")} method="post" as="button" className="flex items-center gap-1.5 hover:text-front-ink">
                        <LogOut size={14} /> {t("Log out")}
                    </Link>
                </div>
            </form>
        </div>
    );
}
