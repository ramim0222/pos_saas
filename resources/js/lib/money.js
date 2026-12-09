import { currencySymbol } from "./locale";

/**
 * Money helpers for the till. All arithmetic is in whole paisa, mirroring
 * App\Services\SaleService on the server, so the cart shows the same total
 * the server will charge. The server still prices every sale itself.
 */

export const toPaisa = (amount) => Math.round((Number(amount) || 0) * 100);
export const toTaka = (paisa) => Math.round(paisa) / 100;

export function formatMoney(amount, symbol = currencySymbol()) {
    const value = Number(amount) || 0;
    const sign = value < 0 ? "−" : "";
    return `${sign}${symbol} ${Math.abs(value).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

/** PHP's round() rounds halves away from zero; Math.round rounds them up. Match PHP. */
const roundHalfAway = (x) => Math.sign(x) * Math.round(Math.abs(x));

/**
 * Price a cart the way the server does.
 * lines: [{ price, quantity, discount, taxClass }], options: { taxInclusive, taxClasses, groupPercent, cartDiscount }
 */
export function priceCart(lines, { taxInclusive, taxClasses, groupPercent = 0, cartDiscount = 0 }) {
    const rateOf = (cls) => Number(taxClasses.find((t) => t.name === cls)?.rate ?? 0);

    const priced = lines.map((line) => {
        const gross = toPaisa(line.price) * line.quantity;
        const manual = Math.min(toPaisa(line.discount), gross);
        const afterManual = gross - manual;
        const group = roundHalfAway((afterManual * groupPercent) / 100);
        return { gross, discount: manual + group, base: afterManual - group, rate: rateOf(line.taxClass) };
    });

    const base = priced.reduce((sum, l) => sum + l.base, 0);
    const cart = Math.min(toPaisa(cartDiscount), base);
    let left = cart;

    priced.forEach((line, i) => {
        let share = i === priced.length - 1 ? left : base > 0 ? roundHalfAway((cart * line.base) / base) : 0;
        share = Math.min(share, line.base, left);
        left -= share;
        line.discount += share;
        const net = line.base - share;
        line.tax = taxInclusive ? net - roundHalfAway((net * 100) / (100 + line.rate)) : roundHalfAway((net * line.rate) / 100);
        line.lineTotal = taxInclusive ? net - line.tax : net;
        line.amount = net + (taxInclusive ? 0 : line.tax);
    });

    const subtotal = priced.reduce((s, l) => s + l.lineTotal, 0);
    const tax = priced.reduce((s, l) => s + l.tax, 0);

    return {
        lines: priced.map((l) => ({ discount: toTaka(l.discount), tax: toTaka(l.tax), amount: toTaka(l.amount) })),
        gross: toTaka(priced.reduce((s, l) => s + l.gross, 0)),
        discount: toTaka(priced.reduce((s, l) => s + l.discount, 0)),
        tax: toTaka(tax),
        total: toTaka(subtotal + tax),
    };
}

export const METHOD_LABELS = {
    cash: "Cash",
    card: "Card",
    bkash: "bKash",
    nagad: "Nagad",
    due: "On account (due)",
    points: "Points",
    exchange: "Exchange credit",
};
