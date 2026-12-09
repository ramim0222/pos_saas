<?php

/*
 * Regression tests for the Phase 0 fixes listed in PROJECT_AUDIT.md.
 */

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Subscription;
use App\Models\User;
use App\Support\CsvSafe;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** An owner of a fresh store, signed in so records made in the test land in that store. */
function owner(): User
{
    $user = User::factory()->create(['role' => 'owner']);
    test()->actingAs($user);

    return $user;
}

function productPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Rice 5kg',
        'sku' => 'RICE-5',
        'barcode' => null,
        'category_id' => null,
        'brand' => 'Chashi',
        'unit_type' => 'pcs',
        'tax_class' => 'standard',
        'description' => null,
        'status' => 'active',
        'price' => 650,
        'reorder_point' => 5,
        'branch_stocks' => [],
        'variants' => [],
    ], $overrides);
}

function makeProduct(array $attributes = []): Product
{
    return Product::create(array_merge([
        'name' => 'Lentils 1kg',
        'sku' => 'LEN-1',
        'unit_type' => 'pcs',
        'tax_class' => 'standard',
        'status' => 'active',
        'price' => 140,
        'reorder_point' => 3,
    ], $attributes));
}

/* ---------- Products (B11–B19) ---------- */

test('creating a product records opening stock per branch with a movement', function () {
    $user = owner();
    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    $second = Branch::create(['name' => 'Second', 'is_active' => true]);

    $this->actingAs($user)
        ->post(route('admin.products.store'), productPayload([
            'branch_stocks' => [$main->id => 12, $second->id => 0],
        ]))
        ->assertSessionHasNoErrors();

    $product = Product::where('sku', 'RICE-5')->firstOrFail();

    expect($product->total_stock)->toBe(12);
    expect(StockLevel::where('product_id', $product->id)->where('branch_id', $main->id)->value('quantity'))->toBe(12);
    expect(StockMovement::where('product_id', $product->id)->where('type', 'opening_stock')->sum('quantity_delta'))->toEqual(12);
});

test('editing a product through POST with _method=put works and never changes stock', function () {
    $user = owner();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    $product = makeProduct();
    StockLevel::create(['product_id' => $product->id, 'variant_id' => null, 'branch_id' => $branch->id, 'quantity' => 40]);

    $this->actingAs($user)
        ->post(route('admin.products.update', $product), productPayload([
            '_method' => 'put',
            'name' => 'Lentils 1kg (red)',
            'sku' => 'LEN-1',
            'branch_stocks' => [$branch->id => 0],
        ]))
        ->assertSessionHasNoErrors();

    expect($product->fresh()->name)->toBe('Lentils 1kg (red)');
    expect(StockLevel::where('product_id', $product->id)->sum('quantity'))->toEqual(40);
});

test('duplicating a product with a barcode succeeds and copies no stock', function () {
    $user = owner();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    $product = makeProduct(['barcode' => '8901234567890']);
    StockLevel::create(['product_id' => $product->id, 'variant_id' => null, 'branch_id' => $branch->id, 'quantity' => 9]);

    $this->actingAs($user)
        ->post(route('admin.products.duplicate', $product))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $copy = Product::where('id', '!=', $product->id)->latest('id')->firstOrFail();
    expect($copy->barcode)->toBeNull();
    expect($copy->sku)->not->toBe($product->sku);
    expect(StockLevel::where('product_id', $copy->id)->sum('quantity'))->toEqual(0);
});

test('a variant SKU that is already taken returns a validation error instead of a 500', function () {
    $user = owner();
    $other = makeProduct(['sku' => 'TEA-1']);
    ProductVariant::create(['product_id' => $other->id, 'name' => 'Small', 'sku' => 'TEA-1-S', 'price' => 50, 'stock' => 0]);

    $this->actingAs($user)
        ->post(route('admin.products.store'), productPayload([
            'sku' => 'COFFEE-1',
            'variants' => [['name' => 'Small', 'sku' => 'TEA-1-S', 'price' => 80, 'stock' => 0]],
        ]))
        ->assertSessionHasErrors('variants.0.sku');
});

test('import creates products with stock levels and opening movements in the chosen branch', function () {
    $user = owner();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    makeProduct(['sku' => 'EXISTS-1']);

    $this->actingAs($user)
        ->post(route('admin.products.import'), [
            'branch_id' => $branch->id,
            'rows' => [
                ['name' => 'Salt 1kg', 'sku' => 'SALT-1', 'price' => 45, 'stock' => 20],
                ['name' => 'Already here', 'sku' => 'EXISTS-1', 'price' => 10, 'stock' => 5],
            ],
        ])
        ->assertSessionHasNoErrors();

    $salt = Product::where('sku', 'SALT-1')->firstOrFail();
    expect(StockLevel::where('product_id', $salt->id)->where('branch_id', $branch->id)->value('quantity'))->toBe(20);
    expect(StockMovement::where('product_id', $salt->id)->where('type', 'opening_stock')->count())->toBe(1);
    expect(Product::where('sku', 'EXISTS-1')->count())->toBe(1);
});

/* ---------- History is never deleted (B8) ---------- */

test('deleting a product soft-deletes it and keeps its sale history', function () {
    $user = owner();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    $product = makeProduct();
    $sale = Sale::create([
        'sale_number' => 'S-0001',
        'branch_id' => $branch->id,
        'cashier_id' => $user->id,
        'subtotal' => 140,
        'discount_total' => 0,
        'tax_total' => 0,
        'total' => 140,
        'status' => 'completed',
        'sold_at' => now(),
    ]);
    SaleItem::create([
        'sale_id' => $sale->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'unit_price' => 140,
        'discount' => 0,
        'tax' => 0,
        'line_total' => 140,
    ]);

    $this->actingAs($user)
        ->delete(route('admin.products.destroy', $product))
        ->assertSessionHasNoErrors();

    expect(Product::find($product->id))->toBeNull();
    expect(Product::withTrashed()->find($product->id))->not->toBeNull();

    $item = SaleItem::firstOrFail();
    expect($item->product)->not->toBeNull();
    expect($item->product->name)->toBe('Lentils 1kg');
});

/* ---------- Billing (B4, B5) ---------- */

test('pay now is refused until online bKash checkout exists', function () {
    $user = owner();

    $this->actingAs($user)
        ->post(route('admin.billing.pay-now'))
        ->assertSessionHasErrors('billing');

    expect(Subscription::query()->where('status', 'active')->exists())->toBeFalse();
});

test('a paid subscription cannot switch plans for free', function () {
    $user = owner();
    Subscription::create([
        'plan' => 'Starter',
        'billing_cycle' => 'monthly',
        'amount' => 999,
        'status' => 'active',
        'current_period_start' => now(),
        'current_period_end' => now()->addMonth(),
    ]);

    $this->actingAs($user)
        ->post(route('admin.billing.change-plan'), ['plan' => 'Pro', 'billing_cycle' => 'monthly'])
        ->assertSessionHasErrors('billing');

    expect(Subscription::query()->value('plan'))->toBe('Starter');
});

test('a trial store can pick its plan and yearly pricing is ten months', function () {
    $user = owner();

    $this->actingAs($user)
        ->post(route('admin.billing.change-plan'), ['plan' => 'Pro', 'billing_cycle' => 'yearly'])
        ->assertSessionHasNoErrors();

    $subscription = Subscription::query()->firstOrFail();
    expect($subscription->plan)->toBe('Pro');
    expect((float) $subscription->amount)->toEqual(24990.0);
});

/* ---------- Login (B3) ---------- */

test('suspended staff cannot log in', function () {
    $user = User::factory()->create(['role' => 'cashier', 'staff_status' => 'suspended']);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

test('a suspended user with an existing session is signed out', function () {
    $user = User::factory()->create(['role' => 'cashier', 'staff_status' => 'suspended']);

    $this->actingAs($user)
        ->get(route('admin.dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

test('a successful login records last_login_at', function () {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticated();
    expect($user->fresh()->last_login_at)->not->toBeNull();
});

/* ---------- Dates, exports, dashboard (B33, B21) ---------- */

test('bad dates in report and sales filters fall back instead of erroring', function () {
    $user = owner();

    $this->actingAs($user)->get('/admin/sales?from=abc&to=2026-99-99')->assertOk();
    $this->actingAs($user)->get('/admin/reports?from=not-a-date')->assertOk();
});

test('date ranges are swapped when reversed and capped in length', function () {
    $request = Request::create('/', 'GET', ['from' => '2026-12-01', 'to' => '2024-01-01']);
    $range = DateRange::fromRequest($request, CarbonImmutable::parse('2026-12-01'), 30);

    expect($range->from->lte($range->to))->toBeTrue();
    expect((int) $range->from->diffInDays($range->to))->toBeLessThanOrEqual(30);
});

test('csv cells that look like formulas are neutralised', function () {
    expect(CsvSafe::row(['=HYPERLINK("x")', '+1', '-5', '@cmd', 'Rice', 120]))
        ->toBe(["'=HYPERLINK(\"x\")", '+1', '-5', "'@cmd", 'Rice', 120]);
});

test('the store dashboard shows real sales figures', function () {
    $user = owner();
    $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
    Sale::create([
        'sale_number' => 'S-0002',
        'branch_id' => $branch->id,
        'cashier_id' => $user->id,
        'subtotal' => 500,
        'discount_total' => 0,
        'tax_total' => 0,
        'total' => 500,
        'status' => 'completed',
        'sold_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/Dashboard')
            ->where('stats.0.id', 'revenue_today')
            ->where('stats.0.value', 500)
            ->where('stats.2.id', 'transactions_today')
            ->where('stats.2.value', 1)
            ->has('recentSales', 1));
});
