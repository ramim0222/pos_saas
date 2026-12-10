/**
 * English / Bangla. Each person picks their language (users.locale); it is
 * shared with every page and set before the page renders (app.jsx).
 *
 * Text is written in English in the components and looked up here: t("Pay")
 * shows "পরিশোধ" in Bangla. Anything not yet translated shows in English, so
 * a missing entry is never a blank. {name} placeholders are filled from vars.
 *
 * The Bangla words are a separate download, fetched only when a page needs
 * them (loadLanguage): English users never download them. The service worker
 * keeps every build file, so they are there offline too.
 */
const LOADERS = {
    bn: () =>
        Promise.all([import("./i18n/bnSite"), import("./i18n/bnAdmin"), import("./i18n/bn")]).then(([site, admin, till]) => ({
            ...site.default,
            ...admin.default,
            ...till.default,
        })),
};
const DICTIONARIES = {};
const loading = {};
export const LANGUAGES = [
    { code: "en", label: "English" },
    { code: "bn", label: "বাংলা" },
];

let current = "en";

/** Fetches a language's words once; resolves straight away for English. */
export function loadLanguage(code) {
    if (!LOADERS[code] || DICTIONARIES[code]) return Promise.resolve();
    loading[code] ??= LOADERS[code]().then((words) => {
        DICTIONARIES[code] = words;
    });
    return loading[code];
}

export const isLoaded = (code) => !LOADERS[code] || Boolean(DICTIONARIES[code]);

/** Languages a page shows: the person's own, plus the store's receipt language. */
export function languagesFor(props) {
    return [props?.language, props?.store?.locale, props?.settings?.receipt_locale].filter((code) => LOADERS[code]);
}

export function setLanguage(code) {
    current = LOADERS[code] ? code : "en";
    if (typeof document !== "undefined") document.documentElement.lang = current;
}

export const language = () => current;

export function t(text, vars) {
    return tIn(current, text, vars);
}

/** Like t(), in a given language: receipts print in the store's language. */
export function tIn(code, text, vars) {
    const found = DICTIONARIES[code]?.[text] ?? text;
    if (!vars) return found;
    return found.replace(/\{(\w+)\}/g, (match, key) => (key in vars ? String(vars[key]) : match));
}

/** "1 item" / "3 items", in either language. */
export function plural(count, one, many, vars = {}) {
    return t(count === 1 ? one : many, { count, ...vars });
}
