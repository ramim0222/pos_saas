import { useMemo, useState } from "react";
import { Head, Link } from "@inertiajs/react";
import { ArrowLeft, Printer } from "lucide-react";

import { code128Modules } from "@/lib/code128";
import { currencySymbol } from "@/lib/locale";

import { plural, t } from "@/lib/i18n";
const SIZES = {
    small: { label: "Small (38 × 25 mm)", width: "38mm", height: "25mm", barHeight: 34, name: "text-[8px]", price: "text-[10px]" },
    medium: { label: "Medium (50 × 30 mm)", width: "50mm", height: "30mm", barHeight: 44, name: "text-[9px]", price: "text-xs" },
    large: { label: "Large (70 × 40 mm)", width: "70mm", height: "40mm", barHeight: 60, name: "text-[11px]", price: "text-sm" },
};

function Barcode({ code, height }) {
    const modules = useMemo(() => {
        try {
            return code128Modules(code);
        } catch {
            return null;
        }
    }, [code]);

    if (!modules) {
        return <p className="text-[8px] text-red-600">{t("Can't encode \"{code}\"", { code: code })}</p>;
    }

    const quiet = 10;
    const total = modules.reduce((a, b) => a + b, 0) + quiet * 2;
    let x = quiet;

    return (
        <svg viewBox={`0 0 ${total} ${height}`} preserveAspectRatio="none" className="h-full w-full" role="img" aria-label={t("Barcode {code}", { code: code })}>
            {modules.map((width, i) => {
                const rect = i % 2 === 0 ? <rect key={i} x={x} y={0} width={width} height={height} fill="#000" /> : null;
                x += width;
                return rect;
            })}
        </svg>
    );
}

export default function Labels({ labels }) {
    const [copies, setCopies] = useState(() => Object.fromEntries(labels.map((l) => [l.key, 1])));
    const [size, setSize] = useState("medium");
    const [showPrice, setShowPrice] = useState(true);
    const spec = SIZES[size];

    const sheet = labels.flatMap((l) => Array.from({ length: Math.max(0, Number(copies[l.key]) || 0) }, (_, i) => ({ ...l, copy: i })));

    return (
        <div className="min-h-screen bg-front-bg text-front-ink print:bg-white">
            <Head title={t("Print labels")} />

            <div className="border-b border-front-line px-6 py-4 print:hidden">
                <div className="mx-auto flex max-w-5xl flex-wrap items-center gap-4">
                    <Link href={route("admin.products.index")} className="flex items-center gap-1.5 text-sm text-front-muted hover:text-front-ink">
                        <ArrowLeft size={15} />
                       {t("Products")}
                    </Link>
                    <h1 className="font-display text-xl font-medium">{t("Print labels")}</h1>
                    <div className="ml-auto flex flex-wrap items-center gap-3">
                        <select
                            value={size}
                            onChange={(e) => setSize(e.target.value)}
                            className="rounded-lg border border-front-line bg-front-surface px-3 py-2 text-sm text-front-ink"
                            aria-label={t("Label size")}
                        >
                            {Object.entries(SIZES).map(([key, s]) => (
                                <option key={key} value={key}>
                                    {t(s.label)}
                                </option>
                            ))}
                        </select>
                        <label className="flex items-center gap-2 text-sm text-front-muted">
                            <input type="checkbox" checked={showPrice} onChange={(e) => setShowPrice(e.target.checked)} />
                           {t("Show price")}
                        </label>
                        <button
                            type="button"
                            onClick={() => window.print()}
                            disabled={sheet.length === 0}
                            className="flex items-center gap-2 rounded-full bg-front-accent px-4 py-2 text-sm font-medium text-front-accent-ink disabled:opacity-40"
                        >
                            <Printer size={15} />
                           {plural(sheet.length, "Print {count} label", "Print {count} labels")}
                        </button>
                    </div>
                </div>
            </div>

            <div className="mx-auto max-w-5xl px-6 py-6 print:hidden">
                {labels.length === 0 ? (
                    <p className="rounded-xl border border-dashed border-front-line px-4 py-10 text-center text-sm text-front-muted">
                       {t("No products selected. Go back, tick some products and choose \"Print labels\".")}
                    </p>
                ) : (
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-front-line text-left text-xs uppercase text-front-muted">
                                <th className="py-2">{t("Item")}</th>
                                <th className="py-2">{t("Code")}</th>
                                <th className="w-28 py-2">{t("Copies")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {labels.map((l) => (
                                <tr key={l.key} className="border-b border-front-line last:border-0">
                                    <td className="py-2">{l.name}</td>
                                    <td className="py-2 font-mono text-xs text-front-muted">{l.code}</td>
                                    <td className="py-2">
                                        <input
                                            type="number"
                                            min="0"
                                            max="500"
                                            value={copies[l.key]}
                                            onChange={(e) => setCopies((c) => ({ ...c, [l.key]: e.target.value }))}
                                            aria-label={t("Copies of {name}", { name: l.name })}
                                            className="w-20 rounded-lg border border-front-line bg-front-surface px-2 py-1 text-front-ink"
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            <div className="mx-auto max-w-5xl px-6 pb-10 print:max-w-none print:p-0">
                <p className="mb-3 text-xs uppercase tracking-wide text-front-muted print:hidden">{t("Preview")}</p>
                <div className="flex flex-wrap gap-2 print:gap-0">
                    {sheet.map((l) => (
                        <div
                            key={`${l.key}-${l.copy}`}
                            style={{ width: spec.width, height: spec.height }}
                            className="flex break-inside-avoid flex-col overflow-hidden rounded border border-gray-300 bg-white p-[1.5mm] text-black print:rounded-none print:border-dotted"
                        >
                            <p className={`${spec.name} line-clamp-2 font-medium leading-tight`}>{l.name}</p>
                            <div className="my-[1mm] min-h-0 flex-1">
                                <Barcode code={l.code} height={spec.barHeight} />
                            </div>
                            <div className="flex items-baseline justify-between gap-1">
                                <span className="font-mono text-[7px]">{l.code}</span>
                                {showPrice && <span className={`${spec.price} font-semibold`}>{currencySymbol()} {l.price.toLocaleString("en-IN")}</span>}
                            </div>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
