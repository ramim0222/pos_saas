<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Stands in for bKash on a developer machine, so the whole checkout can be
 * tried without merchant credentials. The "bKash page" is a local screen
 * (FakeBkashController) where you approve, cancel or fail the payment.
 * Never used in production: the service provider refuses it there.
 * Needs a cache store that survives between requests (file or database).
 */
class FakeBkashGateway implements BkashGateway
{
    private const TTL = 86400;

    public function create(int $amount, string $invoiceNumber, string $callbackUrl, string $payerReference): array
    {
        $id = 'FAKE'.Str::upper(Str::random(16));

        Cache::put($this->key($id), [
            'amount' => number_format($amount, 2, '.', ''),
            'invoice' => $invoiceNumber,
            'callback' => $callbackUrl,
            'status' => 'Initiated',
            'trx_id' => null,
        ], self::TTL);

        return ['payment_id' => $id, 'redirect_url' => route('billing.bkash.fake', $id)];
    }

    public function execute(string $paymentId): array
    {
        $payment = $this->find($paymentId);

        if ($payment['status'] === 'Authorized') {
            $payment['status'] = 'Completed';
            $payment['trx_id'] = 'FK'.Str::upper(Str::random(8));
            Cache::put($this->key($paymentId), $payment, self::TTL);
        }

        return $this->result($paymentId, $payment);
    }

    public function query(string $paymentId): array
    {
        return $this->result($paymentId, $this->find($paymentId));
    }

    /** Called by the fake bKash page. */
    public function decide(string $paymentId, string $decision): array
    {
        $payment = $this->find($paymentId);

        if ($payment['status'] === 'Initiated') {
            $payment['status'] = match ($decision) {
                'success' => 'Authorized',
                'cancel' => 'Cancelled',
                default => 'Failed',
            };
            Cache::put($this->key($paymentId), $payment, self::TTL);
        }

        return $payment;
    }

    public function find(string $paymentId): array
    {
        return Cache::get($this->key($paymentId)) ?? throw new BkashException('Unknown payment.');
    }

    private function result(string $paymentId, array $payment): array
    {
        return [
            // Before execute, bKash reports an approved payment as still initiated.
            'status' => $payment['status'] === 'Authorized' ? 'Initiated' : $payment['status'],
            'trx_id' => $payment['trx_id'],
            'amount' => $payment['amount'],
            'payment_id' => $paymentId,
            'message' => null,
        ];
    }

    private function key(string $paymentId): string
    {
        return 'bkash.fake.'.$paymentId;
    }
}
