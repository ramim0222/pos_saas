<?php

use App\Support\Plans;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Deleting a store (Phase 9).
 *
 * - subscriptions.suspended_at: when the store became read-only, so the
 *   90-day clock doesn't depend on how the suspension happened.
 * - stores.deletion_warned_*: the last deletion warning emailed to the owner.
 * - deleted_store_billing: a deleted store's payments, kept because the law
 *   requires financial records to outlive the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('grace_ends_at');
        });

        foreach (DB::table('subscriptions')->where('status', 'suspended')->get(['id', 'grace_ends_at', 'current_period_end']) as $s) {
            $since = $s->grace_ends_at
                ?? ($s->current_period_end ? \Illuminate\Support\Carbon::parse($s->current_period_end)->addDays(Plans::GRACE_DAYS) : now());
            DB::table('subscriptions')->where('id', $s->id)->update(['suspended_at' => min(\Illuminate\Support\Carbon::parse($since), now())]);
        }

        Schema::table('stores', function (Blueprint $table) {
            $table->unsignedSmallInteger('deletion_warned_days')->nullable();
            $table->timestamp('deletion_warned_at')->nullable();
        });

        Schema::create('deleted_store_billing', function (Blueprint $table) {
            $table->id();
            // No foreign key: the store is gone.
            $table->unsignedBigInteger('store_id')->index();
            $table->string('store_name');
            $table->string('owner_name')->nullable();
            $table->string('owner_email')->nullable();
            $table->json('payments');
            $table->string('deleted_by');
            $table->timestamp('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_store_billing');
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn(['deletion_warned_days', 'deletion_warned_at']));
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn('suspended_at'));
    }
};
