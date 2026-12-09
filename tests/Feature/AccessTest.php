<?php

/*
 * Phase 1: roles, branch scoping, invitations, sign-up, email verification and the activity log.
 */

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\StaffInvitation;
use App\Support\CurrentStore;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/** A store with two branches and a member of each role; managers and cashiers work only in branch "North". */
function team(): array
{
    $store = Store::factory()->create();

    return CurrentStore::run($store, function () use ($store) {
        $north = Branch::create(['name' => 'North', 'is_active' => true]);
        $south = Branch::create(['name' => 'South', 'is_active' => true]);

        $owner = User::factory()->create(['role' => 'owner']);
        $manager = User::factory()->role('manager')->create();
        $cashier = User::factory()->role('cashier')->create();
        $stock = User::factory()->role('inventory_staff')->create();
        foreach ([$manager, $cashier, $stock] as $member) {
            $member->branches()->attach($north->id);
        }

        $product = \App\Models\Product::create([
            'name' => 'Soap', 'sku' => 'SOAP', 'unit_type' => 'pcs', 'tax_class' => 'zero', 'status' => 'active', 'price' => 100, 'reorder_point' => 1,
        ]);
        $sale = function (Branch $branch, string $number) use ($owner, $product) {
            $sale = Sale::create([
                'sale_number' => $number, 'branch_id' => $branch->id, 'cashier_id' => $owner->id,
                'subtotal' => 100, 'discount_total' => 0, 'tax_total' => 0, 'total' => 100, 'status' => 'completed', 'sold_at' => now(),
            ]);
            \App\Models\SaleItem::create([
                'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 100,
                'discount' => 0, 'tax' => 0, 'line_total' => 100,
            ]);

            return $sale;
        };

        return [
            'store' => $store, 'north' => $north, 'south' => $south,
            'owner' => $owner, 'manager' => $manager, 'cashier' => $cashier, 'stock' => $stock,
            'northSale' => $sale($north, 'N-1'), 'southSale' => $sale($south, 'S-1'),
        ];
    });
}

/* ---------- Roles (B2, B38) ---------- */

test('each role reaches only its own pages', function () {
    $t = team();

    $expect = [
        // page => roles allowed
        'admin.products.index' => ['owner', 'manager', 'stock'],
        'admin.inventory.index' => ['owner', 'manager', 'stock'],
        'admin.purchases.index' => ['owner', 'manager', 'stock'],
        'admin.sales.index' => ['owner', 'manager', 'cashier'],
        'admin.customers.index' => ['owner', 'manager', 'cashier'],
        'admin.reports.index' => ['owner', 'manager'],
        'admin.staff.index' => ['owner', 'manager'],
        'admin.branches.index' => ['owner', 'manager'],
        'admin.billing.index' => ['owner'],
        'admin.settings.index' => ['owner'],
        'admin.sales.export' => ['owner', 'manager'],
        'admin.settings.export' => ['owner'],
    ];

    foreach ($expect as $page => $allowed) {
        foreach (['owner', 'manager', 'cashier', 'stock'] as $role) {
            $status = $this->actingAs($t[$role])->get(route($page))->getStatusCode();
            expect($status)->toBe(in_array($role, $allowed, true) ? 200 : 403, "{$role} on {$page}");
        }
    }
});

test('people who cannot see the dashboard are sent to their first allowed page', function () {
    $t = team();

    $this->actingAs($t['owner'])->get(route('admin.dashboard'))->assertOk();
    $this->actingAs($t['cashier'])->get(route('admin.dashboard'))->assertRedirect(route('admin.pos.index'));
    $this->actingAs($t['stock'])->get(route('admin.dashboard'))->assertRedirect(route('admin.inventory.index'));
});

test('only the owner manages staff, billing and branches', function () {
    $t = team();

    $this->actingAs($t['manager'])->post(route('admin.staff.invite'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'cashier'])->assertForbidden();
    $this->actingAs($t['manager'])->post(route('admin.staff.suspend', $t['cashier']))->assertForbidden();
    $this->actingAs($t['manager'])->post(route('admin.billing.change-plan'), ['plan' => 'Pro', 'billing_cycle' => 'monthly'])->assertForbidden();
    $this->actingAs($t['manager'])->post(route('admin.branches.store'), ['name' => 'East'])->assertForbidden();
    $this->actingAs($t['cashier'])->post(route('admin.sales.refund', $t['northSale']), ['reason' => 'x'])->assertForbidden();
    $this->actingAs($t['stock'])->post(route('admin.purchases.suppliers.store'), ['name' => 'X'])->assertForbidden();

    expect($t['cashier']->fresh()->staff_status)->toBe('active');
});

test('the menu and permissions sent to the page match the role', function () {
    $t = team();

    $this->actingAs($t['cashier'])->get(route('admin.sales.index'))
        ->assertInertia(fn ($page) => $page
            ->where('auth.store.name', $t['store']->name)
            ->where('auth.can', fn ($can) => collect($can)->contains('sales.view')
                && ! collect($can)->contains('products.view')
                && ! collect($can)->contains('sales.refund')));
});

/* ---------- Branch scoping ---------- */

test('managers only see and act on sales in their own branches', function () {
    $t = team();

    $this->actingAs($t['manager'])->get(route('admin.sales.index'))
        ->assertOk()
        ->assertSee('N-1')
        ->assertDontSee('S-1');

    $this->actingAs($t['manager'])->post(route('admin.sales.refund', $t['southSale']), ['reason' => 'Damaged'])->assertNotFound();
    expect($t['southSale']->fresh()->status)->toBe('completed');

    $this->actingAs($t['owner'])->get(route('admin.sales.index'))->assertSee('S-1');
});

test('staff cannot adjust stock in a branch they are not assigned to', function () {
    $t = team();
    $product = CurrentStore::run($t['store'], fn () => \App\Models\Product::create([
        'name' => 'Tea', 'sku' => 'TEA', 'unit_type' => 'pcs', 'tax_class' => 'standard', 'status' => 'active', 'price' => 10, 'reorder_point' => 0,
    ]));

    $this->actingAs($t['stock'])->post(route('admin.inventory.adjust'), [
        'product_id' => $product->id, 'branch_id' => $t['south']->id, 'type' => 'add', 'quantity' => 5, 'reason' => 'correction',
    ])->assertNotFound();

    $this->actingAs($t['stock'])->post(route('admin.inventory.adjust'), [
        'product_id' => $product->id, 'branch_id' => $t['north']->id, 'type' => 'add', 'quantity' => 5, 'reason' => 'correction',
    ])->assertSessionHasNoErrors();
});

/* ---------- Invitations (B24) ---------- */

test('inviting staff emails a signed link, and accepting it sets a password and signs them in', function () {
    Notification::fake();
    $t = team();
    // The team already fills the Starter trial's staff seats.
    CurrentStore::run($t['store'], fn () => Subscription::current()->update(['plan' => 'Pro']));

    $this->actingAs($t['owner'])->post(route('admin.staff.invite'), [
        'name' => 'Nadia', 'email' => 'nadia@example.com', 'role' => 'cashier', 'branch_ids' => [$t['north']->id],
    ])->assertSessionHasNoErrors();

    $invited = User::where('email', 'nadia@example.com')->firstOrFail();
    expect($invited->store_id)->toBe($t['store']->id);
    expect($invited->staff_status)->toBe('invited');

    $link = null;
    Notification::assertSentTo($invited, StaffInvitation::class, function ($notification) use ($invited, &$link) {
        $link = $notification->toMail($invited)->actionUrl;

        return true;
    });

    auth()->logout();

    $this->get($link)->assertOk()->assertInertia(fn ($page) => $page->component('Auth/AcceptInvitation')->where('email', 'nadia@example.com'));

    $this->post($link, ['password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertRedirect(route('admin.dashboard'));

    $invited->refresh();
    expect($invited->staff_status)->toBe('active');
    expect($invited->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($invited);

    // The link can't be used twice.
    auth()->logout();
    $this->get($link)->assertRedirect(route('login'));
});

test('a tampered or expired invitation link is refused', function () {
    $t = team();
    $invited = CurrentStore::run($t['store'], fn () => User::factory()->role('cashier')->create(['staff_status' => 'invited']));
    $other = CurrentStore::run($t['store'], fn () => User::factory()->role('cashier')->create(['staff_status' => 'invited']));

    $link = StaffInvitation::url($invited);
    $this->get(str_replace("/invitation/{$invited->id}", "/invitation/{$other->id}", $link))->assertForbidden();

    $expired = URL::temporarySignedRoute('invitation.show', now()->subMinute(), ['user' => $invited->id]);
    $this->get($expired)->assertForbidden();
});

test('an invited person cannot sign in before accepting', function () {
    $t = team();
    $invited = CurrentStore::run($t['store'], fn () => User::factory()->role('cashier')->create(['staff_status' => 'invited']));

    $this->post('/login', ['email' => $invited->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('an email address can only belong to one account across all stores', function () {
    $a = team();
    $b = team();

    $this->actingAs($b['owner'])->post(route('admin.staff.invite'), [
        'name' => 'Copy', 'email' => $a['cashier']->email, 'role' => 'cashier',
    ])->assertSessionHasErrors('email');
});

/* ---------- Sign-up (B10, B39) ---------- */

test('signing up creates the store, its first branch, a trial and settings', function () {
    $this->post('/register', [
        'name' => 'Salma Akter',
        'store_name' => 'Salma Fashion',
        'branch_name' => 'Dhanmondi',
        'email' => 'salma@example.com',
        'phone' => '01700000001',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertRedirect(route('admin.dashboard', absolute: false));

    $user = User::where('email', 'salma@example.com')->firstOrFail();
    $store = $user->store;

    expect($store->name)->toBe('Salma Fashion');
    expect($store->owner_id)->toBe($user->id);
    expect($user->role)->toBe('owner');

    CurrentStore::run($store, function () use ($user) {
        expect(Branch::pluck('name')->all())->toBe(['Dhanmondi']);
        expect($user->branches()->count())->toBe(1);

        $subscription = Subscription::firstOrFail();
        expect($subscription->status)->toBe('trial');
        expect($subscription->plan)->toBe('Starter');
        // Billing counts days in Dokan's business timezone, not the server's UTC day.
        expect($subscription->trial_ends_at->toDateString())->toBe(\App\Support\Local::businessToday()->addDays(14)->toDateString());

        expect(StoreSetting::value('store_name'))->toBe('Salma Fashion');
    });
});

test('a new owner must verify their email before using the admin area', function () {
    $owner = User::factory()->unverified()->create();

    $this->actingAs($owner)->get(route('admin.dashboard'))->assertRedirect(route('verification.notice'));
});

/* ---------- Activity log (B45) ---------- */

test('signing in and changing things writes the store activity log', function () {
    $t = team();

    $this->post('/login', ['email' => $t['manager']->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($t['manager']);

    $this->post(route('admin.sales.refund', $t['northSale']), ['reason' => 'Damaged box'])->assertSessionHasNoErrors();

    $actions = ActivityLog::withoutGlobalScopes()->where('user_id', $t['manager']->id)->pluck('action')->all();
    expect($actions)->toContain('login');
    expect($actions)->toContain('sale.refund');
    expect(ActivityLog::withoutGlobalScopes()->where('user_id', $t['manager']->id)->value('store_id'))->toBe($t['store']->id);
});
