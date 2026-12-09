<?php

/*
 * Phase 3: the sales engine and the till. Pricing, payment, loyalty, dues,
 * refunds, exchanges and shifts, and a day at the till from open to close.
 */

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\LoyaltyLedgerEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Support\StockAudit;
use Illuminate\Validation\ValidationException;

/**
 * A signed-in owner with one branch, store settings, two stocked products
 * (rice at 5% VAT, soap at 0%), an open shift with a 1000 float and a customer.
 */
function till(array $settings = []): object
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    StoreSetting::create($settings + [
        'store_name' => 'Corner Shop',
        'tax_inclusive' => false,
        'tax_classes' => StoreSetting::DEFAULT_TAX_CLASSES,
        'loyalty_enabled' => true,
        'loyalty_spend_per_point' => 100,
        'loyalty_point_value' => 1,
    ]);

    $rice = Product::create([
        'name' => 'Rice', 'sku' => 'RICE', 'barcode' => '111', 'unit_type' => 'pcs', 'tax_class' => 'standard',
        'status' => 'active', 'price' => 100, 'reorder_point' => 1,
    ]);
    $soap = Product::create([
        'name' => 'Soap', 'sku' => 'SOAP', 'unit_type' => 'pcs', 'tax_class' => 'zero',
        'status' => 'active', 'price' => 45.50, 'reorder_point' => 1,
    ]);
    StockService::receive($rice->id, null, $main->id, 50, 60, 'purchase_receipt');
    StockService::receive($soap->id, null, $main->id, 50, 30, 'purchase_receipt');

    $shift = ShiftService::open($owner, $main->id, 1000);
    $customer = Customer::create(['name' => 'Rahim', 'phone' => '01700000000']);

    return (object) compact('owner', 'main', 'rice', 'soap', 'shift', 'customer');
}

/** Ring up a sale on the till's shift. */
function sell(object $t, array $items, array $payments, array $extra = []): Sale
{
    return SaleService::checkout($extra + ['items' => $items, 'payments' => $payments], $t->owner, $t->shift);
}

function stockOf(Product $product, Branch $branch): int
{
    return (int) \App\Models\StockLevel::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity');
}

function ledgerMatches(Customer $customer): bool
{
    $customer->refresh();

    return (int) LoyaltyLedgerEntry::where('customer_id', $customer->id)->sum('points') === (int) $customer->loyalty_points;
}

/* ---------- Pricing ---------- */

test('prices add VAT on top, line by line, after line and cart discounts', function () {
    $t = till();

    $priced = SaleService::price([
        'items' => [
            ['product_id' => $t->rice->id, 'quantity' => 3, 'discount' => 10],
            ['product_id' => $t->soap->id, 'quantity' => 2],
        ],
        'cart_discount' => 39.10,
    ], null);

    // Rice 290 and soap 91 share the 39.10 cart discount 29.76 / 9.34; VAT only on rice.
    expect(SaleService::taka($priced['lines'][0]['line_total']))->toBe(260.24);
    expect(SaleService::taka($priced['lines'][0]['tax']))->toBe(13.01);
    expect(SaleService::taka($priced['lines'][1]['line_total']))->toBe(81.66);
    expect(SaleService::taka($priced['discount_total']))->toBe(49.10);
    expect(SaleService::taka($priced['total']))->toBe(354.91);

    // Gross less discounts plus VAT is the total, so a receipt adds up (B30).
    expect(300 + 91 - 49.10 + 13.01)->toEqualWithDelta(354.91, 0.001);
});

test('tax-inclusive prices keep the shelf price as the total', function () {
    $t = till(['tax_inclusive' => true]);

    $priced = SaleService::price(['items' => [['product_id' => $t->rice->id, 'quantity' => 1]]], null);

    expect(SaleService::taka($priced['total']))->toBe(100.0);
    expect(SaleService::taka($priced['tax_total']))->toBe(4.76);
    expect(SaleService::taka($priced['subtotal']))->toBe(95.24);
});

test('a customer group discount comes off before VAT', function () {
    $t = till();
    $group = CustomerGroup::create(['name' => 'Staff', 'discount_percent' => 10]);
    $t->customer->update(['customer_group_id' => $group->id]);

    $priced = SaleService::price(['items' => [['product_id' => $t->rice->id, 'quantity' => 1]]], $t->customer->fresh('group'));

    expect(SaleService::taka($priced['discount_total']))->toBe(10.0);
    expect(SaleService::taka($priced['total']))->toBe(94.5);
});

test('pricing refuses discounts bigger than the bill and missing variants', function () {
    $t = till();

    expect(fn () => SaleService::price(['items' => [['product_id' => $t->rice->id, 'quantity' => 1, 'discount' => 101]]], null))
        ->toThrow(ValidationException::class);
    expect(fn () => SaleService::price(['items' => [['product_id' => $t->rice->id, 'quantity' => 1]], 'cart_discount' => 200], null))
        ->toThrow(ValidationException::class);

    $t->rice->variants()->create(['name' => 'Large', 'sku' => 'RICE-L', 'price' => 150]);
    expect(fn () => SaleService::price(['items' => [['product_id' => $t->rice->id, 'quantity' => 1]]], null))
        ->toThrow(ValidationException::class);
});

/* ---------- Checkout ---------- */

test('a cash sale takes stock, snapshots cost, numbers the invoice and gives change', function () {
    $t = till();

    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 500]]);

    expect($sale->sale_number)->toBe('INV-1');
    expect((float) $sale->total)->toBe(210.0);
    expect((float) $sale->amount_tendered)->toBe(500.0);
    expect((float) $sale->change_due)->toBe(290.0);
    expect((float) $sale->payments->firstWhere('method', 'cash')->amount)->toBe(210.0);
    expect((float) $sale->items->first()->unit_cost)->toBe(60.0);
    expect(stockOf($t->rice, $t->main))->toBe(48);

    $next = sell($t, [['product_id' => $t->soap->id, 'quantity' => 1]], [['method' => 'card', 'amount' => 45.50]]);
    expect($next->sale_number)->toBe('INV-2');
    expect(StockAudit::mismatches())->toBeEmpty();
});

test('the same client reference twice records one sale', function () {
    $t = till();
    $data = ['client_ref' => 'tap-1'];

    $first = sell($t, [['product_id' => $t->rice->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 105]], $data);
    $again = sell($t, [['product_id' => $t->rice->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 105]], $data);

    expect($again->id)->toBe($first->id);
    expect(Sale::count())->toBe(1);
    expect(stockOf($t->rice, $t->main))->toBe(49);
    expect(StockMovement::where('type', 'sale')->count())->toBe(1);
});

test('only cash can be more than the bill, and the bill must be covered', function () {
    $t = till();
    $rice = [['product_id' => $t->rice->id, 'quantity' => 1]];

    expect(fn () => sell($t, $rice, [['method' => 'card', 'amount' => 200]]))->toThrow(ValidationException::class);
    expect(fn () => sell($t, $rice, [['method' => 'cash', 'amount' => 100]]))->toThrow(ValidationException::class);
    expect(fn () => sell($t, $rice, [['method' => 'due', 'amount' => 105]]))->toThrow(ValidationException::class);

    $split = sell($t, $rice, [['method' => 'bkash', 'amount' => 50], ['method' => 'cash', 'amount' => 100]]);
    expect((float) $split->change_due)->toBe(45.0);
    expect($split->payments->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())->toEqual(['bkash' => 50.0, 'cash' => 55.0]);
});

test('selling more than is in stock is refused and nothing is saved', function () {
    $t = till();

    expect(fn () => sell($t, [['product_id' => $t->rice->id, 'quantity' => 51]], [['method' => 'cash', 'amount' => 6000]]))
        ->toThrow(ValidationException::class);
    expect(Sale::count())->toBe(0);
    expect(stockOf($t->rice, $t->main))->toBe(50);
});

/* ---------- Loyalty and dues ---------- */

test('points are earned on money paid, can be spent, and the ledger matches the balance', function () {
    $t = till();
    $rice = fn ($q) => [['product_id' => $t->rice->id, 'quantity' => $q]];

    $first = sell($t, $rice(3), [['method' => 'cash', 'amount' => 315]], ['customer_id' => $t->customer->id]);
    expect($first->points_earned)->toBe(3);

    // 2 points (worth 2) plus 103 cash; points are earned on the 103 only.
    $second = sell($t, $rice(1), [['method' => 'cash', 'amount' => 103]], ['customer_id' => $t->customer->id, 'redeem_points' => 2]);
    expect($second->points_redeemed)->toBe(2);
    expect((float) $second->points_value)->toBe(2.0);
    expect($second->points_earned)->toBe(1);
    expect($t->customer->fresh()->loyalty_points)->toBe(2);
    expect(ledgerMatches($t->customer))->toBeTrue();

    expect(fn () => sell($t, $rice(1), [['method' => 'cash', 'amount' => 105]], ['customer_id' => $t->customer->id, 'redeem_points' => 50]))
        ->toThrow(ValidationException::class);
});

test('a sale on account adds to what the customer owes, earns nothing on that part, and can be paid off', function () {
    $t = till();

    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 110], ['method' => 'due', 'amount' => 100]], ['customer_id' => $t->customer->id]);

    expect((float) $sale->due_amount)->toBe(100.0);
    expect($sale->points_earned)->toBe(1);
    expect((float) $t->customer->fresh()->due_balance)->toBe(100.0);

    expect(fn () => SaleService::collectDue($t->customer, 150, 'cash', $t->owner, $t->shift))->toThrow(ValidationException::class);
    SaleService::collectDue($t->customer, 60, 'cash', $t->owner, $t->shift);
    expect((float) $t->customer->fresh()->due_balance)->toBe(40.0);

    // The collected cash belongs in the drawer.
    expect(ShiftService::summary($t->shift)['expected_cash'])->toBe(1000 + 110 + 60.0);
});

test('a manual points change can never take the balance below zero (B35)', function () {
    $t = till();
    $t->customer->update(['loyalty_points' => 5]);
    LoyaltyLedgerEntry::create(['customer_id' => $t->customer->id, 'type' => 'adjusted', 'points' => 5, 'reason' => 'Opening']);

    $this->post(route('admin.customers.points', $t->customer), ['type' => 'redeemed', 'points' => 9, 'reason' => 'x'])
        ->assertSessionHasErrors('points');
    $this->post(route('admin.customers.points', $t->customer), ['type' => 'redeemed', 'points' => 3, 'reason' => 'x'])
        ->assertSessionHasNoErrors();

    expect($t->customer->fresh()->loyalty_points)->toBe(2);
    expect(ledgerMatches($t->customer))->toBeTrue();
});

/* ---------- Refunds, voids and exchanges ---------- */

test('a partial refund returns its share, and the last one takes the exact remainder', function () {
    $t = till();
    $t->soap->update(['price' => 33.33]);
    $sale = sell($t, [['product_id' => $t->soap->id, 'quantity' => 3]], [['method' => 'cash', 'amount' => 98.99]], ['cart_discount' => 1]);
    $item = $sale->items->first();

    expect((float) $sale->total)->toBe(98.99);

    $one = SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'Damaged', $t->owner, $t->shift);
    $two = SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'Damaged', $t->owner, $t->shift);
    expect((float) $one->amount)->toBe(33.0);
    expect((float) $two->amount)->toBe(33.0);
    expect($sale->fresh()->status)->toBe('completed');
    expect($sale->fresh()->isPartlyRefunded())->toBeTrue();

    $last = SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'Damaged', $t->owner, $t->shift);
    expect((float) $last->amount)->toBe(32.99);
    expect($sale->fresh()->status)->toBe('refunded');
    expect((float) $sale->fresh()->refunded_total)->toBe(98.99);
    expect(stockOf($t->soap, $t->main))->toBe(50);

    expect(fn () => SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'x', $t->owner, $t->shift))
        ->toThrow(ValidationException::class);
    expect(StockAudit::mismatches())->toBeEmpty();
});

test('refunds take back earned points and give back spent points and dues (B34)', function () {
    $t = till();
    $t->customer->update(['loyalty_points' => 10]);
    LoyaltyLedgerEntry::create(['customer_id' => $t->customer->id, 'type' => 'adjusted', 'points' => 10, 'reason' => 'Opening']);

    // 420 = 10 points + 100 on account + 310 cash; earns 3 points on the 310.
    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 4]], [['method' => 'cash', 'amount' => 310], ['method' => 'due', 'amount' => 100]],
        ['customer_id' => $t->customer->id, 'redeem_points' => 10]);
    expect($sale->points_earned)->toBe(3);
    expect($t->customer->fresh()->loyalty_points)->toBe(3);

    $refund = SaleService::refund($sale, $sale->items->map(fn ($i) => ['sale_item_id' => $i->id, 'quantity' => 4])->all(), 'cash', 'Changed mind', $t->owner, $t->shift);

    expect(collect($refund->payments)->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())
        ->toEqual(['points' => 10.0, 'due' => 100.0, 'cash' => 310.0]);
    $customer = $t->customer->fresh();
    expect($customer->loyalty_points)->toBe(10);
    expect((float) $customer->due_balance)->toBe(0.0);
    expect(ledgerMatches($customer))->toBeTrue();
    expect($customer->total_spend)->toBe(0.0);
});

test('a void pays back by the original methods and is refused after a partial refund', function () {
    $t = till();
    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 2]], [['method' => 'card', 'amount' => 100], ['method' => 'cash', 'amount' => 200]]);

    $void = SaleService::void($sale, 'Wrong items', $t->owner, $t->shift);
    expect(collect($void->payments)->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())->toEqual(['cash' => 110.0, 'card' => 100.0]);
    expect($sale->fresh()->status)->toBe('voided');
    expect(stockOf($t->rice, $t->main))->toBe(50);

    $other = sell($t, [['product_id' => $t->rice->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 210]]);
    SaleService::refund($other, [['sale_item_id' => $other->items->first()->id, 'quantity' => 1]], 'cash', 'x', $t->owner, $t->shift);
    expect(fn () => SaleService::void($other, 'x', $t->owner, $t->shift))->toThrow(ValidationException::class);
});

test('an exchange uses the returned value as credit and pays out any excess', function () {
    $t = till();
    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 105]]);
    $line = [['sale_item_id' => $sale->items->first()->id, 'quantity' => 1]];

    // Rice (105) for two soaps (91): 91 credit, 14 back in cash.
    [$refund, $new] = SaleService::exchange($sale, $line, ['items' => [['product_id' => $t->soap->id, 'quantity' => 2]], 'payments' => []], 'Wrong item', $t->owner, $t->shift);

    expect(collect($refund->payments)->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())->toEqual(['exchange' => 91.0, 'cash' => 14.0]);
    expect((float) $new->total)->toBe(91.0);
    expect($new->payments->pluck('method')->all())->toBe(['exchange']);
    expect($sale->fresh()->status)->toBe('refunded');
    expect(stockOf($t->rice, $t->main))->toBe(50);
    expect(stockOf($t->soap, $t->main))->toBe(48);

    // Trading up: the difference is paid.
    $soapSale = $new;
    [, $bigger] = SaleService::exchange($soapSale, [['sale_item_id' => $soapSale->items->first()->id, 'quantity' => 2]],
        ['items' => [['product_id' => $t->rice->id, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 119]]], 'Upgrade', $t->owner, $t->shift);
    expect((float) $bigger->total)->toBe(210.0);
    expect((float) $bigger->payments->firstWhere('method', 'cash')->amount)->toBe(119.0);
    expect(StockAudit::mismatches())->toBeEmpty();
});

/* ---------- Shifts ---------- */

test('one open shift per person, and cash out is limited to the drawer', function () {
    $t = till();

    expect(fn () => ShiftService::open($t->owner, $t->main->id, 0))->toThrow(ValidationException::class);
    expect(fn () => ShiftService::moveCash($t->shift, 'out', 1000.01, 'Bank', $t->owner))->toThrow(ValidationException::class);
    expect(fn () => SaleService::checkout(['items' => [['product_id' => $t->rice->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 105]]],
        $t->owner, ShiftService::close($t->shift, 1000, null, $t->owner)))->toThrow(ValidationException::class);
});

test('a full day at the till: the drawer reconciles at close', function () {
    $t = till();
    $rice = fn ($q) => [['product_id' => $t->rice->id, 'quantity' => $q]];

    $a = sell($t, $rice(2), [['method' => 'cash', 'amount' => 500]]);                       // cash 210, change 290
    sell($t, $rice(1), [['method' => 'card', 'amount' => 105]]);                               // card 105
    sell($t, $rice(1), [['method' => 'nagad', 'amount' => 5], ['method' => 'cash', 'amount' => 100]]); // nagad 5, cash 100
    ShiftService::moveCash($t->shift, 'out', 300, 'Banked', $t->owner);
    ShiftService::moveCash($t->shift, 'in', 50, 'Change from safe', $t->owner);
    SaleService::refund($a, [['sale_item_id' => $a->items->first()->id, 'quantity' => 1]], 'cash', 'Torn bag', $t->owner, $t->shift); // cash back 105

    $summary = ShiftService::summary($t->shift);
    expect($summary['sales_count'])->toBe(3);
    expect($summary['expected_cash'])->toBe(1000 + 210 + 100 - 105 - 300 + 50.0);
    expect(collect($summary['methods'])->firstWhere('method', 'card')['taken'])->toBe(105.0);

    $closed = ShiftService::close($t->shift, 950, 'Short 5', $t->owner);
    expect((float) $closed->expected_cash)->toBe(955.0);
    expect((float) $closed->difference)->toBe(-5.0);
    expect(ShiftService::current($t->owner))->toBeNull();
});

/* ---------- The till over HTTP ---------- */

test('a cashier lands on the till, opens a shift, sells, and closes', function () {
    $t = till();
    ShiftService::close($t->shift, 1000, null, $t->owner);
    $cashier = User::factory()->role('cashier')->create();
    $cashier->branches()->attach($t->main->id);

    $this->actingAs($cashier)->get(route('admin.dashboard'))->assertRedirect(route('admin.pos.index'));
    $this->get(route('admin.pos.index'))->assertInertia(fn ($page) => $page->component('Admin/Pos/Index')->where('shift', null));

    $this->post(route('admin.pos.shift.open'), ['branch_id' => $t->main->id, 'opening_float' => 500])->assertSessionHasNoErrors();
    $this->get(route('admin.pos.index'))->assertInertia(fn ($page) => $page
        ->where('shift.branch', 'Main')
        ->missing('catalog'));
    $this->getJson(route('admin.pos.catalog'))->assertOk()
        ->assertJsonPath('full', true)
        ->assertJsonCount(2, 'products')
        ->assertJsonPath('products.0.stock', 50);

    $cart = ['items' => [['product_id' => $t->rice->id, 'quantity' => 1]]];
    $this->postJson(route('admin.pos.quote'), $cart)->assertOk()->assertJsonPath('total', 105);
    $sale = $this->postJson(route('admin.pos.checkout'), $cart + ['client_ref' => 'abc', 'payments' => [['method' => 'cash', 'amount' => 200]]])
        ->assertOk()->assertJsonPath('sale.change_due', 95)->json('sale');

    $this->get(route('admin.sales.receipt', $sale['id']))->assertInertia(fn ($page) => $page
        ->component('Admin/Sales/Receipt')
        ->where('sale.total', 105)
        ->where('sale.amount_tendered', 200)
        ->where('store.paper', '80'));

    // Cashiers can't refund or exchange.
    $this->postJson(route('admin.pos.sales.return', $sale['id']), ['lines' => [], 'reason' => 'x', 'method' => 'cash'])->assertForbidden();

    $this->post(route('admin.pos.shift.close'), ['counted_cash' => 605])->assertRedirect();
    $shift = Shift::where('user_id', $cashier->id)->first();
    expect((float) $shift->difference)->toBe(0.0);
    $this->get(route('admin.shifts.report', $shift))->assertOk();
    $this->get(route('admin.shifts.index'))->assertForbidden();
});

test('held carts park a cart for later at the same branch', function () {
    $t = till();
    $cart = ['label' => 'Blue shirt man', 'customer_id' => $t->customer->id, 'items' => [['product_id' => $t->rice->id, 'quantity' => 2, 'discount' => 0]]];

    $held = $this->postJson(route('admin.pos.held.store'), $cart)->assertOk()->json('held.0');
    $this->postJson(route('admin.pos.held.resume', $held['id']))->assertOk()
        ->assertJsonPath('cart.items.0.quantity', 2)
        ->assertJsonPath('cart.customer.name', 'Rahim')
        ->assertJsonCount(0, 'held');
});

test('sales figures are net of refunds and leave out voided sales (B31)', function () {
    $t = till();
    $kept = sell($t, [['product_id' => $t->rice->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 210]]);
    $voided = sell($t, [['product_id' => $t->rice->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 105]]);
    SaleService::refund($kept, [['sale_item_id' => $kept->items->first()->id, 'quantity' => 1]], 'cash', 'x', $t->owner, $t->shift);
    SaleService::void($voided, 'x', $t->owner, $t->shift);

    $this->get(route('admin.sales.index'))->assertInertia(fn ($page) => $page
        ->where('summary.total_sales', 105)
        ->where('summary.total_transactions', 1)
        ->where('summary.total_refunds', 105));
});

test('looking up a sale tells the till what is still refundable and how', function () {
    $t = till();
    $t->customer->update(['loyalty_points' => 20]);
    $sale = sell($t, [['product_id' => $t->rice->id, 'quantity' => 4]], [['method' => 'cash', 'amount' => 400]],
        ['customer_id' => $t->customer->id, 'redeem_points' => 20]);
    $item = $sale->items->first();

    SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'x', $t->owner, $t->shift);

    $found = $this->getJson(route('admin.pos.sales.find', ['number' => $sale->sale_number]))->assertOk()->json('sale');
    expect($found['refund_basis'])->toEqual(['outstanding' => 315, 'points_value_left' => 15, 'due_left' => 0]);
    expect($found['items'][0]['remaining'])->toEqual(315);
    expect($found['items'][0]['returnable'])->toBe(3);

    // Returning one more comes back the same way the till works it out: 5 as points, 100 as money.
    $refund = SaleService::refund($sale, [['sale_item_id' => $item->id, 'quantity' => 1]], 'cash', 'x', $t->owner, $t->shift);
    expect(collect($refund->payments)->pluck('amount', 'method')->map(fn ($a) => (float) $a)->all())->toEqual(['points' => 5.0, 'cash' => 100.0]);
});
