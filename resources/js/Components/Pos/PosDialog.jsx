import { useEffect, useRef } from "react";
import { X } from "lucide-react";

import { t } from "@/lib/i18n";

/** A centred dialog for the till. Esc closes it; it focuses its first field on open. */
export default function PosDialog({ title, subtitle, onClose, children, footer, width = "max-w-lg" }) {
    const panelRef = useRef(null);
    const closeRef = useRef(onClose);
    closeRef.current = onClose;

    // Once, on open: Esc to close, and focus the first field.
    useEffect(() => {
        const onKey = (e) => {
            if (e.key === "Escape") {
                e.stopPropagation();
                closeRef.current();
            }
        };
        window.addEventListener("keydown", onKey);
        const panel = panelRef.current;
        (panel?.querySelector("[data-autofocus]") ?? panel?.querySelector("input, select, textarea, button:not([data-close])"))?.focus();
        return () => window.removeEventListener("keydown", onKey);
    }, []);

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label={title}>
            <div className="absolute inset-0 bg-black/60" onClick={onClose} aria-hidden="true" />
            <div ref={panelRef} className={`relative flex max-h-[90vh] w-full ${width} flex-col rounded-2xl border border-front-line bg-front-bg shadow-2xl`}>
                <div className="flex shrink-0 items-start justify-between gap-4 border-b border-front-line px-5 py-4">
                    <div>
                        <h2 className="font-display text-lg font-medium text-front-ink">{title}</h2>
                        {subtitle && <p className="mt-0.5 text-xs text-front-muted">{subtitle}</p>}
                    </div>
                    <button
                        type="button"
                        data-close
                        onClick={onClose}
                        aria-label={t("Close")}
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <X size={18} />
                    </button>
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto px-5 py-4">{children}</div>
                {footer && <div className="flex shrink-0 items-center justify-end gap-3 border-t border-front-line px-5 py-3">{footer}</div>}
            </div>
        </div>
    );
}

export const fieldClass =
    "w-full min-w-0 rounded-lg border border-front-line bg-front-surface px-3 py-2.5 text-sm text-front-ink outline-none placeholder:text-front-muted focus:border-front-accent";

export const labelClass = "mb-1.5 block text-xs font-medium tracking-wide text-front-muted uppercase";

export const ghostButton =
    "rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent disabled:opacity-40";

export const primaryButton =
    "rounded-full bg-front-accent px-5 py-2 text-sm font-semibold text-front-accent-ink hover:brightness-105 disabled:opacity-40";

/** The first validation message from a failed request, or a generic one. */
export function errorMessage(error) {
    const errors = error?.response?.data?.errors;
    if (errors) {
        const first = Object.values(errors)[0];
        return Array.isArray(first) ? first[0] : String(first);
    }
    if (error?.response?.status === 419) return t("Your session expired. Reload the page.");
    if (error?.response?.data?.message) return error.response.data.message;
    // A local failure, such as the device refusing to store an offline sale.
    if (!error?.response && error?.message && !error?.isAxiosError) return error.message;
    return t("Something went wrong. Try again.");
}

/** A fresh id for each checkout, so a double submit is recognised as the same sale. */
export function newClientRef() {
    if (window.crypto?.randomUUID) return window.crypto.randomUUID();
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}
