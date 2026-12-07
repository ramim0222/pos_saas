import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Info } from "lucide-react";

// Online bKash checkout arrives with the billing integration. Until then this
// card shows what is due and points to the manual payment form below it.
export default function PayNowSection({ subscription }) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.from(rootRef.current, { opacity: 0, y: 14, duration: 0.5, ease: "power2.out", delay: 0.08 });
        },
        { scope: rootRef },
    );

    const cycleLabel = subscription.billing_cycle === "yearly" ? "12 months" : "month";

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <p className="font-display text-lg font-medium text-front-ink">Renew your subscription</p>

            <div className="mt-5 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-front-line bg-front-bg px-5 py-4">
                <div>
                    <p className="text-xs text-front-muted uppercase">Amount per renewal</p>
                    <p className="mt-1 font-display text-2xl font-semibold tabular-figures text-front-ink">
                        ৳ {subscription.amount.toLocaleString("en-US")}
                    </p>
                    <p className="mt-0.5 text-xs text-front-muted">
                        Covers one {cycleLabel} of your {subscription.plan} plan
                    </p>
                </div>
                <a
                    href="#manual-payment"
                    className="rounded-full border border-front-accent px-4 py-2 text-sm font-medium text-front-accent hover:bg-front-accent hover:text-front-accent-ink"
                >
                    Pay manually
                </a>
            </div>

            <p className="mt-4 flex items-start gap-1.5 text-xs text-front-muted">
                <Info size={13} className="mt-0.5 shrink-0" />
                Online bKash checkout isn't live yet. Send the amount with bKash Send Money and submit the
                transaction ID below. Your renewal is applied once we confirm the payment.
            </p>
        </div>
    );
}
