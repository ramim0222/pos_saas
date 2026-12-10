import { Head, useForm } from "@inertiajs/react";
import { Loader2 } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import InputError from "@/Components/InputError";
import FrontTextInput from "@/Components/Front/FrontTextInput";
import { FrontButton } from "@/Components/Front/Button";
import AuthLayout from "@/Layouts/AuthLayout";

const labelClass = "!text-xs !font-medium !tracking-wide !text-front-muted uppercase";

export default function PlatformResetPassword({ email, token }) {
    const { data, setData, post, processing, errors, reset } = useForm({ token, email: email ?? "", password: "", password_confirmation: "", code: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.password.store"), { onFinish: () => reset("password", "password_confirmation", "code") });
    };

    return (
        <AuthLayout panelEyebrow="Dokan Platform" panelTitle="Set your password." panelIntro="At least 12 characters. A password manager makes this easy.">
            <Head title="Set password" />

            <div data-auth-item>
                <h1 className="font-display text-3xl font-semibold tracking-tight text-front-ink">Set your password</h1>
            </div>

            <form onSubmit={submit} noValidate className="mt-8 space-y-6">
                <div data-auth-item>
                    <InputLabel htmlFor="email" value="Email" className={labelClass} />
                    <FrontTextInput id="email" type="email" value={data.email} className="mt-2" autoComplete="username" onChange={(e) => setData("email", e.target.value)} />
                    <InputError message={errors.email} className="mt-2 !text-red-400" />
                </div>
                <div data-auth-item>
                    <InputLabel htmlFor="password" value="New password" className={labelClass} />
                    <FrontTextInput id="password" type="password" value={data.password} className="mt-2" autoComplete="new-password" isFocused onChange={(e) => setData("password", e.target.value)} />
                    <InputError message={errors.password} className="mt-2 !text-red-400" />
                </div>
                <div data-auth-item>
                    <InputLabel htmlFor="password_confirmation" value="Repeat password" className={labelClass} />
                    <FrontTextInput id="password_confirmation" type="password" value={data.password_confirmation} className="mt-2" autoComplete="new-password" onChange={(e) => setData("password_confirmation", e.target.value)} />
                </div>
                <div data-auth-item>
                    <InputLabel htmlFor="code" value="Authenticator code" className={labelClass} />
                    <FrontTextInput id="code" value={data.code} className="mt-2" autoComplete="one-time-code" onChange={(e) => setData("code", e.target.value)} />
                    <p className="mt-2 text-xs text-front-muted">The 6-digit code from your authenticator app, or one of your recovery codes. Leave it empty if you haven't set up two-step sign-in yet.</p>
                    <InputError message={errors.code} className="mt-2 !text-red-400" />
                </div>

                <FrontButton type="submit" disabled={processing} data-auth-item className="w-full">
                    {processing ? <Loader2 size={15} className="animate-spin" /> : "Save password"}
                </FrontButton>
            </form>
        </AuthLayout>
    );
}
