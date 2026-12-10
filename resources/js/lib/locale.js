/**
 * The store's currency, kept in step with the page being shown (B41).
 *
 * The server shares `locale` on store pages (App\Support\Local). app.jsx and
 * ssr.jsx call setLocale() with each page's props before the page renders,
 * so plain helpers like money() can be used anywhere, even outside React.
 * Pages without a locale (the website, the platform admin) get taka, which
 * is what Dokan itself charges in.
 */

const DEFAULTS = { currency_symbol: "৳", currency_code: "BDT", date_format: "d M Y", timezone: "Asia/Dhaka" };

let current = DEFAULTS;

export function setLocale(locale) {
    current = { ...DEFAULTS, ...(locale ?? {}) };
}

export function currencySymbol() {
    return current.currency_symbol;
}

/**
 * "৳ 1,234.5" style: up to `decimals` decimal places, grouped thousands,
 * minus sign in front of the symbol.
 */
export function money(amount, { decimals = 2, fixed = false } = {}) {
    const value = Number(amount) || 0;
    const sign = value < 0 ? "−" : "";
    const digits = Math.abs(value).toLocaleString("en-US", {
        minimumFractionDigits: fixed ? decimals : 0,
        maximumFractionDigits: decimals,
    });

    return `${sign}${current.currency_symbol} ${digits}`;
}

/** "1,234.50" → "১,২৩৪.৫০": Bangla digits, for receipts printed in Bangla when the store asks for them. */
export function banglaDigits(text) {
    return String(text ?? "").replace(/[0-9]/g, (d) => "০১২৩৪৫৬৭৮৯"[d]);
}

/** Taka for Dokan's own prices (plans, invoices), whatever the store shows. */
export function taka(amount, { decimals = 0 } = {}) {
    return `৳ ${(Number(amount) || 0).toLocaleString("en-US", { maximumFractionDigits: decimals })}`;
}
