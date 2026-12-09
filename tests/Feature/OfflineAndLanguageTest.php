<?php

/*
 * Phase 7: sales rung up offline and sent later, the installable app, and
 * each person's language.
 */

use App\Models\Branch;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StockLevel;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ShiftService;
use App\Services\StockService;
use Illuminate\Support\Carbon;

/** A signed-in owner with an open shift and rice (100, 5% VAT) in stock. */
function offlineTill(int $stock = 50): object
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    StoreSetting::create([
        'store_name' => 'Corner Shop', 'tax_inclusive' => false, 'tax_classes' => StoreSetting::DEFAULT_TAX_CLASSES,
        'loyalty_enabled' => true, 'loyalty_spend_per_point' => 100, 'loyalty_point_value' => 1,
    ]);
    $rice = Product::create([
        'name' => 'Rice', 'sku' => 'RICE', 'unit_type' => 'pcs', 'tax_class' => 'standard',
        'status' => 'active', 'price' => 100, 'reorder_point' => 0,
    ]);
    StockService::receive($rice->id, null, $main->id, $stock, 60, 'purchase_receipt');
    $shift = ShiftService::open($owner, $main->id, 1000);
    $shift->update(['opened_at' => now()->subHour()]);

    return (object) compact('owner', 'main', 'rice', 'shift');
}

/** What the till sends for an offline sale of $qty rice at $price, paid in cash. */
function offlinePayload(object $t, int $qty = 2, float $price = 100, array $extra = []): array
{
    $total = round($qty * $price * 1.05, 2);

    return $extra + [
        'client_ref' => 'off-'.uniqid(),
        'shift_id' => $t->shift->id,
        'sold_at' => now()->subMinutes(20)->toIso8601String(),
        'items' => [['product_id' => $t->rice->id, 'variant_id' => null, 'quantity' => $qty, 'discount' => 0]],
        'cart_discount' => 0,
        'payments' => [['method' => 'cash', 'amount' => $total]],
        'total' => $total,
        'pins' => ['group_percent' => 0, 'lines' => [['unit_price' => $price, 'tax_rate' => 5]]],
    ];
}

function riceStock(object $t): int
{
    return (int) StockLevel::where('product_id', $t->rice->id)->where('branch_id', $t->main->id)->value('quantity');
}

/* ---------- Offline sales ---------- */

test('an offline sale is recorded at the time it was made, once, however often it is sent', function () {
    $t = offlineTill();
    $payload = offlinePayload($t, 2);

    $first = $this->postJson(route('admin.pos.sync'), $payload)->assertOk()->json();
    $again = $this->postJson(route('admin.pos.sync'), $payload)->assertOk()->json();

    expect($again['sale']['id'])->toBe($first['sale']['id']);
    expect(Sale::count())->toBe(1);
    $sale = Sale::first();
    expect($sale->offline)->toBeTrue();
    expect($sale->sync_issues)->toBeNull();
    expect($sale->shift_id)->toBe($t->shift->id);
    expect($sale->sold_at->diffInMinutes(now()))->toBeGreaterThanOrEqual(19);
    expect((float) $sale->total)->toBe(210.0);
    expect(riceStock($t))->toBe(48);
    expect($first['issues'])->toBe([]);
});

test('an offline sale keeps the price the customer paid, and a manager is told it changed', function () {
    $t = offlineTill();
    $manager = User::factory()->create(['role' => 'manager']);
    $t->rice->update(['price' => 120]);

    $response = $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100))->assertOk();

    $sale = Sale::first();
    expect((float) $sale->total)->toBe(105.0);
    expect((float) $sale->items->first()->unit_price)->toBe(100.0);
    expect($response->json('issues.0'))->toContain('was sold at 100')->toContain('now 120');
    expect($manager->notifications()->first()->data)->toMatchArray(['kind' => 'offline_sync']);
});

test('selling more offline than the system had is recorded, and the shortfall is flagged', function () {
    $t = offlineTill(stock: 2);

    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 5))->assertOk();

    expect(riceStock($t))->toBe(-3);
    expect(Sale::first()->sync_issues[0])->toContain('stock is now -3');
});

test('an offline sale that arrives after its shift closed still goes into that shift, flagged', function () {
    $t = offlineTill();
    ShiftService::close($t->shift, 1000, null, $t->owner);

    $this->postJson(route('admin.pos.sync'), offlinePayload($t))->assertOk();

    $sale = Sale::first();
    expect($sale->shift_id)->toBe($t->shift->id);
    expect($sale->sync_issues[0])->toContain('after its shift was closed');
});

test('offline sales are refused when the total, the shift or the time does not add up', function () {
    $t = offlineTill();

    // The till showed a different total from what the lines work out at.
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 2, 100, ['total' => 200, 'payments' => [['method' => 'cash', 'amount' => 200]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('total');

    // Someone else's shift.
    $other = User::factory()->create(['role' => 'cashier']);
    $otherShift = Shift::create(['branch_id' => $t->main->id, 'user_id' => $other->id, 'opening_float' => 0, 'opened_at' => now()->subHour()]);
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['shift_id' => $otherShift->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('shift_id');

    // In the future, or before the shift opened.
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['sold_at' => now()->addHour()->toIso8601String()]))
        ->assertUnprocessable()->assertJsonValidationErrors('sold_at');
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['sold_at' => now()->subDays(2)->toIso8601String()]))
        ->assertUnprocessable()->assertJsonValidationErrors('sold_at');

    // A price for every line.
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['pins' => ['group_percent' => 0, 'lines' => []]]))
        ->assertUnprocessable()->assertJsonValidationErrors('pins.lines');

    expect(Sale::count())->toBe(0);
    expect(riceStock($t))->toBe(50);
});

test('a read-only store can send what it sold before, but nothing sold after', function () {
    $t = offlineTill();
    $this->travelTo(Carbon::parse('2026-12-09 10:00', 'UTC'));
    $t->shift->update(['opened_at' => now()->subDays(3)]);
    Subscription::current()->update(['status' => 'suspended', 'grace_ends_at' => '2026-12-07']);

    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['sold_at' => '2026-12-07T15:00:00Z']))->assertOk();
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 1, 100, ['sold_at' => '2026-12-09T09:00:00Z']))
        ->assertUnprocessable()->assertJsonValidationErrors('sold_at');

    // An ordinary checkout is still blocked while read-only.
    $this->postJson(route('admin.pos.checkout'), ['client_ref' => 'x', 'items' => [['product_id' => $t->rice->id, 'quantity' => 1]], 'payments' => []])
        ->assertStatus(402);
    expect(Sale::count())->toBe(1);
});

test('the sales page marks offline sales and shows what needs a look', function () {
    $t = offlineTill(stock: 1);
    $this->postJson(route('admin.pos.sync'), offlinePayload($t, 2))->assertOk();

    $this->get(route('admin.sales.index'))
        ->assertInertia(fn ($page) => $page->where('sales.0.offline', true)
            ->where('sales.0.sync_issues.0', fn ($issue) => str_contains($issue, 'stock is now -1')));
});

/* ---------- The installable app ---------- */

test('the app manifest, icons, service worker and offline page are in place', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);

    expect($manifest['display'])->toBe('standalone');
    foreach ($manifest['icons'] as $icon) {
        expect(file_exists(public_path(ltrim($icon['src'], '/'))))->toBeTrue();
    }
    expect(file_get_contents(public_path('sw.js')))->toContain('/admin/pos')->toContain('/build/manifest.json');
    expect(file_exists(public_path('offline.html')))->toBeTrue();

    $this->actingAs(User::factory()->create(['role' => 'owner']))
        ->get(route('admin.dashboard'))
        ->assertSee('/manifest.webmanifest', false);
});

/* ---------- Language ---------- */

test('each person picks English or Bangla for themselves', function () {
    $owner = User::factory()->create(['role' => 'owner']);
    $cashier = User::factory()->create(['role' => 'cashier', 'store_id' => $owner->store_id]);

    $this->actingAs($owner)->get(route('admin.dashboard'))->assertInertia(fn ($page) => $page->where('language', 'en'));

    $this->put(route('profile.language'), ['locale' => 'bn'])->assertRedirect();
    $this->put(route('profile.language'), ['locale' => 'fr'])->assertSessionHasErrors('locale');

    expect($owner->fresh()->locale)->toBe('bn');
    expect($cashier->fresh()->locale)->toBe('en');
    $this->get(route('admin.dashboard'))->assertInertia(fn ($page) => $page->where('language', 'bn'));
});
