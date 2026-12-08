import { useState } from "react";
import { Head, usePage } from "@inertiajs/react";
import {
    LayoutDashboard,
    Package,
    Boxes,
    ClipboardList,
    Receipt,
    Users,
    BarChart3,
    Wallet,
    UserCog,
    Building2,
    Settings,
    Tags,
    ShoppingCart,
    Clock,
} from "lucide-react";

import Sidebar from "@/Components/Admin/Sidebar";
import Topbar from "@/Components/Admin/Topbar";
import Toaster from "@/Components/Admin/Toaster";
import SubscriptionBanner from "@/Components/Admin/SubscriptionBanner";
import SupportSessionBanner from "@/Components/Admin/SupportSessionBanner";

const NAV_ITEMS = [
    { label: "Dashboard", href: "/admin/dashboard", icon: LayoutDashboard, can: "dashboard.view" },
    { label: "Till (POS)", href: "/admin/pos", icon: ShoppingCart, can: "pos.use" },
    { label: "Products", href: "/admin/products", icon: Package, can: "products.view" },
    { label: "Catalog", href: "/admin/catalog", icon: Tags, can: "products.manage" },
    { label: "Inventory", href: "/admin/inventory", icon: Boxes, can: "inventory.view" },
    { label: "Purchases", href: "/admin/purchases", icon: ClipboardList, can: "purchases.view" },
    { label: "Sales", href: "/admin/sales", icon: Receipt, can: "sales.view" },
    { label: "Shifts", href: "/admin/shifts", icon: Clock, can: "shifts.view" },
    { label: "Customers", href: "/admin/customers", icon: Users, can: "customers.view" },
    { label: "Reports", href: "/admin/reports", icon: BarChart3, can: "reports.view" },
    { label: "Billing", href: "/admin/billing", icon: Wallet, can: "billing.manage" },
    { label: "Staff", href: "/admin/staff", icon: UserCog, can: "staff.view" },
    { label: "Branches", href: "/admin/branches", icon: Building2, can: "branches.view" },
    { label: "Settings", href: "/admin/settings", icon: Settings, can: "settings.manage" },
];

export default function AdminLayout({
    title,
    topbarTitle,
    topbarSubtitle,
    children,
}) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const { auth } = usePage().props;
    const storeName = auth?.store?.name;
    const abilities = auth?.can ?? [];
    const navItems = NAV_ITEMS.filter((item) => abilities.includes(item.can));
    const homeHref = navItems[0]?.href ?? "/admin/dashboard";

    return (
        <div className="flex min-h-screen bg-front-bg font-sans">
            {title && <Head title={title} />}

            <Sidebar
                navItems={navItems}
                brandLabel={storeName || "Dokan"}
                homeHref={homeHref}
                collapsed={collapsed}
                setCollapsed={setCollapsed}
                mobileOpen={mobileOpen}
                setMobileOpen={setMobileOpen}
            />

            <div className="flex min-w-0 flex-1 flex-col">
                <SupportSessionBanner />
                <Topbar
                    setMobileOpen={setMobileOpen}
                    title={topbarTitle ?? title ?? "Overview"}
                    subtitle={topbarSubtitle}
                />
                <main className="flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
                    <SubscriptionBanner />
                    {children}
                </main>
            </div>

            <Toaster />
        </div>
    );
}
