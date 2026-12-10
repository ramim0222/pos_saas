import { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";

import AdminLayout from "@/Layouts/AdminLayout";
import useCan from "@/lib/useCan";
import PurchasesTabs from "@/Components/Admin/PurchasesTabs";
import PurchaseOrdersHeader from "@/Components/Admin/PurchaseOrdersHeader";
import PurchaseOrderTable from "@/Components/Admin/PurchaseOrderTable";
import PurchaseOrderFormPanel from "@/Components/Admin/PurchaseOrderFormPanel";
import PurchaseOrderDetailPanel from "@/Components/Admin/PurchaseOrderDetailPanel";
import ReceiveStockModal from "@/Components/Admin/ReceiveStockModal";
import SuppliersHeader from "@/Components/Admin/SuppliersHeader";
import SupplierTable from "@/Components/Admin/SupplierTable";
import SupplierFormPanel from "@/Components/Admin/SupplierFormPanel";
import SupplierDetailPanel from "@/Components/Admin/SupplierDetailPanel";
import Pagination from "@/Components/Admin/Pagination";

import { t } from "@/lib/i18n";
export default function Index({ branches, suppliers, purchaseOrders, pagination, filters }) {
    const can = useCan();
    const canManage = can("purchases.manage");
    const [tab, setTab] = useState("orders");

    // Orders are paged and filtered on the server (PurchaseOrderController::index).
    const [orderSearch, setOrderSearch] = useState(filters.search ?? "");
    const debounceRef = useRef(null);
    const [orderFormOpen, setOrderFormOpen] = useState(false);
    const [editingOrder, setEditingOrder] = useState(null);
    const [detailOrder, setDetailOrder] = useState(null);
    const [receivingOrder, setReceivingOrder] = useState(null);

    const [supplierSearch, setSupplierSearch] = useState("");
    const [supplierFormOpen, setSupplierFormOpen] = useState(false);
    const [editingSupplier, setEditingSupplier] = useState(null);
    const [detailSupplier, setDetailSupplier] = useState(null);

    const applyFilters = (patch) => {
        router.get(route("admin.purchases.index"), { ...filters, search: orderSearch, ...patch }, { preserveState: true, preserveScroll: true, replace: true });
    };

    useEffect(() => {
        if (orderSearch === (filters.search ?? "")) return;
        window.clearTimeout(debounceRef.current);
        debounceRef.current = window.setTimeout(() => applyFilters({ search: orderSearch }), 400);
        return () => window.clearTimeout(debounceRef.current);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [orderSearch]);

    const filteredSuppliers = useMemo(() => {
        if (!supplierSearch) return suppliers;
        const q = supplierSearch.toLowerCase();
        return suppliers.filter((s) => s.name.toLowerCase().includes(q) || s.contact_person?.toLowerCase().includes(q));
    }, [suppliers, supplierSearch]);

    const openNewOrder = () => {
        setEditingOrder(null);
        setOrderFormOpen(true);
    };

    const openEditOrder = (po) => {
        setDetailOrder(null);
        setEditingOrder(po);
        setOrderFormOpen(true);
    };

    const sendOrder = (po) => {
        router.post(route("admin.purchases.orders.send", po.id), {}, { preserveScroll: true });
        setDetailOrder(null);
    };

    const cancelOrder = (po) => {
        if (!confirm(t("Cancel {po_number}? This cannot be undone.", { po_number: po.po_number }))) return;
        router.post(route("admin.purchases.orders.cancel", po.id), {}, { preserveScroll: true });
        setDetailOrder(null);
    };

    const deleteOrder = (po) => {
        if (!confirm(t("Delete draft {po_number}?", { po_number: po.po_number }))) return;
        router.delete(route("admin.purchases.orders.destroy", po.id), { preserveScroll: true });
    };

    const openReceive = (po) => {
        setDetailOrder(null);
        setReceivingOrder(po);
    };

    const openNewSupplier = () => {
        setEditingSupplier(null);
        setSupplierFormOpen(true);
    };

    const openEditSupplier = (supplier) => {
        setDetailSupplier(null);
        setEditingSupplier(supplier);
        setSupplierFormOpen(true);
    };

    const toggleSupplierActive = (supplier) => {
        router.post(route("admin.purchases.suppliers.deactivate", supplier.id), {}, { preserveScroll: true });
    };

    return (
        <AdminLayout title={t("Purchases")} topbarTitle="Purchases" topbarSubtitle="Suppliers and purchase order lifecycle">
            <PurchasesTabs active={tab} onChange={setTab}>
                {tab === "orders" ? (
                    <div className="space-y-6">
                        <PurchaseOrdersHeader
                            total={pagination.total}
                            search={orderSearch}
                            onSearchChange={setOrderSearch}
                            status={filters.status ?? ""}
                            onStatusChange={(status) => applyFilters({ status })}
                            onNewOrder={canManage ? openNewOrder : undefined}
                        />
                        <PurchaseOrderTable
                            orders={purchaseOrders}
                            onView={setDetailOrder}
                            onSend={canManage ? sendOrder : undefined}
                            onReceive={openReceive}
                            onCancel={canManage ? cancelOrder : undefined}
                            onDelete={canManage ? deleteOrder : undefined}
                        />
                        <Pagination meta={pagination} noun="orders" />
                    </div>
                ) : (
                    <div className="space-y-6">
                        <SuppliersHeader
                            total={filteredSuppliers.length}
                            search={supplierSearch}
                            onSearchChange={setSupplierSearch}
                            onAddSupplier={canManage ? openNewSupplier : undefined}
                        />
                        <SupplierTable
                            suppliers={filteredSuppliers}
                            onView={setDetailSupplier}
                            onEdit={canManage ? openEditSupplier : undefined}
                            onToggleActive={canManage ? toggleSupplierActive : undefined}
                        />
                    </div>
                )}
            </PurchasesTabs>

            <PurchaseOrderFormPanel
                open={orderFormOpen}
                onClose={() => setOrderFormOpen(false)}
                order={editingOrder}
                suppliers={suppliers}
                branches={branches}
            />

            <PurchaseOrderDetailPanel
                open={Boolean(detailOrder)}
                onClose={() => setDetailOrder(null)}
                order={detailOrder}
                onEdit={canManage ? openEditOrder : undefined}
                onSend={canManage ? sendOrder : undefined}
                onReceive={openReceive}
                onCancel={canManage ? cancelOrder : undefined}
            />

            <ReceiveStockModal open={Boolean(receivingOrder)} onClose={() => setReceivingOrder(null)} order={receivingOrder} />

            <SupplierFormPanel open={supplierFormOpen} onClose={() => setSupplierFormOpen(false)} supplier={editingSupplier} />

            <SupplierDetailPanel
                open={Boolean(detailSupplier)}
                onClose={() => setDetailSupplier(null)}
                supplier={detailSupplier}
                canRecordPayment={canManage}
            />
        </AdminLayout>
    );
}
