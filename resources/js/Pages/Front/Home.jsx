import { Head } from "@inertiajs/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";

import Navbar from "@/Components/Front/Navbar";
import Hero from "@/Components/Front/Hero";
import TrustBar from "@/Components/Front/TrustBar";
import FeaturesShowcase from "@/Components/Front/FeaturesShowcase";
import HowItWorks from "@/Components/Front/HowItWorks";
import ProductShowcase from "@/Components/Front/ProductShowcase";
import PricingTeaser from "@/Components/Front/PricingTeaser";
import FAQ from "@/Components/Front/FAQ";
import FinalCTA from "@/Components/Front/FinalCTA";
import Footer from "@/Components/Front/Footer";

import { t } from "@/lib/i18n";
if (typeof window !== "undefined") {
    gsap.registerPlugin(ScrollTrigger);
}

export default function Home({ canLogin, canRegister, plans }) {
    return (
        <>
            <Head title={t("Dokan — Store management & POS for your shop")} />

            <div className="bg-front-bg font-sans">
                <Navbar canLogin={canLogin} canRegister={canRegister} />
                <main>
                    <Hero canRegister={canRegister} />
                    <TrustBar />
                    <FeaturesShowcase />
                    <HowItWorks />
                    <ProductShowcase />
                    <PricingTeaser plans={plans} />
                    <FAQ />
                    <FinalCTA canRegister={canRegister} />
                </main>
                <Footer />
            </div>
        </>
    );
}
