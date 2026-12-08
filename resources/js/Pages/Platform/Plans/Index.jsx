import { useForm } from "@inertiajs/react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Button, Field, Panel, inputClass } from "@/Components/Platform/ui";

export default function PlansIndex({ plans, canManage }) {
    return (
        <PlatformLayout title="Plans" topbarTitle="Plans" topbarSubtitle="Prices, limits and the features shown on the website">
            <p className="mb-5 max-w-3xl text-sm text-front-muted">
                A new price applies to each store from its next renewal; nothing already paid changes. Limits apply at once. Plans that aren't self-serve are sold by the team
                at a price set on each store.
                {!canManage && " Only platform admins can edit plans."}
            </p>
            <div className="grid gap-6 xl:grid-cols-3">
                {plans.map((plan) => (
                    <PlanForm key={plan.id} plan={plan} canManage={canManage} />
                ))}
            </div>
        </PlatformLayout>
    );
}

function PlanForm({ plan, canManage }) {
    const { data, setData, put, processing, errors, isDirty } = useForm({
        description: plan.description ?? "",
        self_serve: plan.self_serve,
        featured: plan.featured,
        monthly_price: plan.monthly_price ?? "",
        yearly_price: plan.yearly_price ?? "",
        max_branches: plan.max_branches ?? "",
        max_staff: plan.max_staff ?? "",
        features: (plan.features ?? []).join("\n"),
        sort_order: plan.sort_order,
    });

    const submit = (e) => {
        e.preventDefault();
        put(route("platform.plans.update", plan.id), {
            preserveScroll: true,
            transform: (d) => ({ ...d, features: d.features.split("\n").map((f) => f.trim()).filter(Boolean) }),
        });
    };

    const featureError = errors.features ?? Object.entries(errors).find(([key]) => key.startsWith("features."))?.[1];

    return (
        <Panel
            title={plan.name}
            subtitle={`${plan.stores} ${plan.stores === 1 ? "store" : "stores"} on this plan${plan.is_trial_plan ? " · new stores trial on it" : ""}`}
            action={plan.featured ? <Badge tone="accent">Featured</Badge> : null}
        >
            <form onSubmit={submit} className="space-y-4">
                <fieldset disabled={!canManage} className="space-y-4">
                    <Field label="Description" error={errors.description}>
                        <input value={data.description} onChange={(e) => setData("description", e.target.value)} className={inputClass} />
                    </Field>

                    <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm text-front-ink">
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={data.self_serve} onChange={(e) => setData("self_serve", e.target.checked)} className="h-4 w-4 accent-front-accent" />
                            Owners can buy it themselves
                        </label>
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={data.featured} onChange={(e) => setData("featured", e.target.checked)} className="h-4 w-4 accent-front-accent" />
                            Featured on the website
                        </label>
                    </div>
                    {errors.self_serve && <p className="text-sm text-red-400">{errors.self_serve}</p>}

                    <div className="grid grid-cols-2 gap-3">
                        <Field label="Monthly (৳)" error={errors.monthly_price}>
                            <input type="number" min="1" value={data.monthly_price} onChange={(e) => setData("monthly_price", e.target.value)} className={inputClass} placeholder={data.self_serve ? "" : "Custom"} />
                        </Field>
                        <Field label="Yearly (৳)" error={errors.yearly_price}>
                            <input type="number" min="1" value={data.yearly_price} onChange={(e) => setData("yearly_price", e.target.value)} className={inputClass} placeholder={data.self_serve ? "" : "Custom"} />
                        </Field>
                        <Field label="Branches" error={errors.max_branches} hint="Empty = unlimited">
                            <input type="number" min="1" value={data.max_branches} onChange={(e) => setData("max_branches", e.target.value)} className={inputClass} />
                        </Field>
                        <Field label="Staff" error={errors.max_staff} hint="Empty = unlimited">
                            <input type="number" min="1" value={data.max_staff} onChange={(e) => setData("max_staff", e.target.value)} className={inputClass} />
                        </Field>
                    </div>

                    <Field label="Features (one per line)" error={featureError}>
                        <textarea value={data.features} onChange={(e) => setData("features", e.target.value)} rows={6} className={inputClass} />
                    </Field>

                    <Field label="Order on the website" error={errors.sort_order}>
                        <input type="number" min="0" value={data.sort_order} onChange={(e) => setData("sort_order", e.target.value)} className={`${inputClass} !w-28`} />
                    </Field>
                </fieldset>

                {canManage && (
                    <div className="flex justify-end">
                        <Button type="submit" processing={processing} disabled={!isDirty}>
                            Save {plan.name}
                        </Button>
                    </div>
                )}
            </form>
        </Panel>
    );
}
