<?php

namespace App\Support;

use App\Models;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

/**
 * Everything the current store has, as a ZIP of CSV files (B43). One file
 * per table, every column but internal ones, so it opens in Excel and is
 * complete enough to move to another system.
 *
 * Rows come through each model's store scope, so another store's data can't
 * get in. Passwords, tokens and 2FA secrets are never exported.
 */
class StoreExport
{
    /** file name => model whose (store-scoped) rows it holds */
    private const TABLES = [
        'branches' => Models\Branch::class,
        'products' => Models\Product::class,
        'product_variants' => Models\ProductVariant::class,
        'product_categories' => Models\ProductCategory::class,
        'brands' => Models\Brand::class,
        'units' => Models\Unit::class,
        'stock_levels' => Models\StockLevel::class,
        'stock_movements' => Models\StockMovement::class,
        'product_batches' => Models\ProductBatch::class,
        'stock_counts' => Models\StockCount::class,
        'stock_count_items' => Models\StockCountItem::class,
        'transfer_requests' => Models\TransferRequest::class,
        'customers' => Models\Customer::class,
        'customer_groups' => Models\CustomerGroup::class,
        'customer_payments' => Models\CustomerPayment::class,
        'loyalty_ledger' => Models\LoyaltyLedgerEntry::class,
        'suppliers' => Models\Supplier::class,
        'supplier_payments' => Models\SupplierPayment::class,
        'purchase_orders' => Models\PurchaseOrder::class,
        'purchase_order_items' => Models\PurchaseOrderItem::class,
        'sales' => Models\Sale::class,
        'sale_items' => Models\SaleItem::class,
        'sale_refunds' => Models\SaleRefund::class,
        'sale_refund_items' => Models\SaleRefundItem::class,
        'shifts' => Models\Shift::class,
        'cash_movements' => Models\CashMovement::class,
        'subscription_payments' => Models\BillingPayment::class,
        'activity_log' => Models\ActivityLog::class,
    ];

    /** Never leave the database, whatever table they're in. */
    private const HIDDEN = ['store_id', 'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'bkash_payment_id'];

    /** Builds the ZIP in a temp file and returns its path; the caller deletes it. */
    public static function build(string $storeName): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is needed to export data.');
        }

        $path = tempnam(sys_get_temp_dir(), 'dokan-export-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $parts = [];

        $counts = [];
        foreach (self::TABLES as $file => $model) {
            // Deleted products and the like still appear in old sales: include them.
            $query = method_exists($model, 'bootSoftDeletes') ? $model::withTrashed() : $model::query();
            $counts[$file] = self::addCsv($zip, $parts, $file, $query);
        }

        // Payments have no store column of their own: take them through their sales.
        $saleIds = Sale::query()->select('id');
        $counts['sale_payments'] = self::addCsv($zip, $parts, 'sale_payments',
            DB::table('sale_payments')->whereIn('sale_id', $saleIds->toBase()));

        $counts['staff'] = self::addCsv($zip, $parts, 'staff', User::inCurrentStore()->toBase()
            ->select(['id', 'name', 'email', 'phone', 'role', 'staff_status', 'invited_at', 'last_login_at', 'created_at']));

        $zip->addFromString('README.txt', self::readme($storeName, $counts));
        $zip->close();

        foreach ($parts as $part) {
            @unlink($part);
        }

        return $path;
    }

    private static function addCsv(ZipArchive $zip, array &$parts, string $file, Builder|QueryBuilder $query): int
    {
        $base = $query instanceof Builder ? $query->toBase() : $query;
        $part = tempnam(sys_get_temp_dir(), 'dokan-csv-');
        $parts[] = $part;
        $handle = fopen($part, 'w');
        // A UTF-8 mark so Excel shows ৳ and Bangla names correctly.
        fwrite($handle, "\xEF\xBB\xBF");

        $header = null;
        $count = 0;
        $base->orderBy($base->from.'.id')->chunk(1000, function ($rows) use ($handle, &$header, &$count) {
            foreach ($rows as $row) {
                $row = array_diff_key((array) $row, array_flip(self::HIDDEN));
                if ($header === null) {
                    $header = array_keys($row);
                    fputcsv($handle, $header);
                }
                fputcsv($handle, CsvSafe::row(array_values($row)));
                $count++;
            }
        });

        if ($header === null) {
            fputcsv($handle, ['(no rows)']);
        }

        fclose($handle);
        $zip->addFile($part, "{$file}.csv");

        return $count;
    }

    private static function readme(string $storeName, array $counts): string
    {
        $lines = [
            "Dokan data export for {$storeName}",
            'Made '.Local::dateTime(now()).' ('.Local::timezone().').',
            '',
            'One CSV file per table. Times inside the files are in UTC; money is in '.Local::settings()['currency_code'].'.',
            'Rows link to each other by id: sale_items.sale_id is sales.id, and so on.',
            'Passwords and security codes are never included.',
            '',
            'Rows per file:',
        ];

        foreach ($counts as $file => $count) {
            $lines[] = str_pad("{$file}.csv", 28).$count;
        }

        return implode("\r\n", $lines)."\r\n";
    }
}
