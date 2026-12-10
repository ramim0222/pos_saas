import { Head } from "@inertiajs/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";

import Navbar from "@/Components/Front/Navbar";
import PageHeader from "@/Components/Front/PageHeader";
import PricingCards from "@/Components/Front/PricingCards";
import PricingComparisonTable from "@/Components/Front/PricingComparisonTable";
import BkashBillingExplainer from "@/Components/Front/BkashBillingExplainer";
import FAQ from "@/Components/Front/FAQ";
import FinalCTA from "@/Components/Front/FinalCTA";
import Footer from "@/Components/Front/Footer";

import { t } from "@/lib/i18n";
if (typeof window !== "undefined") {
    gsap.registerPlugin(ScrollTrigger);
}

const BILLING_FAQS = [
    {
        q: "What happens if my payment fails?",
        a: "If a bKash payment doesn't go through, we'll let you know and give you a short grace period to retry. Your data and settings stay exactly as they were — nothing is deleted.",
    },
    {
        q: "Can I switch plans later?",
        a: "Yes, from Billing in your account. An upgrade starts as soon as you pay the difference for the days left in your current period. A downgrade takes effect when your current period ends.",
    },
    {
        q: "Is there a free trial?",
        a: "Every store starts with a 14-day free trial — no card required. You can explore the full feature set before deciding to subscribe.",
    },
    {
        q: "Do you offer refunds?",
        a: "If something isn't right within the first 7 days of a paid plan, contact us and we'll refund that payment in full.",
    },
    {
        q: "How do I switch from monthly to yearly billing?",
        a: "Choose yearly in Billing and it starts at your next renewal; that renewal payment is the yearly price.",
    },
    {
        q: "Is anything added at checkout?",
        a: "No. The price shown is the amount you pay through bKash.",
    },
];

export default function Pricing({ canLogin, canRegister, plans }) {
    return (
        <>
            <Head title={t("Pricing — Dokan")} />

            <div className="bg-front-bg font-sans">
                <Navbar canLogin={canLogin} canRegister={canRegister} />
                <main>
                    <PageHeader
                        eyebrow="Plans"
                        title={t("Simple pricing, built for growing stores.")}
                        intro="Start on one branch, grow to twenty — pay only for what your shop actually needs, billed through bKash."
                    />
                    <PricingCards canRegister={canRegister} plans={plans} />
                    <PricingComparisonTable plans={plans} />
                    <BkashBillingExplainer />
                    <FAQ
                        id="billing-faq"
                        eyebrow="Billing questions"
                        title={t("Before you subscribe")}
                        items={BILLING_FAQS}
                    />
                    <FinalCTA
                        canRegister={canRegister}
                        title={t("Pick a plan and open for business.")}
                        subtitle={t("Start free today. Upgrade or downgrade as your shop changes — no contract.")}
                    />
                </main>
                <Footer />
            </div>
        </>
    );
}
