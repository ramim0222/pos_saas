import { Head, useForm } from "@inertiajs/react";
import { Loader2 } from "lucide-react";

import InputLabel from "@/Components/InputLabel";
import InputError from "@/Components/InputError";
import FrontTextInput from "@/Components/Front/FrontTextInput";
import { FrontButton } from "@/Components/Front/Button";
import AuthLayout from "@/Layouts/AuthLayout";

import { t } from "@/lib/i18n";
const labelClass = "!text-xs !font-medium !tracking-wide !text-front-muted uppercase";

export default function AcceptInvitation({ name, email, storeName, action }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        password: "",
        password_confirmation: "",
    });

    const submit = (e) => {
        e.preventDefault();
        // `action` is the signed invitation URL; the signature authorises this POST.
        post(action, { onFinish: () => reset("password", "password_confirmation") });
    };

    return (
        <AuthLayout
            panelEyebrow="Dokan"
            panelTitle={t("Your team is waiting.")}
            panelIntro={t("Set a password to start working with your store on Dokan.")}
        >
            <Head title={t("Accept invitation")} />

            <div data-auth-item>
                <h1 className="font-display text-3xl font-semibold tracking-tight text-front-ink">
                    {storeName ? t("Join {store}", { store: storeName }) : t("Join your store")}
                </h1>
                <p className="mt-2 text-sm text-front-muted">
                    {t("Hi {name}, choose a password for", { name })} <span className="text-front-ink">{email}</span>.
                </p>
            </div>

            <form onSubmit={submit} noValidate className="mt-8 space-y-6">
                <div data-auth-item>
                    <InputLabel htmlFor="password" value="Password" className={labelClass} />
                    <FrontTextInput
                        id="password"
                        type="password"
                        name="password"
                        value={data.password}
                        className="mt-2"
                        autoComplete="new-password"
                        isFocused={true}
                        onChange={(e) => setData("password", e.target.value)}
                    />
                    <InputError message={errors.password} className="mt-2 !text-red-400" />
                </div>

                <div data-auth-item>
                    <InputLabel htmlFor="password_confirmation" value="Confirm password" className={labelClass} />
                    <FrontTextInput
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        value={data.password_confirmation}
                        className="mt-2"
                        autoComplete="new-password"
                        onChange={(e) => setData("password_confirmation", e.target.value)}
                    />
                    <InputError message={errors.password_confirmation} className="mt-2 !text-red-400" />
                </div>

                <FrontButton type="submit" disabled={processing} data-auth-item className="w-full">
                    {processing ? (
                        <>
                            <Loader2 size={15} className="animate-spin" />
                           {t("Joining")}
                        </>
                    ) : (
                        t("Accept and sign in")
                    )}
                </FrontButton>
            </form>
        </AuthLayout>
    );
}
