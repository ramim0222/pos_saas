<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each till (browser) reports how many offline sales it is still holding,
 * so owners notice a device left offline with sales on it (Phase 11).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('till_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('label', 120)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('waiting')->default(0);
            $table->unsignedInteger('problems')->default(0);
            $table->decimal('waiting_total', 14, 2)->default(0);
            $table->timestamp('oldest_waiting_at')->nullable();
            $table->timestamp('reported_at')->nullable();
            // When owners were told this device has gone quiet with sales on it.
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'device_id']);
            $table->index(['store_id', 'waiting']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('till_devices');
    }
};
