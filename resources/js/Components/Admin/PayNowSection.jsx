import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Info, Loader2 } from "lucide-react";

import { t } from "@/lib/i18n";
function explain(subscription, renewal) {
    const cycle = renewal.cycle === "yearly" ? t("year") : t("month");
    const date = subscription.current_period_end;
    switch (subscription.status) {
        case "trial":
            return t("Paying now doesn't cut your trial short: your first paid {cycle} starts when the trial ends.", { cycle });
        case "active":
            return t("Paying early keeps every day you've paid for: the new {cycle} is added after {date}.", { cycle, date });
        case "grace":
            return t("Your new {cycle} counts from {date}, when the last one ended.", { cycle, date });
        default:
            return t("Your new {cycle} starts today and the store opens again straight away.", { cycle });
    }
}

export default function PayNowSection({ subscription, renewal, onlineCheckout }) {
    const rootRef = useRef(null);
    const [processing, setProcessing] = useState(false);

    useGSAP(
        () => {
            gsap.from(rootRef.current, { opacity: 0, y: 14, duration: 0.5, ease: "power2.out", delay: 0.08 });
        },
        { scope: rootRef },
    );

    const pay = () => {
        setProcessing(true);
        // The server answers with a redirect to bKash's payment page.
        router.post(route("admin.billing.pay-now"), {}, { preserveScroll: true, onFinish: () => setProcessing(false) });
    };

    const urgent = subscription.status === "grace" || subscription.status === "suspended";

    return (
        <div
            ref={rootRef}
            className={`rounded-2xl border bg-front-surface p-6 sm:p-8 ${urgent ? "border-amber-400/50" : "border-front-line"}`}
        >
            <p className="font-display text-lg font-medium text-front-ink">
                {subscription.status === "trial" ? t("Subscribe") : t("Renew your subscription")}
            </p>

            <div className="mt-5 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-front-line bg-front-bg px-5 py-4">
                <div>
                    <p className="text-xs text-front-muted uppercase">{t("Next payment")}</p>
                    {renewal.amount ? (
                        <p className="mt-1 font-display text-2xl font-semibold tabular-figures text-front-ink">
                            ৳ {renewal.amount.toLocaleString("en-US")}
                        </p>
                    ) : (
                        <p className="mt-1 font-display text-2xl font-semibold text-front-ink">{t("Custom")}</p>
                    )}
                    <p className="mt-0.5 text-xs text-front-muted">
                       {t("{plan}, billed {cycle} · covers {period_start} – {period_end}", { plan: renewal.plan, cycle: renewal.cycle, period_start: renewal.period_start, period_end: renewal.period_end })}
                    </p>
                </div>

                <div className="flex flex-wrap gap-2">
                    {onlineCheckout && renewal.amount ? (
                        <button
                            type="button"
                            onClick={pay}
                            disabled={processing}
                            className="flex items-center gap-1.5 rounded-full bg-[#e2136e] px-5 py-2 text-sm font-semibold text-white hover:bg-[#c8105f] disabled:opacity-60"
                        >
                            {processing && <Loader2 size={14} className="animate-spin" />}
                           {t("Pay with bKash")}
                        </button>
                    ) : null}
                    <a
                        href="#manual-payment"
                        className="rounded-full border border-front-accent px-4 py-2 text-sm font-medium text-front-accent hover:bg-front-accent hover:text-front-accent-ink"
                    >
                       {t("Pay manually")}
                    </a>
                </div>
            </div>

            <p className="mt-4 flex items-start gap-1.5 text-xs text-front-muted">
                <Info size={13} className="mt-0.5 shrink-0" />
                <span>
                    {renewal.amount ? explain(subscription, renewal) : t("Your plan is priced per store. Contact us to renew.")}
                    {!onlineCheckout && t(" Online bKash checkout isn't switched on yet, so send the amount by bKash and submit the transaction ID below.")}
                </span>
            </p>
        </div>
    );
}
