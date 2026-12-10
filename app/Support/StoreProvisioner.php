<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sets up a new store at signup: the store, its owner, a first branch,
 * a trial subscription and default settings, in one transaction.
 */
class StoreProvisioner
{
    /**
     * @param  array{store_name: string, branch_name?: ?string, name: string, email: string, phone: string, password: string}  $data
     */
    public static function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $store = Store::create(['name' => $data['store_name'], 'phone' => $data['phone']]);

            return CurrentStore::run($store, function () use ($store, $data) {
                $owner = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'password' => $data['password'],
                    'role' => 'owner',
                    'staff_status' => 'active',
                    'locale' => $data['locale'] ?? 'en',
                ]);

                $store->update(['owner_id' => $owner->id]);

                $branch = Branch::create([
                    'name' => $data['branch_name'] ?? null ?: 'Main branch',
                    'phone' => $data['phone'],
                    'manager_id' => $owner->id,
                    'is_active' => true,
                ]);
                $owner->branches()->attach($branch->id);

                Subscription::current();

                StoreSetting::create([
                    'store_name' => $store->name,
                    'phone' => $data['phone'],
                    'email' => $data['email'],
                ]);

                return $owner;
            });
        });
    }
}
