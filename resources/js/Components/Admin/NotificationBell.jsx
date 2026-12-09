import { useEffect, useRef, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { AlertTriangle, Bell, CloudOff, CreditCard, LineChart, Info } from "lucide-react";

import { t } from "@/lib/i18n";

const ICONS = {
    low_stock: { icon: AlertTriangle, className: "text-amber-400" },
    daily_summary: { icon: LineChart, className: "text-front-green" },
    billing: { icon: CreditCard, className: "text-front-accent" },
    offline_sync: { icon: CloudOff, className: "text-amber-400" },
};

/**
 * The bell in the top bar: low-stock alerts, daily summaries and billing
 * notices for the signed-in member. Shared by HandleInertiaRequests.
 */
export default function NotificationBell() {
    const notifications = usePage().props.notifications;
    const [open, setOpen] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        if (!open) return;
        const close = (e) => {
            if (!rootRef.current?.contains(e.target)) setOpen(false);
        };
        const escape = (e) => e.key === "Escape" && setOpen(false);
        document.addEventListener("mousedown", close);
        document.addEventListener("keydown", escape);
        return () => {
            document.removeEventListener("mousedown", close);
            document.removeEventListener("keydown", escape);
        };
    }, [open]);

    if (!notifications) return null;

    const { unread, recent } = notifications;

    const openOne = (n) => {
        setOpen(false);
        router.post(route("admin.notifications.open", n.id));
    };

    const readAll = () => {
        router.post(route("admin.notifications.read-all"), {}, { preserveScroll: true, preserveState: true });
    };

    return (
        <div ref={rootRef} className="relative">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="relative flex h-9 w-9 items-center justify-center rounded-full text-front-muted hover:bg-front-surface hover:text-front-ink"
                aria-label={unread > 0 ? t("Notifications, {count} unread", { count: unread }) : t("Notifications")}
                aria-expanded={open}
            >
                <Bell size={18} />
                {unread > 0 && (
                    <span className="absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-front-accent px-1 text-[10px] font-semibold text-front-accent-ink">
                        {unread > 9 ? "9+" : unread}
                    </span>
                )}
            </button>

            {open && (
                <div className="absolute right-0 z-50 mt-2 w-[22rem] max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-front-line bg-front-surface shadow-xl">
                    <div className="flex items-center justify-between border-b border-front-line px-4 py-3">
                        <p className="text-sm font-medium text-front-ink">{t("Notifications")}</p>
                        {unread > 0 && (
                            <button type="button" onClick={readAll} className="text-xs text-front-accent hover:underline">
                                {t("Mark all read")}
                            </button>
                        )}
                    </div>

                    {recent.length === 0 ? (
                        <p className="px-4 py-8 text-center text-sm text-front-muted">
                            {t("Nothing yet. Low-stock alerts and daily summaries show up here.")}
                        </p>
                    ) : (
                        <ul className="max-h-96 divide-y divide-front-line overflow-y-auto">
                            {recent.map((n) => {
                                const { icon: Icon, className } = ICONS[n.kind] ?? { icon: Info, className: "text-front-muted" };
                                return (
                                    <li key={n.id}>
                                        <button
                                            type="button"
                                            onClick={() => openOne(n)}
                                            className={`flex w-full gap-3 px-4 py-3 text-left hover:bg-front-bg ${n.read ? "opacity-70" : ""}`}
                                        >
                                            <Icon size={16} className={`mt-0.5 shrink-0 ${className}`} />
                                            <span className="min-w-0 flex-1">
                                                <span className={`block text-sm ${n.read ? "text-front-ink/80" : "font-medium text-front-ink"}`}>
                                                    {n.title}
                                                </span>
                                                {n.body && <span className="mt-0.5 block text-xs text-front-muted">{n.body}</span>}
                                                <span className="mt-1 block text-[11px] text-front-muted">{n.ago}</span>
                                            </span>
                                            {!n.read && <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-front-accent" aria-label={t("Unread")} />}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
