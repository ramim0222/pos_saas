import { useState } from "react";
import { router } from "@inertiajs/react";
import { Archive, ArchiveRestore, Mail, MailOpen, Search } from "lucide-react";

import PlatformLayout from "@/Layouts/PlatformLayout";
import { Badge, Button, Pagination, Tabs, inputClass } from "@/Components/Platform/ui";

const SUBJECTS = { general: "General", sales: "Sales", support: "Support", demo: "Demo request" };

export default function InboxIndex({ messages, filters }) {
    const [search, setSearch] = useState(filters.search);
    const [open, setOpen] = useState(null);

    const post = (name, message, options = {}) => router.post(route(name, message.id), {}, { preserveScroll: true, preserveState: true, ...options });

    const toggle = (message) => {
        const opening = open !== message.id;
        setOpen(opening ? message.id : null);
        if (opening && !message.read) post("platform.inbox.read", message);
    };

    return (
        <PlatformLayout title="Inbox" topbarTitle="Inbox" topbarSubtitle="Messages from the contact form on the website">
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <Tabs
                    current={filters.folder}
                    tabs={[
                        { key: "inbox", label: "Inbox", href: route("platform.inbox.index") },
                        { key: "unread", label: "Unread", href: route("platform.inbox.index", { folder: "unread" }) },
                        { key: "archived", label: "Archived", href: route("platform.inbox.index", { folder: "archived" }) },
                    ]}
                />
                <form
                    className="relative"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(route("platform.inbox.index"), { ...filters, search }, { preserveState: true, replace: true });
                    }}
                >
                    <Search size={15} className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-front-muted" />
                    <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name, email, store or text" className={`${inputClass} !mt-0 w-64 pl-9`} aria-label="Search messages" />
                </form>
            </div>

            <div className="divide-y divide-front-line overflow-hidden rounded-2xl border border-front-line bg-front-surface">
                {messages.data.length === 0 && <p className="px-6 py-12 text-center text-sm text-front-muted">No messages here.</p>}
                {messages.data.map((m) => (
                    <article key={m.id}>
                        <button type="button" onClick={() => toggle(m)} className="flex w-full items-start gap-3 px-5 py-4 text-left hover:bg-front-bg/60" aria-expanded={open === m.id}>
                            {m.read ? <MailOpen size={16} className="mt-0.5 shrink-0 text-front-muted" /> : <Mail size={16} className="mt-0.5 shrink-0 text-front-accent" />}
                            <div className="min-w-0 flex-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className={`text-sm ${m.read ? "text-front-ink/80" : "font-semibold text-front-ink"}`}>{m.name}</span>
                                    {m.store_name && <span className="text-xs text-front-muted">{m.store_name}</span>}
                                    <Badge tone={m.subject === "support" ? "amber" : m.subject === "demo" || m.subject === "sales" ? "accent" : "muted"}>{SUBJECTS[m.subject] ?? m.subject}</Badge>
                                </div>
                                <p className={`mt-1 text-sm text-front-muted ${open === m.id ? "" : "truncate"}`}>{open === m.id ? null : m.message}</p>
                            </div>
                            <span className="shrink-0 text-xs text-front-muted" title={m.received}>
                                {m.received_ago}
                            </span>
                        </button>

                        {open === m.id && (
                            <div className="px-5 pb-5 pl-12">
                                <p className="text-sm whitespace-pre-line text-front-ink/90">{m.message}</p>
                                <p className="mt-3 text-xs text-front-muted">
                                    {m.email} · {m.received}
                                </p>
                                <div className="mt-4 flex flex-wrap gap-2">
                                    <a
                                        href={`mailto:${m.email}?subject=${encodeURIComponent(`Re: your message to Dokan (${SUBJECTS[m.subject] ?? m.subject})`)}`}
                                        className="inline-flex items-center gap-1.5 rounded-full border border-transparent bg-front-accent px-4 py-2 text-sm font-medium text-front-accent-ink hover:opacity-90"
                                    >
                                        <Mail size={14} /> Reply by email
                                    </a>
                                    {m.archived ? (
                                        <Button variant="ghost" onClick={() => post("platform.inbox.restore", m)}>
                                            <ArchiveRestore size={14} /> Move to inbox
                                        </Button>
                                    ) : (
                                        <Button variant="ghost" onClick={() => post("platform.inbox.archive", m, { onSuccess: () => setOpen(null) })}>
                                            <Archive size={14} /> Archive
                                        </Button>
                                    )}
                                    {m.read && !m.archived && (
                                        <Button variant="ghost" onClick={() => post("platform.inbox.unread", m, { onSuccess: () => setOpen(null) })}>
                                            Mark unread
                                        </Button>
                                    )}
                                </div>
                            </div>
                        )}
                    </article>
                ))}
            </div>

            <Pagination paginator={messages} />
        </PlatformLayout>
    );
}
