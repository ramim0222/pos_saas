<?php

namespace App\Http\Controllers\Platform;

use App\Billing\BillingService;
use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\ManualPaymentSubmission;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Manual bKash payments to review (replaces `php artisan billing:manual`),
 * and every subscription payment across stores.
 */
class PaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['review', 'history'])],
            'review' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'status' => ['nullable', Rule::in(['paid', 'pending', 'failed'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $tab = $filters['tab'] ?? 'review';
        $search = trim($filters['search'] ?? '');

        $submissions = ManualPaymentSubmission::acrossStores()->with('store:id,name')
            ->where('status', $filters['review'] ?? 'pending')
            ->when($search !== '', fn ($q) => $q->where('transaction_id', 'like', "%{$search}%"))
            ->orderBy(($filters['review'] ?? 'pending') === 'pending' ? 'id' : 'reviewed_at', ($filters['review'] ?? 'pending') === 'pending' ? 'asc' : 'desc')
            ->paginate(20, pageName: 'review_page')
            ->withQueryString()
            ->through(fn (ManualPaymentSubmission $m) => self::submissionRow($m, withDue: ($filters['review'] ?? 'pending') === 'pending'));

        $payments = BillingPayment::acrossStores()->with('store:id,name')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('invoice_number', 'like', "%{$search}%")
                ->orWhere('transaction_id', 'like', "%{$search}%")))
            ->latest('id')
            ->paginate(25, pageName: 'history_page')
            ->withQueryString()
            ->through(fn (BillingPayment $p) => [
                'id' => $p->id,
                'store' => ['id' => $p->store_id, 'name' => $p->store?->name],
                'invoice' => $p->invoice_number,
                'date' => ($p->paid_at ?? $p->created_at)->format('d M Y H:i'),
                'plan' => $p->plan,
                'cycle' => $p->billing_cycle,
                'purpose' => $p->purpose,
                'method' => $p->methodLabel(),
                'amount' => (float) $p->amount,
                'status' => $p->status,
                'transaction_id' => $p->transaction_id,
                'failure_reason' => $p->failure_reason,
            ]);

        return Inertia::render('Platform/Payments/Index', [
            'tab' => $tab,
            'filters' => ['review' => $filters['review'] ?? 'pending', 'status' => $filters['status'] ?? '', 'search' => $search],
            'submissions' => $submissions,
            'payments' => $payments,
        ]);
    }

    public function screenshot(int $submission): SymfonyResponse
    {
        $submission = ManualPaymentSubmission::acrossStores()->findOrFail($submission);
        abort_unless($submission->screenshot_path && Storage::disk('local')->exists($submission->screenshot_path), 404);

        return Storage::disk('local')->response($submission->screenshot_path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approve(Request $request, int $submission, BillingService $billing): RedirectResponse
    {
        $data = $request->validate(['allow_short' => ['boolean']]);
        $submission = ManualPaymentSubmission::acrossStores()->with('store:id,name')->findOrFail($submission);

        try {
            $payment = $billing->approveManual($submission, (bool) ($data['allow_short'] ?? false));
        } catch (RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        PlatformAuditLog::record(
            'payment.approved',
            "Approved manual payment {$submission->transaction_id} (৳".number_format((float) $submission->amount)."): {$payment->plan}, paid until {$payment->period_end->format('d M Y')}. Invoice {$payment->invoice_number}."
                .(($data['allow_short'] ?? false) ? ' Accepted below the price due.' : ''),
            $submission->store_id,
            ['submission_id' => $submission->id, 'billing_payment_id' => $payment->id],
        );

        return back()->with('status', "Approved. {$submission->store?->name} is paid until {$payment->period_end->format('d M Y')}.");
    }

    public function reject(Request $request, int $submission, BillingService $billing): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $submission = ManualPaymentSubmission::acrossStores()->findOrFail($submission);

        try {
            $billing->rejectManual($submission, $data['reason']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        PlatformAuditLog::record(
            'payment.rejected',
            "Rejected manual payment {$submission->transaction_id} (৳".number_format((float) $submission->amount)."). Reason: {$data['reason']}",
            $submission->store_id,
            ['submission_id' => $submission->id],
        );

        return back()->with('status', 'Payment rejected. The owner sees the reason on their billing page.');
    }

    public static function submissionRow(ManualPaymentSubmission $m, bool $withDue = false): array
    {
        $row = [
            'id' => $m->id,
            'store' => ['id' => $m->store_id, 'name' => $m->store?->name],
            'transaction_id' => $m->transaction_id,
            'amount' => (float) $m->amount,
            'plan' => $m->plan,
            'cycle' => $m->billing_cycle,
            'status' => $m->status,
            'submitted' => $m->created_at->format('d M Y H:i'),
            'reviewed' => $m->reviewed_at?->format('d M Y H:i'),
            'review_note' => $m->review_note,
            'screenshot' => $m->screenshot_path ? route('platform.payments.manual.screenshot', $m->id) : null,
            'due' => null,
        ];

        if ($withDue) {
            // The price approveManual() will check the amount against.
            $subscription = Subscription::acrossStores()->where('store_id', $m->store_id)->first();
            $plan = $m->plan ?: $subscription?->renewalPlan();
            $row['due'] = $plan && Plans::isSelfServe($plan)
                ? Plans::price($plan, $m->billing_cycle ?: $subscription?->renewalCycle() ?? 'monthly')
                : $subscription?->renewalPrice();
            $row['subscription_status'] = $subscription?->status;
        }

        return $row;
    }
}
