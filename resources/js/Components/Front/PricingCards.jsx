import { useRef, useState } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";

import PricingToggle from "@/Components/Front/PricingToggle";
import PricingCard from "@/Components/Front/PricingCard";

gsap.registerPlugin(ScrollTrigger);

// Prices, limits and feature lists come from the plans table (the server).
function toTier(plan) {
    if (plan.custom) {
        return {
            name: plan.name,
            description: plan.description,
            custom: true,
            features: plan.features,
            featured: plan.featured,
            ctaLabel: "Contact sales",
            ctaHref: "mailto:hello@dokan.app",
        };
    }

    return {
        name: plan.name,
        description: plan.description,
        monthlyPrice: plan.monthly,
        yearlyMonthlyPrice: Math.round(plan.yearly / 12),
        yearlyBilledTotal: plan.yearly,
        features: plan.features,
        featured: plan.featured,
        ctaLabel: "Start free trial",
        ctaHref: "/register",
    };
}
export default function PricingCards({ canRegister, plans = [] }) {
    const tiers = plans.map(toTier);
    const rootRef = useRef(null);
    const [billing, setBilling] = useState("monthly");

    useGSAP(
        () => {
            gsap.from("[data-pricing-card]", {
                opacity: 0,
                y: 30,
                duration: 0.7,
                stagger: 0.12,
                ease: "power3.out",
                scrollTrigger: { trigger: rootRef.current, start: "top 78%" },
            });
        },
        { scope: rootRef },
    );

    return (
        <section id="pricing" ref={rootRef} className="bg-front-bg py-24 lg:py-32">
            <div className="mx-auto max-w-[1400px] px-6 lg:px-10">
                <div className="mb-12 flex justify-center">
                    <PricingToggle billing={billing} onChange={setBilling} />
                </div>

                <div className="grid gap-8 lg:grid-cols-3 lg:gap-6">
                    {tiers.map((tier) => (
                        <div key={tier.name} data-pricing-card>
                            <PricingCard {...tier} billing={billing} canRegister={canRegister} />
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}
