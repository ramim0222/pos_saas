<?php

/*
 * Phase 11: offline till, second round. Loyalty points used offline against
 * the balance the till last saw, and tills reporting the sales they still
 * hold so owners notice a device left offline.
 */

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\TillDevice;
use App\Models\User;
use App\Notifications\StoreAlert;
use App\Services\ShiftService;
use App\Services\StockService;
use Illuminate\Support\Facades\Notification;

/** An owner with an open shift, tea at 100 (no VAT) and a customer with 50 points worth 1 each. */
function pointsTill(): object
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    $owner->branches()->attach($main->id);
    StoreSetting::create([
        'store_name' => 'Corner Shop', 'tax_inclusive' => false, 'tax_classes' => StoreSetting::DEFAULT_TAX_CLASSES,
        'loyalty_enabled' => true, 'loyalty_spend_per_point' => 100, 'loyalty_point_value' => 1,
    ]);
    $tea = Product::create([
        'name' => 'Tea', 'sku' => 'TEA', 'unit_type' => 'pcs', 'tax_class' => 'zero',
        'status' => 'active', 'price' => 100, 'reorder_point' => 0,
    ]);
    StockService::receive($tea->id, null, $main->id, 20, 60, 'purchase_receipt');
    $shift = ShiftService::open($owner, $main->id, 0);
    $shift->update(['opened_at' => now()->subHour()]);
    $customer = Customer::create(['name' => 'Rahim', 'phone' => '01700000000', 'loyalty_points' => 50]);

    return (object) compact('owner', 'main', 'tea', 'shift', 'customer');
}

/** An offline sale of one tea (100) for the customer, $points of it paid in points at $pointValue each. */
function pointsPayload(object $t, int $points, float $pointValue = 1): array
{
    return [
        'client_ref' => 'off-'.uniqid(),
        'shift_id' => $t->shift->id,
        'sold_at' => now()->subMinutes(10)->toIso8601String(),
        'customer_id' => $t->customer->id,
        'items' => [['product_id' => $t->tea->id, 'variant_id' => null, 'quantity' => 1, 'discount' => 0]],
        'cart_discount' => 0,
        'payments' => [['method' => 'cash', 'amount' => 100 - $points * $pointValue]],
        'redeem_points' => $points,
        'total' => 100,
        'pins' => ['group_percent' => 0, 'point_value' => $pointValue, 'lines' => [['unit_price' => 100, 'tax_rate' => 0]]],
    ];
}

/* ---------- Loyalty points offline ---------- */

test('points used offline within the balance go through without a flag', function () {
    $t = pointsTill();

    $this->postJson(route('admin.pos.sync'), pointsPayload($t, 30))->assertOk()->assertJsonPath('issues', []);

    $sale = Sale::first();
    expect($sale->points_redeemed)->toBe(30)
        ->and((float) $sale->points_value)->toBe(30.0)
        ->and($sale->sync_issues)->toBeNull()
        // 50 - 30 used + 0 earned on the 70 paid in cash (one point per 100).
        ->and($t->customer->fresh()->loyalty_points)->toBe(20);
});

test('points spent elsewhere meanwhile: the offline sale is kept and flagged, and the balance goes below zero', function () {
    $t = pointsTill();
    $manager = User::factory()->role('manager')->create();
    Notification::fake();

    // The customer spent 40 of their 50 points at another till while this one was offline.
    $t->customer->update(['loyalty_points' => 10]);

    $issues = $this->postJson(route('admin.pos.sync'), pointsPayload($t, 30))->assertOk()->json('issues');

    expect($issues)->toBe(['Rahim used 30 points offline but had 10 when the sale arrived: 20 points short, so their balance went below zero.'])
        ->and(Sale::first()->points_redeemed)->toBe(30)
        ->and($t->customer->fresh()->loyalty_points)->toBe(-20);
    Notification::assertSentTo([$t->owner, $manager], StoreAlert::class, fn ($n) => $n->kind === 'offline_sync');
});

test('a change to the point value or loyalty being switched off is flagged, using the value the till showed', function () {
    $t = pointsTill();
    StoreSetting::current()->update(['loyalty_point_value' => 2]);

    // The till still thought a point was worth 1: 20 points paid 20 of the 100.
    $issues = $this->postJson(route('admin.pos.sync'), pointsPayload($t, 20, 1))->assertOk()->json('issues');
    expect($issues)->toContain('A point was worth 1 offline, 2 now.')
        ->and((float) Sale::first()->points_value)->toBe(20.0);

    StoreSetting::current()->update(['loyalty_enabled' => false, 'loyalty_point_value' => 1]);
    $issues = $this->postJson(route('admin.pos.sync'), pointsPayload($t, 10))->assertOk()->json('issues');
    expect($issues)->toBe(['Loyalty is off now, but 10 points were used offline.']);
});

test('online, points beyond the balance are still refused', function () {
    $t = pointsTill();
    $payload = pointsPayload($t, 60);
    unset($payload['pins'], $payload['total'], $payload['sold_at'], $payload['shift_id']);

    $this->postJson(route('admin.pos.checkout'), $payload)->assertStatus(422)->assertJsonValidationErrors('redeem_points');
    expect(Sale::count())->toBe(0);
});

/* ---------- Tills reporting what they hold ---------- */

function deviceReport(array $extra = []): array
{
    return $extra + [
        'device_id' => '3f1c9a5e-0000-4000-8000-000000000001',
        'label' => 'Chrome on Windows',
        'waiting' => 3,
        'problems' => 1,
        'waiting_total' => 450.5,
        'oldest_waiting_at' => now()->subHours(2)->toIso8601String(),
    ];
}

test('a till reports the offline sales it holds, and the dashboard shows it', function () {
    $t = pointsTill();

    $this->postJson(route('admin.pos.device'), deviceReport(['branch_id' => $t->main->id]))->assertOk();
    $this->postJson(route('admin.pos.device'), deviceReport(['branch_id' => $t->main->id, 'waiting' => 2]))->assertOk();

    expect(TillDevice::count())->toBe(1);
    $device = TillDevice::first();
    expect($device->waiting)->toBe(2)->and($device->user_id)->toBe($t->owner->id)->and($device->branch_id)->toBe($t->main->id);

    $this->get(route('admin.dashboard'))->assertInertia(fn ($page) => $page
        ->has('tills', 1)
        ->where('tills.0.label', 'Chrome on Windows')
        ->where('tills.0.branch', 'Main')
        ->where('tills.0.waiting', 2)
        ->where('tills.0.problems', 1)
        ->where('tills.0.total', 450.5)
        ->where('tills.0.quiet', false));

    // Everything sent: the till drops off the dashboard.
    $this->postJson(route('admin.pos.device'), deviceReport(['waiting' => 0, 'problems' => 0, 'waiting_total' => 0, 'oldest_waiting_at' => null]))->assertOk();
    $this->get(route('admin.dashboard'))->assertInertia(fn ($page) => $page->has('tills', 0));
});

test('device reports are checked, and still accepted while the store is read-only', function () {
    $t = pointsTill();

    $this->postJson(route('admin.pos.device'), deviceReport(['device_id' => 'not/a valid id']))->assertStatus(422);
    $this->postJson(route('admin.pos.device'), deviceReport(['waiting' => -1]))->assertStatus(422);

    Subscription::current()->update(['status' => 'suspended', 'grace_ends_at' => now()->subDays(3)]);
    $this->postJson(route('admin.pos.device'), deviceReport())->assertOk();
});

test('a manager sees only the tills of their own branches', function () {
    $t = pointsTill();
    $other = Branch::create(['name' => 'Second', 'is_active' => true]);
    TillDevice::create(['device_id' => 'a', 'branch_id' => $t->main->id, 'waiting' => 1, 'reported_at' => now()]);
    TillDevice::create(['device_id' => 'b', 'branch_id' => $other->id, 'waiting' => 4, 'reported_at' => now()]);

    $manager = User::factory()->role('manager')->create();
    $manager->branches()->attach($other->id);

    $this->actingAs($manager)->get(route('admin.dashboard'))->assertInertia(fn ($page) => $page
        ->has('tills', 1)->where('tills.0.branch', 'Second'));
});

test('owners hear once about a till that has gone quiet with sales on it', function () {
    $t = pointsTill();
    Notification::fake();
    $this->postJson(route('admin.pos.device'), deviceReport(['branch_id' => $t->main->id]))->assertOk();
    TillDevice::create(['device_id' => 'empty', 'waiting' => 0, 'reported_at' => now()->subDays(3)]);

    // Not quiet yet.
    $this->artisan('tills:quiet')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(TillDevice::QUIET_AFTER_HOURS + 1)->hours();
    $this->artisan('tills:quiet')->assertSuccessful();
    Notification::assertSentToTimes($t->owner, StoreAlert::class, 1);
    Notification::assertSentTo($t->owner, StoreAlert::class, fn ($n) => $n->kind === 'till_quiet'
        && $n->email
        && str_contains($n->toArray($t->owner)['body'], 'Chrome on Windows at Main has 4 offline sales'));

    // Told once per silence.
    $this->artisan('tills:quiet')->assertSuccessful();
    Notification::assertSentToTimes($t->owner, StoreAlert::class, 1);

    // Heard from again, then quiet again: news again.
    $this->postJson(route('admin.pos.device'), deviceReport(['branch_id' => $t->main->id]))->assertOk();
    $this->travel(TillDevice::QUIET_AFTER_HOURS + 1)->hours();
    $this->artisan('tills:quiet')->assertSuccessful();
    Notification::assertSentToTimes($t->owner, StoreAlert::class, 2);
});
