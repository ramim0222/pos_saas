import { useState } from "react";
import { router } from "@inertiajs/react";
import { ArrowRight, ClipboardCheck, Inbox, Info } from "lucide-react";

import AdminLayout from "@/Layouts/AdminLayout";
import InventoryPageHeader from "@/Components/Admin/InventoryPageHeader";
import StatCard from "@/Components/Admin/StatCard";
import StockTable from "@/Components/Admin/StockTable";
import StockAdjustmentModal from "@/Components/Admin/StockAdjustmentModal";
import StockTransferModal from "@/Components/Admin/StockTransferModal";
import StockCountModal from "@/Components/Admin/StockCountModal";
import TransferRequestModal from "@/Components/Admin/TransferRequestModal";
import StockHistoryPanel from "@/Components/Admin/StockHistoryPanel";
import BatchExpiryTable from "@/Components/Admin/BatchExpiryTable";
import useCan from "@/lib/useCan";

const REQUEST_STATUS = {
    pending: "bg-front-accent/15 text-front-accent",
    approved: "bg-front-green/15 text-front-green",
    rejected: "bg-red-400/15 text-red-400",
};

function TransferRequestList({ requests }) {
    return (
        <section className="rounded-2xl border border-front-line bg-front-surface p-6">
            <div className="mb-4 flex items-center gap-2">
                <Inbox size={16} className="text-front-accent" />
                <h2 className="font-display text-lg font-medium text-front-ink">Transfer requests</h2>
            </div>
            {requests.length === 0 ? (
                <p className="py-6 text-center text-sm text-front-muted">No transfer requests yet.</p>
            ) : (
                <ul className="divide-y divide-front-line">
                    {requests.map((r) => (
                        <li key={r.id} className="flex items-center justify-between gap-3 py-2.5">
                            <div className="min-w-0">
                                <p className="truncate text-sm text-front-ink">
                                    {r.quantity} × {r.product}
                                </p>
                                <p className="flex items-center gap-1 text-xs text-front-muted">
                                    {r.from} <ArrowRight size={11} /> {r.to} · {r.requested_by} · {r.created_at}
                                </p>
                            </div>
                            <span className={`shrink-0 rounded-full px-2.5 py-0.5 text-xs font-medium capitalize ${REQUEST_STATUS[r.status] ?? ""}`}>
                                {r.status}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function RecentCounts({ counts }) {
    return (
        <section className="rounded-2xl border border-front-line bg-front-surface p-6">
            <div className="mb-4 flex items-center gap-2">
                <ClipboardCheck size={16} className="text-front-accent" />
                <h2 className="font-display text-lg font-medium text-front-ink">Recent stock counts</h2>
            </div>
            {counts.length === 0 ? (
                <p className="py-6 text-center text-sm text-front-muted">No stock counts yet.</p>
            ) : (
                <ul className="divide-y divide-front-line">
                    {counts.map((c) => (
                        <li key={c.id} className="flex items-center justify-between gap-3 py-2.5">
                            <div className="min-w-0">
                                <p className="truncate text-sm text-front-ink">{c.branch}</p>
                                <p className="text-xs text-front-muted">
                                    {c.user} · {c.created_at}
                                </p>
                            </div>
                            <p className="shrink-0 text-xs text-front-muted">
                                {c.lines} counted · <span className={c.changed ? "text-front-accent" : ""}>{c.changed} changed</span>
                            </p>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export default function Index({
    branches,
    allBranches,
    selectedBranch,
    summary,
    rows,
    products,
    history,
    batches,
    stockLevels,
    transferRequests,
    recentCounts,
}) {
    const can = useCan();
    const canManage = can("inventory.manage");

    const [adjustmentOpen, setAdjustmentOpen] = useState(false);
    const [transferOpen, setTransferOpen] = useState(false);
    const [requestOpen, setRequestOpen] = useState(false);
    const [countOpen, setCountOpen] = useState(false);
    const [presetProduct, setPresetProduct] = useState(null);
    const [historyFilterProduct, setHistoryFilterProduct] = useState(null);

    const changeBranch = (branch) => {
        router.get(
            route("admin.inventory.index"),
            { branch },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const openWith = (setOpen) => (row) => {
        setPresetProduct(row ? { id: row.id } : null);
        setOpen(true);
    };

    const viewHistory = (row) => {
        setHistoryFilterProduct(row.name);
        document.getElementById("stock-history")?.scrollIntoView({ behavior: "smooth", block: "start" });
    };

    // Transfers need two branches the user works at; a request only needs another branch to exist.
    const canTransfer = canManage && branches.length > 1;
    const canRequest = canManage && allBranches.length > 1;

    return (
        <AdminLayout title="Inventory" topbarTitle="Inventory" topbarSubtitle="Stock across your branches">
            <div className="space-y-6">
                <InventoryPageHeader
                    branches={branches}
                    selectedBranch={selectedBranch}
                    onBranchChange={changeBranch}
                    onAdjust={canManage ? () => openWith(setAdjustmentOpen)(null) : null}
                    onTransfer={canTransfer ? () => openWith(setTransferOpen)(null) : null}
                    onRequest={canRequest ? () => openWith(setRequestOpen)(null) : null}
                    onCount={canManage ? () => setCountOpen(true) : null}
                />

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard label="Total SKUs" value={summary.total_skus} format="number" />
                    <StatCard label="Stock value (at cost)" value={summary.total_stock_value} format="currency" />
                    <StatCard label="Low stock" value={summary.low_stock} format="number" />
                    <StatCard label="Out of stock" value={summary.out_of_stock} format="number" />
                </div>

                {summary.uncosted_items > 0 && (
                    <p className="flex items-start gap-2 rounded-xl border border-front-line bg-front-surface px-4 py-3 text-sm text-front-muted">
                        <Info size={15} className="mt-0.5 shrink-0 text-front-accent" />
                        {summary.uncosted_items} product{summary.uncosted_items === 1 ? " has" : "s have"} stock but no cost price, so
                        {summary.uncosted_items === 1 ? " it isn't" : " they aren't"} counted in the stock value. Add a cost price on the
                        product, or receive it through a purchase order.
                    </p>
                )}

                <StockTable
                    rows={rows}
                    onAdjust={canManage ? openWith(setAdjustmentOpen) : null}
                    onTransfer={canTransfer ? openWith(setTransferOpen) : null}
                    onViewHistory={viewHistory}
                />

                <div className="grid gap-6 lg:grid-cols-2">
                    <TransferRequestList requests={transferRequests} />
                    <RecentCounts counts={recentCounts} />
                </div>

                <div id="stock-history">
                    <StockHistoryPanel
                        history={history}
                        filterProduct={historyFilterProduct}
                        onClearFilter={() => setHistoryFilterProduct(null)}
                    />
                </div>

                <BatchExpiryTable batches={batches} />
            </div>

            <StockAdjustmentModal
                open={adjustmentOpen}
                onClose={() => setAdjustmentOpen(false)}
                products={products}
                branches={branches}
                stockLevels={stockLevels}
                defaultBranch={selectedBranch}
                presetProduct={presetProduct}
            />

            <StockTransferModal
                open={transferOpen}
                onClose={() => setTransferOpen(false)}
                products={products}
                branches={branches}
                presetProduct={presetProduct}
            />

            <TransferRequestModal
                open={requestOpen}
                onClose={() => setRequestOpen(false)}
                products={products}
                branches={branches}
                allBranches={allBranches}
                presetProduct={presetProduct}
            />

            <StockCountModal
                open={countOpen}
                onClose={() => setCountOpen(false)}
                products={products}
                branches={branches}
                stockLevels={stockLevels}
                defaultBranch={selectedBranch}
            />
        </AdminLayout>
    );
}
