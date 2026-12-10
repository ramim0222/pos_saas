<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\LoyaltyLedgerEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleRefund;
use App\Models\Shift;
use App\Models\StockLevel;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only code that creates or reverses sales. Prices are always worked out
 * here from the catalogue, never taken from the till, and all arithmetic is
 * done in whole paisa so totals, refunds and drawer counts add up exactly.
 *
 * Line arithmetic (per line, in paisa):
 *   gross      = unit price × quantity
 *   discount   = manual line discount + customer-group discount + share of any cart discount
 *   net        = gross − discount (what the customer pays for the line)
 *   tax        = exclusive: net × rate; inclusive: the tax part already inside net
 *   line_total = revenue excluding tax (exclusive: net; inclusive: net − tax)
 * Sale: subtotal = Σ line_total, tax_total = Σ tax, total = subtotal + tax_total.
 */
class SaleService
{
    /** Ways a customer can pay money in or get money back. */
    public const MONEY_METHODS = ['cash', 'card', 'bkash', 'nagad'];

    /** Tenders the till may send: money, or 'due' to put it on the customer's account. */
    public const TENDER_METHODS = ['cash', 'card', 'bkash', 'nagad', 'due'];

    /**
     * Price a cart without saving anything.
     *
     * An offline sale arrives with $cart['pins']: the unit price and VAT rate
     * of each line and the customer-group discount the till used when it had
     * no connection. Those were charged, so they are used as they are; every
     * difference from today's catalogue is listed in 'issues' for a manager.
     *
     * @param  array{items: array<int, array{product_id: int, variant_id?: ?int, quantity: int, discount?: float|string|null}>, cart_discount?: float|string|null}  $cart
     * @return array{lines: array<int, array>, subtotal: int, discount_total: int, tax_total: int, total: int, group_discount: float}
     */
    public static function price(array $cart, ?Customer $customer, ?StoreSetting $settings = null): array
    {
        $settings ??= StoreSetting::current();
        $items = array_values($cart['items'] ?? []);
        if ($items === []) {
            throw ValidationException::withMessages(['items' => __('The cart is empty.')]);
        }

        $pins = $cart['pins'] ?? null;
        $issues = [];
        $products = Product::with('variants')
            ->when($pins, fn ($q) => $q->withTrashed())
            ->whereIn('id', collect($items)->pluck('product_id'))->get()->keyBy('id');
        $groupPercent = (float) ($customer?->group?->discount_percent ?? 0);
        if ($pins && abs((float) $pins['group_percent'] - $groupPercent) > 0.001) {
            $issues[] = "The customer's group discount was {$pins['group_percent']}% at the till, {$groupPercent}% now.";
            $groupPercent = (float) $pins['group_percent'];
        }

        $lines = [];
        foreach ($items as $i => $item) {
            $product = $products->get((int) $item['product_id']);
            if (! $product || (! $pins && $product->status !== 'active')) {
                throw ValidationException::withMessages(["items.{$i}.product_id" => __('This product is not for sale.')]);
            }
            if ($pins && ($product->trashed() || $product->status !== 'active')) {
                $issues[] = "{$product->name} is no longer for sale, but was sold offline.";
            }

            $variantId = isset($item['variant_id']) && $item['variant_id'] ? (int) $item['variant_id'] : null;
            StockService::requireMatchingVariant($product->id, $variantId, "items.{$i}.variant_id");
            $variant = $variantId ? $product->variants->firstWhere('id', $variantId) : null;

            $quantity = (int) $item['quantity'];
            if ($quantity < 1) {
                throw ValidationException::withMessages(["items.{$i}.quantity" => __('Quantity must be at least 1.')]);
            }

            $unit = self::paisa($variant?->price ?? $product->price);
            $rate = $settings->taxRate($product->tax_class);
            if ($pins) {
                $pin = $pins['lines'][$i] ?? null;
                if (! $pin) {
                    throw ValidationException::withMessages(["items.{$i}" => __('The offline sale is missing the price of a line.')]);
                }
                $charged = self::paisa($pin['unit_price']);
                if ($charged !== $unit) {
                    $issues[] = "{$product->name}".($variant ? " ({$variant->name})" : '').' was sold at '.self::taka($charged).' offline; the price is now '.self::taka($unit).'.';
                }
                if (abs((float) $pin['tax_rate'] - $rate) > 0.001) {
                    $issues[] = "VAT on {$product->name} was {$pin['tax_rate']}% offline, {$rate}% now.";
                }
                $unit = $charged;
                $rate = (float) $pin['tax_rate'];
            }
            $gross = $unit * $quantity;
            $manual = self::paisa($item['discount'] ?? 0);
            if ($manual < 0 || $manual > $gross) {
                throw ValidationException::withMessages(["items.{$i}.discount" => __('A line discount must be between 0 and the line amount.')]);
            }
            $afterManual = $gross - $manual;
            $group = (int) round($afterManual * $groupPercent / 100);

            $lines[] = [
                'product' => $product,
                'variant' => $variant,
                'name' => $product->name.($variant ? " — {$variant->name}" : ''),
                'quantity' => $quantity,
                'unit' => $unit,
                'gross' => $gross,
                'discount' => $manual + $group,
                'base' => $afterManual - $group,
                'rate' => $rate,
            ];
        }

        // A cart discount is shared across lines in proportion to what's left of
        // each, so every line's tax is still worked out on what was really paid.
        $cartDiscount = self::paisa($cart['cart_discount'] ?? 0);
        $base = array_sum(array_column($lines, 'base'));
        if ($cartDiscount < 0 || $cartDiscount > $base) {
            throw ValidationException::withMessages(['cart_discount' => __('The discount can\'t be more than the bill.')]);
        }
        $left = $cartDiscount;
        foreach ($lines as $i => &$line) {
            $share = $i === array_key_last($lines) ? $left : ($base > 0 ? (int) round($cartDiscount * $line['base'] / $base) : 0);
            $share = min($share, $line['base'], $left);
            $left -= $share;
            $line['discount'] += $share;
            $net = $line['base'] - $share;

            $line['tax'] = $settings->tax_inclusive
                ? $net - (int) round($net * 100 / (100 + $line['rate']))
                : (int) round($net * $line['rate'] / 100);
            $line['line_total'] = $settings->tax_inclusive ? $net - $line['tax'] : $net;
            unset($line['base']);
        }
        unset($line);

        $subtotal = array_sum(array_column($lines, 'line_total'));
        $tax = array_sum(array_column($lines, 'tax'));

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_total' => array_sum(array_column($lines, 'discount')),
            'tax_total' => $tax,
            'total' => $subtotal + $tax,
            'group_discount' => $groupPercent,
            'issues' => $issues,
        ];
    }

    /** A priced cart as plain data for the till (amounts in taka). */
    public static function quoteForTill(array $priced): array
    {
        return [
            'lines' => array_map(fn ($l) => [
                'product_id' => $l['product']->id,
                'variant_id' => $l['variant']?->id,
                'name' => $l['name'],
                'quantity' => $l['quantity'],
                'unit_price' => self::taka($l['unit']),
                'discount' => self::taka($l['discount']),
                'tax' => self::taka($l['tax']),
                'amount' => self::taka($l['line_total'] + $l['tax']),
            ], $priced['lines']),
            'subtotal' => self::taka($priced['subtotal']),
            'discount_total' => self::taka($priced['discount_total']),
            'tax_total' => self::taka($priced['tax_total']),
            'total' => self::taka($priced['total']),
            'group_discount' => $priced['group_discount'],
        ];
    }

    /**
     * Ring up a sale: price it, take payment, take the stock, move points and dues.
     * The same client_ref twice returns the first sale, so a double tap is harmless.
     *
     * An offline sale ($data['offline']: sold_at, pins and the total the till
     * charged) is recorded as it happened: at its own time, in its shift even if
     * that has closed since, and even if stock runs below zero (the goods have
     * left). What differed is kept in sync_issues. A total that still doesn't
     * match, or points that are no longer there, refuse it instead.
     *
     * @param  array{client_ref?: ?string, customer_id?: ?int, items: array, cart_discount?: mixed, payments?: array<int, array{method: string, amount: mixed}>, redeem_points?: ?int, notes?: ?string}  $data
     * @param  int  $credit  Paisa already paid by returned goods (an exchange); internal only.
     */
    public static function checkout(array $data, User $cashier, Shift $shift, int $credit = 0): Sale
    {
        $offline = $data['offline'] ?? null;
        if (! $offline && ! $shift->isOpen()) {
            throw ValidationException::withMessages(['shift' => __('Open a shift before selling.')]);
        }

        return DB::transaction(function () use ($data, $cashier, $shift, $credit, $offline) {
            $branch = Branch::findOrFail($shift->branch_id);
            // One checkout at a time per store: keeps sale numbers in sequence and
            // makes the client_ref check below safe against a double submit.
            $counter = DB::table('stores')->where('id', $branch->store_id)->lockForUpdate()->value('sale_counter');

            $ref = $data['client_ref'] ?? null;
            if ($ref && ($existing = Sale::where('client_ref', $ref)->first())) {
                return $existing;
            }

            $customer = ! empty($data['customer_id'])
                ? Customer::with('group')->whereKey($data['customer_id'])->lockForUpdate()->firstOrFail()
                : null;
            $settings = StoreSetting::current();
            $priced = self::price($offline ? $data + ['pins' => $offline['pins']] : $data, $customer, $settings);
            $total = $priced['total'];
            $issues = $priced['issues'];

            if ($offline) {
                if (self::paisa($offline['total']) !== $total) {
                    throw ValidationException::withMessages(['total' => __('The till showed :shown but this sale works out at :total. Check it and ring it up again.', ['shown' => self::taka(self::paisa($offline['total'])), 'total' => self::taka($total)])]);
                }
                if (! $shift->isOpen()) {
                    $issues[] = 'Arrived after its shift was closed, so it is not in that shift\'s cash count.';
                }
            }

            [$tenders, $pointsUsed, $pointsValue, $change, $cashGiven] = self::takePayment($data, $customer, $settings, $total, $credit, $offline ? $offline['pins'] : null, $issues);

            $number = $counter + 1;
            DB::table('stores')->where('id', $branch->store_id)->update(['sale_counter' => $number]);

            $due = $tenders['due'] ?? 0;
            $sale = Sale::create([
                'sale_number' => 'INV-'.$number,
                'client_ref' => $ref,
                'branch_id' => $branch->id,
                'cashier_id' => $cashier->id,
                'shift_id' => $shift->id,
                'customer_id' => $customer?->id,
                'subtotal' => self::taka($priced['subtotal']),
                'discount_total' => self::taka($priced['discount_total']),
                'tax_total' => self::taka($priced['tax_total']),
                'total' => self::taka($total),
                'amount_tendered' => $cashGiven > 0 ? self::taka($cashGiven) : null,
                'change_due' => self::taka($change),
                'due_amount' => self::taka($due),
                'points_redeemed' => $pointsUsed,
                'points_value' => self::taka($pointsValue),
                'status' => 'completed',
                'notes' => $data['notes'] ?? null,
                'sold_at' => $offline['sold_at'] ?? now(),
                'offline' => (bool) $offline,
                'synced_at' => $offline ? now() : null,
            ]);

            foreach ($priced['lines'] as $i => $line) {
                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $line['product']->id,
                    'variant_id' => $line['variant']?->id,
                    'quantity' => $line['quantity'],
                    'unit_price' => self::taka($line['unit']),
                    'unit_cost' => StockService::averageCost($line['product'], $line['variant']),
                    'discount' => self::taka($line['discount']),
                    'tax' => self::taka($line['tax']),
                    'tax_rate' => $line['rate'],
                    'line_total' => self::taka($line['line_total']),
                ]);

                StockService::change($line['product']->id, $line['variant']?->id, $branch->id, -$line['quantity'], 'sale', [
                    'notes' => "Sold on {$sale->sale_number}".($offline ? ' (offline)' : ''),
                    'user_id' => $cashier->id,
                    'error_key' => "items.{$i}.quantity",
                    'allow_negative' => (bool) $offline,
                ]);
                if ($offline) {
                    $left = (int) StockLevel::where('product_id', $line['product']->id)->where('branch_id', $branch->id)
                        ->where('variant_key', $line['variant']?->id ?? 0)->value('quantity');
                    if ($left < 0) {
                        $issues[] = "{$line['name']}: stock is now {$left} at {$branch->name}. More was sold offline than the system had; count it.";
                    }
                }
            }

            foreach ($tenders as $method => $amount) {
                if ($amount > 0) {
                    SalePayment::create(['sale_id' => $sale->id, 'method' => $method, 'amount' => self::taka($amount)]);
                }
            }

            if ($customer) {
                if ($pointsUsed > 0) {
                    self::movePoints($customer, $sale, 'redeemed', -$pointsUsed, "Redeemed on {$sale->sale_number}", $cashier);
                }

                // Points are earned on what was paid in money, not on points or credit.
                $earned = self::pointsFor($total - $pointsValue - $due - ($tenders['exchange'] ?? 0), $settings);
                if ($earned > 0) {
                    self::movePoints($customer, $sale, 'earned', $earned, "Earned on {$sale->sale_number}", $cashier);
                    $sale->update(['points_earned' => $earned]);
                }

                if ($due > 0) {
                    $customer->update(['due_balance' => self::taka(self::paisa($customer->due_balance) + $due)]);
                }
            }

            if ($issues) {
                $sale->forceFill(['sync_issues' => array_values(array_unique($issues))])->save();
            }

            return $sale->fresh(['items', 'payments']);
        });
    }

    /**
     * Check the tenders against the total. Card, mobile, credit and points
     * can't exceed the bill; only cash can, and the excess is change.
     *
     * @return array{0: array<string, int>, 1: int, 2: int, 3: int, 4: int} tenders by method (cash as kept), points used, their value, change, cash handed over
     */
    private static function takePayment(array $data, ?Customer $customer, StoreSetting $settings, int $total, int $credit, ?array $pins = null, array &$issues = []): array
    {
        $tenders = [];
        foreach ($data['payments'] ?? [] as $i => $payment) {
            $method = $payment['method'] ?? null;
            $amount = self::paisa($payment['amount'] ?? 0);
            if (! in_array($method, self::TENDER_METHODS, true)) {
                throw ValidationException::withMessages(["payments.{$i}.method" => __('Unknown payment method.')]);
            }
            if ($amount <= 0) {
                throw ValidationException::withMessages(["payments.{$i}.amount" => __('Each payment must be more than zero.')]);
            }
            $tenders[$method] = ($tenders[$method] ?? 0) + $amount;
        }

        if (($tenders['due'] ?? 0) > 0 && ! $customer) {
            throw ValidationException::withMessages(['payments' => __('Pick a customer to put this on their account.')]);
        }

        $pointsUsed = (int) ($data['redeem_points'] ?? 0);
        $pointsValue = 0;
        if ($pointsUsed > 0 && $pins !== null && $customer) {
            // Sold offline against the balance the till last saw. The customer already
            // had the discount, so the sale is kept; what changed meanwhile is flagged.
            $pointValue = isset($pins['point_value']) ? (float) $pins['point_value'] : (float) $settings->loyalty_point_value;
            if (! $settings->loyalty_enabled) {
                $issues[] = "Loyalty is off now, but {$pointsUsed} points were used offline.";
            }
            if (abs($pointValue - (float) $settings->loyalty_point_value) > 0.00001) {
                $issues[] = 'A point was worth '.self::taka(self::paisa($pointValue)).' offline, '.self::taka(self::paisa($settings->loyalty_point_value)).' now.';
            }
            if ($pointsUsed > $customer->loyalty_points) {
                $short = $pointsUsed - $customer->loyalty_points;
                $issues[] = "{$customer->name} used {$pointsUsed} points offline but had {$customer->loyalty_points} when the sale arrived: {$short} points short, so their balance went below zero.";
            }
            $pointsValue = (int) round($pointsUsed * self::paisa($pointValue));
        } elseif ($pointsUsed > 0) {
            if (! $customer || ! $settings->loyalty_enabled) {
                throw ValidationException::withMessages(['redeem_points' => __('Points can only be used by a customer with loyalty on.')]);
            }
            if ($pointsUsed > $customer->loyalty_points) {
                throw ValidationException::withMessages(['redeem_points' => __(':name has only :points points.', ['name' => $customer->name, 'points' => $customer->loyalty_points])]);
            }
            $pointsValue = (int) round($pointsUsed * self::paisa($settings->loyalty_point_value));
        }

        $cashGiven = $tenders['cash'] ?? 0;
        $exact = $credit + $pointsValue + array_sum($tenders) - $cashGiven;
        if ($exact > $total) {
            throw ValidationException::withMessages(['payments' => __('Card, mobile, credit and points can\'t add up to more than the bill. Only cash gets change.')]);
        }

        $paid = $exact + $cashGiven;
        if ($paid < $total) {
            throw ValidationException::withMessages(['payments' => __(':amount still to pay.', ['amount' => self::taka($total - $paid)])]);
        }

        $change = $paid - $total;
        if ($cashGiven > 0) {
            $tenders['cash'] = $cashGiven - $change;
        }
        if ($pointsValue > 0) {
            $tenders['points'] = $pointsValue;
        }
        if ($credit > 0) {
            $tenders['exchange'] = $credit;
        }

        return [$tenders, $pointsUsed, $pointsValue, $change, $cashGiven];
    }

    /**
     * Give back some or all of a sale. Money returns the way it came in: points
     * go back as points, an unpaid (due) part comes off the customer's account,
     * and the rest is paid out by $method. Points earned on the returned part are
     * taken back.
     *
     * @param  array<int, array{sale_item_id: int, quantity: int}>  $lines
     * @param  int|null  $exchangeCap  For an exchange: paisa that become credit on the new sale instead of being paid out.
     */
    public static function refund(Sale $sale, array $lines, string $method, string $reason, User $user, ?Shift $shift, bool $restock = true, string $type = 'refund', ?int $exchangeCap = null): SaleRefund
    {
        if (! in_array($method, self::MONEY_METHODS, true)) {
            throw ValidationException::withMessages(['method' => __('Pick how the money goes back.')]);
        }

        return DB::transaction(function () use ($sale, $lines, $method, $reason, $user, $shift, $restock, $type, $exchangeCap) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->with(['items', 'refunds', 'payments'])->firstOrFail();
            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages(['status' => __(':number is already :status.', ['number' => $sale->sale_number, 'status' => __($sale->status)])]);
            }
            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => __('Pick at least one item to return.')]);
            }

            // Work out what each returned line is worth.
            $taken = [];
            $amount = 0;
            foreach (array_values($lines) as $i => $line) {
                $item = $sale->items->firstWhere('id', (int) $line['sale_item_id']);
                $quantity = (int) $line['quantity'];
                if (! $item) {
                    throw ValidationException::withMessages(["lines.{$i}.sale_item_id" => __('That item is not on this sale.')]);
                }
                if (isset($taken[$item->id])) {
                    throw ValidationException::withMessages(["lines.{$i}.sale_item_id" => __('Each item can only be listed once.')]);
                }
                if ($quantity < 1 || $quantity > $item->refundableQuantity()) {
                    throw ValidationException::withMessages(["lines.{$i}.quantity" => __('Only :count of this item can be returned.', ['count' => $item->refundableQuantity()])]);
                }

                $remaining = self::paisa($item->gross()) - self::paisa($item->refunded_amount);
                $value = $quantity === $item->refundableQuantity()
                    ? $remaining
                    : min($remaining, (int) round(self::paisa($item->gross()) * $quantity / $item->quantity));

                $taken[$item->id] = ['item' => $item, 'quantity' => $quantity, 'amount' => $value];
                $amount += $value;
            }

            [
                'outstanding' => $outstanding, 'points_value_left' => $pointsValueLeft, 'points_left' => $pointsLeft,
                'due_left' => $dueLeft, 'earned_left' => $earnedLeft,
            ] = self::refundBasis($sale);
            $final = $amount >= $outstanding;
            $share = fn (int $left) => $final ? $left : ($outstanding > 0 ? (int) round($left * $amount / $outstanding) : 0);

            $customer = $sale->customer_id ? Customer::whereKey($sale->customer_id)->lockForUpdate()->first() : null;

            $pointsBack = min($share($pointsValueLeft), $amount);
            $pointsCount = $final ? $pointsLeft : ($pointsValueLeft > 0 ? (int) round($pointsLeft * $pointsBack / $pointsValueLeft) : 0);
            // If they've since paid off what they owed, the rest comes back as money.
            $dueBack = min($share($dueLeft), $amount - $pointsBack, $customer ? max(0, self::paisa($customer->due_balance)) : 0);
            $money = $amount - $pointsBack - $dueBack;

            $payments = [];
            if ($pointsBack > 0) {
                $payments[] = ['method' => 'points', 'amount' => self::taka($pointsBack)];
            }
            if ($dueBack > 0) {
                $payments[] = ['method' => 'due', 'amount' => self::taka($dueBack)];
            }
            if ($money > 0) {
                if ($type === 'void') {
                    // A void hands back exactly what was paid, by the same methods.
                    foreach (self::MONEY_METHODS as $paidBy) {
                        $paid = min($money, self::paisa($sale->payments->where('method', $paidBy)->sum('amount')));
                        if ($paid > 0) {
                            $payments[] = ['method' => $paidBy, 'amount' => self::taka($paid)];
                            $money -= $paid;
                        }
                    }
                    $method = 'cash';
                }
                if ($exchangeCap !== null && $money > 0) {
                    $credit = min($money, $exchangeCap);
                    if ($credit > 0) {
                        $payments[] = ['method' => 'exchange', 'amount' => self::taka($credit)];
                        $money -= $credit;
                    }
                }
                if ($money > 0) {
                    $payments[] = ['method' => $method, 'amount' => self::taka($money)];
                }
            }

            $refund = SaleRefund::create([
                'sale_id' => $sale->id,
                'shift_id' => $shift?->isOpen() ? $shift->id : null,
                'user_id' => $user->id,
                'type' => $type,
                'reason' => $reason,
                'amount' => self::taka($amount),
                'payments' => $payments,
                'points_returned' => $pointsCount,
                'due_reduced' => self::taka($dueBack),
                'restocked' => $restock,
            ]);

            foreach ($taken as $entry) {
                $item = $entry['item'];
                $refund->items()->create(['sale_item_id' => $item->id, 'quantity' => $entry['quantity'], 'amount' => self::taka($entry['amount'])]);
                $item->update([
                    'refunded_quantity' => $item->refunded_quantity + $entry['quantity'],
                    'refunded_amount' => self::taka(self::paisa($item->refunded_amount) + $entry['amount']),
                ]);

                if ($restock) {
                    StockService::change($item->product_id, $item->variant_id, $sale->branch_id, $entry['quantity'], $type === 'void' ? 'sale_void' : 'sale_refund', [
                        'reason' => $reason,
                        'notes' => ucfirst($type)." on {$sale->sale_number}",
                        'user_id' => $user->id,
                    ]);
                }
            }

            if ($customer) {
                if ($pointsCount > 0) {
                    self::movePoints($customer, $sale, 'adjusted', $pointsCount, "Points returned: {$type} on {$sale->sale_number}", $user);
                }
                // Take back points earned on what was returned, as far as they still have them.
                $reverse = min($share($earnedLeft), $customer->loyalty_points);
                if ($reverse > 0) {
                    self::movePoints($customer, $sale, 'adjusted', -$reverse, "Points earned on {$sale->sale_number} taken back ({$type})", $user);
                    $refund->update(['points_reversed' => $reverse]);
                }
                if ($dueBack > 0) {
                    $customer->update(['due_balance' => self::taka(self::paisa($customer->due_balance) - $dueBack)]);
                }
            }

            $refundedTotal = self::paisa($sale->refunded_total) + $amount;
            $changes = ['refunded_total' => self::taka($refundedTotal)];
            if ($final) {
                $changes += $type === 'void'
                    ? ['status' => 'voided', 'void_reason' => $reason, 'voided_at' => now()]
                    : ['status' => 'refunded', 'refund_reason' => $reason, 'refunded_at' => now()];
            }
            $sale->update($changes);

            return $refund;
        });
    }

    /**
     * What is still refundable on a sale (paisa, and points), net of earlier
     * refunds. A refund of part of the outstanding amount takes the same share
     * of each of these; the till uses it to show what will come back how.
     *
     * @return array{outstanding: int, points_value_left: int, points_left: int, due_left: int, earned_left: int}
     */
    public static function refundBasis(Sale $sale): array
    {
        $refunds = $sale->relationLoaded('refunds') ? $sale->refunds : $sale->refunds()->get();

        return [
            'outstanding' => self::paisa($sale->total) - self::paisa($sale->refunded_total),
            'points_value_left' => self::paisa($sale->points_value) - $refunds->sum(fn ($r) => self::paisa($r->paidBy('points'))),
            'points_left' => $sale->points_redeemed - (int) $refunds->sum('points_returned'),
            'due_left' => self::paisa($sale->due_amount) - $refunds->sum(fn ($r) => self::paisa($r->paidBy('due'))),
            'earned_left' => $sale->points_earned - (int) $refunds->sum('points_reversed'),
        ];
    }

    /** Cancel a sale outright: everything back on the shelf and every payment handed back. */
    public static function void(Sale $sale, string $reason, User $user, ?Shift $shift): SaleRefund
    {
        if ((float) $sale->refunded_total > 0) {
            throw ValidationException::withMessages(['status' => __(':number is already partly refunded. Refund the rest instead.', ['number' => $sale->sale_number])]);
        }

        $lines = $sale->items()->get()->map(fn (SaleItem $item) => ['sale_item_id' => $item->id, 'quantity' => $item->quantity])->all();

        return self::refund($sale, $lines, 'cash', $reason, $user, $shift, true, 'void');
    }

    /**
     * Swap goods: return lines from an earlier sale and ring up a new cart in one
     * go. The returned value pays for the new cart first; if it's worth more, the
     * rest is paid out in cash.
     *
     * @return array{0: SaleRefund, 1: Sale}
     */
    public static function exchange(Sale $original, array $returnLines, array $newCart, string $reason, User $user, Shift $shift): array
    {
        return DB::transaction(function () use ($original, $returnLines, $newCart, $reason, $user, $shift) {
            // Take the store lock first, as checkout does, so the two can't deadlock.
            DB::table('stores')->where('id', $original->store_id)->lockForUpdate()->value('id');

            $newCart['customer_id'] ??= $original->customer_id;
            $customer = ! empty($newCart['customer_id']) ? Customer::with('group')->find($newCart['customer_id']) : null;
            $newTotal = self::price($newCart, $customer)['total'];

            $refund = self::refund($original, $returnLines, 'cash', $reason, $user, $shift, true, 'exchange', $newTotal);
            $credit = self::paisa($refund->paidBy('exchange'));

            $sale = self::checkout($newCart, $user, $shift, $credit);

            return [$refund, $sale];
        });
    }

    /** A customer pays off some of what they owe. */
    public static function collectDue(Customer $customer, float $amount, string $method, User $user, ?Shift $shift, ?string $notes = null): CustomerPayment
    {
        if (! in_array($method, self::MONEY_METHODS, true)) {
            throw ValidationException::withMessages(['method' => __('Pick how they paid.')]);
        }

        return DB::transaction(function () use ($customer, $amount, $method, $user, $shift, $notes) {
            $customer = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $paying = self::paisa($amount);
            $owed = self::paisa($customer->due_balance);

            if ($paying <= 0) {
                throw ValidationException::withMessages(['amount' => __('Enter an amount.')]);
            }
            if ($paying > $owed) {
                throw ValidationException::withMessages(['amount' => __(':name owes only :amount.', ['name' => $customer->name, 'amount' => self::taka($owed)])]);
            }

            $customer->update(['due_balance' => self::taka($owed - $paying)]);

            return CustomerPayment::create([
                'customer_id' => $customer->id,
                'branch_id' => $shift?->branch_id,
                'shift_id' => $shift?->isOpen() ? $shift->id : null,
                'user_id' => $user->id,
                'amount' => self::taka($paying),
                'method' => $method,
                'notes' => $notes,
            ]);
        });
    }

    /** Points earned on an amount (paisa) under the store's loyalty settings. */
    public static function pointsFor(int $amount, StoreSetting $settings): int
    {
        $per = self::paisa($settings->loyalty_spend_per_point);
        if (! $settings->loyalty_enabled || $per <= 0 || $amount <= 0) {
            return 0;
        }

        return intdiv($amount, $per);
    }

    /** Change a customer's points and write the matching ledger line, so the two never drift (B35). */
    private static function movePoints(Customer $customer, Sale $sale, string $type, int $points, string $reason, User $user): void
    {
        $customer->update(['loyalty_points' => $customer->loyalty_points + $points]);
        LoyaltyLedgerEntry::create([
            'customer_id' => $customer->id,
            'sale_id' => $sale->id,
            'type' => $type,
            'points' => $points,
            'reason' => $reason,
            'created_by' => $user->id,
        ]);
    }

    public static function paisa(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function taka(int $paisa): float
    {
        return round($paisa / 100, 2);
    }
}
