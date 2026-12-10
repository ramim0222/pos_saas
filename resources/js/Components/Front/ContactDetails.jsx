import { useRef } from "react";
import { usePage } from "@inertiajs/react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { Mail, Phone, MessageCircle, MapPin, Clock } from "lucide-react";

import { t } from "@/lib/i18n";
/** Only the details set in config/contact.php are shown. */
export default function ContactDetails() {
    const rootRef = useRef(null);
    const contact = usePage().props.contact ?? {};
    const DETAILS = [
        contact.email && { icon: Mail, label: "Email", value: contact.email, href: `mailto:${contact.email}` },
        contact.phone && { icon: Phone, label: "Phone", value: contact.phone, href: contact.phone_href },
        contact.whatsapp && { icon: MessageCircle, label: "WhatsApp", value: contact.whatsapp, href: contact.whatsapp_href },
    ].filter(Boolean);

    useGSAP(
        () => {
            gsap.from("[data-detail-item]", {
                opacity: 0,
                y: 14,
                duration: 0.6,
                stagger: 0.09,
                ease: "power2.out",
                delay: 0.15,
            });
        },
        { scope: rootRef },
    );

    return (
        <div ref={rootRef} className="lg:pl-4">
            <div className="space-y-6">
                {DETAILS.length === 0 && (
                    <p data-detail-item className="text-sm text-front-muted">
                       {t("Use the form and we'll reply by email.")}
                    </p>
                )}
                {DETAILS.map(({ icon: Icon, label, value, href }) => (
                    <a
                        key={label}
                        href={href}
                        data-detail-item
                        target={href.startsWith("http") ? "_blank" : undefined}
                        rel={href.startsWith("http") ? "noreferrer" : undefined}
                        className="group flex items-start gap-4"
                    >
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-front-line text-front-accent transition-colors group-hover:border-front-accent">
                            <Icon size={16} />
                        </span>
                        <span>
                            <span className="block text-xs tracking-wide text-front-muted uppercase">
                                {t(label)}
                            </span>
                            <span className="block text-sm font-medium text-front-ink/90">
                                {value}
                            </span>
                        </span>
                    </a>
                ))}

                {contact.address?.length > 0 && (
                    <div data-detail-item className="flex items-start gap-4">
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-front-line text-front-accent">
                            <MapPin size={16} />
                        </span>
                        <span>
                            <span className="block text-xs tracking-wide text-front-muted uppercase">
                               {t("Office")}
                            </span>
                            <span className="block text-sm font-medium text-front-ink/90">
                                {contact.address.map((line) => (
                                    <span key={line} className="block">
                                        {t(line)}
                                    </span>
                                ))}
                            </span>
                        </span>
                    </div>
                )}

                {contact.hours && DETAILS.length > 0 && (
                    <div data-detail-item className="flex items-start gap-4">
                        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-front-line text-front-accent">
                            <Clock size={16} />
                        </span>
                        <span>
                            <span className="block text-xs tracking-wide text-front-muted uppercase">
                               {t("Business hours")}
                            </span>
                            <span className="block text-sm font-medium text-front-ink/90">
                                {contact.hours}
                            </span>
                        </span>
                    </div>
                )}
            </div>
        </div>
    );
}
