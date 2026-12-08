import { useForm } from "@inertiajs/react";
import { ShieldCheck } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Button, Field, Panel, inputClass } from "@/Components/Platform/ui";

export default function PlatformAccount({ account, recoveryCodes }) {
    return (
        <PlatformLayout title="Account" topbarTitle="Your account" topbarSubtitle={`${account.name} · ${account.email} · ${account.role}`}>
            <div className="grid max-w-5xl gap-6 lg:grid-cols-2">
                {recoveryCodes && (
                    <Panel title="Save your recovery codes" subtitle="Shown once. Each code signs you in one time if you lose your phone." className="lg:col-span-2 !border-front-accent">
                        <ul className="grid grid-cols-2 gap-2 font-mono text-sm text-front-ink sm:grid-cols-4">
                            {recoveryCodes.map((code) => (
                                <li key={code} className="rounded-lg border border-front-line bg-front-bg px-3 py-2 text-center select-all">
                                    {code}
                                </li>
                            ))}
                        </ul>
                        <p className="mt-3 text-sm text-front-muted">Keep them in your password manager, not on the same phone as your authenticator app.</p>
                    </Panel>
                )}

                <Panel title="Authenticator app">
                    <p className="flex items-center gap-2 text-sm text-front-ink">
                        <ShieldCheck size={16} className="text-front-green" />
                        Connected since {account.two_factor_since}
                    </p>
                    <p className="mt-2 text-sm text-front-muted">
                        {account.recovery_codes_left} recovery {account.recovery_codes_left === 1 ? "code" : "codes"} left. Lost your phone? Sign in with a recovery code and ask an admin to
                        reset your authenticator.
                    </p>
                    <RecoveryCodesForm />
                </Panel>

                <Panel title="Change password">
                    <PasswordForm />
                </Panel>
            </div>
        </PlatformLayout>
    );
}

function RecoveryCodesForm() {
    const { data, setData, post, processing, errors, reset } = useForm({ current_password: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.account.recovery-codes"), { preserveScroll: true, onFinish: () => reset() });
    };

    return (
        <form onSubmit={submit} className="mt-4 flex flex-wrap items-end gap-3">
            <Field label="Your password" error={errors.current_password} className="min-w-48 flex-1">
                <input type="password" value={data.current_password} onChange={(e) => setData("current_password", e.target.value)} className={inputClass} autoComplete="current-password" />
            </Field>
            <Button type="submit" variant="ghost" processing={processing}>
                Make new recovery codes
            </Button>
        </form>
    );
}

function PasswordForm() {
    const { data, setData, put, processing, errors, reset } = useForm({ current_password: "", password: "", password_confirmation: "" });

    const submit = (e) => {
        e.preventDefault();
        put(route("platform.account.password"), { preserveScroll: true, onFinish: () => reset() });
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <Field label="Current password" error={errors.current_password}>
                <input type="password" value={data.current_password} onChange={(e) => setData("current_password", e.target.value)} className={inputClass} autoComplete="current-password" />
            </Field>
            <Field label="New password" error={errors.password} hint="At least 12 characters.">
                <input type="password" value={data.password} onChange={(e) => setData("password", e.target.value)} className={inputClass} autoComplete="new-password" />
            </Field>
            <Field label="Repeat new password">
                <input type="password" value={data.password_confirmation} onChange={(e) => setData("password_confirmation", e.target.value)} className={inputClass} autoComplete="new-password" />
            </Field>
            <div className="flex justify-end">
                <Button type="submit" processing={processing}>
                    Change password
                </Button>
            </div>
        </form>
    );
}
