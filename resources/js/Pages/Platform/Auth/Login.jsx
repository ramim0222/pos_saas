import { Head, Link, useForm } from "@inertiajs/react";
import { Loader2 } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import InputError from "@/Components/InputError";
import StatusBanner from "@/Components/Auth/StatusBanner";
import FrontTextInput from "@/Components/Front/FrontTextInput";
import { FrontButton } from "@/Components/Front/Button";
import AuthLayout from "@/Layouts/AuthLayout";

const labelClass = "!text-xs !font-medium !tracking-wide !text-front-muted uppercase";

export default function PlatformLogin({ status }) {
    const { data, setData, post, processing, errors, reset } = useForm({ email: "", password: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.login.store"), { onFinish: () => reset("password") });
    };

    return (
        <AuthLayout
            panelEyebrow="Dokan Platform"
            panelTitle="For the Dokan team only."
            panelIntro="Store owners and staff sign in on the main login page. Every action here is recorded in the audit log."
        >
            <Head title="Platform sign-in" />

            <div data-auth-item>
                <h1 className="font-display text-3xl font-semibold tracking-tight text-front-ink">Platform sign-in</h1>
                <p className="mt-2 text-sm text-front-muted">You'll be asked for a code from your authenticator app next.</p>
            </div>

            {status && (
                <div data-auth-item className="mt-6">
                    <StatusBanner message={status} />
                </div>
            )}

            <form onSubmit={submit} noValidate className="mt-8 space-y-6">
                <div data-auth-item>
                    <InputLabel htmlFor="email" value="Email" className={labelClass} />
                    <FrontTextInput id="email" type="email" value={data.email} className="mt-2" autoComplete="username" isFocused onChange={(e) => setData("email", e.target.value)} />
                    <InputError message={errors.email} className="mt-2 !text-red-400" />
                </div>

                <div data-auth-item>
                    <InputLabel htmlFor="password" value="Password" className={labelClass} />
                    <FrontTextInput id="password" type="password" value={data.password} className="mt-2" autoComplete="current-password" onChange={(e) => setData("password", e.target.value)} />
                    <InputError message={errors.password} className="mt-2 !text-red-400" />
                </div>

                <div data-auth-item className="flex justify-end">
                    <Link href={route("platform.password.request")} className="text-sm font-medium text-front-accent hover:underline">
                        Forgot password?
                    </Link>
                </div>

                <FrontButton type="submit" disabled={processing} data-auth-item className="w-full">
                    {processing ? (
                        <>
                            <Loader2 size={15} className="animate-spin" /> Checking
                        </>
                    ) : (
                        "Continue"
                    )}
                </FrontButton>
            </form>
        </AuthLayout>
    );
}
