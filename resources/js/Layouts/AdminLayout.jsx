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
} from "lucide-react";

import Sidebar from "@/Components/Admin/Sidebar";
import Topbar from "@/Components/Admin/Topbar";
import Toaster from "@/Components/Admin/Toaster";

const NAV_ITEMS = [
    { label: "Dashboard", href: "/admin/dashboard", icon: LayoutDashboard },
    { label: "Products", href: "/admin/products", icon: Package },
    { label: "Inventory", href: "/admin/inventory", icon: Boxes },
    { label: "Purchases", href: "/admin/purchases", icon: ClipboardList },
    { label: "Sales", href: "/admin/sales", icon: Receipt },
    { label: "Customers", href: "/admin/customers", icon: Users },
    { label: "Reports", href: "/admin/reports", icon: BarChart3 },
    { label: "Billing", href: "/admin/billing", icon: Wallet },
    { label: "Staff", href: "/admin/staff", icon: UserCog },
    { label: "Branches", href: "/admin/branches", icon: Building2 },
    { label: "Settings", href: "/admin/settings", icon: Settings },
];

export default function AdminLayout({
    title,
    topbarTitle,
    topbarSubtitle,
    children,
}) {
    const [collapsed, setCollapsed] = useState(false);
    const [mobileOpen, setMobileOpen] = useState(false);
    const storeName = usePage().props.auth?.user?.store_name;

    return (
        <div className="flex min-h-screen bg-front-bg font-sans">
            {title && <Head title={title} />}

            <Sidebar
                navItems={NAV_ITEMS}
                brandLabel={storeName || "Dokan"}
                homeHref="/admin/dashboard"
                collapsed={collapsed}
                setCollapsed={setCollapsed}
                mobileOpen={mobileOpen}
                setMobileOpen={setMobileOpen}
            />

            <div className="flex min-w-0 flex-1 flex-col">
                <Topbar
                    setMobileOpen={setMobileOpen}
                    title={topbarTitle ?? title ?? "Overview"}
                    subtitle={topbarSubtitle}
                />
                <main className="flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8">{children}</main>
            </div>

            <Toaster />
        </div>
    );
}
