<?php

namespace Database\Seeders;

use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Demo data only: sample products, sales and known logins must never reach a live store.
        if (app()->environment('production')) {
            $this->command?->error('DatabaseSeeder adds demo data and known logins. It will not run in production.');

            return;
        }

        User::firstOrCreate(
            ['email' => 'test@example.com'],
            User::factory()->make([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ])->getAttributes(),
        );

        $this->call(ProductCatalogSeeder::class);
        $this->call(InventorySeeder::class);
        $this->call(PurchaseSeeder::class);
        $this->call(SalesSeeder::class);
        $this->call(CustomerGroupSeeder::class);
        $this->call(BillingSeeder::class);
        $this->call(StaffSeeder::class);
        $this->call(StoreSettingSeeder::class);
        $this->call(BranchSeeder::class);
    }
}
