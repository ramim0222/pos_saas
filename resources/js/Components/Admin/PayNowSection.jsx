import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Info, Loader2 } from "lucide-react";

function explain(subscription, renewal) {
    const cycle = renewal.cycle === "yearly" ? "year" : "month";
    switch (subscription.status) {
        case "trial":
            return `Paying now doesn't cut your trial short: your first paid ${cycle} starts when the trial ends.`;
        case "active":
            return `Paying early keeps every day you've paid for: the new ${cycle} is added after ${subscription.current_period_end}.`;
        case "grace":
            return `Your new ${cycle} counts from ${subscription.current_period_end}, when the last one ended.`;
        default:
            return `Your new ${cycle} starts today and the store opens again straight away.`;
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
                {subscription.status === "trial" ? "Subscribe" : "Renew your subscription"}
            </p>

            <div className="mt-5 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-front-line bg-front-bg px-5 py-4">
                <div>
                    <p className="text-xs text-front-muted uppercase">Next payment</p>
                    {renewal.amount ? (
                        <p className="mt-1 font-display text-2xl font-semibold tabular-figures text-front-ink">
                            ৳ {renewal.amount.toLocaleString("en-US")}
                        </p>
                    ) : (
                        <p className="mt-1 font-display text-2xl font-semibold text-front-ink">Custom</p>
                    )}
                    <p className="mt-0.5 text-xs text-front-muted">
                        {renewal.plan}, billed {renewal.cycle} · covers {renewal.period_start} – {renewal.period_end}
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
                            Pay with bKash
                        </button>
                    ) : null}
                    <a
                        href="#manual-payment"
                        className="rounded-full border border-front-accent px-4 py-2 text-sm font-medium text-front-accent hover:bg-front-accent hover:text-front-accent-ink"
                    >
                        Pay manually
                    </a>
                </div>
            </div>

            <p className="mt-4 flex items-start gap-1.5 text-xs text-front-muted">
                <Info size={13} className="mt-0.5 shrink-0" />
                <span>
                    {renewal.amount ? explain(subscription, renewal) : "Your plan is priced per store. Contact us to renew."}
                    {!onlineCheckout && " Online bKash checkout isn't switched on yet, so send the amount by bKash and submit the transaction ID below."}
                </span>
            </p>
        </div>
    );
}
