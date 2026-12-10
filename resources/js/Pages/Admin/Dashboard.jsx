import { useRef } from "react";
import { Link } from "@inertiajs/react";
import gsap from "gsap";
import { useGSAP } from "@gsap/react";
import { AlertTriangle, ArrowRight, CalendarClock, ClipboardList, MonitorSmartphone, Receipt } from "lucide-react";

import AdminLayout from "@/Layouts/AdminLayout";
import StatCard from "@/Components/Admin/StatCard";
import RevenueChart from "@/Components/Admin/RevenueChart";
import { money } from "@/lib/locale";

import { plural, t } from "@/lib/i18n";
const STATUS_STYLES = {
    completed: "bg-front-green/15 text-front-green",
    refunded: "bg-amber-400/15 text-amber-400",
    voided: "bg-red-400/15 text-red-400",
};


function Panel({ title, href, linkLabel, children }) {
    return (
        <div className="rounded-2xl border border-front-line bg-front-surface p-6">
            <div className="flex items-center justify-between gap-3">
                <p className="font-display text-lg font-medium text-front-ink">{title}</p>
                {href && (
                    <Link href={href} className="flex items-center gap-1 text-sm text-front-accent hover:underline">
                        {t(linkLabel)}
                        <ArrowRight size={14} />
                    </Link>
                )}
            </div>
            <div className="mt-4">{children}</div>
        </div>
    );
}

function Empty({ children }) {
    return <p className="rounded-xl border border-dashed border-front-line px-4 py-8 text-center text-sm text-front-muted">{children}</p>;
}

/** Tills holding offline sales that haven't reached the server. */
function TillsPanel({ tills }) {
    return (
        <Panel title={t("Sales waiting on tills")}>
            <p className="-mt-2 mb-3 text-sm text-front-muted">
               {t("These sales were made offline and are only on the device until it is back online and the till is opened.")}
            </p>
            <ul className="divide-y divide-front-line">
                {tills.map((till) => (
                    <li key={till.id} className="flex items-center gap-3 py-3">
                        <MonitorSmartphone size={16} className={`shrink-0 ${till.quiet || till.problems ? "text-red-400" : "text-amber-400"}`} />
                        <div className="min-w-0 flex-1">
                            <p className="truncate text-sm font-medium text-front-ink">
                                {[till.label, till.branch].filter(Boolean).join(" · ")}
                                {till.user && <span className="font-normal text-front-muted"> · {till.user}</span>}
                            </p>
                            <p className="truncate text-xs text-front-muted">
                                {till.oldest && t("Oldest from {oldest} · ", { oldest: till.oldest })}
                                <span className={till.quiet ? "text-red-400" : ""}>{t("Last online {seen}", { seen: till.seen })}</span>
                            </p>
                        </div>
                        <div className="text-right">
                            <p className="font-display text-sm tabular-figures text-front-ink">
                               {t("{waiting} waiting · {total}", { waiting: till.waiting, total: money(till.total) })}
                            </p>
                            {till.problems > 0 && (
                                <p className="text-xs text-red-400">
                                   {t("{problems} refused, needs the cashier", { problems: till.problems })}
                                </p>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </Panel>
    );
}

export default function Dashboard({ stats, revenueTrend, recentSales, lowStock, expiring = [], pendingPurchaseOrders, tills = [] }) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.from("[data-dash-section]", { opacity: 0, y: 18, duration: 0.55, stagger: 0.12, ease: "power2.out" });
        },
        { scope: rootRef },
    );

    return (
        <AdminLayout title={t("Dashboard")} topbarTitle="Dashboard" topbarSubtitle="How your store is doing today">
            <div ref={rootRef} className="space-y-6">
                <div data-dash-section className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5">
                    {stats.map((stat) => (
                        <StatCard key={stat.id} {...stat} />
                    ))}
                </div>

                {pendingPurchaseOrders > 0 && (
                    <Link
                        data-dash-section
                        href={route("admin.purchases.index")}
                        className="flex items-center gap-3 rounded-2xl border border-front-line bg-front-surface px-5 py-4 text-sm text-front-ink hover:border-front-accent"
                    >
                        <ClipboardList size={18} className="text-front-accent" />
                        <span className="flex-1">
                            {plural(pendingPurchaseOrders, "{count} purchase order is waiting to be received.", "{count} purchase orders are waiting to be received.")}
                        </span>
                        <ArrowRight size={16} className="text-front-muted" />
                    </Link>
                )}

                {tills.length > 0 && (
                    <div data-dash-section>
                        <TillsPanel tills={tills} />
                    </div>
                )}

                <div data-dash-section>
                    <RevenueChart series={revenueTrend} />
                </div>

                <div data-dash-section className="grid gap-6 xl:grid-cols-[1.4fr_1fr]">
                    <Panel title={t("Recent sales")} href={route("admin.sales.index")} linkLabel="All sales">
                        {recentSales.length === 0 ? (
                            <Empty>{t("No sales yet. Sales made at the POS show up here.")}</Empty>
                        ) : (
                            <ul className="divide-y divide-front-line">
                                {recentSales.map((sale) => (
                                    <li key={sale.id} className="flex items-center gap-3 py-3">
                                        <Receipt size={16} className="shrink-0 text-front-muted" />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium text-front-ink">
                                                {sale.sale_number}
                                                {sale.customer && <span className="font-normal text-front-muted"> · {sale.customer}</span>}
                                            </p>
                                            <p className="truncate text-xs text-front-muted">
                                                {[sale.branch, sale.cashier].filter(Boolean).join(" · ")}
                                                {sale.time && (
                                                    <span title={sale.ago}>
                                                        {sale.branch || sale.cashier ? " · " : ""}
                                                        {sale.time}
                                                    </span>
                                                )}
                                            </p>
                                        </div>
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-[11px] font-medium capitalize ${
                                                STATUS_STYLES[sale.status] ?? "bg-front-line text-front-muted"
                                            }`}
                                        >
                                            {t(sale.status)}
                                        </span>
                                        <span className="w-24 text-right font-display text-sm tabular-figures text-front-ink">
                                            {money(sale.total)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>

                    <Panel title={t("Needs restocking")} href={route("admin.inventory.index")} linkLabel="Inventory">
                        {lowStock.length === 0 ? (
                            <Empty>{t("Every product is above its reorder point.")}</Empty>
                        ) : (
                            <ul className="divide-y divide-front-line">
                                {lowStock.map((product) => (
                                    <li key={product.id} className="flex items-center gap-3 py-3">
                                        <AlertTriangle
                                            size={16}
                                            className={`shrink-0 ${product.status === "out" ? "text-red-400" : "text-amber-400"}`}
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium text-front-ink">{product.name}</p>
                                            <p className="truncate text-xs text-front-muted">
                                               {t("{sku} · reorder at {reorder_point}", { sku: product.sku, reorder_point: product.reorder_point })}
                                            </p>
                                        </div>
                                        <span
                                            className={`font-display text-sm tabular-figures ${
                                                product.status === "out" ? "text-red-400" : "text-front-ink"
                                            }`}
                                        >
                                            {product.status === "out" ? t("Out") : t("{stock} left", { stock: product.stock })}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>

                {expiring.length > 0 && (
                    <div data-dash-section>
                        <Panel title={t("Expiring soon")} href={route("admin.inventory.index")} linkLabel="Inventory">
                            <ul className="divide-y divide-front-line">
                                {expiring.map((batch) => (
                                    <li key={batch.id} className="flex items-center gap-3 py-3">
                                        <CalendarClock
                                            size={16}
                                            className={`shrink-0 ${batch.days_left < 0 ? "text-red-400" : batch.days_left <= 7 ? "text-amber-400" : "text-front-muted"}`}
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium text-front-ink">{batch.name}</p>
                                            <p className="truncate text-xs text-front-muted">
                                                {[`Batch ${batch.batch_number}`, batch.branch, `${batch.quantity} in stock`].filter(Boolean).join(" · ")}
                                            </p>
                                        </div>
                                        <span
                                            className={`text-right text-sm tabular-figures ${
                                                batch.days_left < 0 ? "text-red-400" : batch.days_left <= 7 ? "text-amber-400" : "text-front-ink"
                                            }`}
                                        >
                                            {batch.days_left < 0
                                                ? t("Expired {expiry_date}", { expiry_date: batch.expiry_date })
                                                : batch.days_left === 0
                                                  ? t("Expires today")
                                                  : `${plural(batch.days_left, "{count} day", "{count} days")} · ${batch.expiry_date}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}
