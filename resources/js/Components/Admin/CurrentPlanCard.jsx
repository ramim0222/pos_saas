import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { CalendarClock, Repeat } from "lucide-react";

import { plural, t } from "@/lib/i18n";

const STATUS_META = {
    trial: { label: (s) => plural(s.days_left ?? 0, "Trial — {count} day left", "Trial — {count} days left"), className: "bg-front-accent/15 text-front-accent" },
    active: { label: () => t("Active"), className: "bg-front-green/15 text-front-green" },
    grace: { label: (s) => plural(s.days_left ?? 0, "Grace period — {count} day left", "Grace period — {count} days left"), className: "bg-amber-400/15 text-amber-500" },
    suspended: { label: () => t("Read-only"), className: "bg-red-400/15 text-red-400" },
};

function periodLine(s) {
    switch (s.status) {
        case "trial":
            return <>{t("Free trial until")} <strong className="font-medium text-front-ink">{s.current_period_end}</strong></>;
        case "active":
            return <>{t("Paid until")} <strong className="font-medium text-front-ink">{s.current_period_end}</strong> {t("(renewal date)")}</>;
        case "grace":
            return (
                <>
                   {t("Ended")} <strong className="font-medium text-front-ink">{s.current_period_end}</strong>{t(". Everything keeps working until")} <strong className="font-medium text-front-ink">{s.grace_ends_at}</strong>{t(", then the store becomes read-only.")}
                </>
            );
        default:
            return (
                <>
                   {t("Read-only since")} <strong className="font-medium text-front-ink">{s.grace_ends_at ?? s.current_period_end}</strong>{t(". You can view and export everything; renew to sell and make changes again.")}
                </>
            );
    }
}

export default function CurrentPlanCard({ subscription }) {
    const rootRef = useRef(null);
    const badgeRef = useRef(null);

    useGSAP(
        () => {
            gsap.from(rootRef.current, { opacity: 0, y: 14, duration: 0.5, ease: "power2.out" });
        },
        { scope: rootRef },
    );

    useGSAP(
        () => {
            if (!badgeRef.current) return;
            gsap.fromTo(badgeRef.current, { opacity: 0, y: -4 }, { opacity: 1, y: 0, duration: 0.4, ease: "power2.out" });
        },
        { scope: rootRef, dependencies: [subscription.status, subscription.days_left] },
    );

    const meta = STATUS_META[subscription.status] ?? STATUS_META.active;
    const pending = subscription.pending_plan || subscription.pending_billing_cycle;

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p className="text-xs font-medium tracking-wide text-front-muted uppercase">{t("Current plan")}</p>
                    <p className="mt-2 font-display text-3xl font-semibold text-front-ink">{subscription.plan}</p>
                    <p className="mt-1 text-sm text-front-muted">
                        ৳ {subscription.amount.toLocaleString("en-US")} / {subscription.billing_cycle === "yearly" ? t("year") : t("month")}
                    </p>
                </div>

                <span ref={badgeRef} className={`inline-flex items-center rounded-full px-3 py-1.5 text-xs font-medium ${meta.className}`}>
                    {meta.label(subscription)}
                </span>
            </div>

            <div className="mt-6 space-y-2">
                <div className="flex items-start gap-2 rounded-xl border border-front-line bg-front-bg px-4 py-3 text-sm text-front-ink/85">
                    <CalendarClock size={16} className="mt-0.5 shrink-0 text-front-muted" />
                    <span>{periodLine(subscription)}</span>
                </div>
                {pending && (
                    <div className="flex items-start gap-2 rounded-xl border border-front-line bg-front-bg px-4 py-3 text-sm text-front-ink/85">
                        <Repeat size={16} className="mt-0.5 shrink-0 text-front-muted" />
                        <span>
                           {t("From your next renewal:")} <strong className="font-medium text-front-ink">{subscription.pending_plan ?? subscription.plan}</strong>{t(", billed")} {subscription.pending_billing_cycle ?? subscription.billing_cycle}.
                        </span>
                    </div>
                )}
            </div>
        </div>
    );
}
