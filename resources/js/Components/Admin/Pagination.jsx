import { Link } from "@inertiajs/react";
import { ChevronLeft, ChevronRight } from "lucide-react";

import { t } from "@/lib/i18n";
/**
 * Previous / next for a server-paged list. `meta` comes from App\Support\Paging.
 * Pass `only` (prop names) to reload just that part of the page and keep the rest as it is.
 */
export default function Pagination({ meta, noun = "rows", only }) {
    if (!meta || meta.last_page <= 1) return null;

    const button = "flex items-center gap-1 rounded-full border border-front-line px-3.5 py-1.5 text-sm";
    const partial = only ? { only, preserveState: true } : {};

    return (
        <nav aria-label={t("Pages")} className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-xs text-front-muted">
               {t("{from}–{to} of {value} {noun} · page {current_page} of {last_page}", { from: meta.from, to: meta.to, value: meta.total.toLocaleString("en-US"), noun: t(noun), current_page: meta.current_page, last_page: meta.last_page })}
            </p>
            <div className="flex gap-2">
                {meta.prev_url ? (
                    <Link href={meta.prev_url} preserveScroll {...partial} className={`${button} text-front-ink hover:border-front-accent`}>
                        <ChevronLeft size={14} /> {t("Previous")}
                    </Link>
                ) : (
                    <span className={`${button} text-front-muted opacity-50`}>
                        <ChevronLeft size={14} /> {t("Previous")}
                    </span>
                )}
                {meta.next_url ? (
                    <Link href={meta.next_url} preserveScroll {...partial} className={`${button} text-front-ink hover:border-front-accent`}>
                       {t("Next")} <ChevronRight size={14} />
                    </Link>
                ) : (
                    <span className={`${button} text-front-muted opacity-50`}>
                       {t("Next")} <ChevronRight size={14} />
                    </span>
                )}
            </div>
        </nav>
    );
}
