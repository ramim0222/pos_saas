import { usePage } from "@inertiajs/react";

/**
 * Returns can(ability), checked against the abilities the server allows
 * this user (config/permissions.php). The server still enforces every
 * action; this only hides buttons that would be refused.
 */
export default function useCan() {
    const abilities = usePage().props.auth?.can ?? [];

    return (ability) => abilities.includes(ability);
}
