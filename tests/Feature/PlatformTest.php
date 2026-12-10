<?php

/*
 * Phase 5: the platform admin. Separate accounts and guard, mandatory 2FA,
 * real platform numbers, stores and subscriptions, payment review, plans,
 * the contact inbox, the team, the audit log, and audited sign-in as owner.
 */

use App\Http\Controllers\Platform\Auth\LoginController;
use App\Models\ActivityLog;
use App\Models\BillingPayment;
use App\Models\ContactMessage;
use App\Models\ManualPaymentSubmission;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PlatformPasswordLink;
use App\Platform\Impersonation;
use App\Support\Activity;
use App\Support\CurrentStore;
use App\Support\Plans;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;

const PLATFORM_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

function platformMember(string $role = 'admin', bool $twoFactor = true, array $attributes = []): PlatformAdmin
{
    $admin = PlatformAdmin::create($attributes + [
        'name' => ucfirst($role).' Person',
        'email' => $role.fake()->unique()->numberBetween(1, 99999).'@dokan.test',
        'password' => 'correct-horse-battery',
        'role' => $role,
        'is_active' => true,
    ]);

    if ($twoFactor) {
        $admin->forceFill([
            'two_factor_secret' => PLATFORM_SECRET,
            'two_factor_recovery_codes' => ['aaaaa-bbbbb', 'ccccc-ddddd'],
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $admin;
}

/**
 * The test app keeps one auth manager across requests, and actingAs() or the
 * auth:platform middleware make "platform" the default guard. Real requests
 * start on "web"; this puts the test back there before a store-admin request.
 */
function storeSide(): void
{
    Auth::shouldUse('web');
}

function signInPlatform(?PlatformAdmin $admin = null): PlatformAdmin
{
    $admin ??= platformMember();
    test()->actingAs($admin, 'platform');

    return $admin;
}

function totp(int $offsetSteps = 0): string
{
    $engine = new Google2FA;

    return $engine->oathTotp(PLATFORM_SECRET, $engine->getTimestamp() + $offsetSteps);
}

/** A store with an owner and a subscription, made without anyone signed in. */
function shop(array $subscription = [], string $name = 'Rahman Traders'): array
{
    $store = Store::factory()->create(['name' => $name]);
    $owner = User::factory()->forStore($store)->create(['role' => 'owner']);
    $store->update(['owner_id' => $owner->id]);

    $sub = CurrentStore::run($store, fn () => Subscription::create($subscription + [
        'plan' => 'Starter',
        'billing_cycle' => 'monthly',
        'amount' => 999,
        'status' => 'active',
        'current_period_start' => today()->subDays(10),
        'current_period_end' => today()->addDays(20),
    ]));

    return [$store->fresh(), $owner, $sub];
}

beforeEach(fn () => Cache::flush());

// --- Accounts, guard and 2FA ---------------------------------------------------

test('store users and platform staff are separate: neither can open the other area', function () {
    [, $owner] = shop();

    $this->actingAs($owner)->get('/platform')->assertRedirect(route('platform.login'));
    $this->get('/platform/stores')->assertRedirect(route('platform.login'));

    Auth::guard('web')->logout();
    signInPlatform();
    storeSide();
    $this->get('/admin/dashboard')->assertRedirect(route('login'));
});

test('signing in takes a password and then an authenticator code', function () {
    $admin = platformMember();

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery'])
        ->assertRedirect(route('platform.two-factor.challenge'));
    $this->assertGuest('platform');

    $this->post('/platform/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
    $this->assertGuest('platform');

    $this->post('/platform/two-factor-challenge', ['code' => totp()])->assertRedirect(route('platform.dashboard'));
    $this->assertAuthenticatedAs($admin, 'platform');
    expect(PlatformAuditLog::where('action', 'login')->where('platform_admin_id', $admin->id)->exists())->toBeTrue();
});

test('an authenticator code works only once', function () {
    $admin = platformMember();
    $code = totp();

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery']);
    $this->post('/platform/two-factor-challenge', ['code' => $code])->assertRedirect(route('platform.dashboard'));
    $this->post('/platform/logout');

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery']);
    $this->post('/platform/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest('platform');
});

test('a recovery code signs in once', function () {
    $admin = platformMember();

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery']);
    $this->post('/platform/two-factor-challenge', ['recovery_code' => 'aaaaa-bbbbb'])->assertRedirect(route('platform.dashboard'));
    expect($admin->fresh()->two_factor_recovery_codes)->toBe(['ccccc-ddddd']);

    $this->post('/platform/logout');
    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery']);
    $this->post('/platform/two-factor-challenge', ['recovery_code' => 'aaaaa-bbbbb'])->assertSessionHasErrors('recovery_code');
});

test('the code step can not be reached or reused without a fresh password check', function () {
    $this->get('/platform/two-factor-challenge')->assertRedirect(route('platform.login'));
    $this->post('/platform/two-factor-challenge', ['code' => totp()])->assertRedirect(route('platform.login'));

    $admin = platformMember();
    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery']);
    $this->travel(6)->minutes();
    $this->post('/platform/two-factor-challenge', ['code' => totp()])->assertRedirect(route('platform.login'));
    $this->assertGuest('platform');
});

test('too many wrong passwords lock the sign-in for a while', function () {
    $admin = platformMember();

    foreach (range(1, 5) as $i) {
        $this->post('/platform/login', ['email' => $admin->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    }

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery'])->assertSessionHasErrors('email');
    expect(session()->has(LoginController::PENDING_KEY))->toBeFalse();
});

test('an account without an authenticator must connect one before anything else', function () {
    $admin = platformMember(twoFactor: false);

    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery'])
        ->assertRedirect(route('platform.two-factor.setup'));
    $this->get('/platform/stores')->assertRedirect(route('platform.two-factor.setup'));

    $this->get('/platform/two-factor/setup')->assertInertia(fn (Assert $page) => $page->component('Platform/Auth/TwoFactorSetup')->has('qrCode')->has('secret'));
    $secret = session('platform.two-factor.secret');

    $this->post('/platform/two-factor/setup', ['code' => '123456'])->assertSessionHasErrors('code');

    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->post('/platform/two-factor/setup', ['code' => $code])
        ->assertRedirect(route('platform.account'))
        ->assertSessionHas('recovery_codes', fn ($codes) => count($codes) === 8);

    expect($admin->fresh()->hasTwoFactor())->toBeTrue();
    $this->get('/platform/stores')->assertOk();
});

test('a disabled account can not sign in and is signed out mid-session', function () {
    $admin = platformMember(attributes: ['is_active' => false]);
    $this->post('/platform/login', ['email' => $admin->email, 'password' => 'correct-horse-battery'])->assertSessionHasErrors('email');

    $active = signInPlatform();
    $this->get('/platform')->assertOk();
    $active->update(['is_active' => false]);
    $this->get('/platform')->assertRedirect(route('platform.login'));
    $this->assertGuest('platform');
});

test('platform passwords are reset with an emailed link', function () {
    Notification::fake();
    $admin = platformMember();

    $this->post('/platform/forgot-password', ['email' => $admin->email])->assertSessionHas('status');
    $this->post('/platform/forgot-password', ['email' => 'nobody@dokan.test'])->assertSessionHas('status');

    $token = null;
    Notification::assertSentTo($admin, PlatformPasswordLink::class, function ($n) use (&$token) {
        $token = $n->token;

        return ! $n->invite;
    });

    $this->post('/platform/reset-password', ['token' => $token, 'email' => $admin->email, 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors('password');
    $this->post('/platform/reset-password', ['token' => $token, 'email' => $admin->email, 'password' => 'a-much-longer-password', 'password_confirmation' => 'a-much-longer-password', 'code' => totp()])
        ->assertRedirect(route('platform.login'));

    expect(Hash::check('a-much-longer-password', $admin->fresh()->password))->toBeTrue();
    $this->assertGuest('platform');
});

test('an admin with two-step sign-in needs a code to reset the password', function () {
    $admin = platformMember();
    $broker = Password::broker('platform_admins');
    $new = ['email' => $admin->email, 'password' => 'a-much-longer-password', 'password_confirmation' => 'a-much-longer-password'];

    // A link alone isn't enough: someone who gets into the mailbox can't take over the account.
    $token = $broker->createToken($admin);
    $this->post('/platform/reset-password', $new + ['token' => $token])->assertSessionHasErrors('code');
    $this->post('/platform/reset-password', $new + ['token' => $token, 'code' => '000000'])->assertSessionHasErrors('code');
    expect(Hash::check('correct-horse-battery', $admin->fresh()->password))->toBeTrue();

    // A wrong link never uses up a recovery code.
    $this->post('/platform/reset-password', $new + ['token' => 'not-the-token', 'code' => 'aaaaa-bbbbb'])->assertSessionHasErrors('email');
    expect($admin->fresh()->two_factor_recovery_codes)->toContain('aaaaa-bbbbb');

    // A recovery code works once.
    $this->post('/platform/reset-password', $new + ['token' => $token, 'code' => 'aaaaa-bbbbb'])->assertRedirect(route('platform.login'));
    expect(Hash::check('a-much-longer-password', $admin->fresh()->password))->toBeTrue()
        ->and($admin->fresh()->two_factor_recovery_codes)->not->toContain('aaaaa-bbbbb');
});

test('a new team member without two-step sign-in sets a password with the link alone', function () {
    $admin = platformMember(twoFactor: false);
    $token = Password::broker('platform_admins')->createToken($admin);

    $this->post('/platform/reset-password', ['token' => $token, 'email' => $admin->email, 'password' => 'a-much-longer-password', 'password_confirmation' => 'a-much-longer-password'])
        ->assertRedirect(route('platform.login'));
    expect(Hash::check('a-much-longer-password', $admin->fresh()->password))->toBeTrue();
});

// --- Roles ----------------------------------------------------------------------

test('support can look and review but not change plans, subscriptions or the team', function () {
    [$store] = shop();
    $plan = Plan::where('name', 'Pro')->first();
    signInPlatform(platformMember('support'));

    $this->get('/platform/stores')->assertOk();
    $this->get("/platform/stores/{$store->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->put("/platform/plans/{$plan->id}", ['self_serve' => true, 'featured' => true, 'monthly_price' => 1, 'yearly_price' => 1, 'sort_order' => 1])->assertForbidden();
    $this->put("/platform/stores/{$store->id}/subscription", [])->assertForbidden();
    $this->post('/platform/team', ['name' => 'X', 'email' => 'x@dokan.test', 'role' => 'admin'])->assertForbidden();
});

// --- Overview -------------------------------------------------------------------

test('the overview shows real numbers across stores', function () {
    [$a] = shop(['plan' => 'Starter', 'amount' => 999], 'Alpha');
    [$b] = shop(['plan' => 'Pro', 'billing_cycle' => 'yearly', 'amount' => 24990], 'Beta');
    shop(['status' => 'trial'], 'Gamma');
    shop(['status' => 'active', 'current_period_end' => today()->subDays(20)], 'Delta'); // long unpaid: read-only

    CurrentStore::run($a, fn () => BillingPayment::create([
        'plan' => 'Starter', 'purpose' => 'renewal', 'billing_cycle' => 'monthly', 'amount' => 999,
        'method' => 'bkash', 'status' => 'paid', 'paid_at' => now(), 'invoice_number' => 'BILL-000901',
    ]));
    ContactMessage::create(['name' => 'A', 'email' => 'a@example.com', 'subject' => 'sales', 'message' => 'Hi']);

    signInPlatform();

    $this->get('/platform')->assertInertia(fn (Assert $page) => $page
        ->component('Platform/Dashboard')
        ->where('stats.0.value', 4)
        ->where('stats.1.value', 2)
        ->where('stats.2.value', 3082) // 999 + 24990 / 12
        ->where('stats.3.value', 999)
        ->where('counts.trial', 1)
        ->where('counts.suspended', 1)
        ->where('counts.unreadMessages', 1)
        ->where('attention.0.name', 'Delta')
        ->where('attention.0.status', 'overdue'));

    // Looking caught the long-unpaid store up, without waiting for the scheduler.
    expect(Subscription::acrossStores()->whereHas('store', fn ($q) => $q->where('name', 'Delta'))->value('status'))->toBe('suspended');
});

// --- Stores -----------------------------------------------------------------------

test('stores can be searched and filtered by status and plan', function () {
    shop(['plan' => 'Pro', 'amount' => 2499], 'Karim Pharmacy');
    shop(['status' => 'trial'], 'Nadia Fashion');
    signInPlatform();

    $this->get('/platform/stores?search=pharm')->assertInertia(fn (Assert $page) => $page->has('stores.data', 1)->where('stores.data.0.name', 'Karim Pharmacy'));
    $this->get('/platform/stores?status=trial')->assertInertia(fn (Assert $page) => $page->has('stores.data', 1)->where('stores.data.0.name', 'Nadia Fashion'));
    $this->get('/platform/stores?plan=Pro')->assertInertia(fn (Assert $page) => $page->has('stores.data', 1)->where('stores.data.0.branches', 0));
});

test('a store page shows its people, payments and counts from that store only', function () {
    [$store, $owner] = shop();
    [$other] = shop([], 'Other Store');
    User::factory()->forStore($store)->create(['role' => 'cashier']);
    CurrentStore::run($other, fn () => BillingPayment::create(['plan' => 'Starter', 'amount' => 999, 'method' => 'bkash', 'status' => 'paid', 'paid_at' => now()]));
    signInPlatform();

    $this->get("/platform/stores/{$store->id}")->assertInertia(fn (Assert $page) => $page
        ->component('Platform/Stores/Show')
        ->where('store.owner.email', $owner->email)
        ->where('store.owner.can_impersonate', true)
        ->has('users', 2)
        ->has('payments', 0)
        ->where('subscription.plan', 'Starter'));
});

test('an admin can give a store a custom Enterprise price and new dates, and it is audited', function () {
    [$store, , $sub] = shop(['pending_plan' => 'Pro']);
    signInPlatform();

    $this->put("/platform/stores/{$store->id}/subscription", [
        'plan' => 'Enterprise', 'billing_cycle' => 'monthly', 'status' => 'active',
        'current_period_end' => today()->addDays(45)->toDateString(), 'reason' => 'Signed contract',
    ])->assertSessionHasErrors('amount');

    $this->put("/platform/stores/{$store->id}/subscription", [
        'plan' => 'Enterprise', 'billing_cycle' => 'monthly', 'status' => 'active', 'amount' => 6200,
        'current_period_end' => today()->addDays(45)->toDateString(), 'reason' => 'Signed contract',
    ])->assertSessionHasNoErrors();

    $sub->refresh();
    expect($sub->plan)->toBe('Enterprise')
        ->and($sub->pending_plan)->toBeNull()
        ->and($sub->renewalPrice())->toBe(6200)
        ->and($sub->current_period_end->toDateString())->toBe(today()->addDays(45)->toDateString());

    $log = PlatformAuditLog::where('action', 'subscription.updated')->first();
    expect($log->store_id)->toBe($store->id)
        ->and($log->meta['before']['plan'])->toBe('Starter')
        ->and($log->meta['after']['amount'])->toBe('6200.00')
        ->and($log->description)->toContain('Signed contract');
});

test('extending a store out of read-only reopens it; self-serve plans keep the list price', function () {
    [$store, , $sub] = shop(['status' => 'suspended', 'current_period_end' => today()->subDays(10), 'grace_ends_at' => today()->subDays(3)]);
    signInPlatform();

    $this->put("/platform/stores/{$store->id}/subscription", [
        'plan' => 'Pro', 'billing_cycle' => 'monthly', 'status' => 'trial', 'amount' => 5,
        'current_period_end' => today()->addDays(14)->toDateString(), 'reason' => 'Extra trial after demo',
    ])->assertSessionHasNoErrors();

    $sub->refresh();
    expect($sub->status)->toBe('trial')
        ->and($sub->isReadOnly())->toBeFalse()
        ->and($sub->grace_ends_at)->toBeNull()
        ->and((int) $sub->amount)->toBe(Plans::price('Pro', 'monthly'));

    $this->put("/platform/stores/{$store->id}/subscription", [
        'plan' => 'Pro', 'billing_cycle' => 'monthly', 'status' => 'suspended', 'reason' => 'Chargeback',
    ])->assertSessionHasNoErrors();
    expect($sub->fresh()->isReadOnly())->toBeTrue();
});

// --- Payments ---------------------------------------------------------------------

function manualSubmission(Store $store, array $attributes = []): ManualPaymentSubmission
{
    return CurrentStore::run($store, fn () => ManualPaymentSubmission::create($attributes + [
        'user_id' => $store->owner_id,
        'transaction_id' => 'TXN'.fake()->unique()->numberBetween(1000, 9999),
        'amount' => 999,
        'status' => 'pending',
        'plan' => 'Starter',
        'billing_cycle' => 'monthly',
    ]));
}

test('approving a manual payment on screen renews the store and is audited', function () {
    [$store, , $sub] = shop(['status' => 'grace', 'current_period_end' => today()->subDays(2), 'grace_ends_at' => today()->addDays(5)]);
    $submission = manualSubmission($store);
    signInPlatform(platformMember('support'));

    $this->get('/platform/payments')->assertInertia(fn (Assert $page) => $page->has('submissions.data', 1)->where('submissions.data.0.due', 999));

    $this->post("/platform/payments/manual/{$submission->id}/approve")->assertSessionHasNoErrors();

    expect($submission->fresh()->status)->toBe('approved')
        ->and($sub->fresh()->status)->toBe('active')
        ->and(PlatformAuditLog::where('action', 'payment.approved')->value('store_id'))->toBe($store->id);

    $this->post("/platform/payments/manual/{$submission->id}/approve")->assertSessionHasErrors('status');
});

test('a short manual payment needs an explicit yes, and rejecting tells the owner why', function () {
    [$store] = shop();
    $short = manualSubmission($store, ['amount' => 500]);
    $bad = manualSubmission($store);
    signInPlatform();

    $this->post("/platform/payments/manual/{$short->id}/approve")->assertSessionHasErrors('status');
    expect($short->fresh()->status)->toBe('pending');
    $this->post("/platform/payments/manual/{$short->id}/approve", ['allow_short' => true])->assertSessionHasNoErrors();
    expect($short->fresh()->status)->toBe('approved');

    $this->post("/platform/payments/manual/{$bad->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post("/platform/payments/manual/{$bad->id}/reject", ['reason' => 'Not in our statement'])->assertSessionHasNoErrors();
    expect($bad->fresh()->review_note)->toBe('Not in our statement');
});

test('screenshots open for the platform team and stay private otherwise', function () {
    Storage::fake('local');
    [$store, $owner] = shop();
    $path = UploadedFile::fake()->image('proof.jpg')->store('manual-payments', 'local');
    $submission = manualSubmission($store, ['screenshot_path' => $path]);

    $this->get("/platform/payments/manual/{$submission->id}/screenshot")->assertRedirect(route('platform.login'));
    $this->actingAs($owner)->get("/platform/payments/manual/{$submission->id}/screenshot")->assertRedirect(route('platform.login'));

    signInPlatform();
    $this->get("/platform/payments/manual/{$submission->id}/screenshot")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

// --- Plans ------------------------------------------------------------------------

test('changing a plan updates prices everywhere and is audited', function () {
    $pro = Plan::where('name', 'Pro')->first();
    signInPlatform();

    $this->put("/platform/plans/{$pro->id}", [
        'description' => 'For growing shops', 'self_serve' => true, 'featured' => true,
        'monthly_price' => 2799, 'yearly_price' => 27990, 'max_branches' => 6, 'max_staff' => 20,
        'features' => ['Up to 6 branches', ' ', 'Priority support'], 'sort_order' => 2,
    ])->assertSessionHasNoErrors();

    expect(Plans::price('Pro', 'monthly'))->toBe(2799)
        ->and(Plans::limit('Pro', 'branches'))->toBe(6)
        ->and($pro->fresh()->features)->toBe(['Up to 6 branches', 'Priority support'])
        ->and(PlatformAuditLog::where('action', 'plan.updated')->value('description'))->toContain('monthly price');

    storeSide();
    $this->get('/pricing')->assertInertia(fn (Assert $page) => $page->where('plans.1.monthly', 2799));
});

test('the trial plan stays self-serve and self-serve plans need prices', function () {
    $starter = Plan::where('name', Plans::TRIAL_PLAN)->first();
    $enterprise = Plan::where('name', 'Enterprise')->first();
    signInPlatform();

    $this->put("/platform/plans/{$starter->id}", ['self_serve' => false, 'featured' => false, 'sort_order' => 1])->assertSessionHasErrors('self_serve');
    $this->put("/platform/plans/{$enterprise->id}", ['self_serve' => true, 'featured' => false, 'sort_order' => 3])->assertSessionHasErrors(['monthly_price', 'yearly_price']);
});

// --- Inbox ------------------------------------------------------------------------

test('contact messages land in the inbox, where they can be read and archived', function () {
    $this->post('/contact', ['name' => 'Rafiq', 'email' => 'rafiq@example.com', 'subject' => 'sales', 'message' => 'Price for 5 branches?'])->assertRedirect();
    $message = ContactMessage::first();
    signInPlatform();

    $this->get('/platform/inbox?folder=unread')->assertInertia(fn (Assert $page) => $page->has('messages.data', 1)->where('messages.data.0.read', false));
    $this->post("/platform/inbox/{$message->id}/read");
    expect($message->fresh()->read_at)->not->toBeNull();

    $this->post("/platform/inbox/{$message->id}/archive");
    $this->get('/platform/inbox')->assertInertia(fn (Assert $page) => $page->has('messages.data', 0));
    $this->get('/platform/inbox?folder=archived')->assertInertia(fn (Assert $page) => $page->has('messages.data', 1));
});

test('the contact form is rate limited (B48)', function () {
    $post = fn () => $this->from('/contact')->post('/contact', ['name' => 'Spam', 'email' => 'spam@example.com', 'subject' => 'general', 'message' => 'Buy now']);

    foreach (range(1, 3) as $i) {
        $post()->assertSessionHasNoErrors();
    }

    $post()->assertRedirect('/contact')->assertSessionHasErrors('message');
    expect(ContactMessage::count())->toBe(3);
});

// --- Team -------------------------------------------------------------------------

test('adding a team member emails them a link to set a password', function () {
    Notification::fake();
    signInPlatform();

    $this->post('/platform/team', ['name' => 'Sadia', 'email' => 'sadia@dokan.test', 'role' => 'support'])->assertSessionHasNoErrors();

    $member = PlatformAdmin::where('email', 'sadia@dokan.test')->first();
    expect($member->role)->toBe('support')->and($member->hasTwoFactor())->toBeFalse();
    Notification::assertSentTo($member, PlatformPasswordLink::class, fn ($n) => $n->invite && Password::broker('platform_admins')->tokenExists($member, $n->token));
    expect(PlatformAuditLog::where('action', 'team.added')->exists())->toBeTrue();
});

test('nobody can lock themselves out, and there is always an active admin', function () {
    $me = signInPlatform();
    $support = platformMember('support');

    $this->put("/platform/team/{$me->id}", ['role' => 'support', 'active' => true])->assertSessionHasErrors('status');
    $this->put("/platform/team/{$me->id}", ['role' => 'admin', 'active' => false])->assertSessionHasErrors('status');
    $this->post("/platform/team/{$me->id}/reset-two-factor")->assertSessionHasErrors('status');

    $other = platformMember('admin');
    $this->put("/platform/team/{$other->id}", ['role' => 'admin', 'active' => false])->assertSessionHasNoErrors();
    expect($other->fresh()->is_active)->toBeFalse();

    // Demoting me via another admin would leave none: refused.
    $other->update(['is_active' => true]);
    $this->actingAs($other, 'platform');
    $me->update(['role' => 'admin']);
    $other->update(['role' => 'support']);
    $this->put("/platform/team/{$me->id}", ['role' => 'support', 'active' => true])->assertForbidden();

    $this->actingAs($me, 'platform');
    $this->post("/platform/team/{$support->id}/reset-two-factor")->assertSessionHasNoErrors();
    expect($support->fresh()->hasTwoFactor())->toBeFalse();
});

test('platform:admin creates the first account from the command line', function () {
    $this->artisan('platform:admin', ['email' => 'Owner@Dokan.test', '--name' => 'Founder'])
        ->expectsQuestion('Password (12+ characters)', 'a-very-long-password')
        ->expectsQuestion('Repeat the password', 'a-very-long-password')
        ->assertSuccessful();

    $admin = PlatformAdmin::where('email', 'owner@dokan.test')->first();
    expect($admin->isAdmin())->toBeTrue()->and(Hash::check('a-very-long-password', $admin->password))->toBeTrue();
});

// --- Signing in as the owner ------------------------------------------------------

test('signing in as the owner needs a reason, is logged on both sides, and keeps the owner signed in elsewhere', function () {
    [$store, $owner] = shop();
    $rememberToken = $owner->remember_token;
    $admin = signInPlatform(platformMember('support'));

    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => ''])->assertSessionHasErrors('reason');

    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => 'Help with receipt printer'])
        ->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($owner, 'web');
    $this->assertAuthenticatedAs($admin, 'platform');
    storeSide();
    $this->get('/admin/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('impersonation.admin', $admin->name)
        ->where('impersonation.store', $store->name));

    expect(PlatformAuditLog::where('action', 'impersonation.started')->where('store_id', $store->id)->value('description'))->toContain('Help with receipt printer');
    $storeLog = ActivityLog::acrossStores()->where('store_id', $store->id)->where('action', 'support.access')->first();
    expect($storeLog->description)->toContain($admin->name)->toContain('Help with receipt printer');
    expect(ActivityLog::acrossStores()->where('action', 'login')->exists())->toBeFalse();

    // "Log out" in the store admin ends the support session only.
    storeSide();
    $this->post('/logout')->assertRedirect(route('platform.stores.show', $store->id));
    $this->assertGuest('web');
    $this->assertAuthenticatedAs($admin, 'platform');
    expect($owner->fresh()->remember_token)->toBe($rememberToken)
        ->and(PlatformAuditLog::where('action', 'impersonation.ended')->exists())->toBeTrue();
});

test('a support session can not change the password, pay, change the plan or manage staff', function () {
    [$store, $owner] = shop();
    signInPlatform();
    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => 'Checking stock report']);
    storeSide();

    $this->from('/profile')->patch('/profile', ['name' => 'Hacked', 'email' => 'new@example.com'])->assertSessionHasErrors('status');
    $this->put('/password', ['current_password' => 'password', 'password' => 'x', 'password_confirmation' => 'x'])->assertSessionHasErrors('status');
    $this->post('/admin/billing/pay-now')->assertSessionHasErrors('status');
    $this->post('/admin/billing/change-plan', ['plan' => 'Pro', 'billing_cycle' => 'monthly'])->assertSessionHasErrors('status');
    $this->post('/admin/staff', ['name' => 'X', 'email' => 'x@example.com', 'role' => 'cashier'])->assertSessionHasErrors('status');

    expect($owner->fresh()->name)->not->toBe('Hacked');

    // Ordinary work is allowed, and the store's log says who did it.
    CurrentStore::run($store, fn () => Activity::log('customer.create', 'Added customer Mina', $owner));
    expect(ActivityLog::acrossStores()->where('action', 'customer.create')->value('description'))->toContain('by Dokan support');
});

test('a support session times out, and ends when the platform session does', function () {
    [$store] = shop();
    $admin = signInPlatform();
    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => 'Looking at sales']);

    $this->travel(Impersonation::MINUTES + 1)->minutes();
    storeSide();
    $this->get('/admin/dashboard')->assertRedirect(route('platform.stores.show', $store->id));
    $this->assertGuest('web');
    expect(PlatformAuditLog::where('action', 'impersonation.ended')->value('meta')['why'])->toBe('expired');

    $this->travelBack();
    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => 'Second look']);
    $this->post('/platform/logout');
    $this->assertGuest('web');
    $this->assertGuest('platform');
    storeSide();
    $this->get('/admin/dashboard')->assertRedirect(route('login'));
});

test('signing in as an owner is only possible for an active owner of that store', function () {
    [$store, $owner] = shop();
    $owner->update(['staff_status' => 'suspended']);
    signInPlatform();

    $this->post("/platform/stores/{$store->id}/impersonate", ['reason' => 'Trying anyway'])->assertSessionHasErrors('status');
    $this->assertGuest('web');
});

// --- Audit log ----------------------------------------------------------------------

test('the audit log lists platform actions and filters by store and kind', function () {
    [$store] = shop();
    $admin = signInPlatform();
    PlatformAuditLog::record('payment.approved', 'Approved X', $store);
    PlatformAuditLog::record('plan.updated', 'Changed Pro');

    $this->get('/platform/activity')->assertInertia(fn (Assert $page) => $page->has('logs.data', 2)->where('logs.data.0.admin', $admin->name));
    $this->get("/platform/activity?store={$store->id}")->assertInertia(fn (Assert $page) => $page->has('logs.data', 1));
    $this->get('/platform/activity?action=plan')->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.action', 'plan.updated'));
});
