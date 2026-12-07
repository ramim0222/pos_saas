<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use App\Support\CurrentStore;
use App\Support\StoreProvisioner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * A small second store (owner second@example.com / password) for checking
 * by hand that one store never sees another's data.
 */
class SecondStoreSeeder extends Seeder
{
    public function run(): void
    {
        if (User::where('email', 'second@example.com')->exists()) {
            return;
        }

        $owner = StoreProvisioner::create([
            'store_name' => 'Rahim Traders',
            'branch_name' => 'Bogura',
            'name' => 'Rahim Uddin',
            'email' => 'second@example.com',
            'phone' => '01800-000000',
            'password' => Hash::make('password'),
        ]);
        $owner->forceFill(['email_verified_at' => now()])->save();

        CurrentStore::run($owner->store_id, function () use ($owner) {
            $branchId = $owner->branches()->value('branches.id');

            foreach ([['Mustard Oil, 1L', 'RT-OIL-1', 310, 24], ['Atta, 2kg', 'RT-ATTA-2', 150, 40]] as [$name, $sku, $price, $qty]) {
                $product = Product::create([
                    'name' => $name,
                    'sku' => $sku,
                    'price' => $price,
                    'unit_type' => 'pcs',
                    'tax_class' => 'standard',
                    'status' => 'active',
                    'reorder_point' => 5,
                ]);
                StockService::change($product->id, null, $branchId, $qty, 'opening_stock', ['notes' => 'Opening stock']);
            }

            Customer::create(['name' => 'Karim Sheikh', 'phone' => '01900-111222']);
        });
    }
}
