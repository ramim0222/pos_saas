<?php

/*
 * Phase 9: deleting a store. Everything goes (records, staff, sessions,
 * notifications, files) except an archive of its payments and an audit entry;
 * other stores are untouched; unpaid stores are warned, then deleted.
 */

use App\Models\BillingPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\ManualPaymentSubmission;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\StoreDeletionNotice;
use App\Platform\StoreDeletion;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Support\CurrentStore;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

/** A store with something in most tables: sale, stock, customer, staff, files, payments. */
function busyStore(string $name, array $subscription = []): object
{
    $store = Store::factory()->create(['name' => $name]);
    $owner = User::factory()->forStore($store)->create(['role' => 'owner']);
    $store->update(['owner_id' => $owner->id]);
    $cashier = User::factory()->forStore($store)->create(['role' => 'cashier']);

    Auth::guard('web')->setUser($owner);

    return CurrentStore::run($store, function () use ($store, $owner, $cashier, $subscription) {
        $sub = Subscription::create($subscription + [
            'plan' => 'Starter', 'billing_cycle' => 'monthly', 'amount' => 999, 'status' => 'active',
            'current_period_start' => today()->subDays(10), 'current_period_end' => today()->addDays(20),
        ]);
        $branch = Branch::create(['name' => 'Main', 'is_active' => true]);
        $cashier->branches()->attach($branch->id);

        $product = Product::create(['name' => 'Rice', 'sku' => 'RICE-'.$store->id, 'unit_type' => 'pcs', 'tax_class' => 'zero', 'status' => 'active', 'price' => 100, 'cost_price' => 60, 'reorder_point' => 1]);
        Storage::disk('public')->put("products/rice-{$store->id}.jpg", 'img');
        ProductImage::create(['product_id' => $product->id, 'path' => "products/rice-{$store->id}.jpg", 'sort_order' => 0]);
        Storage::disk('public')->put("logos/{$store->id}.png", 'logo');
        StoreSetting::current()->fill(['logo_path' => "logos/{$store->id}.png"])->save();

        StockService::receive($product->id, null, $branch->id, 10, 60, 'purchase_receipt');
        $customer = Customer::create(['name' => 'Karim', 'phone' => '0171'.$store->id]);
        $shift = ShiftService::open($owner, $branch->id, 500);
        SaleService::checkout([
            'customer_id' => $customer->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 200]],
        ], $owner, $shift);

        BillingPayment::create(['invoice_number' => 'BILL-'.$store->id, 'plan' => 'Starter', 'purpose' => 'renewal', 'billing_cycle' => 'monthly', 'amount' => 999, 'method' => 'bkash', 'status' => 'paid', 'paid_at' => now()]);
        Storage::disk('local')->put("manual-payments/{$store->id}.png", 'shot');
        ManualPaymentSubmission::create(['user_id' => $owner->id, 'transaction_id' => 'TRX'.$store->id, 'amount' => 999, 'plan' => 'Starter', 'billing_cycle' => 'monthly', 'screenshot_path' => "manual-payments/{$store->id}.png", 'status' => 'pending']);

        $owner->notify(new StoreDeletionNotice($store->name, now()->addDays(30)));
        DB::table('password_reset_tokens')->insert(['email' => $owner->email, 'token' => 'x', 'created_at' => now()]);

        return (object) compact('store', 'owner', 'cashier', 'sub', 'product');
    });
}

function rowsFor(int $storeId): array
{
    return collect(Schema::getTables())->pluck('name')
        ->filter(fn ($t) => ! in_array($t, ['platform_audit_logs', 'deleted_store_billing'], true) && Schema::hasColumn($t, 'store_id'))
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->where('store_id', $storeId)->count()])
        ->filter()->all();
}

function deletionAdmin(string $role = 'admin'): PlatformAdmin
{
    $admin = PlatformAdmin::create(['name' => 'Del Admin', 'email' => $role.'-del@dokan.test', 'password' => 'correct-horse-battery', 'role' => $role, 'is_active' => true]);
    $admin->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => ['a'], 'two_factor_confirmed_at' => now()])->save();

    return $admin;
}

test('an admin deletes a store: every record, account, file and session goes; payments are archived; other stores are untouched', function () {
    Notification::fake();
    $gone = busyStore('Gone Traders');
    $kept = busyStore('Kept Traders');
    Auth::guard('web')->logout();
    Notification::fake();
    Notification::fake();

    expect(rowsFor($gone->store->id))->toHaveKeys(['sales', 'sale_items', 'stock_levels', 'stock_movements', 'customers', 'shifts', 'billing_payments', 'users']);
    $keptBefore = rowsFor($kept->store->id);

    $admin = deletionAdmin();
    // A platform admin's session row whose user_id happens to equal a deleted user's id.
    DB::table('sessions')->insert(['id' => 'platform-'.$gone->cashier->id, 'user_id' => $gone->cashier->id, 'payload' => '', 'last_activity' => time()]);
    $this->actingAs($admin, 'platform')
        ->delete(route('platform.stores.destroy', $gone->store), ['reason' => 'Owner asked to close the account', 'confirm_name' => 'Gone Traders'])
        ->assertRedirect(route('platform.stores.index'))
        ->assertSessionHas('status');

    expect(Store::find($gone->store->id))->toBeNull()
        ->and(rowsFor($gone->store->id))->toBe([])
        ->and(DB::table('users')->whereIn('id', [$gone->owner->id, $gone->cashier->id])->exists())->toBeFalse()
        // Sessions aren't matched by user id: that column can hold a platform admin's id.
        ->and(DB::table('sessions')->where('id', 'platform-'.$gone->cashier->id)->exists())->toBeTrue()
        ->and(DB::table('notifications')->where('notifiable_id', $gone->owner->id)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $gone->owner->email)->exists())->toBeFalse()
        ->and(DB::table('staff_branches')->where('user_id', $gone->cashier->id)->exists())->toBeFalse()
        ->and(DB::table('product_images')->where('product_id', $gone->product->id)->exists())->toBeFalse()
        ->and(DB::table('sale_payments')->whereNotIn('sale_id', DB::table('sales')->select('id'))->exists())->toBeFalse();

    Storage::disk('public')->assertMissing("products/rice-{$gone->store->id}.jpg");
    Storage::disk('public')->assertMissing("logos/{$gone->store->id}.png");
    Storage::disk('local')->assertMissing("manual-payments/{$gone->store->id}.png");

    // The other store is exactly as it was, files included.
    expect(rowsFor($kept->store->id))->toBe($keptBefore);
    Storage::disk('public')->assertExists("products/rice-{$kept->store->id}.jpg");
    Storage::disk('public')->assertExists("logos/{$kept->store->id}.png");
    Storage::disk('local')->assertExists("manual-payments/{$kept->store->id}.png");

    $archive = DB::table('deleted_store_billing')->where('store_id', $gone->store->id)->first();
    expect($archive->store_name)->toBe('Gone Traders')
        ->and($archive->owner_email)->toBe($gone->owner->email)
        ->and($archive->deleted_by)->toBe('Del Admin')
        ->and(collect(json_decode($archive->payments, true))->pluck('invoice_number')->all())->toBe(['BILL-'.$gone->store->id]);

    $log = PlatformAuditLog::where('action', 'store.deleted')->sole();
    expect($log->platform_admin_id)->toBe($admin->id)
        ->and($log->description)->toContain('Gone Traders')->toContain('Owner asked to close the account')
        ->and($log->meta['store_id'])->toBe($gone->store->id);
});

test('deleting needs the admin role, a reason and the store name typed exactly', function () {
    Notification::fake();
    $s = busyStore('Rahman Traders');
    Auth::guard('web')->logout();
    Notification::fake();

    $this->actingAs(deletionAdmin('support'), 'platform')
        ->delete(route('platform.stores.destroy', $s->store), ['reason' => 'Owner asked to close it', 'confirm_name' => 'Rahman Traders'])
        ->assertForbidden();

    $this->actingAs(deletionAdmin(), 'platform')
        ->delete(route('platform.stores.destroy', $s->store), ['reason' => 'x', 'confirm_name' => 'rahman traders'])
        ->assertSessionHasErrors(['reason', 'confirm_name']);

    expect(Store::find($s->store->id))->not->toBeNull()
        ->and(DB::table('sales')->where('store_id', $s->store->id)->count())->toBe(1);
});

test('a table the deletion doesn\'t know about makes it refuse and roll everything back', function () {
    Notification::fake();
    $s = busyStore('Rahman Traders');
    Auth::guard('web')->logout();
    Notification::fake();

    Schema::create('future_things', function ($table) {
        $table->id();
        $table->unsignedBigInteger('store_id');
    });
    DB::table('future_things')->insert(['store_id' => $s->store->id]);

    expect(fn () => app(StoreDeletion::class)->delete($s->store, 'test', 'test'))
        ->toThrow(RuntimeException::class, 'future_things');

    expect(Store::find($s->store->id))->not->toBeNull()
        ->and(DB::table('sales')->where('store_id', $s->store->id)->count())->toBe(1)
        ->and(DB::table('deleted_store_billing')->count())->toBe(0);
    Storage::disk('public')->assertExists("products/rice-{$s->store->id}.jpg");
});

test('the store page shows what deletion would remove and when automatic deletion is due', function () {
    Notification::fake();
    config(['retention.prune_enabled' => true]);
    $this->travelTo(now()->startOfDay()->addHours(6));
    $s = busyStore('Rahman Traders', ['status' => 'suspended', 'current_period_end' => today()->subDays(47), 'grace_ends_at' => today()->subDays(40)]);
    Auth::guard('web')->logout();
    Notification::fake();

    $this->actingAs(deletionAdmin(), 'platform')->get(route('platform.stores.show', $s->store))
        ->assertInertia(fn ($page) => $page
            ->where('deletion.read_only_days', 40)
            ->where('deletion.warned', null)
            ->where('deletion.deletes_on', today()->addDays(50)->format('d M Y'))
            ->missing('contents'));

    $this->get(route('platform.stores.show', $s->store), [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion(),
        'X-Inertia-Partial-Component' => 'Platform/Stores/Show', 'X-Inertia-Partial-Data' => 'contents',
    ])->assertJsonPath('props.contents.sales', 1)->assertJsonPath('props.contents.users', 2);
});

/* ---------- Automatic pruning ---------- */

test('suspension time is recorded when a store goes read-only and cleared when it pays', function () {
    Notification::fake();
    $s = busyStore('Rahman Traders', ['current_period_end' => today()->subDays(10)]);

    $s->sub->advance();
    expect($s->sub->fresh()->status)->toBe('suspended')
        ->and($s->sub->fresh()->suspended_at->toDateString())->toBe(today()->subDays(3)->toDateString());

    $s->sub->update(['status' => 'active', 'current_period_end' => today()->addMonth()]);
    expect($s->sub->fresh()->suspended_at)->toBeNull();
});

test('unpaid stores are warned at 60 and 83 days and deleted at 90, never sooner than 7 days after the last warning', function () {
    Notification::fake();
    config(['retention.prune_enabled' => true]);
    $this->travelTo(now()->startOfDay()->addHours(6));
    $s = busyStore('Rahman Traders', ['status' => 'suspended', 'current_period_end' => today()->subDays(7), 'grace_ends_at' => today()]);
    $paying = busyStore('Paying Traders');
    Auth::guard('web')->logout();
    Notification::fake();
    $s->sub->refresh();
    expect($s->sub->suspended_at)->not->toBeNull();

    $this->artisan('stores:prune')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(60)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    Notification::assertSentTo($s->owner, StoreDeletionNotice::class, fn ($n) => $n->toArray($s->owner)['title'] === 'Your store will be deleted on '.today()->addDays(30)->format('d M Y'));
    expect($s->store->fresh()->deletion_warned_days)->toBe(60);

    // Running again the same day sends nothing new.
    $this->artisan('stores:prune')->assertSuccessful();
    Notification::assertSentToTimes($s->owner, StoreDeletionNotice::class, 1);

    $this->travel(23)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    Notification::assertSentToTimes($s->owner, StoreDeletionNotice::class, 2);
    expect($s->store->fresh()->deletion_warned_days)->toBe(83);

    $this->travel(6)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    expect(Store::find($s->store->id))->not->toBeNull();

    $this->travel(1)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    expect(Store::find($s->store->id))->toBeNull()
        ->and(Store::find($paying->store->id))->not->toBeNull()
        ->and(PlatformAuditLog::where('action', 'store.deleted')->sole()->description)->toContain('automatic');
});

test('a store already long unpaid when pruning is switched on gets its final warning first and a full week to act', function () {
    Notification::fake();
    $this->travelTo(now()->startOfDay()->addHours(6));
    $s = busyStore('Rahman Traders', ['status' => 'suspended', 'current_period_end' => today()->subDays(207), 'grace_ends_at' => today()->subDays(200)]);
    Auth::guard('web')->logout();
    Notification::fake();

    // Off: only a preview, nothing sent or deleted.
    $this->artisan('stores:prune')->expectsOutputToContain('Store pruning is off')->expectsOutputToContain('would warn')->assertSuccessful();
    Notification::assertNothingSent();

    config(['retention.prune_enabled' => true]);
    $this->artisan('stores:prune')->assertSuccessful();
    Notification::assertSentToTimes($s->owner, StoreDeletionNotice::class, 1);
    expect($s->store->fresh()->deletion_warned_days)->toBe(83);

    $this->travel(6)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    expect(Store::find($s->store->id))->not->toBeNull();

    $this->travel(1)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    expect(Store::find($s->store->id))->toBeNull();
});

test('paying resets the clock: old warnings don\'t count towards a later suspension', function () {
    Notification::fake();
    config(['retention.prune_enabled' => true]);
    $this->travelTo(now()->startOfDay()->addHours(6));
    $s = busyStore('Rahman Traders', ['status' => 'suspended', 'current_period_end' => today()->subDays(90), 'grace_ends_at' => today()->subDays(83)]);
    Auth::guard('web')->logout();
    Notification::fake();

    $this->artisan('stores:prune')->assertSuccessful();
    expect($s->store->fresh()->deletion_warned_days)->toBe(83);

    // Pays, then lapses again 10 days later.
    $s->sub->refresh()->update(['status' => 'active', 'current_period_end' => today()->addDays(1)]);
    $this->travel(10)->days();
    $s->sub->refresh()->advance();
    expect($s->sub->status)->toBe('suspended');

    $this->travel(20)->days();
    $this->artisan('stores:prune')->assertSuccessful();
    expect(Store::find($s->store->id))->not->toBeNull();
    Notification::assertSentToTimes($s->owner, StoreDeletionNotice::class, 1);
});

test('stores:delete deletes one store from the command line, with a reason and the name typed', function () {
    $doomed = busyStore('Doomed Shop');
    $other = busyStore('Other Shop');
    Auth::guard('web')->logout();

    // Messages its staff sent through the contact form go too; others stay.
    DB::table('contact_messages')->insert([
        ['name' => 'Owner', 'email' => $doomed->owner->email, 'subject' => 'Help', 'message' => 'Hi', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'Other', 'email' => $other->owner->email, 'subject' => 'Help', 'message' => 'Hi', 'created_at' => now(), 'updated_at' => now()],
    ]);

    // A wrong name deletes nothing.
    $this->artisan('stores:delete', ['store' => $doomed->store->id, '--reason' => 'Asked to close the account'])
        ->expectsQuestion('This cannot be undone. Type the store name to confirm', 'Doomed')
        ->assertFailed();
    expect(Store::find($doomed->store->id))->not->toBeNull();

    // Without a terminal it needs --force and a reason.
    $this->artisan('stores:delete', ['store' => $doomed->store->id, '--force' => true, '--no-interaction' => true])->assertFailed();
    $this->artisan('stores:delete', ['store' => 999999])->assertFailed();

    $this->artisan('stores:delete', ['store' => $doomed->store->id, '--reason' => 'Asked to close the account'])
        ->expectsQuestion('This cannot be undone. Type the store name to confirm', 'Doomed Shop')
        ->assertSuccessful();

    expect(Store::find($doomed->store->id))->toBeNull()
        ->and(rowsFor($doomed->store->id))->toBe([])
        ->and(DB::table('contact_messages')->pluck('email')->all())->toBe([$other->owner->email])
        ->and(rowsFor($other->store->id))->not->toBe([])
        ->and(PlatformAuditLog::where('action', 'store.deleted')->first()->description)->toContain('command line (stores:delete)');
});
