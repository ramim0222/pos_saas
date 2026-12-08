<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: the platform team gets its own accounts, separate from store users.
 *
 * - platform_admins: their own sign-in (guard "platform") with mandatory 2FA.
 * - platform_audit_logs: every platform action, including signing in as an owner.
 * - contact_messages: read and archived markers for the support inbox.
 *
 * Users that were marked role=platform_admin move to platform_admins (same
 * password) and leave the users table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 20)->default('support');
            $table->boolean('is_active')->default(true);
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('platform_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('platform_admin_id')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('action', 64)->index();
            $table->text('description');
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::table('contact_messages', function (Blueprint $table) {
            $table->timestamp('read_at')->nullable()->after('message');
            $table->timestamp('archived_at')->nullable()->after('read_at');
        });

        $this->moveUsersToPlatformAdmins();
    }

    public function down(): void
    {
        $now = now();
        foreach (DB::table('platform_admins')->get() as $admin) {
            if (! DB::table('users')->where('email', $admin->email)->exists()) {
                DB::table('users')->insert([
                    'name' => $admin->name,
                    'email' => $admin->email,
                    'password' => $admin->password,
                    'role' => 'platform_admin',
                    'staff_status' => 'active',
                    'email_verified_at' => $now,
                    'created_at' => $admin->created_at ?? $now,
                    'updated_at' => $now,
                ]);
            }
        }

        Schema::table('contact_messages', function (Blueprint $table) {
            $table->dropColumn(['read_at', 'archived_at']);
        });

        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_password_reset_tokens');
        Schema::dropIfExists('platform_admins');
    }

    private function moveUsersToPlatformAdmins(): void
    {
        $users = DB::table('users')->where('role', 'platform_admin')->whereNull('store_id')->get();

        foreach ($users as $user) {
            DB::table('platform_admins')->insert([
                'name' => $user->name,
                'email' => $user->email,
                'password' => $user->password,
                'role' => 'admin',
                'is_active' => true,
                'last_login_at' => $user->last_login_at,
                'created_at' => $user->created_at,
                'updated_at' => now(),
            ]);

            // A storeless platform user has nothing of its own except its
            // activity log rows (which cascade). If something still points at
            // it, keep the row but stop it signing in to the store admin.
            try {
                DB::table('users')->where('id', $user->id)->delete();
            } catch (\Throwable) {
                DB::table('users')->where('id', $user->id)->update(['staff_status' => 'suspended']);
            }
        }
    }
};
