import { useRef } from "react";
import { Link, useForm, usePage } from "@inertiajs/react";

import AdminLayout from "@/Layouts/AdminLayout";
import { FrontButton } from "@/Components/Front/Button";

import { t } from "@/lib/i18n";
const fieldClass =
    "mt-2 w-full rounded-lg border border-front-line bg-front-bg px-3 py-2.5 text-sm text-front-ink outline-none focus:border-front-accent";
const labelClass = "text-xs font-medium tracking-wide text-front-muted uppercase";

function Section({ title, description, children }) {
    return (
        <section className="rounded-2xl border border-front-line bg-front-surface p-6 sm:p-8">
            <p className="font-display text-lg font-medium text-front-ink">{title}</p>
            <p className="mt-1 text-sm text-front-muted">{description}</p>
            <div className="mt-6 max-w-xl">{children}</div>
        </section>
    );
}

function Field({ label, error, children }) {
    return (
        <label className="block">
            <span className={labelClass}>{label}</span>
            {children}
            {error && <p className="mt-2 text-sm text-red-400">{error}</p>}
        </label>
    );
}

function ProfileInformation({ mustVerifyEmail, status }) {
    const user = usePage().props.auth.user;
    const { data, setData, patch, errors, processing } = useForm({ name: user.name, email: user.email });

    return (
        <Section title={t("Profile information")} description={t("Your name and the email you sign in with.")}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    patch(route("profile.update"), { preserveScroll: true });
                }}
                className="space-y-5"
            >
                <Field label={t("Name")} error={errors.name}>
                    <input className={fieldClass} value={data.name} onChange={(e) => setData("name", e.target.value)} required autoComplete="name" />
                </Field>
                <Field label={t("Email")} error={errors.email}>
                    <input
                        type="email"
                        className={fieldClass}
                        value={data.email}
                        onChange={(e) => setData("email", e.target.value)}
                        required
                        autoComplete="username"
                    />
                </Field>

                {mustVerifyEmail && user.email_verified_at === null && (
                    <p className="text-sm text-front-muted">
                       {t("Your email address is unverified.")}{" "}
                        <Link href={route("verification.send")} method="post" as="button" className="text-front-accent underline">
                           {t("Re-send the verification email")}
                        </Link>
                        {status === "verification-link-sent" && <span className="block text-front-green">{t("A new link has been sent.")}</span>}
                    </p>
                )}

                <FrontButton type="submit" size="sm" magnetic={false} disabled={processing}>
                   {t("Save")}
                </FrontButton>
            </form>
        </Section>
    );
}

function UpdatePassword() {
    const passwordInput = useRef(null);
    const currentPasswordInput = useRef(null);
    const { data, setData, errors, put, reset, processing } = useForm({
        current_password: "",
        password: "",
        password_confirmation: "",
    });

    const submit = (e) => {
        e.preventDefault();
        put(route("password.update"), {
            preserveScroll: true,
            onSuccess: () => reset(),
            onError: (errs) => {
                if (errs.password) {
                    reset("password", "password_confirmation");
                    passwordInput.current?.focus();
                }
                if (errs.current_password) {
                    reset("current_password");
                    currentPasswordInput.current?.focus();
                }
            },
        });
    };

    return (
        <Section title={t("Password")} description={t("Use a long, random password that you don't use anywhere else.")}>
            <form onSubmit={submit} className="space-y-5">
                <Field label={t("Current password")} error={errors.current_password}>
                    <input
                        ref={currentPasswordInput}
                        type="password"
                        className={fieldClass}
                        value={data.current_password}
                        onChange={(e) => setData("current_password", e.target.value)}
                        autoComplete="current-password"
                    />
                </Field>
                <Field label={t("New password")} error={errors.password}>
                    <input
                        ref={passwordInput}
                        type="password"
                        className={fieldClass}
                        value={data.password}
                        onChange={(e) => setData("password", e.target.value)}
                        autoComplete="new-password"
                    />
                </Field>
                <Field label={t("Confirm new password")} error={errors.password_confirmation}>
                    <input
                        type="password"
                        className={fieldClass}
                        value={data.password_confirmation}
                        onChange={(e) => setData("password_confirmation", e.target.value)}
                        autoComplete="new-password"
                    />
                </Field>
                <FrontButton type="submit" size="sm" magnetic={false} disabled={processing}>
                   {t("Update password")}
                </FrontButton>
            </form>
        </Section>
    );
}

function DeleteAccount() {
    const { data, setData, delete: destroy, errors, processing, reset } = useForm({ password: "" });

    const submit = (e) => {
        e.preventDefault();
        if (!window.confirm(t("Delete your account? This can't be undone."))) return;
        destroy(route("profile.destroy"), { preserveScroll: true, onFinish: () => reset() });
    };

    return (
        <Section
            title={t("Delete account")}
            description={t("Removes your staff login. Sales and stock records you created stay in the store's history.")}
        >
            <form onSubmit={submit} className="space-y-5">
                <Field label={t("Confirm with your password")} error={errors.password}>
                    <input
                        type="password"
                        className={fieldClass}
                        value={data.password}
                        onChange={(e) => setData("password", e.target.value)}
                        autoComplete="current-password"
                        required
                    />
                </Field>
                <button
                    type="submit"
                    disabled={processing}
                    className="rounded-full border border-red-400/60 px-5 py-2 text-xs font-semibold tracking-wide text-red-400 uppercase hover:bg-red-400/10 disabled:opacity-40"
                >
                   {t("Delete account")}
                </button>
            </form>
        </Section>
    );
}

export default function Edit({ mustVerifyEmail, status }) {
    const isOwner = usePage().props.auth.user.role === "owner";

    return (
        <AdminLayout title={t("Profile")} topbarTitle="Your profile" topbarSubtitle="Account details and password">
            <div className="space-y-6">
                <ProfileInformation mustVerifyEmail={mustVerifyEmail} status={status} />
                <UpdatePassword />
                {isOwner ? (
                    <section className="rounded-2xl border border-front-line bg-front-surface p-6 text-sm text-front-muted sm:p-8">
                       {t("You're the store owner, so this account can't be deleted here. Contact support to close your store.")}
                    </section>
                ) : (
                    <DeleteAccount />
                )}
            </div>
        </AdminLayout>
    );
}
