import { useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";

import AdminLayout from "@/Layouts/AdminLayout";
import SettingsTabs from "@/Components/Admin/SettingsTabs";
import StoreProfileSection from "@/Components/Admin/StoreProfileSection";
import ReceiptSection from "@/Components/Admin/ReceiptSection";
import TaxSection from "@/Components/Admin/TaxSection";
import LoyaltySection from "@/Components/Admin/LoyaltySection";
import LocalizationSection from "@/Components/Admin/LocalizationSection";
import DataBackupSection from "@/Components/Admin/DataBackupSection";
import NotificationsSection from "@/Components/Admin/NotificationsSection";

import { t } from "@/lib/i18n";

const SECTIONS = ["profile", "receipt", "tax", "loyalty", "localization", "data", "notifications"];

export default function Index({ settings, alertSettings }) {
    // ?tab=receipt (and so on) opens that section, so other pages can link straight to it.
    const { url } = usePage();
    const [section, setSection] = useState(() => {
        const tab = new URLSearchParams(url.split("?")[1] ?? "").get("tab");
        return SECTIONS.includes(tab) ? tab : "profile";
    });
    const changeSection = (next) => {
        setSection(next);
        const query = new URL(window.location.href);
        query.searchParams.set("tab", next);
        window.history.replaceState(window.history.state, "", query);
    };
    const headerRef = useRef(null);

    useGSAP(
        () => {
            gsap.from(headerRef.current, { opacity: 0, y: 10, duration: 0.4, ease: "power2.out" });
        },
        { scope: headerRef },
    );

    return (
        <AdminLayout title={t("Settings")} topbarTitle="Settings" topbarSubtitle="Store profile, receipts, tax, and data">
            <div className="space-y-6">
                <div ref={headerRef}>
                    <h1 className="font-display text-2xl font-semibold text-front-ink">{t("Settings")}</h1>
                    <p className="mt-1 text-sm text-front-muted">{t("Central configuration for how your store looks, taxes, and communicates")}</p>
                </div>

                <SettingsTabs active={section} onChange={changeSection}>
                    {section === "profile" && <StoreProfileSection settings={settings} />}
                    {section === "receipt" && <ReceiptSection settings={settings} />}
                    {section === "tax" && <TaxSection settings={settings} />}
                    {section === "loyalty" && <LoyaltySection settings={settings} />}
                    {section === "localization" && <LocalizationSection settings={settings} />}
                    {section === "data" && <DataBackupSection settings={settings} />}
                    {section === "notifications" && <NotificationsSection notifications={alertSettings} />}
                </SettingsTabs>
            </div>
        </AdminLayout>
    );
}
