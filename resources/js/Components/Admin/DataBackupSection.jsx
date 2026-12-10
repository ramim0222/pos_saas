import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Database, Download, Info } from "lucide-react";

import { t } from "@/lib/i18n";
export default function DataBackupSection({ settings }) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.from(rootRef.current, { opacity: 0, y: 12, duration: 0.4, ease: "power2.out" });
        },
        { scope: rootRef },
    );

    return (
        <div ref={rootRef} className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <div className="flex items-center gap-2">
                <Database size={16} className="text-front-accent" />
                <p className="font-display text-lg font-medium text-front-ink">{t("Data & backup")}</p>
            </div>
            <p className="mt-1 text-sm text-front-muted">{t("Download a full copy of your store's data whenever you like.")}</p>

            <div className="mt-6 rounded-xl border border-front-line bg-front-bg px-5 py-4">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p className="text-sm font-medium text-front-ink">{t("Export store data")}</p>
                        <p className="mt-1 text-xs text-front-muted">
                           {t("A ZIP of spreadsheet (CSV) files: products, stock, customers, suppliers, purchases, every sale and refund, shifts and the activity log. Opens in Excel or Google Sheets.")}
                        </p>
                    </div>
                    <a
                        href={route("admin.settings.export")}
                        className="flex shrink-0 items-center gap-2 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                        <Download size={14} />
                       {t("Download ZIP")}
                    </a>
                </div>
            </div>

            <div className="mt-4 flex items-start gap-2.5 rounded-xl border border-front-line bg-front-bg px-5 py-4">
                <Info size={16} className="mt-0.5 shrink-0 text-front-muted" />
                <p className="text-xs text-front-muted">
                   {t("Last downloaded:")} <span className="text-front-ink/85">{settings.last_exported_at ?? "never"}</span>{t(". Keep a copy somewhere safe, such as Google Drive, once a week or so.")}
                </p>
            </div>
        </div>
    );
}
