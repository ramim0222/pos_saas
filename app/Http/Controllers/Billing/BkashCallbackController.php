<?php

namespace App\Http\Controllers\Billing;

use App\Billing\BillingService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where bKash sends the owner back after the payment screen. Does not need
 * a session: the payment is found by its bKash paymentID and confirmed with
 * bKash directly, so a forged or replayed return link changes nothing.
 */
class BkashCallbackController extends Controller
{
    public function __invoke(Request $request, BillingService $billing): RedirectResponse
    {
        $paymentId = (string) $request->query('paymentID', '');
        $status = (string) $request->query('status', '');
        $payment = $paymentId !== '' ? $billing->completeCheckout($paymentId, $status) : null;

        $redirect = redirect()->route('admin.billing.index');

        return match ($payment?->status) {
            'paid' => $redirect->with('status', $payment->purpose === 'upgrade'
                ? "Payment received. You're now on {$payment->plan}."
                : 'Payment received. Your subscription is paid until '.$payment->period_end->format('d M Y').'.'),
            'failed' => $redirect->withErrors(['billing' => $payment->failure_reason === 'Cancelled at bKash.'
                ? 'The bKash payment was cancelled. Nothing was charged.'
                : 'The payment did not go through: '.$payment->failure_reason]),
            'pending' => $redirect->with('status', "bKash hasn't confirmed the payment yet. We'll keep checking; this page updates once it does."),
            default => $redirect->withErrors(['billing' => "We couldn't find that payment."]),
        };
    }
}
