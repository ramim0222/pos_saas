import { Head, Link, usePage } from "@inertiajs/react";

import Navbar from "@/Components/Front/Navbar";
import Footer from "@/Components/Front/Footer";

/*
 * Terms of service and privacy policy. Plain-language drafts that describe what
 * the software actually does; have them reviewed by a lawyer before launch
 * (see DEPLOY.md). Contact details come from config/contact.php.
 */

const UPDATED = "15 December 2026";

function Section({ title, children }) {
    return (
        <section className="mt-10">
            <h2 className="font-display text-2xl font-medium text-front-ink">{title}</h2>
            <div className="mt-3 space-y-3 text-[0.95rem] leading-relaxed text-front-ink/80">{children}</div>
        </section>
    );
}

function List({ items }) {
    return (
        <ul className="list-disc space-y-2 pl-5">
            {items.map((item) => (
                <li key={item}>{item}</li>
            ))}
        </ul>
    );
}

function Reach({ contact }) {
    if (contact.email) {
        return (
            <a className="text-front-accent underline" href={`mailto:${contact.email}`}>
                {contact.email}
            </a>
        );
    }
    return (
        <Link className="text-front-accent underline" href="/contact">
            our contact page
        </Link>
    );
}

function Terms({ contact }) {
    const us = contact.company || "Dokan";

    return (
        <>
            <p>
                These terms are an agreement between you (the shop owner who registers a store) and {us} (&ldquo;we&rdquo;),
                the provider of Dokan. By creating an account you agree to them.
            </p>

            <Section title="The service">
                <p>
                    Dokan is online software for running a shop: a point-of-sale till, stock, purchasing, customers, reports and
                    staff accounts. We host it and keep it running; you use it through a web browser.
                </p>
            </Section>

            <Section title="Your account">
                <List
                    items={[
                        "You must give accurate details and keep your password private. You are responsible for what happens under your account and the staff accounts you create.",
                        "You decide who on your staff can see and do what. Give each person their own login.",
                        "You must be allowed to run the business you register, and use Dokan only for lawful trade.",
                    ]}
                />
            </Section>

            <Section title="Trial, plans and payment">
                <List
                    items={[
                        "Every new store gets a 14-day free trial. No payment details are needed for it.",
                        "After the trial, the store continues on the plan you choose, paid monthly or yearly in Bangladeshi taka through bKash. The price shown on the pricing page is the price you pay.",
                        "Each period is paid in advance. We email a reminder before renewal. There is no automatic charge; if a renewal isn't paid, the store gets a 7-day grace period with full access and then becomes read-only until payment is made.",
                        "An upgrade starts once you pay the difference for the days left in the current period. A downgrade or a change between monthly and yearly takes effect at the next renewal.",
                        "If something isn't right within the first 7 days of a paid period, contact us and we will refund that payment.",
                        "We may change prices. We will tell you by email at least 30 days before a change affects your next renewal.",
                    ]}
                />
            </Section>

            <Section title="Your data">
                <p>
                    The products, sales, customers and other records you put into Dokan are yours. We only use them to provide
                    the service to you. You can export products, sales and reports as CSV files at any time. How we handle
                    personal data is described in our{" "}
                    <Link className="text-front-accent underline" href="/privacy">
                        privacy policy
                    </Link>
                    .
                </p>
                <p>
                    You are responsible for the records you keep and for your own tax and VAT filings. Dokan&apos;s reports help,
                    but check them before you rely on them for a filing.
                </p>
            </Section>

            <Section title="Offline till">
                <p>
                    A device that has opened the till before can keep taking cash sales without a connection. Those sales are
                    stored on that device until it reconnects and syncs. If the device is lost, wiped or its browser data is
                    cleared before it syncs, those sales cannot be recovered.
                </p>
            </Section>

            <Section title="Acceptable use">
                <List
                    items={[
                        "Don't try to reach another store's data, break or overload the service, or get around plan limits.",
                        "Don't use Dokan to store anything unlawful.",
                        "We may suspend a store that breaks these rules or puts the service or other customers at risk. Where we can, we will warn you first.",
                    ]}
                />
            </Section>

            <Section title="Availability">
                <p>
                    We work to keep Dokan available and back up the database daily, but we can&apos;t promise it will never be
                    interrupted. Planned maintenance will be announced in advance where possible.
                </p>
            </Section>

            <Section title="Leaving">
                <p>
                    You can stop at any time by not renewing. Export anything you want to keep first. After a store has been
                    unpaid for 90 days we may delete it; ask us and we will delete it sooner. Backups containing it are
                    overwritten within 14 days after that.
                </p>
            </Section>

            <Section title="Liability">
                <p>
                    Dokan is provided as it is. To the extent the law allows, we are not liable for lost profits or indirect
                    losses, and our total liability for any claim is limited to what you paid us in the 12 months before it.
                    Nothing in these terms limits rights you have under the laws of Bangladesh that can&apos;t be limited.
                </p>
            </Section>

            <Section title="Changes and law">
                <p>
                    We may update these terms and will email store owners about significant changes before they take effect.
                    These terms are governed by the laws of Bangladesh.
                </p>
            </Section>

            <Section title="Contact">
                <p>
                    Questions about these terms: <Reach contact={contact} />.
                </p>
            </Section>
        </>
    );
}

function Privacy({ contact }) {
    const us = contact.company || "Dokan";

    return (
        <>
            <p>
                This policy explains what personal data {us} (&ldquo;we&rdquo;) handles when you use Dokan, and why.
            </p>

            <Section title="Two kinds of data">
                <List
                    items={[
                        "Account data: the name, email, phone number and password of store owners and their staff. We are responsible for this.",
                        "Store data: what a shop records in Dokan — its customers' names, phone numbers and purchase history, sales, stock, suppliers. The shop decides what to record and is responsible for it; we process it only to run the service for that shop.",
                    ]}
                />
            </Section>

            <Section title="What we collect">
                <List
                    items={[
                        "What you type in when you register, invite staff, or fill in the contact form.",
                        "Billing records: plan, amounts, dates and bKash transaction IDs. Payments are made on bKash's own pages; we never see your bKash PIN.",
                        "Technical records: sign-in times, the IP address of requests, and error reports. When a page crashes, the browser sends us the error message and the page address — never what was typed into forms.",
                        "An activity log of important actions in a store (for example refunds, price changes, staff changes), so owners can see who did what.",
                    ]}
                />
            </Section>

            <Section title="Cookies and storage on your device">
                <p>
                    We use only the cookies Dokan needs to work: one that keeps you signed in and one that protects forms
                    against forgery. There are no advertising or analytics cookies. The till also stores the product list and
                    any offline sales in your browser so it can work without a connection.
                </p>
            </Section>

            <Section title="How we use it">
                <List
                    items={[
                        "To run the service: sign-ins, the till, reports, renewal reminders and account emails.",
                        "To support you. With a reason recorded, our support staff can view a store as its owner sees it to fix a problem; every such visit is logged.",
                        "To keep the service secure and find faults.",
                    ]}
                />
                <p>We don&apos;t sell personal data and don&apos;t use store data for advertising.</p>
            </Section>

            <Section title="Who else sees it">
                <List
                    items={[
                        "Our hosting provider, which stores the servers and backups, and a cloud storage provider that keeps a copy of the backups.",
                        "Our email provider, to deliver account and reminder emails.",
                        "bKash, for payments you make to us.",
                        "Authorities, only where the law requires it.",
                    ]}
                />
            </Section>

            <Section title="How long we keep it">
                <List
                    items={[
                        "Store data: while the store exists. When a store is deleted its data goes with it; database backups are kept for 14 days.",
                        "Billing records: as long as the law requires us to keep financial records.",
                        "Error logs: 14 days.",
                    ]}
                />
            </Section>

            <Section title="Security">
                <p>
                    Each store&apos;s data is kept separate from every other store&apos;s. Passwords are stored hashed, the site is
                    served over HTTPS, staff see only what their role allows, and the database is backed up daily with restores
                    tested weekly.
                </p>
            </Section>

            <Section title="Your choices">
                <p>
                    You can see and correct your account details in your profile. To get a copy of your data or have it
                    deleted, contact us. If you are a shop&apos;s customer, contact that shop — it controls its own records.
                </p>
            </Section>

            <Section title="Contact">
                <p>
                    Privacy questions: <Reach contact={contact} />. We will tell store owners by email before any significant
                    change to this policy.
                </p>
            </Section>
        </>
    );
}

export default function Legal({ doc, canLogin, canRegister }) {
    const contact = usePage().props.contact ?? {};
    const title = doc === "privacy" ? "Privacy policy" : "Terms of service";

    return (
        <>
            <Head title={`${title} — Dokan`} />

            <div className="bg-front-bg font-sans">
                <Navbar canLogin={canLogin} canRegister={canRegister} />
                <main className="mx-auto max-w-3xl px-6 pt-36 pb-24 lg:pt-44">
                    <p className="mb-4 text-xs font-medium tracking-[0.2em] text-front-accent uppercase">Legal</p>
                    <h1 className="font-display text-4xl font-semibold tracking-tight text-front-ink lg:text-5xl">{title}</h1>
                    <p className="mt-3 text-sm text-front-muted">Last updated {UPDATED}</p>
                    <div className="mt-8 text-[0.95rem] leading-relaxed text-front-ink/80">
                        {doc === "privacy" ? <Privacy contact={contact} /> : <Terms contact={contact} />}
                    </div>
                </main>
                <Footer />
            </div>
        </>
    );
}
