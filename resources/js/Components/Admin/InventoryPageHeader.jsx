import { useRef } from "react";
import { useGSAP } from "@gsap/react";
import gsap from "gsap";
import { ArrowLeftRight, ClipboardCheck, Inbox, SlidersHorizontal } from "lucide-react";

import { FrontButton } from "@/Components/Front/Button";

import { t } from "@/lib/i18n";
const outlineButton =
    "flex items-center gap-2 rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink transition-colors hover:border-front-accent hover:text-front-accent";

export default function InventoryPageHeader({
    branches,
    selectedBranch,
    onBranchChange,
    onAdjust,
    onTransfer,
    onRequest,
    onCount,
}) {
    const rootRef = useRef(null);

    useGSAP(
        () => {
            gsap.from(rootRef.current, {
                opacity: 0,
                y: 10,
                duration: 0.4,
                ease: "power2.out",
            });
        },
        { scope: rootRef },
    );

    return (
        <div
            ref={rootRef}
            className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <h1 className="font-display text-2xl font-semibold text-front-ink">
                   {t("Inventory")}
                </h1>
                <p className="mt-1 text-sm text-front-muted">
                   {t("Stock levels, transfers, and adjustments across your branches")}
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <select
                    value={selectedBranch}
                    onChange={(e) => onBranchChange(e.target.value)}
                    className="rounded-full border border-front-line bg-front-surface px-4 py-2 text-sm text-front-ink outline-none focus:border-front-accent"
                >
                    <option value="all">{t("All branches")}</option>
                    {branches.map((b) => (
                        <option key={b.id} value={b.id}>
                            {b.name}
                        </option>
                    ))}
                </select>
                {onCount && (
                    <button type="button" onClick={onCount} className={outlineButton}>
                        <ClipboardCheck size={15} />
                       {t("Count stock")}
                    </button>
                )}
                {onRequest && (
                    <button type="button" onClick={onRequest} className={outlineButton}>
                        <Inbox size={15} />
                       {t("Request stock")}
                    </button>
                )}
                {onTransfer && (
                    <button type="button" onClick={onTransfer} className={outlineButton}>
                        <ArrowLeftRight size={15} />
                       {t("Transfer stock")}
                    </button>
                )}
                {onAdjust && (
                    <FrontButton size="sm" onClick={onAdjust}>
                        <SlidersHorizontal size={15} />
                       {t("Stock adjustment")}
                    </FrontButton>
                )}
            </div>
        </div>
    );
}
