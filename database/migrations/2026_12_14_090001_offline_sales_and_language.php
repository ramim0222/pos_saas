<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: sales rung up while the till was offline, and each person's
 * language (English or Bangla).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            // Rung up offline and sent later; sold_at is when it happened at the till.
            $table->boolean('offline')->default(false)->after('client_ref');
            $table->timestamp('synced_at')->nullable()->after('offline');
            // Anything that differed from the catalogue when it arrived, for a manager to look at.
            $table->json('sync_issues')->nullable()->after('synced_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('en')->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn(['offline', 'synced_at', 'sync_issues']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('locale'));
    }
};
