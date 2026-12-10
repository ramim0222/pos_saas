import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Sparkles } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import Toggle from "@/Components/Admin/Toggle";
import SaveButton from "@/Components/Admin/SaveButton";

import { t } from "@/lib/i18n";
/** How customers earn and spend loyalty points at the till. */
export default function LoyaltySection({ settings }) {
    const rootRef = useRef(null);
    const [enabled, setEnabled] = useState(settings.loyalty_enabled);
    const [spendPerPoint, setSpendPerPoint] = useState(String(settings.loyalty_spend_per_point));
    const [pointValue, setPointValue] = useState(String(settings.loyalty_point_value));
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [saved, setSaved] = useState(false);
    const symbol = settings.currency_symbol || "৳";

    useGSAP(
        () => {
            gsap.from(rootRef.current, { opacity: 0, y: 12, duration: 0.4, ease: "power2.out" });
        },
        { scope: rootRef },
    );

    const submit = (e) => {
        e.preventDefault();
        setProcessing(true);
        setSaved(false);
        router.post(
            route("admin.settings.loyalty"),
            { loyalty_enabled: enabled, loyalty_spend_per_point: spendPerPoint, loyalty_point_value: pointValue },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onError: setErrors,
                onSuccess: () => {
                    setErrors({});
                    setSaved(true);
                    window.setTimeout(() => setSaved(false), 2000);
                },
            },
        );
    };

    const spend = Number(spendPerPoint) || 0;
    const value = Number(pointValue) || 0;
    const returnPercent = spend > 0 ? (value / spend) * 100 : 0;
    const fieldClass =
        "mt-2 w-full rounded-lg border border-front-line bg-front-bg px-3 py-2.5 text-sm text-front-ink outline-none focus:border-front-accent";

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <div className="flex items-center gap-2">
                <Sparkles size={16} className="text-front-accent" />
                <p className="font-display text-lg font-medium text-front-ink">{t("Loyalty points")}</p>
            </div>
            <p className="mt-1 text-sm text-front-muted">{t("Customers earn points on what they pay and can spend them at the till.")}</p>

            <form id="loyalty-form" onSubmit={submit} noValidate className="mt-6 space-y-5">
                <div className="flex items-center justify-between rounded-xl border border-front-line bg-front-bg px-4 py-3">
                    <div>
                        <p className="text-sm font-medium text-front-ink">{t("Loyalty programme")}</p>
                        <p className="text-xs text-front-muted">{enabled ? t("Points are earned and can be redeemed") : t("No points are earned or redeemed")}</p>
                    </div>
                    <Toggle checked={enabled} onChange={setEnabled} label={t("Toggle loyalty points")} />
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div>
                        <InputLabel value={`Spend per point (${symbol})`} className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
                        <input
                            type="number"
                            min="1"
                            step="0.01"
                            value={spendPerPoint}
                            onChange={(e) => setSpendPerPoint(e.target.value)}
                            disabled={!enabled}
                            className={fieldClass}
                        />
                        {errors.loyalty_spend_per_point && <p className="mt-1.5 text-xs text-red-400">{errors.loyalty_spend_per_point}</p>}
                    </div>
                    <div>
                        <InputLabel value={`One point is worth (${symbol})`} className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
                        <input
                            type="number"
                            min="0.01"
                            step="0.01"
                            value={pointValue}
                            onChange={(e) => setPointValue(e.target.value)}
                            disabled={!enabled}
                            className={fieldClass}
                        />
                        {errors.loyalty_point_value && <p className="mt-1.5 text-xs text-red-400">{errors.loyalty_point_value}</p>}
                    </div>
                </div>

                {enabled && spend > 0 && value > 0 && (
                    <p className="rounded-lg bg-front-bg px-4 py-3 text-sm text-front-muted">
                       {t("A customer who pays {symbol} {value} earns 1 point, worth {symbol2} {value2} off a later bill: about {value3}% back. Points aren't earned on the part paid with points, on account, or with exchange credit, and a refund takes them back.", { symbol: symbol, value: spend.toLocaleString("en-US"), symbol2: symbol, value2: value.toLocaleString("en-US"), value3: returnPercent.toLocaleString("en-US", { maximumFractionDigits: 2 }) })}
                    </p>
                )}
            </form>

            <div className="mt-6 flex justify-end border-t border-front-line pt-5">
                <SaveButton processing={processing} saved={saved} form="loyalty-form" />
            </div>
        </div>
    );
}
