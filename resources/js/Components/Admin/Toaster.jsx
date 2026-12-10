import { useEffect, useRef, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { CheckCircle2, X, XCircle } from "lucide-react";

import { t } from "@/lib/i18n";

/*
 * Shared success/error toasts for the store admin.
 *
 * - Success: any `->with('status', ...)` flash from a controller. Slugs such as
 *   "product-created" are turned into "Product created"; full sentences pass through.
 * - Error: validation errors on keys that no form field shows (status, role, billing),
 *   e.g. "Only completed sales can be refunded."
 *
 * The store lives at module level because AdminLayout remounts on every page visit.
 */

const ERROR_KEYS = ["status", "role", "billing"];
const DURATION = 4500;

const MESSAGES = {
    "plan-changed": "Plan updated",
    "manual-payment-submitted": "Payment submitted. We'll confirm it shortly.",
    "verification-link-sent": "Verification link sent",
    "products-deleted": "Products deleted",
    "products-updated": "Products updated",
};

let toasts = [];
let nextId = 1;
const listeners = new Set();
let listening = false;
let initialFlashShown = false;

function emit() {
    listeners.forEach((listener) => listener(toasts));
}

export function toast(message, type = "success") {
    if (!message) return;
    const id = nextId++;
    toasts = [...toasts.slice(-3), { id, message, type }];
    emit();
    window.setTimeout(() => dismiss(id), DURATION);
}

function dismiss(id) {
    toasts = toasts.filter((item) => item.id !== id);
    emit();
}

export function humanizeStatus(status) {
    if (typeof status !== "string" || status.trim() === "") return null;
    if (MESSAGES[status]) return t(MESSAGES[status]);
    // Already a sentence (contains spaces or punctuation) — show as is.
    if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(status)) return status;
    const words = status.replace(/-/g, " ");
    return t(words.charAt(0).toUpperCase() + words.slice(1));
}

function listen() {
    if (listening || typeof window === "undefined") return;
    listening = true;

    router.on("success", (event) => {
        const message = humanizeStatus(event.detail.page.props.flash?.status);
        if (message) toast(message, "success");
    });

    router.on("error", (event) => {
        const errors = event.detail.errors ?? {};
        ERROR_KEYS.forEach((key) => {
            if (errors[key]) toast(errors[key], "error");
        });
    });
}

export default function Toaster() {
    const [items, setItems] = useState(toasts);
    const initialStatus = usePage().props.flash?.status;
    const firstRender = useRef(true);

    useEffect(() => {
        listen();
        listeners.add(setItems);

        // A full page load (e.g. right after login) doesn't fire router "success".
        if (firstRender.current && !initialFlashShown) {
            initialFlashShown = true;
            const message = humanizeStatus(initialStatus);
            if (message) toast(message, "success");
        }
        firstRender.current = false;

        return () => listeners.delete(setItems);
    }, []);

    return (
        <div
            aria-live="polite"
            className="pointer-events-none fixed inset-x-0 bottom-4 z-[100] flex flex-col items-center gap-2 px-4 sm:inset-x-auto sm:right-6 sm:bottom-6 sm:items-end"
        >
            {items.map((item) => {
                const Icon = item.type === "error" ? XCircle : CheckCircle2;
                return (
                    <div
                        key={item.id}
                        role={item.type === "error" ? "alert" : "status"}
                        className="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border border-front-line bg-front-surface px-4 py-3 text-sm text-front-ink shadow-lg"
                    >
                        <Icon
                            size={18}
                            className={`mt-0.5 shrink-0 ${item.type === "error" ? "text-red-400" : "text-front-green"}`}
                        />
                        <p className="flex-1">{item.message}</p>
                        <button
                            type="button"
                            onClick={() => dismiss(item.id)}
                            className="shrink-0 text-front-muted hover:text-front-ink"
                            aria-label={t("Dismiss")}
                        >
                            <X size={16} />
                        </button>
                    </div>
                );
            })}
        </div>
    );
}
