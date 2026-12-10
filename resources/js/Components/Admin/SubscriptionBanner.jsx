import { Link, usePage } from "@inertiajs/react";
import { AlertTriangle, Clock, Lock } from "lucide-react";

import { plural, t } from "@/lib/i18n";
import useCan from "@/lib/useCan";

/**
 * Tells everyone in the store when the trial is nearly over, the
 * subscription is in its grace period, or the store is read-only.
 */
export default function SubscriptionBanner({ compact = false }) {
    const subscription = usePage().props.auth?.subscription;
    const can = useCan();

    if (!subscription) return null;

    const owner = can("billing.manage");
    const { status, days_left: days } = subscription;
    let tone;
    let Icon;
    let text;
    let cta;

    if (status === "suspended") {
        tone = "border-red-400/40 bg-red-400/10 text-red-500";
        Icon = Lock;
        text = t("The subscription has ended, so the store is read-only. You can view and export everything, but sales and changes are paused.");
        cta = owner ? t("Renew now") : t("Ask the store owner to renew.");
    } else if (status === "grace") {
        tone = "border-amber-400/40 bg-amber-400/10 text-amber-600";
        Icon = AlertTriangle;
        text = plural(
            days ?? 0,
            "The subscription has ended. Everything keeps working for {count} more day, then the store becomes read-only.",
            "The subscription has ended. Everything keeps working for {count} more days, then the store becomes read-only.",
        );
        cta = owner ? t("Renew now") : t("Ask the store owner to renew.");
    } else if (status === "trial" && days !== null && days <= 3 && owner) {
        tone = "border-front-accent/40 bg-front-accent/10 text-front-accent";
        Icon = Clock;
        text = days === 0 ? t("Your free trial ends today.") : plural(days, "Your free trial ends in {count} day.", "Your free trial ends in {count} days.");
        cta = t("Choose a plan");
    } else {
        return null;
    }

    return (
        <div className={`flex flex-wrap items-center gap-x-3 gap-y-1 border text-sm ${compact ? "mx-4 mt-2 shrink-0 rounded-lg px-3 py-2" : "mb-6 rounded-xl px-4 py-3"} ${tone}`}>
            <Icon size={16} className="shrink-0" />
            <span className="min-w-0 flex-1">{text}</span>
            {owner ? (
                <Link href={route("admin.billing.index")} className="shrink-0 font-semibold underline underline-offset-2">
                    {cta}
                </Link>
            ) : (
                <span className="shrink-0 font-medium">{cta}</span>
            )}
        </div>
    );
}
