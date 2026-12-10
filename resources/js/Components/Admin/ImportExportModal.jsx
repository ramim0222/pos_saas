import { useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { AlertCircle, Download, FileDown, Loader2, UploadCloud } from "lucide-react";

import Modal from "@/Components/Modal";
import { FrontButton } from "@/Components/Front/Button";

import { plural, t } from "@/lib/i18n";
const TEMPLATE_HEADER = ["name", "sku", "brand", "price", "cost", "stock"];
const TEMPLATE_EXAMPLE = ["Chinigura Rice, 5kg", "SKU-EXAMPLE01", "Pran", "620", "540", "40"];

// RFC 4180 parsing: handles quoted cells containing commas, doubled quotes
// and line breaks, which spreadsheet apps produce for names like "Rice, 5kg".
export function parseCsvRecords(text) {
    const records = [];
    let record = [];
    let cell = "";
    let inQuotes = false;
    const input = text.replace(/^﻿/, "");

    for (let i = 0; i < input.length; i += 1) {
        const ch = input[i];
        if (inQuotes) {
            if (ch === '"' && input[i + 1] === '"') {
                cell += '"';
                i += 1;
            } else if (ch === '"') {
                inQuotes = false;
            } else {
                cell += ch;
            }
        } else if (ch === '"') {
            inQuotes = true;
        } else if (ch === ",") {
            record.push(cell);
            cell = "";
        } else if (ch === "\n" || ch === "\r") {
            if (ch === "\r" && input[i + 1] === "\n") i += 1;
            record.push(cell);
            records.push(record);
            record = [];
            cell = "";
        } else {
            cell += ch;
        }
    }
    if (cell !== "" || record.length > 0) {
        record.push(cell);
        records.push(record);
    }

    return records.filter((r) => r.some((c) => c.trim() !== ""));
}

function parseCsv(text) {
    const records = parseCsvRecords(text);
    if (records.length === 0) return { header: [], rows: [] };

    const header = records[0].map((h) => h.trim().toLowerCase());
    const rows = records.slice(1).map((cells) =>
        Object.fromEntries(header.map((key, i) => [key, (cells[i] ?? "").trim()])),
    );

    return { header, rows };
}

const csvCell = (value) => (/[",\r\n]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value);

export default function ImportExportModal({ open, onClose, branches = [] }) {
    const inputRef = useRef(null);
    const [parsed, setParsed] = useState(null);
    const [fileName, setFileName] = useState("");
    const [importing, setImporting] = useState(false);
    const [error, setError] = useState("");
    const [branchId, setBranchId] = useState("");
    const targetBranch = branchId || String(branches[0]?.id ?? "");

    const downloadTemplate = () => {
        const csv = [TEMPLATE_HEADER, TEMPLATE_EXAMPLE].map((row) => row.map(csvCell).join(",")).join("\r\n");
        const blob = new Blob([csv], { type: "text/csv" });
        const url = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = url;
        a.download = "dokan-product-import-template.csv";
        a.click();
        URL.revokeObjectURL(url);
    };

    const handleFile = (file) => {
        setError("");
        setFileName(file.name);
        const reader = new FileReader();
        reader.onload = () => {
            const { header, rows } = parseCsv(String(reader.result));
            if (!header.includes("name") || !header.includes("sku")) {
                setError("The file needs at least \"name\" and \"sku\" columns.");
                setParsed(null);
                return;
            }
            setParsed(rows);
        };
        reader.readAsText(file);
    };

    const confirmImport = () => {
        setImporting(true);
        router.post(
            route("admin.products.import"),
            { rows: parsed, branch_id: targetBranch },
            {
                preserveScroll: true,
                onFinish: () => setImporting(false),
                onSuccess: () => {
                    setParsed(null);
                    setFileName("");
                    onClose();
                },
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            "Some rows couldn't be imported. Check the format and try again.",
                    ),
            },
        );
    };

    const reset = () => {
        setParsed(null);
        setFileName("");
        setError("");
    };

    return (
        <Modal
            show={open}
            onClose={onClose}
            maxWidth="lg"
            panelClassName="!rounded-2xl !border !border-front-line !bg-front-surface"
        >
            <div className="p-6">
                <h2 className="font-display text-xl font-medium text-front-ink">
                   {t("Import / Export products")}
                </h2>
                <p className="mt-1 text-sm text-front-muted">
                   {t("Bring in a product list from a spreadsheet, or download your current catalog.")}
                </p>

                <div className="mt-6 rounded-xl border border-front-line p-4">
                    <div className="flex items-center justify-between">
                        <div>
                            <p className="text-sm font-medium text-front-ink">{t("Export catalog")}</p>
                            <p className="text-xs text-front-muted">
                               {t("Download every product as a CSV file")}
                            </p>
                        </div>
                        <a
                            href={route("admin.products.export")}
                            className="flex items-center gap-1.5 rounded-full border border-front-line px-3 py-1.5 text-xs font-medium text-front-ink hover:border-front-accent hover:text-front-accent"
                        >
                            <Download size={13} />
                           {t("Export CSV")}
                        </a>
                    </div>
                </div>

                <div className="mt-4 rounded-xl border border-front-line p-4">
                    <div className="flex items-center justify-between">
                        <div>
                            <p className="text-sm font-medium text-front-ink">{t("Import products")}</p>
                            <p className="text-xs text-front-muted">
                               {t("Upload a CSV using our template")}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={downloadTemplate}
                            className="flex items-center gap-1.5 rounded-full border border-front-line px-3 py-1.5 text-xs font-medium text-front-ink hover:border-front-accent hover:text-front-accent"
                        >
                            <FileDown size={13} />
                           {t("Get template")}
                        </button>
                    </div>

                    {!parsed ? (
                        <button
                            type="button"
                            onClick={() => inputRef.current?.click()}
                            className="mt-4 flex w-full flex-col items-center gap-2 rounded-lg border border-dashed border-front-line py-8 text-front-muted hover:border-front-accent hover:text-front-accent"
                        >
                            <UploadCloud size={20} />
                            <span className="text-xs">
                                {fileName || t("Click to upload a CSV file")}
                            </span>
                        </button>
                    ) : (
                        <div className="mt-4">
                            <div className="mb-2 flex items-center justify-between">
                                <p className="text-xs text-front-muted">
                                    {plural(parsed.length, "{count} row ready from", "{count} rows ready from")}{" "}
                                    {fileName}
                                </p>
                                <button
                                    type="button"
                                    onClick={reset}
                                    className="text-xs text-front-muted hover:text-front-ink"
                                >
                                   {t("Choose a different file")}
                                </button>
                            </div>
                            <div className="max-h-48 overflow-y-auto rounded-lg border border-front-line">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-front-line text-front-muted">
                                            <th className="px-3 py-2">{t("Name")}</th>
                                            <th className="px-3 py-2">{t("SKU")}</th>
                                            <th className="px-3 py-2">{t("Brand")}</th>
                                            <th className="px-3 py-2">{t("Price")}</th>
                                            <th className="px-3 py-2">{t("Cost")}</th>
                                            <th className="px-3 py-2">{t("Stock")}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {parsed.slice(0, 8).map((row, i) => (
                                            <tr key={i} className="border-b border-front-line last:border-b-0">
                                                <td className="px-3 py-2 text-front-ink/85">{row.name}</td>
                                                <td className="px-3 py-2 text-front-muted">{row.sku}</td>
                                                <td className="px-3 py-2 text-front-muted">{row.brand}</td>
                                                <td className="px-3 py-2 text-front-muted">{row.price}</td>
                                                <td className="px-3 py-2 text-front-muted">{row.cost}</td>
                                                <td className="px-3 py-2 text-front-muted">{row.stock}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    <input
                        ref={inputRef}
                        type="file"
                        accept=".csv,text/csv"
                        className="hidden"
                        onChange={(e) => {
                            if (e.target.files?.[0]) handleFile(e.target.files[0]);
                            e.target.value = "";
                        }}
                    />

                    {parsed && branches.length > 0 && (
                        <label className="mt-4 block text-xs text-front-muted">
                           {t("Put imported stock into")}
                            <select
                                value={targetBranch}
                                onChange={(e) => setBranchId(e.target.value)}
                                className="mt-1.5 w-full rounded-lg border border-front-line bg-front-bg px-3 py-2 text-sm text-front-ink outline-none focus:border-front-accent"
                            >
                                {branches.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}

                    {error && (
                        <p className="mt-3 flex items-center gap-1.5 text-xs text-red-400">
                            <AlertCircle size={13} />
                            {error}
                        </p>
                    )}
                </div>

                <div className="mt-6 flex justify-end gap-3">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-full border border-front-line px-4 py-2 text-sm font-medium text-front-ink hover:border-front-accent"
                    >
                       {t("Close")}
                    </button>
                    {parsed && (
                        <FrontButton onClick={confirmImport} disabled={importing}>
                            {importing ? (
                                <>
                                    <Loader2 size={15} className="animate-spin" />
                                   {t("Importing")}
                                </>
                            ) : (
                                plural(parsed.length, "Import {count} product", "Import {count} products")
                            )}
                        </FrontButton>
                    )}
                </div>
            </div>
        </Modal>
    );
}
