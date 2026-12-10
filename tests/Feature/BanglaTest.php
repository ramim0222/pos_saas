<?php

/*
 * Phase 12: Bangla beyond the till. Server messages follow the signed-in
 * person's language, notices are written in each recipient's language, and
 * receipts print in the store's receipt language.
 */

use App\Models\Branch;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\StaffInvitation;
use App\Notifications\StoreAlert;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Support\CurrentStore;
use Illuminate\Support\Facades\Notification;

/** An owner (in the given language) with a branch, settings and tea in stock. */
function banglaShop(string $locale = 'bn'): object
{
    $owner = User::factory()->create(['role' => 'owner', 'locale' => $locale]);
    test()->actingAs($owner);

    $main = Branch::create(['name' => 'Main', 'is_active' => true]);
    $owner->branches()->attach($main->id);
    StoreSetting::create(['store_name' => 'Corner Shop', 'tax_inclusive' => false, 'tax_classes' => StoreSetting::DEFAULT_TAX_CLASSES]);
    $tea = Product::create([
        'name' => 'Tea', 'sku' => 'TEA', 'unit_type' => 'pcs', 'tax_class' => 'zero',
        'status' => 'active', 'price' => 100, 'reorder_point' => 0,
    ]);
    StockService::receive($tea->id, null, $main->id, 20, 60, 'purchase_receipt');

    return (object) ['owner' => $owner, 'main' => $main, 'tea' => $tea];
}

test('validation errors and server messages follow the person\'s language', function () {
    $t = banglaShop('bn');

    $this->post(route('admin.customers.store'), ['phone' => '01711111111'])
        ->assertSessionHasErrors(['name' => 'নাম দিতে হবে।']);

    // A message the app writes itself.
    $this->postJson(route('admin.pos.checkout'), [
        'client_ref' => 'x1', 'items' => [['product_id' => $t->tea->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 100]],
    ])->assertStatus(422)->assertJsonPath('errors.shift.0', 'আগে একটি শিফট খুলুন।');

    // Slug flashes are worded on the page; sentences come translated.
    $this->post(route('admin.customers.store'), ['name' => 'Rahim', 'phone' => '01711111112'])->assertSessionHas('status', 'customer-created');
});

test('English stays English, and an unknown language falls back to English', function () {
    $t = banglaShop('en');

    $this->post(route('admin.customers.store'), ['phone' => '01711111111'])
        ->assertSessionHasErrors(['name' => 'The name field is required.']);

    $t->owner->forceFill(['locale' => 'fr'])->save();
    $this->post(route('admin.customers.store'), ['phone' => '01711111111'])
        ->assertSessionHasErrors(['name' => 'The name field is required.']);
    expect($t->owner->preferredLocale())->toBe('en');
});

test('a sale message with details comes back in Bangla', function () {
    $t = banglaShop('bn');
    ShiftService::open($t->owner, $t->main->id, 0);

    $this->postJson(route('admin.pos.checkout'), [
        'client_ref' => 'x2',
        'items' => [['product_id' => $t->tea->id, 'quantity' => 50]],
        'payments' => [['method' => 'cash', 'amount' => 5000]],
    ])->assertStatus(422)->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors, JSON_UNESCAPED_UNICODE), 'Main-এ Tea-এর মাত্র 20টি স্টকে আছে।'));
});

test('each person\'s bell entry is written in their own language', function () {
    $t = banglaShop('bn');
    $manager = User::factory()->create(['role' => 'manager', 'locale' => 'en']);

    foreach ([$t->owner, $manager] as $user) {
        $user->notify(new StoreAlert(
            kind: 'low_stock',
            title: ['Low stock: :name', ['name' => 'Tea']],
            body: [':name (:sku) is down to :stock across all branches; it reorders at :reorder.', ['name' => 'Tea', 'sku' => 'TEA', 'stock' => 2, 'reorder' => 5]],
        ));
    }

    expect($t->owner->notifications()->first()->data['title'])->toBe('স্টক কম: Tea');
    expect($t->owner->notifications()->first()->data['body'])->toBe('Tea (TEA) সব শাখা মিলিয়ে 2-এ নেমেছে; রিঅর্ডার পয়েন্ট 5।');
    expect($manager->notifications()->first()->data['title'])->toBe('Low stock: Tea');
    // Plain text still works, as before.
    expect(StoreAlert::say('As is'))->toBe('As is');
    expect(StoreAlert::say([['Gross profit: :profit.', ['profit' => '৳ 5.00']], ['Best sellers: :list.', ['list' => 'Tea']]]))
        ->toBe('Gross profit: ৳ 5.00. Best sellers: Tea.');
});

test('new staff start in the language of the person who invited them', function () {
    Notification::fake();
    $t = banglaShop('bn');
    CurrentStore::run($t->owner->store, fn () => Subscription::current()?->update(['plan' => 'Pro']));

    $this->post(route('admin.staff.invite'), [
        'name' => 'Nadia', 'email' => 'nadia@example.com', 'role' => 'cashier', 'branch_ids' => [$t->main->id],
    ])->assertSessionHasNoErrors()->assertSessionHas('status', 'nadia@example.com-এ আমন্ত্রণ পাঠানো হয়েছে।');

    $nadia = User::where('email', 'nadia@example.com')->firstOrFail();
    expect($nadia->locale)->toBe('bn');
    Notification::assertSentTo($nadia, StaffInvitation::class, fn ($n, $channels, $notifiable, $locale) => $locale === 'bn');
});

test('receipts print in the store\'s receipt language, whatever the cashier uses', function () {
    $t = banglaShop('en');
    ShiftService::open($t->owner, $t->main->id, 0);

    $this->post(route('admin.settings.receipt'), ['receipt_logo_enabled' => false, 'receipt_locale' => 'xx'])
        ->assertSessionHasErrors('receipt_locale');
    $this->post(route('admin.settings.receipt'), ['receipt_logo_enabled' => false, 'receipt_paper' => '58', 'receipt_locale' => 'bn'])
        ->assertSessionHasNoErrors();
    expect(StoreSetting::current()->receipt_locale)->toBe('bn');

    $sale = $this->postJson(route('admin.pos.checkout'), [
        'client_ref' => 'r1', 'items' => [['product_id' => $t->tea->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 100]],
    ])->assertOk()->json('sale');

    $this->get(route('admin.sales.receipt', $sale['id']))->assertInertia(fn ($page) => $page
        ->component('Admin/Sales/Receipt')
        ->where('store.locale', 'bn')
        ->where('store.bangla_digits', false));
    $this->get(route('admin.pos.index'))->assertInertia(fn ($page) => $page->where('settings.receipt_locale', 'bn'));

    // Bangla digits are a separate choice, and only apply to a Bangla receipt.
    $this->post(route('admin.settings.receipt'), ['receipt_logo_enabled' => false, 'receipt_locale' => 'bn', 'receipt_bangla_digits' => true])
        ->assertSessionHasNoErrors();
    $this->get(route('admin.sales.receipt', $sale['id']))->assertInertia(fn ($page) => $page->where('store.bangla_digits', true));
    $this->get(route('admin.pos.index'))->assertInertia(fn ($page) => $page->where('settings.receipt_bangla_digits', true));

    $this->post(route('admin.settings.receipt'), ['receipt_logo_enabled' => false, 'receipt_locale' => 'en'])->assertSessionHasNoErrors();
    $this->get(route('admin.sales.receipt', $sale['id']))->assertInertia(fn ($page) => $page->where('store.bangla_digits', false));
    $this->get(route('admin.pos.index'))->assertInertia(fn ($page) => $page->where('settings.receipt_bangla_digits', false));
});

test('the invitation page and its messages use the invited person\'s language', function () {
    $shop = banglaShop();
    $invitee = User::factory()->create([
        'store_id' => $shop->owner->store_id, 'role' => 'cashier', 'staff_status' => 'invited', 'locale' => 'bn',
    ]);
    auth()->logout();

    $link = URL::temporarySignedRoute('invitation.show', now()->addHour(), ['user' => $invitee->id]);
    $this->get($link)->assertInertia(fn ($page) => $page->component('Auth/AcceptInvitation')->where('language', 'bn'));

    $this->post($link, ['password' => 'Long-enough-9', 'password_confirmation' => 'Other-value-9'])
        ->assertSessionHasErrors(['password' => 'পাসওয়ার্ড নিশ্চিতকরণ মেলেনি।']);
});

test('a settings tab can be linked to directly', function () {
    banglaShop('en');

    $this->get(route('admin.settings.index', ['tab' => 'receipt']))->assertOk();
});

test('visitors choose the website\'s language, and a new owner keeps it', function () {
    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('language', 'en'));

    $this->put(route('language'), ['locale' => 'xx'])->assertSessionHasErrors('locale');
    $this->put(route('language'), ['locale' => 'bn'])->assertSessionHasNoErrors();

    $this->get(route('pricing'))->assertInertia(fn ($page) => $page->where('language', 'bn'));
    // Server messages follow it too.
    $this->post('/register', ['email' => 'not-an-email'])->assertSessionHasErrors(['name' => 'নাম দিতে হবে।']);
    // The platform area stays English.
    $this->get(route('platform.login'))->assertInertia(fn ($page) => $page->where('language', 'en'));
    $this->post(route('platform.login.store'), [])->assertSessionHasErrors(['email' => 'The email field is required.']);

    $this->post('/register', [
        'name' => 'Salma Akter', 'store_name' => 'Salma Fashion', 'email' => 'salma@example.com', 'phone' => '01700000001',
        'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1',
    ])->assertRedirect();
    expect(User::where('email', 'salma@example.com')->value('locale'))->toBe('bn');

    // Signed in, the switch is the account's own setting; the visitor route is for guests.
    $this->put(route('language'), ['locale' => 'en'])->assertRedirect();
    expect(User::where('email', 'salma@example.com')->value('locale'))->toBe('bn');
});
