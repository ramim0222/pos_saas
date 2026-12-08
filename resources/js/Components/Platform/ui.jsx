import { Link } from "@inertiajs/react";
import { Loader2, X } from "lucide-react";

import Modal from "@/Components/Modal";

/* Small building blocks shared by the platform admin pages. */

export const inputClass =
    "mt-2 w-full rounded-lg border border-front-line bg-front-bg px-3 py-2.5 text-sm text-front-ink outline-none placeholder:text-front-muted/70 focus:border-front-accent disabled:opacity-60";

export const money = (value) => `৳ ${Math.round(Number(value) || 0).toLocaleString("en-US")}`;

export function Panel({ title, subtitle, action, children, className = "" }) {
    return (
        <section className={`rounded-2xl border border-front-line bg-front-surface p-6 ${className}`}>
            {(title || action) && (
                <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                    <div>
                        {title && <h2 className="font-display text-lg font-medium text-front-ink">{title}</h2>}
                        {subtitle && <p className="mt-0.5 text-xs text-front-muted">{subtitle}</p>}
                    </div>
                    {action}
                </div>
            )}
            {children}
        </section>
    );
}

export function Field({ label, error, hint, children, className = "" }) {
    return (
        <label className={`block ${className}`}>
            <span className="text-xs font-medium tracking-wide text-front-muted uppercase">{label}</span>
            {children}
            {hint && !error && <span className="mt-1.5 block text-xs text-front-muted">{hint}</span>}
            {error && <span className="mt-1.5 block text-sm text-red-400">{error}</span>}
        </label>
    );
}

export function Button({ variant = "primary", processing = false, className = "", children, ...props }) {
    const styles = {
        primary: "border-transparent bg-front-accent text-front-accent-ink hover:opacity-90",
        ghost: "border-front-line text-front-ink hover:border-front-accent hover:text-front-accent",
        danger: "border-red-400/40 text-red-400 hover:bg-red-400/10",
    }[variant];

    return (
        <button
            type="button"
            disabled={processing || props.disabled}
            {...props}
            className={`inline-flex items-center justify-center gap-1.5 rounded-full border px-4 py-2 text-sm font-medium whitespace-nowrap transition disabled:pointer-events-none disabled:opacity-50 ${styles} ${className}`}
        >
            {processing && <Loader2 size={14} className="animate-spin" />}
            {children}
        </button>
    );
}

const TONES = {
    green: "bg-front-green/15 text-front-green",
    amber: "bg-amber-400/15 text-amber-400",
    red: "bg-red-400/15 text-red-400",
    accent: "bg-front-accent/15 text-front-accent",
    muted: "bg-front-bg text-front-muted border border-front-line",
};

export function Badge({ tone = "muted", children }) {
    return <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ${TONES[tone]}`}>{children}</span>;
}

const SUBSCRIPTION_TONES = { trial: "accent", active: "green", grace: "amber", suspended: "red" };
const SUBSCRIPTION_LABELS = { trial: "Trial", active: "Active", grace: "Grace period", suspended: "Read-only" };

export function SubscriptionBadge({ status }) {
    return <Badge tone={SUBSCRIPTION_TONES[status] ?? "muted"}>{SUBSCRIPTION_LABELS[status] ?? "None"}</Badge>;
}

const PAYMENT_TONES = { paid: "green", pending: "amber", failed: "red", approved: "green", rejected: "red" };

export function PaymentBadge({ status }) {
    return <Badge tone={PAYMENT_TONES[status] ?? "muted"}>{status ? status.charAt(0).toUpperCase() + status.slice(1) : "—"}</Badge>;
}

export function Table({ head, children, empty, minWidth = 800 }) {
    return (
        <div className="overflow-x-auto rounded-2xl border border-front-line bg-front-surface">
            <table className="w-full border-collapse" style={{ minWidth }}>
                <thead>
                    <tr className="border-b border-front-line text-left text-xs font-medium text-front-muted uppercase">
                        {head.map((h, i) => (
                            <th key={i} scope="col" className={`px-4 py-3 ${h?.align === "right" ? "text-right" : ""}`}>
                                {typeof h === "string" ? h : h?.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {children}
                    {empty && (
                        <tr>
                            <td colSpan={head.length} className="px-4 py-12 text-center text-sm text-front-muted">
                                {empty}
                            </td>
                        </tr>
                    )}
                </tbody>
            </table>
        </div>
    );
}

export const rowClass = "border-b border-front-line text-sm last:border-b-0 hover:bg-front-bg/60";
export const cellClass = "px-4 py-3 align-top";

/** Laravel paginator links ({ links, from, to, total }). */
export function Pagination({ paginator }) {
    if (!paginator || paginator.last_page <= 1) return null;

    return (
        <div className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm">
            <p className="text-front-muted">
                {paginator.from}–{paginator.to} of {paginator.total}
            </p>
            <div className="flex flex-wrap gap-1">
                {paginator.links.map((link, i) => {
                    const label = link.label.replace("&laquo;", "‹").replace("&raquo;", "›").replace(" Previous", "").replace("Next ", "");
                    return link.url ? (
                        <Link
                            key={i}
                            href={link.url}
                            preserveScroll
                            className={`min-w-9 rounded-lg border px-3 py-1.5 text-center ${
                                link.active ? "border-front-accent bg-front-accent/10 text-front-accent" : "border-front-line text-front-muted hover:text-front-ink"
                            }`}
                        >
                            {label}
                        </Link>
                    ) : (
                        <span key={i} className="min-w-9 rounded-lg border border-front-line px-3 py-1.5 text-center text-front-muted/50">
                            {label}
                        </span>
                    );
                })}
            </div>
        </div>
    );
}

export function Tabs({ tabs, current }) {
    return (
        <div className="inline-flex flex-wrap rounded-full border border-front-line p-1">
            {tabs.map((tab) => (
                <Link
                    key={tab.key}
                    href={tab.href}
                    preserveState={false}
                    className={`rounded-full px-4 py-1.5 text-sm font-medium transition-colors ${
                        current === tab.key ? "bg-front-accent text-front-accent-ink" : "text-front-muted hover:text-front-ink"
                    }`}
                >
                    {tab.label}
                    {tab.count > 0 && <span className="ml-1.5 tabular-nums opacity-80">({tab.count})</span>}
                </Link>
            ))}
        </div>
    );
}

export function Dialog({ show, onClose, title, children, footer, maxWidth = "lg" }) {
    return (
        <Modal show={show} onClose={onClose} maxWidth={maxWidth} panelClassName="!bg-front-bg border border-front-line !rounded-2xl">
            <div className="flex items-center justify-between border-b border-front-line px-6 py-4">
                <h2 className="font-display text-lg font-medium text-front-ink">{title}</h2>
                <button type="button" onClick={onClose} className="rounded-full p-1.5 text-front-muted hover:bg-front-surface hover:text-front-ink" aria-label="Close">
                    <X size={18} />
                </button>
            </div>
            <div className="space-y-4 px-6 py-5">{children}</div>
            {footer && <div className="flex flex-wrap justify-end gap-2 border-t border-front-line px-6 py-4">{footer}</div>}
        </Modal>
    );
}
