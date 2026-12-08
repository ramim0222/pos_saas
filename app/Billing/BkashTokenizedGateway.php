<?php

namespace App\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * bKash Tokenized Checkout (v1.2.0-beta). Credentials come from config
 * (services.bkash), which reads them from the environment.
 */
class BkashTokenizedGateway implements BkashGateway
{
    public function __construct(private readonly array $config) {}

    public function create(int $amount, string $invoiceNumber, string $callbackUrl, string $payerReference): array
    {
        $body = $this->post('/tokenized/checkout/create', [
            'mode' => '0011',
            'payerReference' => $payerReference,
            'callbackURL' => $callbackUrl,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'BDT',
            'intent' => 'sale',
            'merchantInvoiceNumber' => $invoiceNumber,
        ]);

        if (empty($body['paymentID']) || empty($body['bkashURL'])) {
            throw new BkashException($this->message($body) ?? 'bKash did not start the payment.');
        }

        return ['payment_id' => $body['paymentID'], 'redirect_url' => $body['bkashURL']];
    }

    public function execute(string $paymentId): array
    {
        return $this->normalise($this->post('/tokenized/checkout/execute', ['paymentID' => $paymentId]));
    }

    public function query(string $paymentId): array
    {
        return $this->normalise($this->post('/tokenized/checkout/payment/status', ['paymentID' => $paymentId]));
    }

    private function normalise(array $body): array
    {
        return [
            'status' => $body['transactionStatus'] ?? null,
            'trx_id' => $body['trxID'] ?? null,
            'amount' => $body['amount'] ?? null,
            'payment_id' => $body['paymentID'] ?? null,
            'message' => $this->message($body),
        ];
    }

    private function message(array $body): ?string
    {
        return $body['statusMessage'] ?? $body['errorMessage'] ?? $body['message'] ?? null;
    }

    private function post(string $path, array $payload): array
    {
        try {
            $response = $this->client()
                ->withHeaders(['Authorization' => $this->token(), 'X-APP-Key' => $this->config['app_key']])
                ->post($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw new BkashException('Could not reach bKash.', previous: $e);
        }

        if ($response->status() === 401) {
            // The cached token was revoked early; the next call grants a new one.
            Cache::forget($this->tokenKey());
        }

        if ($response->serverError() || ! is_array($response->json())) {
            throw new BkashException("bKash returned HTTP {$response->status()}.");
        }

        return $response->json();
    }

    private function token(): string
    {
        $cached = Cache::get($this->tokenKey());
        if ($cached) {
            return $cached;
        }

        try {
            $response = $this->client()
                ->withHeaders(['username' => $this->config['username'], 'password' => $this->config['password']])
                ->post($this->url('/tokenized/checkout/token/grant'), [
                    'app_key' => $this->config['app_key'],
                    'app_secret' => $this->config['app_secret'],
                ]);
        } catch (ConnectionException $e) {
            throw new BkashException('Could not reach bKash.', previous: $e);
        }

        $token = $response->json('id_token');
        if (! $token) {
            throw new BkashException('bKash refused the merchant credentials.');
        }

        // Tokens last an hour; refresh a little early.
        $ttl = max(60, ((int) $response->json('expires_in', 3600)) - 300);
        Cache::put($this->tokenKey(), $token, $ttl);

        return $token;
    }

    private function client(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(30);
    }

    private function url(string $path): string
    {
        return rtrim($this->config['base_url'], '/').$path;
    }

    private function tokenKey(): string
    {
        return 'bkash.token.'.sha1($this->config['base_url'].'|'.$this->config['app_key']);
    }
}
