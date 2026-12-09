import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import axios from "axios";
import {
    ArrowLeftRight,
    Banknote,
    LayoutGrid,
    LogOut,
    Minus,
    PauseCircle,
    Plus,
    Power,
    Receipt,
    ScanBarcode,
    Search,
    ShoppingBag,
    Trash2,
    UserRound,
    X,
} from "lucide-react";

import Toaster, { toast } from "@/Components/Admin/Toaster";
import CustomerDialog from "@/Components/Pos/CustomerDialog";
import { HeldDialog, SaleDoneDialog, VariantDialog } from "@/Components/Pos/MiscDialogs";
import OpenShift from "@/Components/Pos/OpenShift";
import PaymentDialog from "@/Components/Pos/PaymentDialog";
import { errorMessage, newClientRef } from "@/Components/Pos/PosDialog";
import SubscriptionBanner from "@/Components/Admin/SubscriptionBanner";
import SupportSessionBanner from "@/Components/Admin/SupportSessionBanner";
import SalesDialog from "@/Components/Pos/SalesDialog";
import { CashDialog, CloseShiftDialog } from "@/Components/Pos/ShiftDialogs";
import { OfflineQueueDialog, OfflineStatus, printOfflineReceipt } from "@/Components/Pos/OfflineDialogs";
import LanguageSwitch from "@/Components/LanguageSwitch";
import { plural, t } from "@/lib/i18n";
import { formatMoney, priceCart, toPaisa, toTaka } from "@/lib/money";
import { isNetworkError, isOnline, markOffline, markOnline, queueSale, removeSale, reportDevice, retrySale, syncOfflineSales, useOfflineSales, useOnline } from "@/lib/offlineSales";
import { cacheTill } from "@/lib/pwa";
import { keepStorage } from "@/lib/tillDb";
import { useTillCatalog } from "@/lib/tillCatalog";
import useCan from "@/lib/useCan";

const AUTO_PRINT_KEY = "pos.autoPrint";
// flash is reloaded too, so an old status message isn't shown again as a toast.
// The products aren't a page prop: they live on the device (lib/tillCatalog).
const LIVE_PROPS = ["shift", "heldCarts", "recentSales", "flash"];

// Tiles drawn at once. Searching narrows the rest; drawing 30,000 would freeze the till.
const MAX_TILES = 200;

const keyOf = (productId, variantId) => `${productId}:${variantId ?? 0}`;

/** Build a cart line from a catalogue product (and variant, if it has them). */
function lineFor(product, variant, quantity = 1, discount = 0) {
    return {
        key: keyOf(product.id, variant?.id),
        product_id: product.id,
        variant_id: variant?.id ?? null,
        name: product.name,
        variant: variant?.name ?? null,
        sku: variant?.sku || product.sku,
        price: variant ? variant.price : product.price,
        taxClass: product.tax_class,
        stock: variant ? variant.stock : product.stock,
        quantity,
        discount,
    };
}

export default function PosIndex({ branches, shift, categories, heldCarts, recentSales, settings }) {
    const can = useCan();
    const { auth } = usePage().props;
    const symbol = settings.currency_symbol;
    const adminHref = can("dashboard.view") ? route("admin.dashboard") : can("sales.view") ? route("admin.sales.index") : null;

    if (!shift) {
        return (
            <>
                <Head title={t("Open shift")} />
                <OpenShift branches={branches} adminHref={adminHref} />
                <Toaster />
            </>
        );
    }

    return <Till {...{ shift, categories, heldCarts, recentSales, settings, symbol, can, adminHref, userName: auth?.user?.name, userId: auth?.user?.id, storeId: auth?.user?.store_id }} />;
}

function Till({ shift, categories, heldCarts, recentSales, settings, symbol, can, adminHref, userName, userId, storeId }) {
    const [cart, setCart] = useState([]);
    const [cartDiscount, setCartDiscount] = useState("");
    const [customer, setCustomer] = useState(null);
    const [clientRef, setClientRef] = useState(newClientRef);
    const [selected, setSelected] = useState(null);
    const [query, setQuery] = useState("");
    const [category, setCategory] = useState(null);
    const [dialog, setDialog] = useState(null);
    const [variantFor, setVariantFor] = useState(null);
    const [held, setHeld] = useState(heldCarts);
    const [doneSale, setDoneSale] = useState(null);
    const [exchange, setExchange] = useState(null);
    const [autoPrint, setAutoPrint] = useState(() => window.localStorage.getItem(AUTO_PRINT_KEY) === "1");
    const searchRef = useRef(null);

    useEffect(() => setHeld(heldCarts), [heldCarts]);

    /* ---------- Offline ---------- */

    const online = useOnline();
    const { products, refresh: refreshCatalog } = useTillCatalog({ storeId, branchId: shift.branch_id, online });
    const catalog = products ?? [];
    const queued = useOfflineSales(userId);
    const [syncing, setSyncing] = useState(false);
    const waiting = queued.filter((s) => s.status === "pending").length;
    const problems = queued.filter((s) => s.status === "problem").length;
    const waitingInShift = queued.filter((s) => s.shift_id === shift.id).length;

    // Points this customer already used in sales still waiting on this device (any cashier).
    const allQueued = useOfflineSales(null, { everyone: true });
    const pointsSpentOffline = useMemo(
        () => (customer ? allQueued.filter((s) => s.customer_id === customer.id).reduce((sum, s) => sum + (s.points_used || 0), 0) : 0),
        [allQueued, customer],
    );

    // Stock already sold offline but not yet on the server.
    const soldOffline = useMemo(() => {
        const sold = {};
        queued.filter((s) => s.branch_id === shift.branch_id).forEach((s) => s.lines.forEach((l) => (sold[l.key] = (sold[l.key] ?? 0) + l.quantity)));
        return sold;
    }, [queued, shift.branch_id]);

    // Reloading needs the server; offline, the till keeps what it has.
    const refresh = () => {
        if (!isOnline()) return;
        router.reload({ only: LIVE_PROPS });
        refreshCatalog(true);
    };

    // Ask the browser to keep the till's data (waiting sales, catalogue) when space runs short.
    useEffect(() => keepStorage(), []);

    // Keep a copy of this page so the till can open with no connection.
    useEffect(() => {
        if (online) cacheTill();
    }, [online]);

    const sync = useCallback(async () => {
        if (!isOnline()) return;
        setSyncing(true);
        const result = await syncOfflineSales(userId);
        setSyncing(false);
        if (result.offline) markOffline();
        if (result.signedOut) toast(t("Sign in again to send the sales made offline. They are safe on this device."), "error");
        if (result.sent.length) {
            const flagged = result.sent.filter((s) => s.issues.length).length;
            toast(
                plural(result.sent.length, "Sent {count} offline sale.", "Sent {count} offline sales.") +
                    (flagged ? " " + plural(flagged, "{count} no longer matched what Dokan has now; a manager will see it.", "{count} no longer matched what Dokan has now; a manager will see them.") : ""),
            );
            refresh();
        }
        if (result.problems) toast(plural(result.problems, "{count} offline sale was refused. Open it to see why.", "{count} offline sales were refused. Open them to see why."), "error");
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [userId]);

    // Tell the server what this device holds, so owners notice a till left offline with sales on it:
    // soon after the queue changes, and every 5 minutes while online.
    const deviceState = `${queued.length}:${waiting}:${problems}`;
    useEffect(() => {
        if (!online) return;
        const soon = window.setTimeout(() => reportDevice(shift.branch_id), 2000);
        const timer = window.setInterval(() => reportDevice(shift.branch_id), 5 * 60000);
        return () => {
            window.clearTimeout(soon);
            window.clearInterval(timer);
        };
    }, [online, deviceState, shift.branch_id]);

    // Send waiting sales when the connection comes back, and every 30 seconds.
    useEffect(() => {
        if (!online || waiting === 0) return;
        sync();
        const timer = window.setInterval(sync, 30000);
        return () => window.clearInterval(timer);
    }, [online, waiting, sync]);

    const needsConnection = (action) => () => {
        if (!online) {
            toast(t("This needs the internet. Sales still work offline."), "error");
            return;
        }
        action();
    };

    /* ---------- Catalogue ---------- */

    const inCart = useMemo(() => Object.fromEntries(cart.map((l) => [l.key, l.quantity])), [cart]);

    const visible = useMemo(() => {
        const term = query.trim().toLowerCase();
        return catalog.filter((p) => (!category || p.category_id === category) && (!term || p.search.includes(term)));
    }, [catalog, query, category]);

    // Barcodes and SKUs for the scanner: one lookup instead of a pass over the catalogue.
    const codes = useMemo(() => {
        const map = new Map();
        for (const p of catalog) {
            if (p.barcode) map.set(p.barcode.toLowerCase(), [p, null]);
            if (p.sku && !p.variants.length && !map.has(p.sku.toLowerCase())) map.set(p.sku.toLowerCase(), [p, null]);
            for (const v of p.variants) if (v.sku && !map.has(v.sku.toLowerCase())) map.set(v.sku.toLowerCase(), [p, v]);
        }
        return map;
    }, [catalog]);

    const stockOf = (product) =>
        product.variants.length
            ? product.variants.reduce((s, v) => s + v.stock - (soldOffline[keyOf(product.id, v.id)] ?? 0), 0)
            : product.stock - (soldOffline[keyOf(product.id)] ?? 0);

    const add = useCallback(
        (product, variant = null) => {
            if (product.variants.length && !variant) {
                setVariantFor(product);
                return;
            }
            const line = lineFor(product, variant);
            line.stock -= soldOffline[line.key] ?? 0;
            const have = inCart[line.key] ?? 0;
            if (have + 1 > line.stock) {
                toast(line.stock > 0 ? t("Only {count} of {name} in stock.", { count: line.stock, name: line.name }) : t("{name} is out of stock.", { name: line.name }), "error");
                return;
            }
            setCart((list) =>
                have ? list.map((l) => (l.key === line.key ? { ...l, quantity: l.quantity + 1 } : l)) : [...list, line],
            );
            setSelected(line.key);
        },
        [inCart, soldOffline],
    );

    /** Enter in the search box: an exact barcode/SKU match goes straight in the cart (scanner input). */
    const onSearchEnter = () => {
        const term = query.trim().toLowerCase();
        if (!term) return;
        const match = codes.get(term);
        if (match) {
            add(match[0], match[1]);
            setQuery("");
            return;
        }
        if (visible.length === 1) {
            add(visible[0]);
            setQuery("");
            return;
        }
        toast(visible.length ? t("Several products match. Tap the one you want.") : t("Nothing matches \"{query}\".", { query: query.trim() }), "error");
    };

    /* ---------- Cart ---------- */

    const setQuantity = (key, quantity) => {
        setCart((list) =>
            list.flatMap((l) => {
                if (l.key !== key) return [l];
                const q = Math.floor(Number(quantity) || 0);
                if (q <= 0) return [];
                if (q > l.stock) {
                    toast(t("Only {count} of {name} in stock.", { count: l.stock, name: l.name }), "error");
                    return [{ ...l, quantity: l.stock }];
                }
                return [{ ...l, quantity: q }];
            }),
        );
    };

    const setLineDiscount = (key, discount) => setCart((list) => list.map((l) => (l.key === key ? { ...l, discount } : l)));

    const clearCart = () => {
        setCart([]);
        setCartDiscount("");
        setCustomer(null);
        setSelected(null);
        setExchange(null);
        setClientRef(newClientRef());
    };

    const priced = useMemo(
        () =>
            priceCart(
                cart.map((l) => ({ price: l.price, quantity: l.quantity, discount: l.discount, taxClass: l.taxClass })),
                {
                    taxInclusive: settings.tax_inclusive,
                    taxClasses: settings.tax_classes,
                    groupPercent: customer?.group_discount ?? 0,
                    cartDiscount,
                },
            ),
        [cart, cartDiscount, customer, settings],
    );

    const cartPayload = useMemo(
        () => ({
            customer_id: customer?.id ?? null,
            items: cart.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, quantity: l.quantity, discount: Number(l.discount) || 0 })),
            cart_discount: Number(cartDiscount) || 0,
        }),
        [cart, cartDiscount, customer],
    );

    /* ---------- Paying ---------- */

    /** Keep the sale on this device; it is sent when the connection is back. */
    const sellOffline = async ({ payments, redeem_points }) => {
        const rateOf = (cls) => Number(settings.tax_classes.find((c) => c.name === cls)?.rate ?? 0);
        const points = customer && settings.loyalty_enabled ? Number(redeem_points) || 0 : 0;
        const pointsPaisa = points * toPaisa(settings.loyalty_point_value);
        const paid = payments.map((p) => ({ method: p.method, amount: Number(p.amount) }));
        const cashGiven = paid.filter((p) => p.method === "cash").reduce((s, p) => s + toPaisa(p.amount), 0);
        const other = paid.filter((p) => p.method !== "cash").reduce((s, p) => s + toPaisa(p.amount), 0);
        const change = Math.max(0, cashGiven + other + pointsPaisa - toPaisa(priced.total));
        const soldAt = new Date().toISOString();
        const entry = {
            client_ref: clientRef,
            local_number: `OFF-${clientRef.replace(/-/g, "").slice(0, 6).toUpperCase()}`,
            user_id: userId,
            shift_id: shift.id,
            branch_id: shift.branch_id,
            branch: shift.branch,
            sold_at: soldAt,
            total: priced.total,
            change: toTaka(change),
            payments: points ? [...paid, { method: "points", amount: toTaka(pointsPaisa) }] : paid,
            customer_id: customer?.id ?? null,
            points_used: points,
            lines: cart.map((l, i) => ({
                key: l.key,
                name: l.variant ? `${l.name} — ${l.variant}` : l.name,
                quantity: l.quantity,
                unit_price: l.price,
                amount: priced.lines[i].amount,
            })),
            payload: {
                ...cartPayload,
                client_ref: clientRef,
                payments,
                redeem_points: points || null,
                shift_id: shift.id,
                sold_at: soldAt,
                total: priced.total,
                pins: {
                    group_percent: customer?.group_discount ?? 0,
                    point_value: Number(settings.loyalty_point_value) || 0,
                    lines: cart.map((l) => ({ unit_price: l.price, tax_rate: rateOf(l.taxClass) })),
                },
            },
        };
        try {
            await queueSale(entry);
        } catch {
            throw new Error(t("This device could not save the sale. Free up some space or reconnect, then try again."));
        }
        clearCart();
        setDialog(null);
        setDoneSale({ offline: true, entry, sale_number: entry.local_number, total: entry.total, change_due: entry.change, points_earned: 0 });
        if (autoPrint) printOfflineReceipt(entry, settings);
    };

    const pay = async ({ payments, redeem_points }) => {
        if (!exchange && !isOnline()) {
            await sellOffline({ payments, redeem_points });
            return;
        }
        let data;
        try {
            ({ data } = await (exchange
                ? axios.post(route("admin.pos.sales.exchange", exchange.sale.id), {
                      ...cartPayload,
                      client_ref: clientRef,
                      payments,
                      lines: exchange.lines,
                      reason: exchange.reason,
                  })
                : axios.post(route("admin.pos.checkout"), { ...cartPayload, client_ref: clientRef, payments, redeem_points })));
            markOnline();
        } catch (error) {
            // The connection dropped mid-sale. The same client_ref makes it safe if the server got it after all.
            if (isNetworkError(error) && !exchange) {
                markOffline();
                await sellOffline({ payments, redeem_points });
                toast(t("No connection. The sale is saved on this device and will be sent later."));
                return;
            }
            throw error;
        }

        // Returned goods worth more than the new cart: the rest is paid out in cash.
        const cashBack = (data.refund?.payments ?? []).filter((p) => p.method === "cash").reduce((s, p) => s + Number(p.amount), 0);
        if (cashBack > 0) toast(t("Also give back {amount} in cash for the returned items.", { amount: formatMoney(cashBack, symbol) }));

        clearCart();
        setDialog(null);
        setDoneSale(data.sale);
        if (autoPrint) window.open(`${data.sale.receipt_url}?print=1`, "_blank");
        refresh();
    };

    const openPayment = () => {
        if (!cart.length) {
            toast(t("The cart is empty."), "error");
            return;
        }
        setDialog("pay");
    };

    /* ---------- Held carts ---------- */

    const hold = async () => {
        if (!cart.length) {
            setDialog("held");
            return;
        }
        if (exchange) {
            toast(t("Finish or cancel the exchange first."), "error");
            return;
        }
        try {
            const { data } = await axios.post(route("admin.pos.held.store"), { ...cartPayload, label: customer?.name ?? null });
            setHeld(data.held);
            clearCart();
            toast(t("Cart held. Resume it from Held."));
        } catch (e) {
            toast(errorMessage(e), "error");
        }
    };

    const resume = async (h) => {
        if (cart.length) {
            toast(t("Hold or clear the current cart first."), "error");
            return;
        }
        try {
            const { data } = await axios.post(route("admin.pos.held.resume", h.id));
            setHeld(data.held);
            const byId = Object.fromEntries(catalog.map((p) => [p.id, p]));
            let missing = 0;
            const lines = data.cart.items.flatMap((item) => {
                const product = byId[item.product_id];
                const variant = item.variant_id ? product?.variants.find((v) => v.id === item.variant_id) : null;
                if (!product || (item.variant_id && !variant)) {
                    missing++;
                    return [];
                }
                return [lineFor(product, variant, item.quantity, item.discount || 0)];
            });
            setCart(lines);
            setCartDiscount(data.cart.cart_discount ? String(data.cart.cart_discount) : "");
            setCustomer(data.cart.customer);
            setClientRef(newClientRef());
            setDialog(null);
            if (missing) toast(plural(missing, "{count} item is no longer on sale and was left out.", "{count} items are no longer on sale and were left out."), "error");
        } catch (e) {
            toast(errorMessage(e), "error");
        }
    };

    const discard = async (h) => {
        if (!window.confirm(t("Discard this held cart?"))) return;
        try {
            const { data } = await axios.delete(route("admin.pos.held.destroy", h.id));
            setHeld(data.held);
        } catch (e) {
            toast(errorMessage(e), "error");
        }
    };

    /* ---------- Keyboard ---------- */

    const keyHandler = useRef(null);
    keyHandler.current = (e) => {
        if (doneSale) {
            if (e.key === "Enter") {
                e.preventDefault();
                setDoneSale(null);
            }
            return;
        }
        if (dialog || variantFor) return;
        const actions = {
            F2: () => searchRef.current?.focus(),
            F4: openPayment,
            // Offline, the customer picker searches the customers kept on this device.
            F6: () => setDialog("customer"),
            F8: needsConnection(hold),
            F9: needsConnection(() => setDialog("sales")),
        };
        if (actions[e.key]) {
            e.preventDefault();
            actions[e.key]();
        }
    };
    useEffect(() => {
        const onKey = (e) => keyHandler.current(e);
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, []);

    // After a dialog closes, the scanner should land in the search box again.
    useEffect(() => {
        if (!dialog && !variantFor && !doneSale) searchRef.current?.focus();
    }, [dialog, variantFor, doneSale]);

    const summary = shift.summary;

    return (
        <div className="flex h-screen flex-col bg-front-bg font-sans text-front-ink">
            <Head title={t("Till")} />

            {/* Top bar */}
            <header className="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 border-b border-front-line px-4 py-2.5">
                <div className="mr-auto min-w-0">
                    <p className="truncate font-display text-base font-medium">{settings.store_name || t("Till")}</p>
                    <p className="truncate text-xs text-front-muted">
                        {shift.branch} · {userName} · {t("since {time}", { time: shift.opened_at })} · {t("drawer {amount}", { amount: formatMoney(summary.expected_cash, symbol) })}
                    </p>
                </div>
                <nav className="flex flex-wrap items-center gap-1.5">
                    <OfflineStatus online={online} waiting={waiting} problems={problems} syncing={syncing} onOpen={() => setDialog("offline")} />
                    <TopButton icon={Banknote} label={t("Cash in/out")} disabled={!online} onClick={() => setDialog("cash")} />
                    <TopButton icon={PauseCircle} label={held.length ? t("Held ({count})", { count: held.length }) : t("Held")} disabled={!online} onClick={() => setDialog("held")} />
                    <TopButton icon={Receipt} label={t("Sales & returns")} hint="F9" disabled={!online} onClick={() => setDialog("sales")} />
                    <TopButton icon={Power} label={t("Close shift")} disabled={!online} onClick={() => setDialog("close")} />
                    <LanguageSwitch />
                    {adminHref && (
                        <Link href={adminHref} className="flex items-center gap-1.5 rounded-full px-3 py-2 text-sm text-front-muted hover:bg-front-surface hover:text-front-ink">
                            <LayoutGrid size={15} /> {t("Admin")}
                        </Link>
                    )}
                    <Link
                        href={route("logout")}
                        method="post"
                        as="button"
                        onBefore={() =>
                            queued.length === 0 ||
                            window.confirm(
                                plural(
                                    queued.length,
                                    "{count} offline sale hasn't been sent yet. It stays on this device and is sent the next time you sign in here. Log out?",
                                    "{count} offline sales haven't been sent yet. They stay on this device and are sent the next time you sign in here. Log out?",
                                ),
                            )
                        }
                        aria-label={t("Log out")}
                        className="rounded-full p-2 text-front-muted hover:bg-front-surface hover:text-front-ink"
                    >
                        <LogOut size={16} />
                    </Link>
                </nav>
            </header>

            <SupportSessionBanner />
            <SubscriptionBanner compact />

            <div className="grid min-h-0 flex-1 grid-rows-[minmax(0,1fr)_minmax(0,1fr)] lg:grid-cols-[minmax(0,1fr)_420px] lg:grid-rows-1">
                {/* Products */}
                <section className="flex min-h-0 flex-col border-b border-front-line lg:border-r lg:border-b-0">
                    <div className="shrink-0 space-y-3 p-4 pb-3">
                        <div className="relative">
                            <Search size={18} className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-front-muted" />
                            <input
                                ref={searchRef}
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === "Enter") {
                                        e.preventDefault();
                                        onSearchEnter();
                                    } else if (e.key === "Escape") {
                                        setQuery("");
                                    }
                                }}
                                placeholder={t("Scan a barcode or search by name or SKU (F2)")}
                                aria-label={t("Search products")}
                                className="w-full rounded-xl border border-front-line bg-front-surface py-3 pr-10 pl-11 text-base text-front-ink outline-none placeholder:text-front-muted focus:border-front-accent"
                            />
                            <ScanBarcode size={18} className="pointer-events-none absolute top-1/2 right-3.5 -translate-y-1/2 text-front-muted" />
                        </div>
                        {categories.length > 0 && (
                            <div className="flex gap-2 overflow-x-auto pb-1">
                                <Chip active={category === null} onClick={() => setCategory(null)}>
                                    {t("All")}
                                </Chip>
                                {categories.map((c) => (
                                    <Chip key={c.id} active={category === c.id} onClick={() => setCategory(c.id)}>
                                        {c.name}
                                    </Chip>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="min-h-0 flex-1 overflow-y-auto px-4 pb-4">
                        {products === null ? (
                            <p className="py-16 text-center text-sm text-front-muted">{t("Loading products…")}</p>
                        ) : visible.length === 0 ? (
                            <p className="py-16 text-center text-sm text-front-muted">{catalog.length ? t("No products match.") : t("No active products yet.")}</p>
                        ) : (
                            <>
                            {visible.length > MAX_TILES && (
                                <p className="mb-3 text-xs text-front-muted">
                                    {t("Showing {shown} of {count} products. Search or pick a category to narrow it down.", { shown: MAX_TILES, count: visible.length.toLocaleString("en-US") })}
                                </p>
                            )}
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5">
                                {visible.slice(0, MAX_TILES).map((p) => {
                                    const stock = stockOf(p) - (p.variants.length ? p.variants.reduce((s, v) => s + (inCart[keyOf(p.id, v.id)] ?? 0), 0) : inCart[keyOf(p.id)] ?? 0);
                                    return (
                                        <button
                                            key={p.id}
                                            type="button"
                                            onClick={() => add(p)}
                                            disabled={stock <= 0}
                                            className="group flex flex-col overflow-hidden rounded-xl border border-front-line bg-front-surface text-left transition hover:border-front-accent active:scale-[0.98] disabled:opacity-40"
                                        >
                                            <div className="flex aspect-[4/3] items-center justify-center bg-front-surface-2">
                                                {p.image ? (
                                                    <img src={p.image} alt="" loading="lazy" className="h-full w-full object-cover" />
                                                ) : (
                                                    <ShoppingBag size={26} className="text-front-muted" />
                                                )}
                                            </div>
                                            <div className="flex flex-1 flex-col gap-1 p-2.5">
                                                <span className="line-clamp-2 text-sm leading-snug text-front-ink">{p.name}</span>
                                                <span className="mt-auto flex items-baseline justify-between gap-2">
                                                    <span className="text-sm font-semibold tabular-nums">
                                                        {p.variants.length ? t("from {amount}", { amount: formatMoney(Math.min(...p.variants.map((v) => v.price)), symbol) }) : formatMoney(p.price, symbol)}
                                                    </span>
                                                    <span className={`text-xs ${stock <= 0 ? "text-red-400" : stock <= 5 ? "text-front-accent" : "text-front-muted"}`}>
                                                        {stock <= 0 ? t("Out") : stock}
                                                    </span>
                                                </span>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                            </>
                        )}
                    </div>
                </section>

                {/* Cart */}
                <section className="flex min-h-0 flex-col bg-front-surface/40">
                    {exchange && (
                        <div className="flex shrink-0 items-center gap-3 border-b border-front-accent/30 bg-front-accent/10 px-4 py-2.5 text-sm">
                            <ArrowLeftRight size={16} className="shrink-0 text-front-accent" />
                            <p className="flex-1">
                                {t("Exchange for {number}: {amount} credit from returned items. Add what they're taking.", { number: exchange.sale.sale_number, amount: formatMoney(exchange.credit, symbol) })}
                            </p>
                            <button type="button" onClick={() => setExchange(null)} className="text-xs text-front-muted underline hover:text-front-ink">
                                {t("Cancel")}
                            </button>
                        </div>
                    )}

                    <div className="flex shrink-0 items-center gap-2 border-b border-front-line px-4 py-2.5">
                        <button
                            type="button"
                            onClick={() => setDialog("customer")}
                            className="flex min-w-0 flex-1 items-center gap-2 rounded-lg px-2 py-1.5 text-left hover:bg-front-surface"
                        >
                            <UserRound size={18} className={customer ? "text-front-accent" : "text-front-muted"} />
                            {customer ? (
                                <span className="min-w-0">
                                    <span className="block truncate text-sm font-medium">{customer.name}</span>
                                    <span className="block truncate text-xs text-front-muted">
                                        {customer.phone}
                                        {settings.loyalty_enabled && ` · ${t("{count} pts", { count: customer.points })}`}
                                        {customer.due > 0 && ` · ${t("owes {amount}", { amount: formatMoney(customer.due, symbol) })}`}
                                        {customer.group_discount > 0 && ` · ${t("{group} {percent}% off", { group: customer.group, percent: customer.group_discount })}`}
                                    </span>
                                </span>
                            ) : (
                                <span className="text-sm text-front-muted">{t("Walk-in customer · add (F6)")}</span>
                            )}
                        </button>
                        {customer && (
                            <button type="button" onClick={() => setCustomer(null)} aria-label={t("Remove customer")} className="rounded-full p-1.5 text-front-muted hover:text-front-ink">
                                <X size={15} />
                            </button>
                        )}
                    </div>

                    <div className="min-h-0 flex-1 overflow-y-auto">
                        {cart.length === 0 ? (
                            <div className="flex h-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-front-muted">
                                <ShoppingBag size={28} />
                                <p>{t("Scan or tap a product to start a sale.")}</p>
                            </div>
                        ) : (
                            <ul className="divide-y divide-front-line">
                                {cart.map((line, i) => (
                                    <CartLine
                                        key={line.key}
                                        line={line}
                                        priced={priced.lines[i]}
                                        symbol={symbol}
                                        selected={selected === line.key}
                                        onSelect={() => setSelected(selected === line.key ? null : line.key)}
                                        onQuantity={(q) => setQuantity(line.key, q)}
                                        onDiscount={(d) => setLineDiscount(line.key, d)}
                                    />
                                ))}
                            </ul>
                        )}
                    </div>

                    {/* Totals */}
                    <div className="shrink-0 space-y-3 border-t border-front-line p-4">
                        <div className="space-y-1 text-sm">
                            <TotalRow label={t("Items")} value={formatMoney(priced.gross, symbol)} />
                            <div className="flex items-center justify-between text-front-muted">
                                <label htmlFor="cart-discount">{t("Cart discount")}</label>
                                <input
                                    id="cart-discount"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    inputMode="decimal"
                                    value={cartDiscount}
                                    onChange={(e) => setCartDiscount(e.target.value)}
                                    placeholder="0.00"
                                    className="w-28 rounded-md border border-front-line bg-front-surface px-2 py-1 text-right text-sm text-front-ink tabular-nums outline-none focus:border-front-accent"
                                />
                            </div>
                            {priced.discount > 0 && <TotalRow label={t("All discounts")} value={formatMoney(-priced.discount, symbol)} />}
                            <TotalRow label={settings.tax_inclusive ? t("VAT (included)") : t("VAT")} value={formatMoney(priced.tax, symbol)} />
                        </div>
                        <div className="flex items-baseline justify-between">
                            <span className="text-sm text-front-muted">{t("Total")}</span>
                            <span className="font-display text-3xl font-semibold tabular-nums">{formatMoney(priced.total, symbol)}</span>
                        </div>
                        <div className="grid grid-cols-[auto_auto_1fr] gap-2">
                            <button
                                type="button"
                                onClick={clearCart}
                                disabled={!cart.length && !exchange}
                                aria-label={t("Clear cart")}
                                className="rounded-xl border border-front-line px-3.5 py-3 text-front-muted hover:border-red-400 hover:text-red-400 disabled:opacity-40"
                            >
                                <Trash2 size={18} />
                            </button>
                            <button
                                type="button"
                                onClick={needsConnection(hold)}
                                disabled={!online}
                                className="rounded-xl border border-front-line px-4 py-3 text-sm font-medium hover:border-front-accent disabled:opacity-40"
                            >
                                {t("Hold")} <span className="text-xs text-front-muted">F8</span>
                            </button>
                            <button
                                type="button"
                                onClick={openPayment}
                                disabled={!cart.length}
                                className="rounded-xl bg-front-accent px-4 py-3 text-base font-semibold text-front-accent-ink hover:brightness-105 disabled:opacity-40"
                            >
                                {exchange ? t("Finish exchange") : t("Pay")} <span className="text-xs font-normal opacity-70">F4</span>
                            </button>
                        </div>
                    </div>
                </section>
            </div>

            {/* Dialogs */}
            {variantFor && (
                <VariantDialog
                    product={variantFor}
                    symbol={symbol}
                    inCart={inCart}
                    onPick={(v) => {
                        add(variantFor, v);
                        setVariantFor(null);
                    }}
                    onClose={() => setVariantFor(null)}
                />
            )}
            {dialog === "pay" && (
                <PaymentDialog
                    cartPayload={cartPayload}
                    estimate={priced.total}
                    customer={!online && customer ? { ...customer, points: Math.max(0, customer.points - pointsSpentOffline) } : customer}
                    settings={settings}
                    credit={exchange?.credit ?? 0}
                    offline={!online && !exchange}
                    localQuote={{ total: priced.total, discount_total: priced.discount, group_discount: customer?.group_discount ?? 0 }}
                    onPay={pay}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === "customer" && (
                <CustomerDialog
                    current={customer}
                    storeId={storeId}
                    symbol={symbol}
                    canAdd={can("customers.manage") && online}
                    offline={!online}
                    onSelect={(c) => {
                        setCustomer(c);
                        setDialog(null);
                    }}
                    onUpdated={(c, message) => {
                        setCustomer(c);
                        toast(message);
                        refresh();
                    }}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === "sales" && (
                <SalesDialog
                    recentSales={recentSales}
                    canRefund={can("sales.refund")}
                    symbol={symbol}
                    onRefunded={(message) => {
                        toast(message);
                        setDialog(null);
                        refresh();
                    }}
                    onStartExchange={({ sale, lines, reason, credit }) => {
                        if (exchange) {
                            toast(t("Finish or cancel the current exchange first."), "error");
                            return;
                        }
                        setExchange({ sale, lines, reason, credit });
                        if (sale.customer) setCustomer(sale.customer);
                        setClientRef(newClientRef());
                        setDialog(null);
                        toast(t("Now add the items they're taking, then finish the exchange."));
                    }}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === "held" && <HeldDialog held={held} onResume={resume} onDiscard={discard} onClose={() => setDialog(null)} />}
            {dialog === "cash" && <CashDialog symbol={symbol} expected={summary.expected_cash} onClose={() => setDialog(null)} />}
            {dialog === "close" && (
                <CloseShiftDialog shift={shift} symbol={symbol} cartHasItems={cart.length > 0} offlineWaiting={waitingInShift} onClose={() => setDialog(null)} />
            )}
            {dialog === "offline" && (
                <OfflineQueueDialog
                    sales={queued}
                    online={online}
                    syncing={syncing}
                    symbol={symbol}
                    onSync={sync}
                    onRetry={(s) => {
                        retrySale(s.client_ref);
                        sync();
                    }}
                    onRemove={(s) => {
                        if (window.confirm(t("Remove {number}? It will never be recorded. Only do this if you rang it up again or it didn't happen.", { number: s.local_number }))) {
                            removeSale(s.client_ref);
                        }
                    }}
                    onPrint={(s) => printOfflineReceipt(s, settings)}
                    onClose={() => setDialog(null)}
                />
            )}
            {doneSale && (
                <SaleDoneDialog
                    sale={doneSale}
                    symbol={symbol}
                    onPrintOffline={() => printOfflineReceipt(doneSale.entry, settings)}
                    autoPrint={autoPrint}
                    onAutoPrintChange={(on) => {
                        setAutoPrint(on);
                        window.localStorage.setItem(AUTO_PRINT_KEY, on ? "1" : "0");
                    }}
                    onNext={() => setDoneSale(null)}
                />
            )}

            <Toaster />
        </div>
    );
}

function CartLine({ line, priced, symbol, selected, onSelect, onQuantity, onDiscount }) {
    return (
        <li className={selected ? "bg-front-surface" : ""}>
            <div className="flex items-center gap-3 px-4 py-2.5">
                <button type="button" onClick={onSelect} className="min-w-0 flex-1 text-left">
                    <span className="block truncate text-sm text-front-ink">
                        {line.name}
                        {line.variant && <span className="text-front-muted"> · {line.variant}</span>}
                    </span>
                    <span className="block text-xs text-front-muted tabular-nums">
                        {formatMoney(line.price, symbol)}
                        {priced?.discount > 0 && <span className="text-front-green"> · −{formatMoney(priced.discount, symbol)}</span>}
                    </span>
                </button>
                <div className="flex items-center rounded-lg border border-front-line">
                    <button type="button" onClick={() => onQuantity(line.quantity - 1)} aria-label={t("One less {name}", { name: line.name })} className="p-2 text-front-muted hover:text-front-ink">
                        <Minus size={14} />
                    </button>
                    <input
                        type="number"
                        min="1"
                        value={line.quantity}
                        onChange={(e) => onQuantity(e.target.value)}
                        onFocus={(e) => e.target.select()}
                        aria-label={t("Quantity of {name}", { name: line.name })}
                        className="w-10 bg-transparent text-center text-sm tabular-nums outline-none [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none"
                    />
                    <button type="button" onClick={() => onQuantity(line.quantity + 1)} aria-label={t("One more {name}", { name: line.name })} className="p-2 text-front-muted hover:text-front-ink">
                        <Plus size={14} />
                    </button>
                </div>
                <span className="w-24 text-right text-sm font-medium tabular-nums">{formatMoney(priced?.amount ?? 0, symbol)}</span>
            </div>
            {selected && (
                <div className="flex items-center gap-3 px-4 pb-3 text-xs text-front-muted">
                    <span>{line.sku}</span>
                    <span>{t("{count} in stock", { count: line.stock })}</span>
                    <label className="ml-auto flex items-center gap-2">
                        {t("Line discount")}
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            inputMode="decimal"
                            value={line.discount || ""}
                            onChange={(e) => onDiscount(e.target.value)}
                            placeholder="0.00"
                            className="w-24 rounded-md border border-front-line bg-front-bg px-2 py-1 text-right text-sm text-front-ink tabular-nums outline-none focus:border-front-accent"
                        />
                    </label>
                    <button type="button" onClick={() => onQuantity(0)} className="text-red-400 hover:underline">
                        {t("Remove")}
                    </button>
                </div>
            )}
        </li>
    );
}

function TopButton({ icon: Icon, label, hint, onClick, disabled = false }) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            title={disabled ? t("Needs the internet") : undefined}
            className="flex items-center gap-1.5 rounded-full border border-front-line px-3 py-2 text-sm hover:border-front-accent disabled:opacity-40"
        >
            <Icon size={15} className="text-front-muted" />
            {label}
            {hint && <span className="text-xs text-front-muted">{hint}</span>}
        </button>
    );
}

function Chip({ active, onClick, children }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={`shrink-0 rounded-full border px-3.5 py-1.5 text-sm ${active ? "border-front-accent bg-front-accent text-front-accent-ink" : "border-front-line text-front-muted hover:text-front-ink"}`}
        >
            {children}
        </button>
    );
}

function TotalRow({ label, value }) {
    return (
        <div className="flex justify-between text-front-muted">
            <span>{label}</span>
            <span className="tabular-nums">{value}</span>
        </div>
    );
}
