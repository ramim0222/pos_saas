import AdminLayout from "@/Layouts/AdminLayout";
import CurrentPlanCard from "@/Components/Admin/CurrentPlanCard";
import PayNowSection from "@/Components/Admin/PayNowSection";
import PlanComparisonSection from "@/Components/Admin/PlanComparisonSection";
import PaymentHistoryTable from "@/Components/Admin/PaymentHistoryTable";
import ManualPaymentSection from "@/Components/Admin/ManualPaymentSection";
import ReminderSettingsCard from "@/Components/Admin/ReminderSettingsCard";

import { t } from "@/lib/i18n";
export default function Index({ subscription, renewal, upgrades, plans, onlineCheckout, manualNumber, payments, manualSubmissions }) {
    return (
        <AdminLayout title={t("Billing")} topbarTitle="Subscription & Billing" topbarSubtitle="Manage your plan and bKash payments">
            <div className="space-y-6">
                <CurrentPlanCard subscription={subscription} />
                <PayNowSection subscription={subscription} renewal={renewal} onlineCheckout={onlineCheckout} />
                <PlanComparisonSection subscription={subscription} plans={plans} upgrades={upgrades} onlineCheckout={onlineCheckout} />
                <PaymentHistoryTable payments={payments} />
                <ManualPaymentSection manualSubmissions={manualSubmissions} manualNumber={manualNumber} amountDue={renewal.amount} />
                <ReminderSettingsCard subscription={subscription} />
            </div>
        </AdminLayout>
    );
}
