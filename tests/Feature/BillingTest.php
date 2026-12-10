<?php

/*
 * Phase 4: billing. Plans as data, the subscription lifecycle, read-only
 * access, bKash Tokenized Checkout (confirmed server-side, applied once),
 * renewals and proration, reminders, invoices and manual payments.
 */

use App\Billing\BillingService;
use App\Billing\BkashGateway;
use App\Models\BillingPayment;
use App\Models\Customer;
use App\Models\ManualPaymentSubmission;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionNotice;
use App\Support\Local;
use App\Support\Plans;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function billingOwner(): User
{
    $owner = User::factory()->create(['role' => 'owner']);
    test()->actingAs($owner);

    return $owner;
}

/** A subscription in the signed-in owner's store. */
function subscription(array $attributes = []): Subscription
{
    Subscription::query()->delete();

    return Subscription::create($attributes + [
        'plan' => 'Starter',
        'billing_cycle' => 'monthly',
        'amount' => 999,
        'status' => 'active',
        'current_period_start' => today()->subDays(10),
        'current_period_end' => today()->addDays(20),
    ]);
}

/** Real Tokenized gateway, talking to a faked bKash. */
function useBkash(string $executeStatus = 'Completed', ?string $queryStatus = null, ?string $paidAmount = null): void
{
    config(['services.bkash' => [
        'driver' => 'tokenized',
        'base_url' => 'https://bkash.test/v1.2.0-beta',
        'app_key' => 'test-app-key',
        'app_secret' => 'test-app-secret',
        'username' => 'test-user',
        'password' => 'test-pass',
        'manual_number' => '01700-000000',
    ]]);
    app()->forgetInstance(BkashGateway::class);
    Cache::flush();

    $amounts = new ArrayObject;
    $result = function (HttpRequest $request, string $status) use ($amounts, $paidAmount) {
        $id = $request['paymentID'];

        return $status === 'error'
            ? Http::response(['statusCode' => '2117', 'statusMessage' => 'Payment execution already been called before'])
            : Http::response([
                'paymentID' => $id,
                'transactionStatus' => $status,
                'trxID' => $status === 'Completed' ? "TRX{$id}" : null,
                'amount' => $paidAmount ?? $amounts[$id] ?? '0.00',
                'statusCode' => '0000',
            ]);
    };

    Http::fake([
        '*/tokenized/checkout/token/grant' => Http::response(['id_token' => 'token-1', 'expires_in' => 3600]),
        '*/tokenized/checkout/create' => function (HttpRequest $request) use ($amounts) {
            $id = 'PAY'.(count($amounts) + 1);
            $amounts[$id] = $request['amount'];

            return Http::response(['paymentID' => $id, 'bkashURL' => "https://bkash.test/pay/{$id}", 'statusCode' => '0000']);
        },
        '*/tokenized/checkout/execute' => fn (HttpRequest $request) => $result($request, $executeStatus),
        '*/tokenized/checkout/payment/status' => fn (HttpRequest $request) => $result($request, $queryStatus ?? $executeStatus),
    ]);
}

function bkashReturns(string $paymentId, string $status = 'success')
{
    return test()->get(route('billing.bkash.callback', ['paymentID' => $paymentId, 'status' => $status]));
}

/* ---------- Plans ---------- */

test('prices and limits come from the plans table', function () {
    Plan::where('name', 'Pro')->update(['monthly_price' => 2999]);
    Plans::flush();
    Plan::where('name', 'Starter')->first()->update(['max_branches' => 2]);

    expect(Plans::price('Pro', 'monthly'))->toBe(2999)
        ->and(Plans::price('Pro', 'yearly'))->toBe(24990)
        ->and(Plans::limit('Starter', 'branches'))->toBe(2)
        ->and(Plans::limit('Enterprise', 'staff'))->toBeNull()
        ->and(Plans::isSelfServe('Enterprise'))->toBeFalse();

    $this->get(route('pricing'))->assertInertia(fn (Assert $page) => $page
        ->where('plans.1.name', 'Pro')
        ->where('plans.1.monthly', 2999)
        ->where('plans.2.custom', true));
});

/* ---------- Lifecycle and access (B7) ---------- */

test('a trial runs into a seven-day grace period and then the store is read-only', function () {
    Carbon::setTestNow('2027-01-01 09:00');
    billingOwner();
    $this->get(route('admin.billing.index'))->assertOk();

    $this->travelTo(Carbon::parse('2027-01-15 09:00'));
    $this->get(route('admin.billing.index'))->assertInertia(fn (Assert $page) => $page
        ->where('subscription.status', 'grace')
        ->where('subscription.days_left', 7)
        ->where('auth.subscription.read_only', false));

    $this->travelTo(Carbon::parse('2027-01-22 09:00'));
    $this->get(route('admin.billing.index'))->assertInertia(fn (Assert $page) => $page
        ->where('subscription.status', 'suspended')
        ->where('auth.subscription.read_only', true));

    expect(Subscription::first()->grace_ends_at->toDateString())->toBe('2027-01-22');
});

test('a read-only store can look at everything but change nothing except billing', function () {
    billingOwner();
    subscription(['status' => 'suspended', 'current_period_end' => today()->subDays(8), 'grace_ends_at' => today()->subDay()]);

    $this->get(route('admin.products.index'))->assertOk();
    $this->get(route('admin.sales.export'))->assertOk();

    $this->post(route('admin.customers.store'), ['name' => 'Rahim', 'phone' => '01711111111'])
        ->assertSessionHasErrors('billing');
    $this->postJson(route('admin.customers.store'), ['name' => 'Rahim', 'phone' => '01711111111'])
        ->assertStatus(402)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'read-only'));

    // Nothing sends SMS yet, so asking for SMS reminders leaves them off.
    $this->post(route('admin.billing.reminders'), ['reminder_email' => true, 'reminder_sms' => true, 'reminder_days_before' => 5])
        ->assertSessionHasNoErrors();

    expect(Customer::count())->toBe(0)
        ->and(Subscription::first()->reminder_days_before)->toBe(5)
        ->and(Subscription::first()->reminder_sms)->toBeFalse();
});

test('the grace period keeps full access', function () {
    billingOwner();
    subscription(['status' => 'grace', 'current_period_end' => today()->subDays(2), 'grace_ends_at' => today()->addDays(5)]);

    $this->post(route('admin.customers.store'), ['name' => 'Rahim', 'phone' => '01711111111'])
        ->assertSessionHasNoErrors();

    expect(Customer::count())->toBe(1);
});

/* ---------- Online checkout ---------- */

test('a bKash renewal is confirmed with bKash, extends from the renewal date and applies only once', function () {
    useBkash();
    billingOwner();
    $sub = subscription();
    $oldEnd = $sub->current_period_end->copy();

    $this->post(route('admin.billing.pay-now'))->assertRedirect('https://bkash.test/pay/PAY1');

    $payment = BillingPayment::firstOrFail();
    expect($payment->status)->toBe('pending')
        ->and((int) $payment->amount)->toBe(999)
        ->and($payment->gateway_payment_id)->toBe('PAY1');

    bkashReturns('PAY1')->assertRedirect(route('admin.billing.index'))->assertSessionHas('status');

    $sub->refresh();
    $payment->refresh();
    expect($sub->status)->toBe('active')
        ->and($sub->current_period_end->toDateString())->toBe($oldEnd->copy()->addMonthNoOverflow()->toDateString())
        ->and($payment->status)->toBe('paid')
        ->and($payment->transaction_id)->toBe('TRXPAY1')
        ->and($payment->invoice_number)->toBe('BILL-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT))
        ->and($payment->period_start->toDateString())->toBe($oldEnd->toDateString());

    // The same return link again, or a forged one, changes nothing.
    bkashReturns('PAY1');
    bkashReturns('PAY1', 'failure');
    bkashReturns('NOT-A-PAYMENT')->assertSessionHasErrors('billing');

    expect($sub->fresh()->current_period_end->toDateString())->toBe($oldEnd->copy()->addMonthNoOverflow()->toDateString())
        ->and($payment->fresh()->status)->toBe('paid');
    Http::assertSentCount(3); // token, create, one execute
});

test('the return link saying success is not enough: bKash must report the payment completed', function () {
    useBkash('Failed');
    billingOwner();
    $sub = subscription();
    $end = $sub->current_period_end->toDateString();

    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1')->assertSessionHasErrors('billing');

    expect(BillingPayment::first()->status)->toBe('failed')
        ->and($sub->fresh()->current_period_end->toDateString())->toBe($end);
});

test('when execute errors, a status query confirms the payment', function () {
    useBkash('error', 'Completed');
    billingOwner();
    subscription();

    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1');

    expect(BillingPayment::first()->status)->toBe('paid');
});

test('a payment for a different amount does not activate anything', function () {
    useBkash(paidAmount: '1.00');
    billingOwner();
    $sub = subscription();
    $end = $sub->current_period_end->toDateString();

    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1');

    expect(BillingPayment::first()->status)->toBe('failed')
        ->and($sub->fresh()->current_period_end->toDateString())->toBe($end);
});

test('cancelling at bKash records a failed payment without executing it', function () {
    useBkash();
    billingOwner();
    subscription();

    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1', 'cancel')->assertSessionHasErrors('billing');

    expect(BillingPayment::first()->status)->toBe('failed');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/execute'));
});

test('paying in the trial keeps the trial days, in grace counts from the old renewal date, and when read-only from today', function () {
    useBkash();
    billingOwner();

    subscription(['status' => 'trial', 'current_period_end' => today()->addDays(5), 'trial_ends_at' => today()->addDays(5)]);
    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1');
    expect(Subscription::first()->current_period_end->toDateString())->toBe(today()->addDays(5)->addMonthNoOverflow()->toDateString());

    subscription(['status' => 'grace', 'current_period_end' => today()->subDays(3), 'grace_ends_at' => today()->addDays(4)]);
    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY2');
    expect(Subscription::first()->current_period_end->toDateString())->toBe(today()->subDays(3)->addMonthNoOverflow()->toDateString());

    subscription(['status' => 'suspended', 'current_period_end' => today()->subDays(20), 'grace_ends_at' => today()->subDays(13)]);
    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY3');
    $sub = Subscription::first();
    expect($sub->status)->toBe('active')
        ->and($sub->current_period_start->toDateString())->toBe(Local::businessToday()->toDateString())
        ->and($sub->current_period_end->toDateString())->toBe(Local::businessToday()->addMonthNoOverflow()->toDateString());
});

/* ---------- Plan changes (B44) ---------- */

test('an upgrade is charged for the days left and applies at once', function () {
    Carbon::setTestNow('2027-01-10 10:00');
    useBkash();
    billingOwner();
    subscription(['current_period_start' => '2026-12-25', 'current_period_end' => '2027-01-25']);

    // (2499 − 999) × 15 days left ÷ 31 days in a month from today, rounded up.
    expect(app(BillingService::class)->upgradeQuote(Subscription::first(), 'Pro')['amount'])->toBe(726);

    $this->post(route('admin.billing.change-plan'), ['plan' => 'Pro', 'billing_cycle' => 'monthly'])
        ->assertRedirect('https://bkash.test/pay/PAY1');
    expect(Subscription::first()->plan)->toBe('Starter');

    bkashReturns('PAY1');

    $sub = Subscription::first();
    $payment = BillingPayment::first();
    expect($sub->plan)->toBe('Pro')
        ->and((int) $sub->amount)->toBe(2499)
        ->and($sub->current_period_end->toDateString())->toBe('2027-01-25')
        ->and($payment->purpose)->toBe('upgrade')
        ->and((int) $payment->amount)->toBe(726);
});

test('a downgrade waits for the renewal, which is charged at the new price', function () {
    useBkash();
    billingOwner();
    subscription(['plan' => 'Pro', 'amount' => 2499]);

    $this->post(route('admin.billing.change-plan'), ['plan' => 'Starter', 'billing_cycle' => 'yearly'])->assertSessionHasNoErrors();

    $sub = Subscription::first();
    expect($sub->plan)->toBe('Pro')
        ->and($sub->pending_plan)->toBe('Starter')
        ->and($sub->pending_billing_cycle)->toBe('yearly')
        ->and($sub->renewalPrice())->toBe(9990);

    $end = $sub->current_period_end->copy();
    $this->post(route('admin.billing.pay-now'));
    bkashReturns('PAY1');

    $sub->refresh();
    expect($sub->plan)->toBe('Starter')
        ->and($sub->billing_cycle)->toBe('yearly')
        ->and($sub->pending_plan)->toBeNull()
        ->and($sub->current_period_end->toDateString())->toBe($end->addYearNoOverflow()->toDateString())
        ->and((int) BillingPayment::first()->amount)->toBe(9990);
});

test('picking the current plan again cancels a scheduled change', function () {
    billingOwner();
    subscription(['plan' => 'Pro', 'amount' => 2499, 'pending_plan' => 'Starter']);

    $this->post(route('admin.billing.change-plan'), ['plan' => 'Pro', 'billing_cycle' => 'monthly'])->assertSessionHasNoErrors();

    expect(Subscription::first()->pending_plan)->toBeNull();
});

/* ---------- Scheduler ---------- */

test('billing:run emails the owner once before renewal and once for each status change', function () {
    Notification::fake();
    Carbon::setTestNow('2027-03-01 08:00');
    $owner = billingOwner();
    subscription(['current_period_start' => '2027-02-04', 'current_period_end' => '2027-03-04', 'reminder_days_before' => 3]);
    auth()->logout();

    $this->artisan('billing:run')->assertSuccessful();
    $this->artisan('billing:run')->assertSuccessful();
    Notification::assertSentToTimes($owner, SubscriptionNotice::class, 1);
    Notification::assertSentTo($owner, SubscriptionNotice::class, fn ($n) => $n->kind === 'due');

    $this->travelTo(Carbon::parse('2027-03-04 08:00'));
    $this->artisan('billing:run');
    $this->artisan('billing:run');
    Notification::assertSentTo($owner, SubscriptionNotice::class, fn ($n) => $n->kind === 'grace');

    $this->travelTo(Carbon::parse('2027-03-11 08:00'));
    $this->artisan('billing:run');
    Notification::assertSentTo($owner, SubscriptionNotice::class, fn ($n) => $n->kind === 'suspended');
    Notification::assertSentToTimes($owner, SubscriptionNotice::class, 3);

    expect(Subscription::withoutGlobalScopes()->first()->status)->toBe('suspended');
});

test('billing:run settles checkouts the owner never came back from', function () {
    useBkash('Initiated', 'Completed');
    billingOwner();
    subscription();

    $this->post(route('admin.billing.pay-now'));
    $this->post(route('admin.billing.pay-now'));
    auth()->logout();

    $this->travel(20)->minutes();
    $this->artisan('billing:run');
    expect(BillingPayment::withoutGlobalScopes()->where('status', 'paid')->count())->toBe(2);
});

test('billing:run closes checkouts that were never finished', function () {
    useBkash('Initiated');
    billingOwner();
    subscription();

    $this->post(route('admin.billing.pay-now'));
    auth()->logout();

    $this->travel(20)->minutes();
    $this->artisan('billing:run');
    expect(BillingPayment::withoutGlobalScopes()->first()->status)->toBe('pending');

    $this->travel(2)->hours();
    $this->artisan('billing:run');
    expect(BillingPayment::withoutGlobalScopes()->first()->status)->toBe('failed');
});

/* ---------- Manual payments (B49) and invoices ---------- */

test('manual payments: one claim per transaction, a private screenshot, and approval renews', function () {
    Storage::fake('local');
    $owner = billingOwner();
    $sub = subscription();
    $end = $sub->current_period_end->copy();

    $this->post(route('admin.billing.manual-payment'), [
        'transaction_id' => 'BKM123', 'amount' => 999, 'screenshot' => UploadedFile::fake()->image('proof.png'),
    ])->assertSessionHasNoErrors();
    $this->post(route('admin.billing.manual-payment'), ['transaction_id' => 'BKM123', 'amount' => 999])
        ->assertSessionHasErrors('transaction_id');

    $submission = ManualPaymentSubmission::firstOrFail();
    Storage::disk('local')->assertExists($submission->screenshot_path);
    expect($submission->plan)->toBe('Starter');
    $this->get(route('admin.billing.manual-payment.screenshot', $submission))->assertOk();

    $manager = User::factory()->forStore($owner->store)->create(['role' => 'manager']);
    $this->actingAs($manager)->get(route('admin.billing.manual-payment.screenshot', $submission))->assertForbidden();
    auth()->logout();

    $this->artisan('billing:manual')->expectsOutputToContain('BKM123')->assertSuccessful();
    $this->artisan('billing:manual', ['id' => $submission->id, '--approve' => true])->assertSuccessful();
    $this->artisan('billing:manual', ['id' => $submission->id, '--approve' => true])->assertFailed();

    $sub = Subscription::withoutGlobalScopes()->first();
    $payment = BillingPayment::withoutGlobalScopes()->first();
    expect($sub->current_period_end->toDateString())->toBe($end->addMonthNoOverflow()->toDateString())
        ->and($submission->fresh()->status)->toBe('approved')
        ->and($payment->method)->toBe('bkash_manual')
        ->and($payment->transaction_id)->toBe('BKM123');
});

test('a short or rejected manual payment does not renew', function () {
    billingOwner();
    subscription();
    $this->post(route('admin.billing.manual-payment'), ['transaction_id' => 'SHORT1', 'amount' => 500]);
    $this->post(route('admin.billing.manual-payment'), ['transaction_id' => 'WRONG1', 'amount' => 999]);
    [$short, $wrong] = ManualPaymentSubmission::orderBy('id')->get()->all();
    auth()->logout();

    $this->artisan('billing:manual', ['id' => $short->id, '--approve' => true])->assertFailed();
    $this->artisan('billing:manual', ['id' => $wrong->id, '--reject' => 'No such transaction on our statement'])->assertSuccessful();

    expect(BillingPayment::withoutGlobalScopes()->count())->toBe(0)
        ->and($wrong->fresh()->review_note)->toBe('No such transaction on our statement');
});

test('invoices exist for paid payments only', function () {
    billingOwner();
    $paid = BillingPayment::create([
        'invoice_number' => 'BILL-000777', 'plan' => 'Pro', 'purpose' => 'renewal', 'billing_cycle' => 'monthly', 'amount' => 2499,
        'method' => 'bkash', 'status' => 'paid', 'transaction_id' => 'TRX1', 'paid_at' => now(),
        'period_start' => today(), 'period_end' => today()->addMonth(),
    ]);
    $pending = BillingPayment::create(['plan' => 'Pro', 'purpose' => 'renewal', 'amount' => 2499, 'method' => 'bkash', 'status' => 'pending']);

    $this->get(route('admin.billing.invoice', $paid))->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Billing/Invoice')
        ->where('invoice.number', 'BILL-000777')
        ->where('invoice.amount', 2499));
    $this->get(route('admin.billing.invoice', $pending))->assertNotFound();
});

test('the fake bKash driver never runs in production', function () {
    config(['services.bkash.driver' => 'fake']);
    expect(BillingService::onlineCheckoutEnabled())->toBeTrue();

    app()->detectEnvironment(fn () => 'production');
    expect(BillingService::onlineCheckoutEnabled())->toBeFalse();
    $this->get(route('billing.bkash.fake', 'FAKE123'))->assertNotFound();
});
