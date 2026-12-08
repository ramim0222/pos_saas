<?php

namespace App\Billing;

/**
 * bKash Tokenized Checkout, as the billing flow needs it.
 *
 * execute() and query() return:
 *   ['status' => 'Completed'|'Initiated'|'Failed'|'Cancelled'|'Expired'|null,
 *    'trx_id' => ?string, 'amount' => ?string, 'payment_id' => ?string, 'message' => ?string]
 * A null status means bKash gave no transaction status (an error reply).
 */
interface BkashGateway
{
    /**
     * Starts a payment and returns ['payment_id' => string, 'redirect_url' => string].
     *
     * @throws BkashException
     */
    public function create(int $amount, string $invoiceNumber, string $callbackUrl, string $payerReference): array;

    /** @throws BkashException */
    public function execute(string $paymentId): array;

    /** @throws BkashException */
    public function query(string $paymentId): array;
}
