import { Link, usePage } from "@inertiajs/react";
import { LifeBuoy } from "lucide-react";

/**
 * Shown while someone from Dokan support is signed in as the owner, so it's
 * never mistaken for the owner's own session.
 */
export default function SupportSessionBanner() {
    const session = usePage().props.impersonation;

    if (!session) return null;

    return (
        <div className="sticky top-0 z-[60] flex flex-wrap items-center gap-x-3 gap-y-1 bg-amber-400 px-4 py-2 text-sm text-black">
            <LifeBuoy size={16} className="shrink-0" />
            <p className="flex-1">
                <strong>Support session:</strong> {session.admin} is signed in as the owner of {session.store}. Ends in {session.minutes_left} min. Passwords, payments, plan and staff
                changes are blocked.
            </p>
            <Link href={route("impersonation.stop")} method="post" as="button" className="rounded-full bg-black px-3 py-1 text-xs font-semibold text-amber-300 hover:bg-black/80">
                End session
            </Link>
        </div>
    );
}
