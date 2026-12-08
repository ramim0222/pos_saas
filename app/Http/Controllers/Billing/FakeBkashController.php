<?php

namespace App\Http\Controllers\Billing;

use App\Billing\BkashException;
use App\Billing\BkashGateway;
use App\Billing\FakeBkashGateway;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The local stand-in for bKash's payment screen (BKASH_DRIVER=fake only).
 */
class FakeBkashController extends Controller
{
    public function show(string $paymentId): View
    {
        $payment = $this->find($paymentId);

        return view('billing.fake-bkash', ['paymentId' => $paymentId, 'payment' => $payment]);
    }

    public function decide(Request $request, string $paymentId): RedirectResponse
    {
        $decision = $request->validate(['decision' => ['required', 'in:success,cancel,failure']])['decision'];
        $payment = $this->find($paymentId);
        $this->gateway()->decide($paymentId, $decision);

        $separator = str_contains($payment['callback'], '?') ? '&' : '?';

        return redirect()->away($payment['callback'].$separator.http_build_query(['paymentID' => $paymentId, 'status' => $decision]));
    }

    private function gateway(): FakeBkashGateway
    {
        abort_if(app()->isProduction() || config('services.bkash.driver') !== 'fake', 404);

        $gateway = app(BkashGateway::class);
        abort_unless($gateway instanceof FakeBkashGateway, 404);

        return $gateway;
    }

    private function find(string $paymentId): array
    {
        try {
            return $this->gateway()->find($paymentId);
        } catch (BkashException) {
            abort(404);
        }
    }
}
