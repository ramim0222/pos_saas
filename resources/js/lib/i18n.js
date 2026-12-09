import bn from "./i18n/bn";

/**
 * English / Bangla. Each person picks their language (users.locale); it is
 * shared with every page and set before the page renders (app.jsx).
 *
 * Text is written in English in the components and looked up here: t("Pay")
 * shows "পরিশোধ" in Bangla. Anything not yet translated shows in English, so
 * a missing entry is never a blank. {name} placeholders are filled from vars.
 */
const DICTIONARIES = { bn };
export const LANGUAGES = [
    { code: "en", label: "English" },
    { code: "bn", label: "বাংলা" },
];

let current = "en";

export function setLanguage(code) {
    current = DICTIONARIES[code] ? code : "en";
    if (typeof document !== "undefined") document.documentElement.lang = current;
}

export const language = () => current;

export function t(text, vars) {
    const found = current === "en" ? text : (DICTIONARIES[current][text] ?? text);
    if (!vars) return found;
    return found.replace(/\{(\w+)\}/g, (match, key) => (key in vars ? String(vars[key]) : match));
}

/** "1 item" / "3 items", in either language. */
export function plural(count, one, many, vars = {}) {
    return t(count === 1 ? one : many, { count, ...vars });
}
