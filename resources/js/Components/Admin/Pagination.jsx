import { Link } from "@inertiajs/react";
import { ChevronLeft, ChevronRight } from "lucide-react";

/** Previous / next for a server-paged list. `meta` comes from App\Support\Paging. */
export default function Pagination({ meta, noun = "rows" }) {
    if (!meta || meta.last_page <= 1) return null;

    const button = "flex items-center gap-1 rounded-full border border-front-line px-3.5 py-1.5 text-sm";

    return (
        <nav aria-label="Pages" className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-xs text-front-muted">
                {meta.from}–{meta.to} of {meta.total.toLocaleString("en-US")} {noun} · page {meta.current_page} of {meta.last_page}
            </p>
            <div className="flex gap-2">
                {meta.prev_url ? (
                    <Link href={meta.prev_url} preserveScroll className={`${button} text-front-ink hover:border-front-accent`}>
                        <ChevronLeft size={14} /> Previous
                    </Link>
                ) : (
                    <span className={`${button} text-front-muted opacity-50`}>
                        <ChevronLeft size={14} /> Previous
                    </span>
                )}
                {meta.next_url ? (
                    <Link href={meta.next_url} preserveScroll className={`${button} text-front-ink hover:border-front-accent`}>
                        Next <ChevronRight size={14} />
                    </Link>
                ) : (
                    <span className={`${button} text-front-muted opacity-50`}>
                        Next <ChevronRight size={14} />
                    </span>
                )}
            </div>
        </nav>
    );
}
