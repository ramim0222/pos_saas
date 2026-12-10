import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Check, Loader2 } from "lucide-react";

import { plural, t } from "@/lib/i18n";
const money = (n) => `৳ ${Number(n).toLocaleString("en-US")}`;

function intro(status) {
    switch (status) {
        case "trial":
            return t("Pick the plan you'll continue on after your trial. Yearly is billed once for 12 months.");
        case "active":
            return t("Upgrades start now: you pay only the difference for the days left. Downgrades and billing-cycle changes start at your next renewal.");
        default:
            return t("Choose the plan your renewal pays for.");
    }
}

export default function PlanComparisonSection({ subscription, plans, upgrades, onlineCheckout }) {
    const rootRef = useRef(null);
    const [cycle, setCycle] = useState(subscription.pending_billing_cycle ?? subscription.billing_cycle);
    const [processingPlan, setProcessingPlan] = useState(null);
    const [confirming, setConfirming] = useState(null);

    useGSAP(
        () => {
            gsap.from("[data-plan-card]", { opacity: 0, y: 16, duration: 0.5, stagger: 0.08, ease: "power2.out" });
        },
        { scope: rootRef },
    );

    const renewalPlan = subscription.pending_plan ?? subscription.plan;
    const renewalCycle = subscription.pending_billing_cycle ?? subscription.billing_cycle;

    const submit = (planName) => {
        setConfirming(null);
        setProcessingPlan(planName);
        router.post(
            route("admin.billing.change-plan"),
            { plan: planName, billing_cycle: cycle },
            { preserveScroll: true, onFinish: () => setProcessingPlan(null) },
        );
    };

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p className="font-display text-lg font-medium text-front-ink">{t("Change plan")}</p>
                    <p className="mt-1 max-w-2xl text-sm text-front-muted">{intro(subscription.status)}</p>
                </div>
                <div className="inline-flex shrink-0 rounded-full border border-front-line p-1">
                    {["monthly", "yearly"].map((c) => (
                        <button
                            key={c}
                            type="button"
                            onClick={() => setCycle(c)}
                            className={`rounded-full px-3.5 py-1.5 text-xs font-medium capitalize transition-colors ${
                                cycle === c ? "bg-front-accent text-front-accent-ink" : "text-front-muted hover:text-front-ink"
                            }`}
                        >
                            {t(c)}
                        </button>
                    ))}
                </div>
            </div>

            <div className="mt-6 grid grid-cols-1 gap-4 lg:grid-cols-3">
                {plans.map((plan) => {
                    const isCurrent = plan.name === subscription.plan && cycle === subscription.billing_cycle;
                    const isRenewal = !isCurrent && plan.name === renewalPlan && cycle === renewalCycle;
                    const price = cycle === "yearly" ? plan.yearly : plan.monthly;
                    const upgrade = subscription.status === "active" ? upgrades[plan.name] : null;
                    const busy = processingPlan === plan.name;

                    let label = "Switch to this plan";
                    if (isCurrent) label = renewalPlan === subscription.plan && renewalCycle === subscription.billing_cycle ? "Current plan" : "Keep this plan";
                    else if (isRenewal) label = "Starts at renewal";
                    else if (upgrade) label = t("Upgrade now — {amount}", { amount: money(upgrade.amount) });
                    else if (subscription.status === "active") label = "Switch at renewal";
                    else if (subscription.status !== "trial") label = "Renew on this plan";

                    const disabled =
                        busy ||
                        isRenewal ||
                        (isCurrent && label === "Current plan") ||
                        (upgrade && !onlineCheckout);

                    return (
                        <div
                            key={plan.name}
                            data-plan-card
                            className={`flex flex-col rounded-xl border p-5 ${
                                isCurrent ? "border-front-accent bg-front-accent/[0.05]" : "border-front-line bg-front-bg"
                            }`}
                        >
                            <div className="flex items-center justify-between">
                                <p className="font-display text-lg font-medium text-front-ink">{plan.name}</p>
                                {isCurrent && (
                                    <span className="rounded-full bg-front-accent/15 px-2.5 py-0.5 text-[11px] font-medium text-front-accent">
                                       {t("Current")}
                                    </span>
                                )}
                                {isRenewal && (
                                    <span className="rounded-full bg-front-line px-2.5 py-0.5 text-[11px] font-medium text-front-muted">
                                       {t("Next renewal")}
                                    </span>
                                )}
                            </div>
                            <p className="mt-2 font-display text-2xl font-semibold tabular-figures text-front-ink">
                                {plan.custom ? (
                                    t("Custom")
                                ) : (
                                    <>
                                        {money(price)}
                                        <span className="text-sm font-normal text-front-muted"> /{cycle === "yearly" ? "yr" : "mo"}</span>
                                    </>
                                )}
                            </p>

                            <ul className="mt-4 flex-1 space-y-2">
                                {plan.features.map((feature) => (
                                    <li key={feature} className="flex items-start gap-2 text-sm text-front-ink/80">
                                        <Check size={14} className="mt-0.5 shrink-0 text-front-green" />
                                        {t(feature)}
                                    </li>
                                ))}
                            </ul>

                            {plan.custom ? (
                                <a
                                    href="mailto:hello@dokan.app?subject=Enterprise%20plan"
                                    className="mt-5 flex items-center justify-center rounded-full border border-front-accent px-4 py-2 text-sm font-medium text-front-accent hover:bg-front-accent hover:text-front-accent-ink"
                                >
                                   {t("Contact sales")}
                                </a>
                            ) : confirming === plan.name && upgrade ? (
                                <div className="mt-5 rounded-lg border border-front-accent/40 bg-front-surface p-3 text-sm text-front-ink/85">
                                    <p>
                                       {t("Pay")} <strong>{money(upgrade.amount)}</strong> {plural(upgrade.days_left, "now for the {count} day left of this period. Then", "now for the {count} days left of this period. Then")} {plan.name} {t("renews at")}{" "}
                                        {money(subscription.billing_cycle === "yearly" ? plan.yearly : plan.monthly)} a{" "}
                                        {subscription.billing_cycle === "yearly" ? t("year") : t("month")}.
                                    </p>
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        <button
                                            type="button"
                                            onClick={() => submit(plan.name)}
                                            className="flex-1 rounded-full bg-[#e2136e] px-3 py-2 text-xs font-semibold whitespace-nowrap text-white hover:bg-[#c8105f]"
                                        >
                                           {t("Pay with bKash")}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setConfirming(null)}
                                            className="flex-1 rounded-full border border-front-line px-3 py-2 text-xs font-medium whitespace-nowrap text-front-ink"
                                        >
                                           {t("Cancel")}
                                        </button>
                                    </div>
                                </div>
                            ) : (
                                <>
                                    <button
                                        type="button"
                                        onClick={() => (upgrade ? setConfirming(plan.name) : submit(plan.name))}
                                        disabled={disabled}
                                        className={`mt-5 flex items-center justify-center gap-1.5 rounded-full border px-4 py-2 text-sm font-medium transition-colors disabled:opacity-50 ${
                                            isCurrent || isRenewal
                                                ? "border-front-line text-front-muted"
                                                : "border-front-accent text-front-accent hover:bg-front-accent hover:text-front-accent-ink"
                                        }`}
                                    >
                                        {busy ? (
                                            <>
                                                <Loader2 size={14} className="animate-spin" />
                                               {t("Saving")}
                                            </>
                                        ) : (
                                            t(label)
                                        )}
                                    </button>
                                    {upgrade && !onlineCheckout && (
                                        <p className="mt-2 text-center text-xs text-front-muted">{t("Upgrades need online bKash checkout. Contact support.")}</p>
                                    )}
                                </>
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
