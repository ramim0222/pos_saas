<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: plans as data, online bKash checkout, the subscription lifecycle
 * and the review trail for manual payments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('description')->nullable();
            // Whole taka. Null means the price is agreed with sales.
            $table->unsignedInteger('monthly_price')->nullable();
            $table->unsignedInteger('yearly_price')->nullable();
            // Null means unlimited.
            $table->unsignedInteger('max_branches')->nullable();
            $table->unsignedInteger('max_staff')->nullable();
            $table->json('features')->nullable();
            $table->boolean('self_serve')->default(true);
            $table->boolean('featured')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('plans')->insert([
            [
                'name' => 'Starter',
                'description' => 'For a single counter finding its feet.',
                'monthly_price' => 999,
                'yearly_price' => 9990,
                'max_branches' => 1,
                'max_staff' => 2,
                'features' => json_encode(['1 branch', '2 staff accounts', 'Up to 500 products', '1 POS terminal', 'Email support']),
                'self_serve' => true,
                'featured' => false,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Pro',
                'description' => 'For shops running more than one branch.',
                'monthly_price' => 2499,
                'yearly_price' => 24990,
                'max_branches' => 5,
                'max_staff' => 15,
                'features' => json_encode(['Up to 5 branches', '15 staff accounts', 'Unlimited products', 'Up to 5 POS terminals', 'Priority support — phone and email']),
                'self_serve' => true,
                'featured' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Enterprise',
                'description' => 'For chains that need it built around them.',
                'monthly_price' => null,
                'yearly_price' => null,
                'max_branches' => null,
                'max_staff' => null,
                'features' => json_encode(['Unlimited branches', 'Unlimited staff accounts', 'Unlimited products', 'Unlimited POS terminals', 'Dedicated account manager']),
                'self_serve' => false,
                'featured' => false,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('subscriptions', function (Blueprint $table) {
            // A downgrade or billing-cycle change waits for the next renewal.
            $table->string('pending_plan')->nullable()->after('plan');
            $table->string('pending_billing_cycle')->nullable()->after('billing_cycle');
            // Which period end the "renewal due" email was sent for, and the
            // last status the owner was told about, so emails go out once.
            $table->date('reminded_for')->nullable();
            $table->string('notified_status')->nullable();
        });

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->string('purpose')->default('renewal')->after('plan');
            $table->string('billing_cycle')->nullable()->after('purpose');
            $table->string('invoice_number')->nullable()->unique()->after('id');
            $table->string('gateway_payment_id')->nullable()->unique()->after('transaction_id');
            $table->string('failure_reason')->nullable()->after('status');
            // A checkout is created before anyone knows when the period starts.
            $table->date('period_start')->nullable()->change();
            $table->date('period_end')->nullable()->change();
        });

        // Earlier payments get invoice numbers too.
        DB::table('billing_payments')->where('status', 'paid')->whereNull('invoice_number')->orderBy('id')
            ->each(fn ($row) => DB::table('billing_payments')->where('id', $row->id)
                ->update(['invoice_number' => 'BILL-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT)]));

        Schema::table('manual_payment_submissions', function (Blueprint $table) {
            $table->string('plan')->nullable()->after('amount');
            $table->string('billing_cycle')->nullable()->after('plan');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note')->nullable();
            $table->foreignId('billing_payment_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('manual_payment_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billing_payment_id');
            $table->dropColumn(['plan', 'billing_cycle', 'reviewed_at', 'review_note']);
        });

        // Unfinished checkouts have no period; they cannot survive the old schema.
        DB::table('billing_payments')->whereNull('period_start')->orWhereNull('period_end')->delete();

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropUnique(['invoice_number']);
            $table->dropUnique(['gateway_payment_id']);
            $table->dropColumn(['purpose', 'billing_cycle', 'invoice_number', 'gateway_payment_id', 'failure_reason']);
        });

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->date('period_start')->nullable(false)->change();
            $table->date('period_end')->nullable(false)->change();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['pending_plan', 'pending_billing_cycle', 'reminded_for', 'notified_status']);
        });

        Schema::dropIfExists('plans');
    }
};
