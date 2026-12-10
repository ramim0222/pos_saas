import { Download, Receipt } from "lucide-react";

import StatCard from "@/Components/Admin/StatCard";
import { money } from "@/lib/locale";

import { t } from "@/lib/i18n";
/**
 * Output VAT collected in the range, by rate, net of refunds. Rates are the
 * ones charged on each sale, so changing a tax class later doesn't rewrite them.
 */
export default function VatReport({ vat, onExport }) {
    return (
        <div className="space-y-6">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <StatCard label={t("Taxable sales")} value={vat.total_taxable} format="currency" />
                <StatCard label={t("VAT collected")} value={vat.total_tax} format="currency" />
                <StatCard label={t("Sales including VAT")} value={vat.total_gross} format="currency" />
            </div>

            <div className="rounded-2xl border border-front-line bg-front-surface">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-front-line px-6 py-4">
                    <div>
                        <p className="font-display text-lg font-medium text-front-ink">{t("VAT by rate")}</p>
                        <p className="text-xs text-front-muted">
                           {t("Completed sales less refunds. Prices are entered")} {vat.tax_inclusive ? "including" : "before"} {t("VAT.")}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onExport}
                        className="flex items-center gap-2 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                        <Download size={14} />
                       {t("VAT CSV, sale by sale")}
                    </button>
                </div>

                {vat.rows.length === 0 ? (
                    <p className="px-6 py-12 text-center text-sm text-front-muted">{t("No completed sales in this range.")}</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[640px] border-collapse">
                            <thead>
                                <tr className="border-b border-front-line text-left text-xs font-medium text-front-muted uppercase">
                                    <th scope="col" className="px-6 py-3">{t("Rate")}</th>
                                    <th scope="col" className="px-4 py-3 text-right">{t("Lines")}</th>
                                    <th scope="col" className="px-4 py-3 text-right">{t("Taxable amount")}</th>
                                    <th scope="col" className="px-4 py-3 text-right">{t("VAT")}</th>
                                    <th scope="col" className="px-6 py-3 text-right">{t("Total with VAT")}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {vat.rows.map((row) => (
                                    <tr key={row.rate} className="border-b border-front-line last:border-b-0">
                                        <td className="px-6 py-3">
                                            <span className="flex items-center gap-2 text-sm text-front-ink">
                                                <Receipt size={14} className="text-front-muted" />
                                                {row.rate}%
                                                {row.label && <span className="text-xs text-front-muted">{row.label}</span>}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right text-sm tabular-figures text-front-muted">{row.lines}</td>
                                        <td className="px-4 py-3 text-right text-sm tabular-figures text-front-ink/85">{money(row.taxable)}</td>
                                        <td className="px-4 py-3 text-right text-sm font-medium tabular-figures text-front-ink">{money(row.tax)}</td>
                                        <td className="px-6 py-3 text-right text-sm tabular-figures text-front-ink/85">{money(row.gross)}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="border-t border-front-line text-sm font-medium text-front-ink">
                                    <td className="px-6 py-3">{t("Total")}</td>
                                    <td />
                                    <td className="px-4 py-3 text-right tabular-figures">{money(vat.total_taxable)}</td>
                                    <td className="px-4 py-3 text-right tabular-figures">{money(vat.total_tax)}</td>
                                    <td className="px-6 py-3 text-right tabular-figures">{money(vat.total_gross)}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}
