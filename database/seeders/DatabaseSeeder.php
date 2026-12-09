<?php

namespace Database\Seeders;

use App\Support\LowStock;
use App\Models\Store;
use App\Models\User;
use App\Support\CurrentStore;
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

        // Demo stock changes shouldn't fill the bell with low-stock alerts.
        LowStock::$paused = true;

        // All demo data belongs to one store; records created below are stamped with it.
        $store = Store::firstOrCreate(['name' => 'Dokan General Store'], ['phone' => '01711-223344']);
        CurrentStore::set($store);

        $owner = User::firstOrCreate(
            ['email' => 'test@example.com'],
            User::factory()->make([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ])->getAttributes(),
        );
        $store->update(['owner_id' => $owner->id]);

        $this->call(ProductCatalogSeeder::class);
        $this->call(InventorySeeder::class);
        $this->call(PurchaseSeeder::class);
        $this->call(SalesSeeder::class);
        $this->call(CustomerGroupSeeder::class);
        $this->call(BillingSeeder::class);
        $this->call(StaffSeeder::class);
        $this->call(StoreSettingSeeder::class);
        $this->call(BranchSeeder::class);

        CurrentStore::forget();

        // A second, separate store to check that stores can't see each other.
        $this->call(SecondStoreSeeder::class);

        // The Dokan team's own sign-in for /platform (B26).
        $this->call(PlatformAdminSeeder::class);

        LowStock::$paused = false;
    }
}
