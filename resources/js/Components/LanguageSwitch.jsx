import { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { Languages } from "lucide-react";

import { LANGUAGES, language, loadLanguage } from "@/lib/i18n";

/**
 * Switches the signed-in person's language between English and Bangla. It is
 * saved on their account, so it follows them to any device. Hidden in a
 * support session: the store's staff choose their own language.
 */
export default function LanguageSwitch({ className = "" }) {
    const { impersonation } = usePage().props;
    const [busy, setBusy] = useState(false);
    if (impersonation) return null;

    const other = LANGUAGES.find((l) => l.code !== language()) ?? LANGUAGES[0];

    return (
        <button
            type="button"
            disabled={busy}
            onClick={() => {
                setBusy(true);
                // Fetch the words first so the page switches in one step.
                loadLanguage(other.code)
                    .catch(() => {})
                    .then(() =>
                        router.put(
                            route("profile.language"),
                            { locale: other.code },
                            { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) },
                        ),
                    );
            }}
            lang={other.code}
            title={other.code === "bn" ? "বাংলায় দেখুন" : "Show in English"}
            className={`flex items-center gap-1.5 rounded-full px-3 py-2 text-sm text-front-muted hover:bg-front-surface hover:text-front-ink disabled:opacity-50 ${className}`}
        >
            <Languages size={15} />
            {other.label}
        </button>
    );
}
