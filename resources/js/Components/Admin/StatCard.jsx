import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";
import { TrendingDown, TrendingUp } from "lucide-react";

import { money } from "@/lib/locale";

gsap.registerPlugin(ScrollTrigger);

function formatValue(value, format) {
    if (format === "currency") {
        return money(Math.round(value), { decimals: 0 });
    }
    return Math.round(value).toLocaleString("en-US");
}

export default function StatCard({ label, value, change, changeLabel, format = "number", tone, note }) {
    const hasTrend = changeLabel != null && changeLabel !== "";
    const cardRef = useRef(null);
    const numRef = useRef(null);
    const firstRunDone = useRef(false);

    // Handles both the initial scroll-gated count-up from zero AND any later
    // change to `value` (e.g. switching the branch filter) — without this,
    // the displayed number would freeze at whatever it showed on first mount.
    useGSAP(
        () => {
            const el = numRef.current;
            if (!el) return;

            if (!firstRunDone.current) {
                firstRunDone.current = true;
                const counter = { value: 0 };
                let fallback;

                const trigger = ScrollTrigger.create({
                    trigger: cardRef.current,
                    start: "top 90%",
                    once: true,
                    onEnter: () => {
                        gsap.to(counter, {
                            value,
                            duration: 1.1,
                            ease: "power2.out",
                            onUpdate: () => {
                                el.textContent = formatValue(counter.value, format);
                            },
                            onComplete: () => {
                                el.textContent = formatValue(value, format);
                            },
                        });

                        fallback = window.setTimeout(() => {
                            el.textContent = formatValue(value, format);
                        }, 2000);
                    },
                });

                return () => {
                    trigger.kill();
                    window.clearTimeout(fallback);
                };
            }

            const current = parseFloat(String(el.textContent).replace(/[^0-9.-]/g, "")) || 0;
            const counter = { value: current };
            const tween = gsap.to(counter, {
                value,
                duration: 0.6,
                ease: "power2.out",
                onUpdate: () => {
                    el.textContent = formatValue(counter.value, format);
                },
                onComplete: () => {
                    el.textContent = formatValue(value, format);
                },
            });
            const fallback = window.setTimeout(() => {
                el.textContent = formatValue(value, format);
            }, 1500);

            return () => {
                tween.kill();
                window.clearTimeout(fallback);
            };
        },
        { dependencies: [value] },
    );

    const isPositive = change >= 0;
    const badNews = tone === "warning" ? isPositive : !isPositive;
    const TrendIcon = isPositive ? TrendingUp : TrendingDown;

    return (
        <div
            ref={cardRef}
            data-stat-card
            className="rounded-2xl border border-front-line bg-front-surface p-6"
        >
            <p className="text-xs tracking-wide text-front-muted uppercase">{label}</p>
            <p className="mt-3 font-display text-3xl font-semibold tabular-figures text-front-ink">
                <span ref={numRef}>{formatValue(0, format)}</span>
            </p>
            {hasTrend && (
                <div className="mt-3 flex items-center gap-1.5 text-xs">
                    <span
                        className={`flex items-center gap-1 font-medium ${
                            badNews ? "text-red-400" : "text-front-green"
                        }`}
                    >
                        <TrendIcon size={13} />
                        {Math.abs(change)}
                        {format === "currency" ? "%" : ""}
                    </span>
                    <span className="text-front-muted">{changeLabel}</span>
                </div>
            )}
            {note && <p className="mt-2 text-xs text-amber-400">{note}</p>}
        </div>
    );
}
