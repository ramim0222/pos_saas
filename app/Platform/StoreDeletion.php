<?php

namespace App\Platform;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Deletes a store and everything in it: records, staff accounts and their
 * notifications, messages its staff sent through the contact form, and
 * uploaded files. Very large stores are better deleted with
 * `php artisan stores:delete`, which has no web time limit. Cannot be undone; backups
 * holding the store age out within backup.keep_days.
 *
 * Kept: the store's billing payments, copied to deleted_store_billing because
 * financial records must outlive the account, and an entry in the platform
 * audit log naming the store.
 *
 * Rows go children first, in one transaction. Before committing, every table
 * with a store_id column is checked; if one still holds a row for the store
 * (a table added later and not listed here), everything is rolled back.
 */
class StoreDeletion
{
    /**
     * Tables deleted by store_id, in foreign key order (children first).
     * A table missing here makes delete() refuse, not leave data behind.
     */
    private const BY_STORE = [
        'sale_refund_items', 'sale_refunds',
        'loyalty_ledger_entries',
        'sale_items', 'sales',
        'customer_payments', 'cash_movements', 'held_carts', 'till_devices',
        'shifts',
        'stock_count_items', 'stock_counts',
        'stock_movements', 'stock_levels', 'product_batches', 'transfer_requests',
        'supplier_payments', 'purchase_order_items', 'purchase_orders', 'suppliers',
        'product_variants', 'products', 'product_categories', 'brands', 'units',
        'customers', 'customer_groups',
        'manual_payment_submissions', 'billing_payments', 'subscriptions',
        'activity_logs', 'store_settings',
        'branches',
    ];

    /** Tables with a store_id that are kept on purpose. */
    private const KEPT = ['platform_audit_logs', 'deleted_store_billing'];

    /** What the store holds now, by table, for the confirmation screen. */
    public function counts(Store $store): array
    {
        return collect(self::BY_STORE)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->where('store_id', $store->id)->count()])
            ->put('users', DB::table('users')->where('store_id', $store->id)->count())
            ->put('contact_messages', DB::table('contact_messages')
                ->whereIn('email', DB::table('users')->where('store_id', $store->id)->select('email'))->count())
            ->filter()
            ->all();
    }

    /**
     * @param  string  $by  who asked: an admin's name, or "automatic (unpaid 90 days)"
     * @return array{deleted: array<string, int>, files: int}
     */
    public function delete(Store $store, string $reason, string $by, ?PlatformAdmin $admin = null): array
    {
        // A large store takes a while (about 12 s for 30,000 sales on MariaDB);
        // don't let the web time limit roll it back halfway.
        set_time_limit(max(300, (int) ini_get('max_execution_time')));

        $id = $store->id;
        $files = $this->files($id);
        $deleted = [];

        DB::transaction(function () use ($store, $id, $reason, $by, $admin, &$deleted) {
            $this->archiveBilling($store, $by);

            $users = DB::table('users')->where('store_id', $id)->select('id');
            $sales = DB::table('sales')->where('store_id', $id)->select('id');
            $products = DB::table('products')->where('store_id', $id)->select('id');

            // Children that have no store_id of their own.
            $deleted['sale_payments'] = DB::table('sale_payments')->whereIn('sale_id', $sales)->delete();
            $deleted['product_images'] = DB::table('product_images')->whereIn('product_id', $products)->delete();

            foreach (self::BY_STORE as $table) {
                $deleted[$table] = DB::table($table)->where('store_id', $id)->delete();
            }

            // Staff accounts and what hangs off them.
            $emails = DB::table('users')->where('store_id', $id)->pluck('email');
            $deleted['staff_branches'] = DB::table('staff_branches')->whereIn('user_id', $users)->delete();
            // Sessions are left to expire: sessions.user_id holds whoever was signed
            // in on the default guard, which in /platform is a platform admin whose id
            // can equal a store user's. A deleted user's session signs nobody in.
            $deleted['notifications'] = DB::table('notifications')
                ->whereIn('notifiable_type', [User::class, (new User)->getMorphClass()])
                ->whereIn('notifiable_id', $users)->delete();
            $deleted['password_reset_tokens'] = DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            // The contact inbox isn't linked to stores; messages are matched by the staff's addresses.
            $deleted['contact_messages'] = DB::table('contact_messages')->whereIn('email', $emails)->delete();

            DB::table('stores')->where('id', $id)->update(['owner_id' => null]);
            $deleted['users'] = DB::table('users')->where('store_id', $id)->delete();

            $this->assertNothingLeft($id);

            DB::table('stores')->where('id', $id)->delete();

            // The store row is gone, so the entry names it instead of linking it.
            PlatformAuditLog::record('store.deleted', "Deleted store #{$id} {$store->name}. By: {$by}. Reason: {$reason}", null, [
                'store_id' => $id,
                'store_name' => $store->name,
                'reason' => $reason,
                'rows' => array_filter($deleted),
            ], $admin);
        });

        // Files only once the rows are gone for good; a failure here leaves
        // orphan files, never records pointing at missing files.
        $removed = 0;
        foreach ($files as [$disk, $path]) {
            try {
                if (Storage::disk($disk)->exists($path)) {
                    Storage::disk($disk)->delete($path);
                    $removed++;
                }
            } catch (Throwable $e) {
                Log::warning("Could not delete {$disk}:{$path} of deleted store #{$id}: {$e->getMessage()}");
            }
        }

        return ['deleted' => array_filter($deleted), 'files' => $removed];
    }

    /** @return array<int, array{0: string, 1: string}> [disk, path] of every file the store uploaded. */
    private function files(int $id): array
    {
        $paths = fn (Builder $query, string $column, string $disk) => $query->whereNotNull($column)->pluck($column)
            ->map(fn ($path) => [$disk, $path])->all();

        return [
            ...$paths(DB::table('product_images')->whereIn('product_id', DB::table('products')->where('store_id', $id)->select('id')), 'path', 'public'),
            ...$paths(DB::table('store_settings')->where('store_id', $id), 'logo_path', 'public'),
            ...$paths(DB::table('manual_payment_submissions')->where('store_id', $id), 'screenshot_path', 'local'),
        ];
    }

    private function archiveBilling(Store $store, string $by): void
    {
        $payments = DB::table('billing_payments')->where('store_id', $store->id)->orderBy('id')->get();
        if ($payments->isEmpty()) {
            return;
        }

        $owner = $store->owner_id ? DB::table('users')->where('id', $store->owner_id)->first(['name', 'email']) : null;

        DB::table('deleted_store_billing')->insert([
            'store_id' => $store->id,
            'store_name' => $store->name,
            'owner_name' => $owner?->name,
            'owner_email' => $owner?->email,
            'payments' => $payments->toJson(),
            'deleted_by' => $by,
            'deleted_at' => now(),
        ]);
    }

    private function assertNothingLeft(int $id): void
    {
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            $name = $table['name'];
            if (in_array($name, self::KEPT, true) || ! Schema::hasColumn($name, 'store_id')) {
                continue;
            }
            if (DB::table($name)->where('store_id', $id)->exists()) {
                throw new RuntimeException("Store #{$id} still has rows in {$name}; nothing was deleted. Add {$name} to StoreDeletion::BY_STORE.");
            }
        }
    }
}
