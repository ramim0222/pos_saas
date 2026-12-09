<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: the notification bell, low-stock alerts, the daily sales email
 * and a real data export.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Laravel's database notifications: what the bell in the top bar reads.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // Set when a low-stock alert goes out; cleared once stock is back
        // above the reorder point, so each drop alerts once.
        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('low_stock_alerted_at')->nullable();
        });

        Schema::table('store_settings', function (Blueprint $table) {
            // The local date the last daily summary covered.
            $table->date('daily_summary_sent_for')->nullable();
            // Replaces last_backup_at, which only ever held a date the seeder
            // made up: it now records the owner's last data export.
            $table->timestamp('last_exported_at')->nullable();
        });

        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn('last_backup_at');
        });

        // Settings saved before validation existed may hold values Local can't use.
        DB::table('store_settings')->whereNotIn('date_format', ['d M Y', 'M d, Y', 'Y-m-d', 'd/m/Y'])->update(['date_format' => 'd M Y']);
        DB::table('store_settings')->where(fn ($q) => $q->whereNull('timezone')->orWhere('timezone', ''))->update(['timezone' => 'Asia/Dhaka']);
    }

    public function down(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->timestamp('last_backup_at')->nullable();
        });

        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn(['daily_summary_sent_for', 'last_exported_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('low_stock_alerted_at');
        });

        Schema::dropIfExists('notifications');
    }
};
