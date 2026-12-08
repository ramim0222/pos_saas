import { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import { Loader2 } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import InputError from "@/Components/InputError";
import FrontTextInput from "@/Components/Front/FrontTextInput";
import { FrontButton } from "@/Components/Front/Button";
import AuthLayout from "@/Layouts/AuthLayout";

const labelClass = "!text-xs !font-medium !tracking-wide !text-front-muted uppercase";

export default function TwoFactorChallenge() {
    const [useRecovery, setUseRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ code: "", recovery_code: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.two-factor.verify"), { onFinish: () => reset() });
    };

    const toggle = () => {
        setUseRecovery(!useRecovery);
        reset();
    };

    return (
        <AuthLayout panelEyebrow="Dokan Platform" panelTitle="One more step." panelIntro="Codes change every 30 seconds. Each one works once.">
            <Head title="Authenticator code" />

            <div data-auth-item>
                <h1 className="font-display text-3xl font-semibold tracking-tight text-front-ink">
                    {useRecovery ? "Use a recovery code" : "Enter your code"}
                </h1>
                <p className="mt-2 text-sm text-front-muted">
                    {useRecovery
                        ? "Type one of the recovery codes you saved when you set up your authenticator app. Each works once."
                        : "Open your authenticator app and type the 6-digit code for Dokan Platform."}
                </p>
            </div>

            <form onSubmit={submit} noValidate className="mt-8 space-y-6">
                {useRecovery ? (
                    <div data-auth-item>
                        <InputLabel htmlFor="recovery_code" value="Recovery code" className={labelClass} />
                        <FrontTextInput id="recovery_code" value={data.recovery_code} className="mt-2 font-mono" autoComplete="one-time-code" isFocused onChange={(e) => setData("recovery_code", e.target.value)} />
                        <InputError message={errors.recovery_code} className="mt-2 !text-red-400" />
                    </div>
                ) : (
                    <div data-auth-item>
                        <InputLabel htmlFor="code" value="Code" className={labelClass} />
                        <FrontTextInput
                            id="code"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={7}
                            value={data.code}
                            className="mt-2 font-mono !text-lg tracking-[0.3em]"
                            isFocused
                            onChange={(e) => setData("code", e.target.value)}
                        />
                        <InputError message={errors.code} className="mt-2 !text-red-400" />
                    </div>
                )}

                <FrontButton type="submit" disabled={processing} data-auth-item className="w-full">
                    {processing ? (
                        <>
                            <Loader2 size={15} className="animate-spin" /> Checking
                        </>
                    ) : (
                        "Sign in"
                    )}
                </FrontButton>
            </form>

            <div data-auth-item className="mt-6 flex flex-wrap justify-between gap-3 text-sm">
                <button type="button" onClick={toggle} className="font-medium text-front-accent hover:underline">
                    {useRecovery ? "Use an authenticator code" : "Lost your phone? Use a recovery code"}
                </button>
                <Link href={route("platform.login")} className="text-front-muted hover:text-front-ink">
                    Start again
                </Link>
            </div>
        </AuthLayout>
    );
}
