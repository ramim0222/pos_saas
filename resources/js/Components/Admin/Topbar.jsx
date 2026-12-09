import { Link, usePage } from "@inertiajs/react";
import { ChevronDown, LogOut, Menu, User } from "lucide-react";

import Dropdown from "@/Components/Dropdown";
import NotificationBell from "@/Components/Admin/NotificationBell";
import LanguageSwitch from "@/Components/LanguageSwitch";
import { t } from "@/lib/i18n";

export default function Topbar({
    setMobileOpen,
    title = "Overview",
    subtitle,
    accountHref,
    accountLabel = "Profile",
    logoutHref,
}) {
    const user = usePage().props.auth?.user;
    const name = user?.name ?? "Admin";
    const initials = name
        .split(" ")
        .map((part) => part[0])
        .join("")
        .slice(0, 2)
        .toUpperCase();

    return (
        <header className="sticky top-0 z-30 flex h-16 shrink-0 items-center justify-between border-b border-front-line bg-front-bg/90 px-4 backdrop-blur sm:px-6">
            <div className="flex items-center gap-3">
                <button
                    type="button"
                    onClick={() => setMobileOpen(true)}
                    className="text-front-muted lg:hidden"
                    aria-label={t("Open menu")}
                >
                    <Menu size={20} />
                </button>
                <div>
                    <p className="font-display text-base font-medium text-front-ink">
                        {t(title)}
                    </p>
                    {subtitle && (
                        <p className="hidden text-xs text-front-muted sm:block">{t(subtitle)}</p>
                    )}
                </div>
            </div>

            <div className="flex items-center gap-2 sm:gap-3">
                <LanguageSwitch />
                <NotificationBell />
                <Dropdown>
                    <Dropdown.Trigger>
                        <button
                            type="button"
                            className="flex items-center gap-2 rounded-full py-1 pr-1 pl-1 text-sm text-front-ink hover:bg-front-surface"
                        >
                            <span className="flex h-8 w-8 items-center justify-center rounded-full bg-front-surface-2 text-xs font-medium text-front-accent">
                                {initials}
                            </span>
                            <span className="hidden font-medium sm:block">{name}</span>
                            <ChevronDown size={14} className="hidden text-front-muted sm:block" />
                        </button>
                    </Dropdown.Trigger>
                    <Dropdown.Content
                        align="right"
                        contentClasses="bg-front-surface border border-front-line py-1"
                    >
                        <Dropdown.Link
                            href={accountHref ?? route("profile.edit")}
                            className="!flex !items-center !gap-2 !text-front-muted hover:!bg-front-bg hover:!text-front-ink"
                        >
                            <User size={14} />
                            {t(accountLabel)}
                        </Dropdown.Link>
                        <Dropdown.Link
                            href={logoutHref ?? route("logout")}
                            method="post"
                            as="button"
                            className="!flex !w-full !items-center !gap-2 !text-front-muted hover:!bg-front-bg hover:!text-front-ink"
                        >
                            <LogOut size={14} />
                            {t("Log out")}
                        </Dropdown.Link>
                    </Dropdown.Content>
                </Dropdown>
            </div>
        </header>
    );
}
