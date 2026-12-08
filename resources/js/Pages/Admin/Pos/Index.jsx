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
import { formatMoney, priceCart } from "@/lib/money";
import useCan from "@/lib/useCan";

const AUTO_PRINT_KEY = "pos.autoPrint";
// flash is reloaded too, so an old status message isn't shown again as a toast.
const LIVE_PROPS = ["shift", "catalog", "heldCarts", "recentSales", "flash"];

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

export default function PosIndex({ branches, shift, catalog, categories, heldCarts, recentSales, settings }) {
    const can = useCan();
    const { auth } = usePage().props;
    const symbol = settings.currency_symbol;
    const adminHref = can("dashboard.view") ? route("admin.dashboard") : can("sales.view") ? route("admin.sales.index") : null;

    if (!shift) {
        return (
            <>
                <Head title="Open shift" />
                <OpenShift branches={branches} adminHref={adminHref} />
                <Toaster />
            </>
        );
    }

    return <Till {...{ shift, catalog, categories, heldCarts, recentSales, settings, symbol, can, adminHref, userName: auth?.user?.name }} />;
}

function Till({ shift, catalog, categories, heldCarts, recentSales, settings, symbol, can, adminHref, userName }) {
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

    const refresh = () => router.reload({ only: LIVE_PROPS });

    /* ---------- Catalogue ---------- */

    const inCart = useMemo(() => Object.fromEntries(cart.map((l) => [l.key, l.quantity])), [cart]);

    const visible = useMemo(() => {
        const term = query.trim().toLowerCase();
        return catalog.filter((p) => {
            if (category && p.category_id !== category) return false;
            if (!term) return true;
            return (
                p.name.toLowerCase().includes(term) ||
                p.sku?.toLowerCase().includes(term) ||
                p.barcode?.toLowerCase().includes(term) ||
                p.variants.some((v) => v.sku?.toLowerCase().includes(term) || v.name.toLowerCase().includes(term))
            );
        });
    }, [catalog, query, category]);

    const stockOf = (product) => (product.variants.length ? product.variants.reduce((s, v) => s + v.stock, 0) : product.stock);

    const add = useCallback(
        (product, variant = null) => {
            if (product.variants.length && !variant) {
                setVariantFor(product);
                return;
            }
            const line = lineFor(product, variant);
            const have = inCart[line.key] ?? 0;
            if (have + 1 > line.stock) {
                toast(line.stock > 0 ? `Only ${line.stock} of ${line.name} in stock.` : `${line.name} is out of stock.`, "error");
                return;
            }
            setCart((list) =>
                have ? list.map((l) => (l.key === line.key ? { ...l, quantity: l.quantity + 1 } : l)) : [...list, line],
            );
            setSelected(line.key);
        },
        [inCart],
    );

    /** Enter in the search box: an exact barcode/SKU match goes straight in the cart (scanner input). */
    const onSearchEnter = () => {
        const term = query.trim().toLowerCase();
        if (!term) return;
        for (const p of catalog) {
            if (p.barcode?.toLowerCase() === term || (p.sku?.toLowerCase() === term && !p.variants.length)) {
                add(p);
                setQuery("");
                return;
            }
            const v = p.variants.find((v) => v.sku?.toLowerCase() === term);
            if (v) {
                add(p, v);
                setQuery("");
                return;
            }
        }
        if (visible.length === 1) {
            add(visible[0]);
            setQuery("");
            return;
        }
        toast(visible.length ? "Several products match. Tap the one you want." : `Nothing matches "${query.trim()}".`, "error");
    };

    /* ---------- Cart ---------- */

    const setQuantity = (key, quantity) => {
        setCart((list) =>
            list.flatMap((l) => {
                if (l.key !== key) return [l];
                const q = Math.floor(Number(quantity) || 0);
                if (q <= 0) return [];
                if (q > l.stock) {
                    toast(`Only ${l.stock} of ${l.name} in stock.`, "error");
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

    const pay = async ({ payments, redeem_points }) => {
        const { data } = exchange
            ? await axios.post(route("admin.pos.sales.exchange", exchange.sale.id), {
                  ...cartPayload,
                  client_ref: clientRef,
                  payments,
                  lines: exchange.lines,
                  reason: exchange.reason,
              })
            : await axios.post(route("admin.pos.checkout"), { ...cartPayload, client_ref: clientRef, payments, redeem_points });

        // Returned goods worth more than the new cart: the rest is paid out in cash.
        const cashBack = (data.refund?.payments ?? []).filter((p) => p.method === "cash").reduce((s, p) => s + Number(p.amount), 0);
        if (cashBack > 0) toast(`Also give back ${formatMoney(cashBack, symbol)} in cash for the returned items.`);

        clearCart();
        setDialog(null);
        setDoneSale(data.sale);
        if (autoPrint) window.open(`${data.sale.receipt_url}?print=1`, "_blank");
        refresh();
    };

    const openPayment = () => {
        if (!cart.length) {
            toast("The cart is empty.", "error");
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
            toast("Finish or cancel the exchange first.", "error");
            return;
        }
        try {
            const { data } = await axios.post(route("admin.pos.held.store"), { ...cartPayload, label: customer?.name ?? null });
            setHeld(data.held);
            clearCart();
            toast("Cart held. Resume it from Held.");
        } catch (e) {
            toast(errorMessage(e), "error");
        }
    };

    const resume = async (h) => {
        if (cart.length) {
            toast("Hold or clear the current cart first.", "error");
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
            if (missing) toast(`${missing} item${missing === 1 ? " is" : "s are"} no longer on sale and were left out.`, "error");
        } catch (e) {
            toast(errorMessage(e), "error");
        }
    };

    const discard = async (h) => {
        if (!window.confirm("Discard this held cart?")) return;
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
            F6: () => setDialog("customer"),
            F8: hold,
            F9: () => setDialog("sales"),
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
            <Head title="Till" />

            {/* Top bar */}
            <header className="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 border-b border-front-line px-4 py-2.5">
                <div className="mr-auto min-w-0">
                    <p className="truncate font-display text-base font-medium">{settings.store_name || "Till"}</p>
                    <p className="truncate text-xs text-front-muted">
                        {shift.branch} · {userName} · since {shift.opened_at} · drawer {formatMoney(summary.expected_cash, symbol)}
                    </p>
                </div>
                <nav className="flex flex-wrap items-center gap-1.5">
                    <TopButton icon={Banknote} label="Cash in/out" onClick={() => setDialog("cash")} />
                    <TopButton icon={PauseCircle} label={`Held${held.length ? ` (${held.length})` : ""}`} onClick={() => setDialog("held")} />
                    <TopButton icon={Receipt} label="Sales & returns" hint="F9" onClick={() => setDialog("sales")} />
                    <TopButton icon={Power} label="Close shift" onClick={() => setDialog("close")} />
                    {adminHref && (
                        <Link href={adminHref} className="flex items-center gap-1.5 rounded-full px-3 py-2 text-sm text-front-muted hover:bg-front-surface hover:text-front-ink">
                            <LayoutGrid size={15} /> Admin
                        </Link>
                    )}
                    <Link
                        href={route("logout")}
                        method="post"
                        as="button"
                        aria-label="Log out"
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
                                placeholder="Scan a barcode or search by name or SKU (F2)"
                                aria-label="Search products"
                                className="w-full rounded-xl border border-front-line bg-front-surface py-3 pr-10 pl-11 text-base text-front-ink outline-none placeholder:text-front-muted focus:border-front-accent"
                            />
                            <ScanBarcode size={18} className="pointer-events-none absolute top-1/2 right-3.5 -translate-y-1/2 text-front-muted" />
                        </div>
                        {categories.length > 0 && (
                            <div className="flex gap-2 overflow-x-auto pb-1">
                                <Chip active={category === null} onClick={() => setCategory(null)}>
                                    All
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
                        {visible.length === 0 ? (
                            <p className="py-16 text-center text-sm text-front-muted">{catalog.length ? "No products match." : "No active products yet."}</p>
                        ) : (
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-5">
                                {visible.map((p) => {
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
                                                        {p.variants.length ? `from ${formatMoney(Math.min(...p.variants.map((v) => v.price)), symbol)}` : formatMoney(p.price, symbol)}
                                                    </span>
                                                    <span className={`text-xs ${stock <= 0 ? "text-red-400" : stock <= 5 ? "text-front-accent" : "text-front-muted"}`}>
                                                        {stock <= 0 ? "Out" : stock}
                                                    </span>
                                                </span>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </section>

                {/* Cart */}
                <section className="flex min-h-0 flex-col bg-front-surface/40">
                    {exchange && (
                        <div className="flex shrink-0 items-center gap-3 border-b border-front-accent/30 bg-front-accent/10 px-4 py-2.5 text-sm">
                            <ArrowLeftRight size={16} className="shrink-0 text-front-accent" />
                            <p className="flex-1">
                                Exchange for <span className="font-medium">{exchange.sale.sale_number}</span>: {formatMoney(exchange.credit, symbol)} credit from returned items. Add what they're taking.
                            </p>
                            <button type="button" onClick={() => setExchange(null)} className="text-xs text-front-muted underline hover:text-front-ink">
                                Cancel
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
                                        {settings.loyalty_enabled && ` · ${customer.points} pts`}
                                        {customer.due > 0 && ` · owes ${formatMoney(customer.due, symbol)}`}
                                        {customer.group_discount > 0 && ` · ${customer.group} ${customer.group_discount}% off`}
                                    </span>
                                </span>
                            ) : (
                                <span className="text-sm text-front-muted">Walk-in customer · add (F6)</span>
                            )}
                        </button>
                        {customer && (
                            <button type="button" onClick={() => setCustomer(null)} aria-label="Remove customer" className="rounded-full p-1.5 text-front-muted hover:text-front-ink">
                                <X size={15} />
                            </button>
                        )}
                    </div>

                    <div className="min-h-0 flex-1 overflow-y-auto">
                        {cart.length === 0 ? (
                            <div className="flex h-full flex-col items-center justify-center gap-2 p-6 text-center text-sm text-front-muted">
                                <ShoppingBag size={28} />
                                <p>Scan or tap a product to start a sale.</p>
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
                            <TotalRow label="Items" value={formatMoney(priced.gross, symbol)} />
                            <div className="flex items-center justify-between text-front-muted">
                                <label htmlFor="cart-discount">Cart discount</label>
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
                            {priced.discount > 0 && <TotalRow label="All discounts" value={formatMoney(-priced.discount, symbol)} />}
                            <TotalRow label={settings.tax_inclusive ? "VAT (included)" : "VAT"} value={formatMoney(priced.tax, symbol)} />
                        </div>
                        <div className="flex items-baseline justify-between">
                            <span className="text-sm text-front-muted">Total</span>
                            <span className="font-display text-3xl font-semibold tabular-nums">{formatMoney(priced.total, symbol)}</span>
                        </div>
                        <div className="grid grid-cols-[auto_auto_1fr] gap-2">
                            <button
                                type="button"
                                onClick={clearCart}
                                disabled={!cart.length && !exchange}
                                aria-label="Clear cart"
                                className="rounded-xl border border-front-line px-3.5 py-3 text-front-muted hover:border-red-400 hover:text-red-400 disabled:opacity-40"
                            >
                                <Trash2 size={18} />
                            </button>
                            <button
                                type="button"
                                onClick={hold}
                                className="rounded-xl border border-front-line px-4 py-3 text-sm font-medium hover:border-front-accent"
                            >
                                Hold <span className="text-xs text-front-muted">F8</span>
                            </button>
                            <button
                                type="button"
                                onClick={openPayment}
                                disabled={!cart.length}
                                className="rounded-xl bg-front-accent px-4 py-3 text-base font-semibold text-front-accent-ink hover:brightness-105 disabled:opacity-40"
                            >
                                {exchange ? "Finish exchange" : "Pay"} <span className="text-xs font-normal opacity-70">F4</span>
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
                    customer={customer}
                    settings={settings}
                    credit={exchange?.credit ?? 0}
                    onPay={pay}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === "customer" && (
                <CustomerDialog
                    current={customer}
                    symbol={symbol}
                    canAdd={can("customers.manage")}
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
                            toast("Finish or cancel the current exchange first.", "error");
                            return;
                        }
                        setExchange({ sale, lines, reason, credit });
                        if (sale.customer) setCustomer(sale.customer);
                        setClientRef(newClientRef());
                        setDialog(null);
                        toast("Now add the items they're taking, then finish the exchange.");
                    }}
                    onClose={() => setDialog(null)}
                />
            )}
            {dialog === "held" && <HeldDialog held={held} onResume={resume} onDiscard={discard} onClose={() => setDialog(null)} />}
            {dialog === "cash" && <CashDialog symbol={symbol} expected={summary.expected_cash} onClose={() => setDialog(null)} />}
            {dialog === "close" && <CloseShiftDialog shift={shift} symbol={symbol} cartHasItems={cart.length > 0} onClose={() => setDialog(null)} />}
            {doneSale && (
                <SaleDoneDialog
                    sale={doneSale}
                    symbol={symbol}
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
                    <button type="button" onClick={() => onQuantity(line.quantity - 1)} aria-label={`One less ${line.name}`} className="p-2 text-front-muted hover:text-front-ink">
                        <Minus size={14} />
                    </button>
                    <input
                        type="number"
                        min="1"
                        value={line.quantity}
                        onChange={(e) => onQuantity(e.target.value)}
                        onFocus={(e) => e.target.select()}
                        aria-label={`Quantity of ${line.name}`}
                        className="w-10 bg-transparent text-center text-sm tabular-nums outline-none [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none"
                    />
                    <button type="button" onClick={() => onQuantity(line.quantity + 1)} aria-label={`One more ${line.name}`} className="p-2 text-front-muted hover:text-front-ink">
                        <Plus size={14} />
                    </button>
                </div>
                <span className="w-24 text-right text-sm font-medium tabular-nums">{formatMoney(priced?.amount ?? 0, symbol)}</span>
            </div>
            {selected && (
                <div className="flex items-center gap-3 px-4 pb-3 text-xs text-front-muted">
                    <span>{line.sku}</span>
                    <span>{line.stock} in stock</span>
                    <label className="ml-auto flex items-center gap-2">
                        Line discount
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
                        Remove
                    </button>
                </div>
            )}
        </li>
    );
}

function TopButton({ icon: Icon, label, hint, onClick }) {
    return (
        <button type="button" onClick={onClick} className="flex items-center gap-1.5 rounded-full border border-front-line px-3 py-2 text-sm hover:border-front-accent">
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
