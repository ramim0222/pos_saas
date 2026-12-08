import { useState } from "react";
import { router, useForm } from "@inertiajs/react";
import { KeyRound, Mail, UserPlus } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Button, Dialog, Field, Table, cellClass, inputClass, rowClass } from "@/Components/Platform/ui";

const ROLE_HELP = {
    admin: "Everything, including plans, subscriptions and the team.",
    support: "Sees everything, reviews payments, answers the inbox, signs in as owners.",
};

export default function TeamIndex({ members, roles, canManage, me }) {
    const [adding, setAdding] = useState(false);
    const [confirm, setConfirm] = useState(null);

    const update = (member, changes) =>
        router.put(route("platform.team.update", member.id), { role: member.role, active: member.active, ...changes }, { preserveScroll: true });

    return (
        <PlatformLayout title="Team" topbarTitle="Team" topbarSubtitle="Who can sign in to the platform admin">
            <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
                <dl className="space-y-1 text-sm text-front-muted">
                    {roles.map((role) => (
                        <div key={role}>
                            <dt className="inline font-medium text-front-ink capitalize">{role}: </dt>
                            <dd className="inline">{ROLE_HELP[role]}</dd>
                        </div>
                    ))}
                </dl>
                {canManage && (
                    <Button onClick={() => setAdding(true)}>
                        <UserPlus size={14} /> Add member
                    </Button>
                )}
            </div>

            <Table head={["Name", "Email", "Role", "Access", "Authenticator", "Last sign-in", ""]} minWidth={900}>
                {members.map((m) => {
                    const self = m.id === me;
                    return (
                        <tr key={m.id} className={rowClass}>
                            <td className={`${cellClass} text-front-ink`}>
                                {m.name}
                                {self && <span className="ml-1.5 text-xs text-front-muted">(you)</span>}
                            </td>
                            <td className={`${cellClass} text-front-muted`}>{m.email}</td>
                            <td className={cellClass}>
                                {canManage && !self ? (
                                    <select value={m.role} onChange={(e) => update(m, { role: e.target.value })} className={`${inputClass} !mt-0 !w-auto !py-1.5`} aria-label={`Role for ${m.name}`}>
                                        {roles.map((role) => (
                                            <option key={role} value={role}>
                                                {role}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <span className="text-front-ink/90 capitalize">{m.role}</span>
                                )}
                            </td>
                            <td className={cellClass}>
                                <Badge tone={m.active ? "green" : "red"}>{m.active ? "Active" : "Disabled"}</Badge>
                            </td>
                            <td className={cellClass}>
                                <Badge tone={m.two_factor ? "green" : "amber"}>{m.two_factor ? "Connected" : "Not set up"}</Badge>
                            </td>
                            <td className={`${cellClass} text-front-muted`}>{m.last_login ?? "Never"}</td>
                            <td className={cellClass}>
                                {canManage && !self && (
                                    <div className="flex justify-end gap-2">
                                        {m.active && (
                                            <Button variant="ghost" className="!px-3 !py-1.5 !text-xs" onClick={() => router.post(route("platform.team.password-link", m.id), {}, { preserveScroll: true })}>
                                                <Mail size={13} /> Password link
                                            </Button>
                                        )}
                                        {m.two_factor && (
                                            <Button variant="ghost" className="!px-3 !py-1.5 !text-xs" onClick={() => setConfirm({ type: "2fa", member: m })}>
                                                <KeyRound size={13} /> Reset 2FA
                                            </Button>
                                        )}
                                        <Button
                                            variant={m.active ? "danger" : "ghost"}
                                            className="!px-3 !py-1.5 !text-xs"
                                            onClick={() => (m.active ? setConfirm({ type: "disable", member: m }) : update(m, { active: true }))}
                                        >
                                            {m.active ? "Disable" : "Enable"}
                                        </Button>
                                    </div>
                                )}
                            </td>
                        </tr>
                    );
                })}
            </Table>

            {adding && <AddMemberDialog roles={roles} onClose={() => setAdding(false)} />}
            {confirm && (
                <Dialog
                    show
                    onClose={() => setConfirm(null)}
                    title={confirm.type === "2fa" ? `Reset ${confirm.member.name}'s authenticator?` : `Disable ${confirm.member.name}?`}
                    footer={
                        <>
                            <Button variant="ghost" onClick={() => setConfirm(null)}>
                                Cancel
                            </Button>
                            <Button
                                variant="danger"
                                onClick={() => {
                                    if (confirm.type === "2fa") {
                                        router.post(route("platform.team.reset-two-factor", confirm.member.id), {}, { preserveScroll: true });
                                    } else {
                                        update(confirm.member, { active: false });
                                    }
                                    setConfirm(null);
                                }}
                            >
                                {confirm.type === "2fa" ? "Reset" : "Disable"}
                            </Button>
                        </>
                    }
                >
                    <p className="text-sm text-front-muted">
                        {confirm.type === "2fa"
                            ? "Use this when they've lost their phone and recovery codes. They'll connect a new app the next time they sign in, so make sure it's really them asking."
                            : "They're signed out on their next click and can't sign in again until enabled. Any session as a store owner ends too."}
                    </p>
                </Dialog>
            )}
        </PlatformLayout>
    );
}

function AddMemberDialog({ roles, onClose }) {
    const { data, setData, post, processing, errors } = useForm({ name: "", email: "", role: "support" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.team.store"), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog
            show
            onClose={onClose}
            title="Add team member"
            footer={
                <>
                    <Button variant="ghost" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="submit" form="add-member-form" processing={processing}>
                        Add and email link
                    </Button>
                </>
            }
        >
            <form id="add-member-form" onSubmit={submit} className="space-y-4">
                <Field label="Name" error={errors.name}>
                    <input value={data.name} onChange={(e) => setData("name", e.target.value)} className={inputClass} autoFocus />
                </Field>
                <Field label="Email" error={errors.email}>
                    <input type="email" value={data.email} onChange={(e) => setData("email", e.target.value)} className={inputClass} />
                </Field>
                <Field label="Role" error={errors.role} hint={ROLE_HELP[data.role]}>
                    <select value={data.role} onChange={(e) => setData("role", e.target.value)} className={inputClass}>
                        {roles.map((role) => (
                            <option key={role} value={role}>
                                {role}
                            </option>
                        ))}
                    </select>
                </Field>
                <p className="text-sm text-front-muted">They get an email link to set a password, then connect an authenticator app at first sign-in.</p>
            </form>
        </Dialog>
    );
}
