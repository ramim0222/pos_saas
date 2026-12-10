/**
 * The Bangla review sheet: every translated line next to its English, for a
 * native speaker to read and correct. Writes a CSV (UTF-8 with BOM, so Excel
 * and Google Sheets show Bangla correctly).
 *
 *   node scripts/bangla-review.mjs [out.csv]     (default: bangla-review.csv)
 *
 * The reviewer fills "Suggested Bangla" (and "Note" for anything unclear);
 * the rows they change are then copied back into the dictionaries:
 *   resources/js/lib/i18n/bnSite.js   website and sign-in pages
 *   resources/js/lib/i18n/bnAdmin.js  store pages
 *   resources/js/lib/i18n/bn.js       till, menus, top bar
 *   lang/bn.json, lang/bn/*.php        server messages, emails, validation
 */
import { execFileSync } from "node:child_process";
import { writeFileSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const out = resolve(process.cwd(), process.argv[2] ?? "bangla-review.csv");

const load = async (file) => (await import(pathToFileURL(resolve(root, file)).href)).default;

const rows = [];
const add = (where, file, dictionary) => {
    for (const [english, bangla] of Object.entries(dictionary)) {
        if (typeof bangla === "string" && english !== bangla) rows.push([where, file, english, bangla]);
    }
};

add("Website and sign-in", "resources/js/lib/i18n/bnSite.js", await load("resources/js/lib/i18n/bnSite.js"));
add("Store pages", "resources/js/lib/i18n/bnAdmin.js", await load("resources/js/lib/i18n/bnAdmin.js"));
add("Till and menus", "resources/js/lib/i18n/bn.js", await load("resources/js/lib/i18n/bn.js"));

// Server side: lang/bn.json is keyed by English; the PHP files pair with Laravel's English files.
const php = (code) => JSON.parse(execFileSync("php", ["-r", code], { cwd: root, encoding: "utf8" }));
add("Server messages and emails", "lang/bn.json", php('echo file_get_contents("lang/bn.json");'));
for (const group of ["auth", "pagination", "passwords", "validation"]) {
    const pairs = php(`
        $en = require "vendor/laravel/framework/src/Illuminate/Translation/lang/en/${group}.php";
        $bn = require "lang/bn/${group}.php";
        $flat = function ($a, $p = "") use (&$flat) { $o = []; foreach ($a as $k => $v) { $o += is_array($v) ? $flat($v, "$p$k.") : ["$p$k" => $v]; } return $o; };
        $e = $flat($en); $b = $flat($bn); $r = [];
        foreach ($b as $k => $v) { if (is_string($v)) $r[$e[$k] ?? $k] = $v; }
        echo json_encode($r);
    `);
    add("Validation and sign-in errors", `lang/bn/${group}.php`, pairs);
}

const cell = (value) => `"${String(value).replace(/"/g, '""')}"`;
const header = ["Where", "File", "English", "Bangla", "Suggested Bangla", "Note"];
const csv = [header, ...rows.map((r) => [...r, "", ""])].map((r) => r.map(cell).join(",")).join("\r\n");
writeFileSync(out, "﻿" + csv + "\r\n", "utf8");

console.log(`${rows.length} lines written to ${out}`);
