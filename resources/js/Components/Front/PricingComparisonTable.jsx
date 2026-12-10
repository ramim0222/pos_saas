import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";
import { Check } from "lucide-react";

import { t } from "@/lib/i18n";
gsap.registerPlugin(ScrollTrigger);

const limit = (n) => (n === null || n === undefined ? t("Unlimited") : n === 1 ? "1" : t("Up to {count}", { count: n }));

function Cell({ value }) {
    if (value === true) return <Check size={16} className="text-front-accent" />;
    if (value === false) return <span className="text-front-muted">—</span>;
    return <span className="tabular-figures text-front-ink/85">{value}</span>;
}

/** Limits come from the plans table; every other feature is in every plan. */
export default function PricingComparisonTable({ plans = [] }) {
    const rootRef = useRef(null);
    const COLUMNS = plans.map((p) => p.name);
    const featured = plans.findIndex((p) => p.featured);
    const ROWS = [
        { label: "Branches", values: plans.map((p) => limit(p.branches)) },
        { label: "Staff accounts", values: plans.map((p) => (p.staff === null ? t("Unlimited") : String(p.staff))) },
        { label: "Products", values: plans.map(() => t("Unlimited")) },
        { label: "Offline cash sales", values: plans.map(() => true) },
        { label: "Customer loyalty points", values: plans.map(() => true) },
        { label: "Inter-branch transfers", values: plans.map((p) => p.branches === null || p.branches > 1) },
        { label: "CSV exports", values: plans.map(() => true) },
        { label: "Renewal reminders by email", values: plans.map(() => true) },
    ];

    useGSAP(
        () => {
            gsap.from(rootRef.current.querySelector("[data-table]"), {
                opacity: 0,
                y: 20,
                duration: 0.6,
                ease: "power2.out",
                scrollTrigger: { trigger: rootRef.current, start: "top 78%" },
            });
        },
        { scope: rootRef },
    );

    return (
        <section ref={rootRef} className="border-t border-front-line bg-front-bg py-24 lg:py-32">
            <div className="mx-auto max-w-[1400px] px-6 lg:px-10">
                <div className="mb-14 max-w-2xl">
                    <p className="mb-4 text-xs font-medium tracking-[0.2em] text-front-accent uppercase">
                        {t("Compare in detail")}
                    </p>
                    <h2 className="font-display text-4xl font-semibold tracking-tight text-front-ink lg:text-5xl">
                        {t("Every plan, side by side.")}
                    </h2>
                </div>

                <div
                    data-table
                    className="overflow-x-auto rounded-2xl border border-front-line bg-front-surface"
                >
                    <table className="w-full min-w-[640px] border-collapse text-left">
                        <caption className="sr-only">
                            {t("Feature comparison across plans")}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col" className="px-6 py-5 text-sm font-normal text-front-muted">
                                    {t("Feature")}
                                </th>
                                {COLUMNS.map((col, i) => (
                                    <th
                                        key={col}
                                        scope="col"
                                        className={`border-l border-front-line px-6 py-5 font-display text-base font-medium ${
                                            i === featured
                                                ? "bg-front-accent/[0.07] text-front-ink"
                                                : "text-front-muted"
                                        }`}
                                    >
                                        {col}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {ROWS.map((row) => (
                                <tr key={row.label}>
                                    <th
                                        scope="row"
                                        className="border-t border-front-line px-6 py-4 text-sm font-normal text-front-ink/85"
                                    >
                                        {t(row.label)}
                                    </th>
                                    {row.values.map((val, i) => (
                                        <td
                                            key={`${row.label}-${COLUMNS[i]}`}
                                            className={`border-t border-l border-front-line px-6 py-4 ${
                                                i === featured ? "bg-front-accent/[0.07]" : ""
                                            }`}
                                        >
                                            <Cell value={val} />
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    );
}
