import { useRef } from "react";
import { Link } from "@inertiajs/react";
import gsap from "gsap";
import { useGSAP } from "@gsap/react";
import { ArrowRight, Inbox, Wallet } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import StatCard from "@/Components/Admin/StatCard";
import RevenueChart from "@/Components/Admin/RevenueChart";
import PlanDistribution from "@/Components/Admin/PlanDistribution";
import AttentionPanel from "@/Components/Admin/AttentionPanel";
import BillingPipelineWidget from "@/Components/Admin/BillingPipelineWidget";
import RecentPaymentsFeed from "@/Components/Admin/RecentPaymentsFeed";
import TopStoresTable from "@/Components/Admin/TopStoresTable";

function Callout({ href, icon: Icon, children }) {
    return (
        <Link
            href={href}
            className="flex items-center gap-3 rounded-2xl border border-front-line bg-front-surface px-5 py-4 text-sm text-front-ink hover:border-front-accent"
        >
            <Icon size={18} className="text-front-accent" />
            <span className="flex-1">{children}</span>
            <ArrowRight size={16} className="text-front-muted" />
        </Link>
    );
}

export default function PlatformDashboard({ stats, counts, revenueTrend, pipeline, plans, attention, recentPayments, topStores }) {
    const rootRef = useRef(null);

    useGSAP(() => {
        gsap.from("[data-dash-section]", { opacity: 0, y: 18, duration: 0.55, stagger: 0.1, ease: "power2.out" });
    }, { scope: rootRef });

    const statusLine = [
        ["trial", "on trial"],
        ["active", "active"],
        ["grace", "in grace"],
        ["suspended", "read-only"],
    ];

    return (
        <PlatformLayout title="Overview" topbarTitle="Platform overview" topbarSubtitle="Every store on Dokan, in one place">
            <div ref={rootRef} className="space-y-6">
                <div data-dash-section className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    {stats.map((stat) => (
                        <StatCard key={stat.id} {...stat} />
                    ))}
                </div>

                <p data-dash-section className="flex flex-wrap gap-x-5 gap-y-1 text-sm text-front-muted">
                    {statusLine.map(([key, label]) => (
                        <Link key={key} href={route("platform.stores.index", { status: key })} className="hover:text-front-ink">
                            <span className="font-medium text-front-ink tabular-nums">{counts[key]}</span> {label}
                        </Link>
                    ))}
                </p>

                {(counts.pendingPayments > 0 || counts.unreadMessages > 0) && (
                    <div data-dash-section className="grid gap-3 md:grid-cols-2">
                        {counts.pendingPayments > 0 && (
                            <Callout href={route("platform.payments.index")} icon={Wallet}>
                                {counts.pendingPayments} manual {counts.pendingPayments === 1 ? "payment is" : "payments are"} waiting for review.
                            </Callout>
                        )}
                        {counts.unreadMessages > 0 && (
                            <Callout href={route("platform.inbox.index", { folder: "unread" })} icon={Inbox}>
                                {counts.unreadMessages} unread {counts.unreadMessages === 1 ? "message" : "messages"} from the contact form.
                            </Callout>
                        )}
                    </div>
                )}

                <div data-dash-section>
                    <RevenueChart series={revenueTrend} title="Subscription payments" subtitle="Paid renewals and upgrades, all stores" />
                </div>

                <div data-dash-section className="grid gap-6 xl:grid-cols-[1.4fr_1fr]">
                    <AttentionPanel stores={attention} />
                    <BillingPipelineWidget pipeline={pipeline} href={route("platform.payments.index")} />
                </div>

                <div data-dash-section className="grid gap-6 xl:grid-cols-3">
                    <PlanDistribution plans={plans} />
                    <RecentPaymentsFeed payments={recentPayments} />
                    <TopStoresTable stores={topStores} />
                </div>
            </div>
        </PlatformLayout>
    );
}
