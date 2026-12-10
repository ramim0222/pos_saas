<?php

namespace App\Http\Controllers\Admin;

use App\Billing\BillingService;
use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\ManualPaymentSubmission;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Support\Activity;
use App\Support\Local;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class BillingController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): Response
    {
        $subscription = Subscription::current();
        $subscription->advance();

        $payments = BillingPayment::query()
            ->where(fn ($q) => $q->where('status', '!=', 'pending')->orWhere('created_at', '>=', now()->subHour()))
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (BillingPayment $p) => [
                'id' => $p->id,
                'invoice_number' => $p->invoice_number,
                'date' => Local::date($p->paid_at ?? $p->created_at),
                'plan' => $p->plan,
                'purpose' => $p->purpose,
                'amount' => (float) $p->amount,
                'period' => $p->period_start && $p->period_end
                    ? Local::date($p->period_start, true).' – '.Local::date($p->period_end, true)
                    : null,
                'method' => $p->methodLabel(),
                'transaction_id' => $p->transaction_id,
                'status' => $p->status,
                'failure_reason' => $p->failure_reason,
            ]);

        $manualSubmissions = ManualPaymentSubmission::query()
            ->latest('id')
            ->get()
            ->map(fn (ManualPaymentSubmission $m) => [
                'id' => $m->id,
                'transaction_id' => $m->transaction_id,
                'amount' => (float) $m->amount,
                'status' => $m->status,
                'review_note' => $m->review_note,
                'has_screenshot' => (bool) $m->screenshot_path,
                'submitted_at' => Local::dateTime($m->created_at),
            ]);

        $renewal = $this->billing->renewalQuote($subscription);

        return Inertia::render('Admin/Billing/Index', [
            'subscription' => $this->transformSubscription($subscription),
            'renewal' => [
                ...$renewal,
                'period_start' => Local::date(Carbon::parse($renewal['period_start']), true),
                'period_end' => Local::date(Carbon::parse($renewal['period_end']), true),
            ],
            'upgrades' => collect(Plans::names())
                ->mapWithKeys(fn (string $plan) => [$plan => $this->billing->upgradeQuote($subscription, $plan)])
                ->filter()
                ->all(),
            'plans' => Plans::forDisplay(),
            'onlineCheckout' => BillingService::onlineCheckoutEnabled(),
            'manualNumber' => config('services.bkash.manual_number'),
            'payments' => $payments,
            'manualSubmissions' => $manualSubmissions,
        ]);
    }

    /** Renew now: send the owner to bKash for the next period. */
    public function payNow(Request $request): SymfonyResponse
    {
        $url = $this->billing->startCheckout(Subscription::current(), 'renewal');

        return Inertia::location($url);
    }

    public function changePlan(Request $request): SymfonyResponse
    {
        $validated = $request->validate([
            'plan' => ['required', Rule::in(Plans::names())],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $subscription = Subscription::current();
        $outcome = $this->billing->changePlan($subscription, $validated['plan'], $validated['billing_cycle']);

        if ($outcome === 'needs_payment') {
            Activity::log('billing.upgrade', "Started paying for an upgrade to {$validated['plan']}");

            return Inertia::location($this->billing->startCheckout($subscription, 'upgrade', $validated['plan']));
        }

        $cycle = $validated['billing_cycle'];
        $message = match ($outcome) {
            'applied' => "You're on {$validated['plan']}, billed {$cycle}.",
            'scheduled' => "{$validated['plan']}, billed {$cycle}, starts at your next renewal.",
            'unscheduled' => 'The scheduled plan change is cancelled.',
            default => null,
        };

        if ($outcome !== 'unchanged') {
            Activity::log('billing.plan', match ($outcome) {
                'applied' => "Chose the {$validated['plan']} plan, billed {$cycle}",
                'scheduled' => "Scheduled {$validated['plan']}, billed {$cycle}, for the next renewal",
                default => 'Cancelled the scheduled plan change',
            });
        }

        return back()->with('status', $message);
    }

    public function submitManualPayment(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'transaction_id' => [
                'required', 'string', 'max:100',
                // The same bKash transaction can't be claimed twice, by any store.
                Rule::unique('manual_payment_submissions', 'transaction_id')->where(fn ($q) => $q->where('status', '!=', 'rejected')),
                Rule::unique('billing_payments', 'transaction_id'),
            ],
            'amount' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'screenshot' => ['nullable', 'image', 'max:4096'],
        ], [
            'transaction_id.unique' => 'This transaction ID has already been submitted.',
        ]);

        $path = null;
        if ($request->hasFile('screenshot')) {
            // Private disk: payment proofs must not be reachable by URL.
            $path = $request->file('screenshot')->store('manual-payments', 'local');
        }

        $subscription = Subscription::current();

        ManualPaymentSubmission::create([
            'user_id' => $request->user()->id,
            'transaction_id' => $validated['transaction_id'],
            'amount' => $validated['amount'],
            // What the payment is for, as quoted when it was sent.
            'plan' => $subscription->renewalPlan(),
            'billing_cycle' => $subscription->renewalCycle(),
            'notes' => $validated['notes'] ?? null,
            'screenshot_path' => $path,
            'status' => 'pending',
        ]);

        Activity::log('billing.manual_payment', "Submitted bKash payment {$validated['transaction_id']} for verification");

        return back()->with('status', 'manual-payment-submitted');
    }

    /** The owner's own payment proof, from private storage. */
    public function screenshot(ManualPaymentSubmission $submission): SymfonyResponse
    {
        abort_unless($submission->screenshot_path && Storage::disk('local')->exists($submission->screenshot_path), 404);

        return Storage::disk('local')->response($submission->screenshot_path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function invoice(BillingPayment $payment): Response
    {
        abort_unless($payment->status === 'paid', 404);

        $settings = StoreSetting::current();

        return Inertia::render('Admin/Billing/Invoice', [
            'invoice' => [
                'number' => $payment->invoice_number,
                'paid_at' => Local::dateTime($payment->paid_at),
                'plan' => $payment->plan,
                'purpose' => $payment->purpose,
                'billing_cycle' => $payment->billing_cycle,
                'period' => $payment->period_start && $payment->period_end
                    ? Local::date($payment->period_start, true).' – '.Local::date($payment->period_end, true)
                    : null,
                'amount' => (float) $payment->amount,
                'method' => $payment->methodLabel(),
                'transaction_id' => $payment->transaction_id,
            ],
            'customer' => [
                'name' => $settings->store_name,
                'address' => $settings->address ?? null,
                'phone' => $settings->phone,
                'email' => $settings->email,
            ],
            'seller' => [
                'name' => 'Dokan',
            ],
        ]);
    }

    public function updateReminders(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'reminder_email' => ['required', 'boolean'],
            'reminder_days_before' => ['required', 'integer', 'min:1', 'max:14'],
        ]);

        // Nothing sends SMS yet, so it stays off whatever is posted.
        Subscription::current()->update([...$validated, 'reminder_sms' => false, 'reminded_for' => null]);

        return back()->with('status', 'reminders-updated');
    }

    private function transformSubscription(Subscription $s): array
    {
        return [
            'plan' => $s->plan,
            'billing_cycle' => $s->billing_cycle,
            'amount' => (float) $s->amount,
            'status' => $s->status,
            'read_only' => $s->isReadOnly(),
            'days_left' => $s->daysLeft(),
            'self_serve' => Plans::isSelfServe($s->plan),
            'pending_plan' => $s->pending_plan,
            'pending_billing_cycle' => $s->pending_billing_cycle,
            'current_period_start' => Local::date($s->current_period_start, true),
            'current_period_end' => Local::date($s->current_period_end, true),
            'grace_ends_at' => Local::date($s->grace_ends_at, true),
            'grace_days' => Plans::GRACE_DAYS,
            'reminder_email' => $s->reminder_email,
            'reminder_sms' => $s->reminder_sms,
            'reminder_days_before' => $s->reminder_days_before,
        ];
    }
}
