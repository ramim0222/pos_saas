import { useState } from "react";
import { Head, usePage } from "@inertiajs/react";
import { Activity, Inbox, LayoutDashboard, Layers, Store, Users, Wallet } from "lucide-react";

import Sidebar from "@/Components/Admin/Sidebar";
import Topbar from "@/Components/Admin/Topbar";
import Toaster from "@/Components/Admin/Toaster";

/** The Dokan team's admin at /platform. */
export default function PlatformLayout({ title, topbarTitle, topbarSubtitle, children }) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const { platform } = usePage().props;

    const navItems = [
        { label: "Overview", href: "/platform", icon: LayoutDashboard, exact: true },
        { label: "Stores", href: "/platform/stores", icon: Store },
        { label: "Payments", href: "/platform/payments", icon: Wallet, badge: platform?.pendingPayments },
        { label: "Plans", href: "/platform/plans", icon: Layers },
        { label: "Inbox", href: "/platform/inbox", icon: Inbox, badge: platform?.unreadMessages },
        { label: "Team", href: "/platform/team", icon: Users },
        { label: "Audit log", href: "/platform/activity", icon: Activity },
    ];

    return (
        <div className="flex min-h-screen bg-front-bg font-sans">
            {title && <Head title={`${title} · Dokan Platform`} />}

            <Sidebar
                navItems={navItems}
                brandLabel="Dokan Platform"
                homeHref="/platform"
                collapsed={collapsed}
                setCollapsed={setCollapsed}
                mobileOpen={mobileOpen}
                setMobileOpen={setMobileOpen}
            />

            <div className="flex min-w-0 flex-1 flex-col">
                <Topbar
                    setMobileOpen={setMobileOpen}
                    title={topbarTitle ?? title ?? "Platform"}
                    subtitle={topbarSubtitle}
                    accountHref={route("platform.account")}
                    accountLabel="Account and 2FA"
                    logoutHref={route("platform.logout")}
                />
                <main className="flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">{children}</main>
            </div>

            <Toaster />
        </div>
    );
}
