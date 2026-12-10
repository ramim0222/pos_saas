import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ScrollTrigger } from "gsap/ScrollTrigger";
import { usePage } from "@inertiajs/react";
import { MessageCircle } from "lucide-react";

import { FrontButton } from "@/Components/Front/Button";

import { t } from "@/lib/i18n";
gsap.registerPlugin(ScrollTrigger);

export default function AltContactOptions() {
    const rootRef = useRef(null);
    const contact = usePage().props.contact ?? {};

    useGSAP(
        () => {
            if (!rootRef.current) return;
            gsap.from(rootRef.current, {
                opacity: 0,
                y: 16,
                duration: 0.6,
                ease: "power2.out",
                scrollTrigger: { trigger: rootRef.current, start: "top 85%" },
            });
        },
        { scope: rootRef },
    );

    // Shown only when a WhatsApp number is set (config/contact.php).
    if (!contact.whatsapp_href) return null;

    return (
        <section className="border-t border-front-line bg-front-bg py-16 lg:py-20">
            <div className="mx-auto max-w-[1400px] px-6 lg:px-10">
                <div
                    ref={rootRef}
                    className="flex flex-col items-start justify-between gap-6 rounded-2xl border border-front-line bg-front-surface p-8 sm:flex-row sm:items-center"
                >
                    <div className="flex items-start gap-4">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-front-accent/15 text-front-accent">
                            <MessageCircle size={18} />
                        </span>
                        <div>
                            <p className="font-display text-xl font-medium text-front-ink">
                                {t("Prefer WhatsApp?")}
                            </p>
                            <p className="mt-1 text-sm text-front-muted">
                                {t("Message us directly — we're usually quick to reply during business hours.")}
                            </p>
                        </div>
                    </div>
                    <FrontButton
                        render={
                            <a
                                href={contact.whatsapp_href}
                                target="_blank"
                                rel="noreferrer"
                            />
                        }
                    >
                        {t("Chat on WhatsApp")}
                    </FrontButton>
                </div>
            </div>
        </section>
    );
}
