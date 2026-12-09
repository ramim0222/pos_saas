<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The first plan feature lists promised limits nothing enforces (a product cap,
 * a number of POS terminals). Replace them with what the plans really differ
 * in, but only where a platform admin hasn't already rewritten the list.
 */
return new class extends Migration
{
    private const CHANGES = [
        'Starter' => [
            ['1 branch', '2 staff accounts', 'Up to 500 products', '1 POS terminal', 'Email support'],
            ['1 branch', '2 staff accounts', 'Unlimited products', 'Offline cash sales', 'Email support'],
        ],
        'Pro' => [
            ['Up to 5 branches', '15 staff accounts', 'Unlimited products', 'Up to 5 POS terminals', 'Priority support — phone and email'],
            ['Up to 5 branches', '15 staff accounts', 'Unlimited products', 'Inter-branch stock transfers', 'Priority support — phone and email'],
        ],
        'Enterprise' => [
            ['Unlimited branches', 'Unlimited staff accounts', 'Unlimited products', 'Unlimited POS terminals', 'Dedicated account manager'],
            ['Unlimited branches', 'Unlimited staff accounts', 'Unlimited products', 'Inter-branch stock transfers', 'Dedicated account manager'],
        ],
    ];

    public function up(): void
    {
        $this->swap(0, 1);
    }

    public function down(): void
    {
        $this->swap(1, 0);
    }

    private function swap(int $from, int $to): void
    {
        foreach (self::CHANGES as $name => $lists) {
            $plan = DB::table('plans')->where('name', $name)->first(['id', 'features']);

            if ($plan && json_decode((string) $plan->features, true) === $lists[$from]) {
                DB::table('plans')->where('id', $plan->id)->update(['features' => json_encode($lists[$to])]);
            }
        }
    }
};
