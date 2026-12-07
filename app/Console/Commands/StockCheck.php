<?php

namespace App\Console\Commands;

use App\Support\StockAudit;
use Illuminate\Console\Command;

class StockCheck extends Command
{
    protected $signature = 'stock:check {--store= : Only check one store}';

    protected $description = 'Check that every stock level equals the sum of its stock movements';

    public function handle(): int
    {
        $mismatches = StockAudit::mismatches($this->option('store') ? (int) $this->option('store') : null);

        if ($mismatches->isEmpty()) {
            $this->info('All stock levels match their movement history.');

            return self::SUCCESS;
        }

        $this->error("{$mismatches->count()} stock level(s) don't match their movements:");
        $this->table(
            ['Store', 'Product', 'Variant', 'Branch', 'Stock', 'Sum of movements'],
            $mismatches->map(fn ($m) => [$m->store_id, $m->product_id, $m->variant_id ?? '—', $m->branch_id, $m->quantity, $m->moved])->all(),
        );

        return self::FAILURE;
    }
}
