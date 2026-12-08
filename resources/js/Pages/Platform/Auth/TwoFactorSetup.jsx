import { Head, Link, useForm } from "@inertiajs/react";
import { Loader2 } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import InputError from "@/Components/InputError";
import FrontTextInput from "@/Components/Front/FrontTextInput";
import { FrontButton } from "@/Components/Front/Button";
import AuthLayout from "@/Layouts/AuthLayout";

/** Required before the platform admin opens: connect an authenticator app. */
export default function TwoFactorSetup({ qrCode, secret }) {
    const { data, setData, post, processing, errors } = useForm({ code: "" });

    const submit = (e) => {
        e.preventDefault();
        post(route("platform.two-factor.setup.confirm"));
    };

    return (
        <AuthLayout
            panelEyebrow="Dokan Platform"
            panelTitle="Two-step sign-in is required."
            panelIntro="The platform admin can see every store, so each account needs a code from a phone as well as a password."
        >
            <Head title="Set up authenticator" />

            <div data-auth-item>
                <h1 className="font-display text-3xl font-semibold tracking-tight text-front-ink">Connect an authenticator app</h1>
                <p className="mt-2 text-sm text-front-muted">
                    In Google Authenticator, Microsoft Authenticator, 1Password or similar, add an account and scan this code.
                </p>
            </div>

            <div data-auth-item className="mt-6 flex flex-col items-center gap-3 rounded-2xl border border-front-line bg-white p-4">
                <div className="h-48 w-48" dangerouslySetInnerHTML={{ __html: qrCode }} />
            </div>
            <p data-auth-item className="mt-3 text-center text-xs text-front-muted">
                Can't scan? Enter this key: <span className="font-mono text-front-ink select-all">{secret}</span>
            </p>

            <form onSubmit={submit} noValidate className="mt-6 space-y-6">
                <div data-auth-item>
                    <InputLabel htmlFor="code" value="6-digit code from the app" className="!text-xs !font-medium !tracking-wide !text-front-muted uppercase" />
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

                <FrontButton type="submit" disabled={processing} data-auth-item className="w-full">
                    {processing ? <Loader2 size={15} className="animate-spin" /> : "Confirm and continue"}
                </FrontButton>
            </form>

            <p data-auth-item className="mt-6 text-sm text-front-muted">
                <Link href={route("platform.logout")} method="post" as="button" className="hover:text-front-ink">
                    Sign out
                </Link>
            </p>
        </AuthLayout>
    );
}
