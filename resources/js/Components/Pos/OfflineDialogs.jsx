import { AlertTriangle, CloudOff, CloudUpload, Loader2, RotateCcw, Trash2, Wifi } from "lucide-react";

import PosDialog, { ghostButton, primaryButton } from "@/Components/Pos/PosDialog";
import { plural, t, tIn } from "@/lib/i18n";
import { formatMoney, METHOD_LABELS } from "@/lib/money";
import { banglaDigits } from "@/lib/locale";

/** The pill in the till's top bar: offline, sales waiting, or sales with a problem. */
export function OfflineStatus({ online, waiting, problems, syncing, onOpen }) {
    if (online && waiting === 0 && problems === 0) return null;

    const tone = problems > 0 ? "border-red-400/40 bg-red-400/10 text-red-300" : online ? "border-front-accent/40 bg-front-accent/10 text-front-accent" : "border-amber-400/40 bg-amber-400/10 text-amber-300";
    const Icon = problems > 0 ? AlertTriangle : syncing ? Loader2 : online ? CloudUpload : CloudOff;
    const label = problems > 0
        ? plural(problems, "{count} sale needs attention", "{count} sales need attention")
        : !online
          ? waiting > 0
              ? plural(waiting, "Offline · {count} sale to send", "Offline · {count} sales to send")
              : t("Offline · sales are saved here")
          : plural(waiting, "Sending {count} sale…", "Sending {count} sales…");

    return (
        <button type="button" onClick={onOpen} className={`flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium ${tone}`}>
            <Icon size={14} className={syncing && problems === 0 ? "animate-spin" : ""} />
            {label}
        </button>
    );
}

/** Every sale on this device that the server doesn't have yet. */
export function OfflineQueueDialog({ sales, online, syncing, symbol, onSync, onRetry, onRemove, onPrint, onClose }) {
    return (
        <PosDialog
            title={t("Offline sales")}
            subtitle={online ? t("Saved on this device until the server has them.") : t("No connection. Sales are saved on this device and sent when it's back.")}
            onClose={onClose}
            width="max-w-2xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={ghostButton}>
                        {t("Close")}
                    </button>
                    <button type="button" onClick={onSync} disabled={!online || syncing || !sales.some((s) => s.status === "pending")} className={`${primaryButton} flex items-center gap-2`}>
                        {syncing ? <Loader2 size={14} className="animate-spin" /> : <Wifi size={14} />}
                        {t("Send now")}
                    </button>
                </>
            }
        >
            {sales.length === 0 ? (
                <p className="py-8 text-center text-sm text-front-muted">{t("Nothing waiting. Every sale is on the server.")}</p>
            ) : (
                <ul className="divide-y divide-front-line rounded-xl border border-front-line">
                    {sales.map((s) => (
                        <li key={s.client_ref} className="px-4 py-3">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-front-ink">
                                        {s.local_number} · {formatMoney(s.total, symbol)}
                                    </p>
                                    <p className="text-xs text-front-muted">
                                        {new Date(s.sold_at).toLocaleString()} · {plural(s.lines.length, "{count} line", "{count} lines")}
                                    </p>
                                    {s.status === "problem" ? (
                                        <p className="mt-1.5 flex gap-1.5 text-sm text-red-300">
                                            <AlertTriangle size={14} className="mt-0.5 shrink-0" /> {s.error}
                                        </p>
                                    ) : (
                                        <p className="mt-1 text-xs text-front-accent">{t("Waiting to send")}</p>
                                    )}
                                </div>
                                <div className="flex shrink-0 gap-1.5">
                                    <button type="button" onClick={() => onPrint(s)} className="rounded-lg px-2.5 py-1.5 text-xs text-front-muted hover:bg-front-surface hover:text-front-ink">
                                        {t("Receipt")}
                                    </button>
                                    {s.status === "problem" && (
                                        <button type="button" onClick={() => onRetry(s)} className="flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs text-front-ink hover:bg-front-surface">
                                            <RotateCcw size={13} /> {t("Retry")}
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => onRemove(s)}
                                        aria-label={t("Remove")}
                                        className="rounded-lg p-1.5 text-front-muted hover:bg-red-400/10 hover:text-red-400"
                                    >
                                        <Trash2 size={14} />
                                    </button>
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            <p className="mt-4 text-xs text-front-muted">
                {t("Removing a sale means it is never recorded. Only do that after ringing it up again, or if it never happened.")}
            </p>
        </PosDialog>
    );
}

const escape = (value) => String(value ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

/**
 * A receipt for a sale the server doesn't have yet, printed from what the till
 * knows. It carries a temporary number; the real invoice number comes on sync.
 */
export function printOfflineReceipt(sale, settings) {
    const lang = settings.receipt_locale || "en";
    // Bangla digits only when the store asks for them; the temporary number stays as it is.
    const d = (value) => (settings.receipt_bangla_digits ? banglaDigits(value) : String(value));
    const r = (text, vars) => d(tIn(lang, text, vars));
    const symbol = settings.currency_symbol;
    const money = (v) => escape(d(formatMoney(v, symbol)));
    const width = settings.receipt_paper === "58" ? "48mm" : "72mm";
    const lines = sale.lines
        .map((l) => `<tr><td>${escape(l.name)}<br><small>${escape(d(l.quantity))} × ${money(l.unit_price)}</small></td><td class="r">${money(l.amount)}</td></tr>`)
        .join("");
    const payments = sale.payments
        .map((p) => `<tr><td>${escape(r(METHOD_LABELS[p.method] ?? p.method))}</td><td class="r">${money(p.amount)}</td></tr>`)
        .join("");

    const html = `<!DOCTYPE html><html lang="${escape(lang)}"><head><meta charset="utf-8"><title>${escape(sale.local_number)}</title>
<style>body{font:12px/1.4 system-ui,"Nirmala UI",sans-serif;width:${width};margin:0 auto;padding:4mm 0;color:#000}h1{font-size:14px;text-align:center;margin:0}p{margin:2px 0;text-align:center}
table{width:100%;border-collapse:collapse;margin-top:6px}td{vertical-align:top;padding:1px 0}.r{text-align:right;white-space:nowrap}.t td{border-top:1px dashed #000;font-weight:bold;padding-top:3px}small{color:#333}</style></head>
<body><h1>${escape(settings.store_name)}</h1><p>${escape(sale.branch)}</p><p>${escape(r("Receipt"))} ${escape(sale.local_number)} · ${escape(d(new Date(sale.sold_at).toLocaleString()))}</p>
<p><small>${escape(r("Made offline. The invoice number is given when the till reconnects."))}</small></p>
<table>${lines}<tr class="t"><td>${escape(r("Total"))}</td><td class="r">${money(sale.total)}</td></tr>${payments}${sale.change > 0 ? `<tr><td>${escape(r("Change"))}</td><td class="r">${money(sale.change)}</td></tr>` : ""}</table>
<p style="margin-top:8px">${escape(r("Thank you!"))}</p></body></html>`;

    const win = window.open("", "_blank", "width=420,height=640");
    if (!win) return false;
    win.document.open();
    win.document.write(html);
    win.document.close();
    // Printed from here: the receipt window runs no script of its own (CSP).
    win.focus();
    win.print();
    return true;
}
