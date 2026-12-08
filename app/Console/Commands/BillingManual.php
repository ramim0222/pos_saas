<?php

namespace App\Console\Commands;

use App\Billing\BillingService;
use App\Models\ManualPaymentSubmission;
use App\Models\Scopes\StoreScope;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Reviews manual bKash payments from the command line. The platform admin
 * (/platform/payments) does the same on screen and records who did it.
 * Check each transaction against the bKash merchant statement before
 * approving.
 *
 *   php artisan billing:manual                       list pending submissions
 *   php artisan billing:manual 12 --approve          renew the store's subscription
 *   php artisan billing:manual 12 --reject="reason"  tell the owner why
 */
class BillingManual extends Command
{
    protected $signature = 'billing:manual
        {id? : Submission to review}
        {--approve : Approve it and renew the subscription}
        {--reject= : Reject it with this reason (shown to the owner)}
        {--allow-short : Approve even if the amount is below the price due}';

    protected $description = 'List, approve or reject manual bKash payment submissions';

    public function handle(BillingService $billing): int
    {
        $id = $this->argument('id');

        if (! $id) {
            $pending = ManualPaymentSubmission::withoutGlobalScope(StoreScope::class)->with('store')->where('status', 'pending')->orderBy('id')->get();

            if ($pending->isEmpty()) {
                $this->info('No manual payments are waiting.');

                return self::SUCCESS;
            }

            $this->table(
                ['ID', 'Store', 'Transaction', 'Amount', 'For', 'Screenshot', 'Submitted'],
                $pending->map(fn (ManualPaymentSubmission $m) => [
                    $m->id,
                    "{$m->store?->name} (#{$m->store_id})",
                    $m->transaction_id,
                    $m->amount,
                    trim("{$m->plan} {$m->billing_cycle}"),
                    $m->screenshot_path ? 'storage/app/private/'.$m->screenshot_path : '—',
                    $m->created_at->format('d M Y H:i'),
                ])->all(),
            );

            return self::SUCCESS;
        }

        $submission = ManualPaymentSubmission::withoutGlobalScope(StoreScope::class)->find($id);
        if (! $submission) {
            $this->error("No submission #{$id}.");

            return self::FAILURE;
        }

        try {
            if ($this->option('approve')) {
                $payment = $billing->approveManual($submission, (bool) $this->option('allow-short'));
                $this->info("Approved. Invoice {$payment->invoice_number}: {$payment->plan}, paid until {$payment->period_end->format('d M Y')}.");

                return self::SUCCESS;
            }

            if (filled($this->option('reject'))) {
                $billing->rejectManual($submission, (string) $this->option('reject'));
                $this->info('Rejected.');

                return self::SUCCESS;
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->error('Pass --approve or --reject="reason".');

        return self::FAILURE;
    }
}
