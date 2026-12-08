<?php

namespace Database\Seeders;

use App\Models\ContactMessage;
use App\Models\PlatformAdmin;
use Illuminate\Database\Seeder;

/**
 * Demo platform team: admin@dokan.app (admin) and support@dokan.app
 * (support), password "password". Each connects an authenticator app at
 * first sign-in. Never runs in production (DatabaseSeeder refuses); create
 * real accounts with `php artisan platform:admin`.
 */
class PlatformAdminSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['email' => 'admin@dokan.app', 'name' => 'Dokan Admin', 'role' => 'admin'],
            ['email' => 'support@dokan.app', 'name' => 'Dokan Support', 'role' => 'support'],
        ] as $member) {
            PlatformAdmin::firstOrCreate(['email' => $member['email']], [...$member, 'password' => 'password', 'is_active' => true]);
        }

        if (ContactMessage::count() === 0) {
            ContactMessage::create([
                'name' => 'Farhana Akter',
                'email' => 'farhana@example.com',
                'store_name' => 'Akter Pharmacy',
                'subject' => 'demo',
                'message' => 'We run two pharmacies in Mirpur and would like a demo of batch and expiry tracking.',
            ]);
            ContactMessage::create([
                'name' => 'Rafiq Hasan',
                'email' => 'rafiq@example.com',
                'store_name' => null,
                'subject' => 'sales',
                'message' => 'Is there a discount for paying yearly with five branches?',
            ]);
        }
    }
}
