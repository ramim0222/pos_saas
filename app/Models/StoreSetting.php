<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\CurrentStore;
use App\Support\Local;
use Illuminate\Database\Eloquent\Model;

class StoreSetting extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_name',
        'logo_path',
        'address',
        'phone',
        'email',
        'business_hours',
        'receipt_logo_enabled',
        'receipt_header',
        'receipt_footer',
        'tax_inclusive',
        'tax_classes',
        'currency_symbol',
        'currency_code',
        'date_format',
        'timezone',
        'last_exported_at',
        'daily_summary_sent_for',
        'notify_low_stock',
        'notify_daily_sales_email',
        'loyalty_enabled',
        'loyalty_spend_per_point',
        'loyalty_point_value',
        'receipt_paper',
        'receipt_locale',
        'receipt_bangla_digits',
    ];

    public const DEFAULT_TAX_CLASSES = [
        ['name' => 'standard', 'label' => 'Standard', 'rate' => 5],
        ['name' => 'reduced', 'label' => 'Reduced', 'rate' => 2.5],
        ['name' => 'zero', 'label' => 'Zero-rated', 'rate' => 0],
    ];

    protected function casts(): array
    {
        return [
            'business_hours' => 'array',
            'tax_classes' => 'array',
            'receipt_logo_enabled' => 'boolean',
            'receipt_bangla_digits' => 'boolean',
            'tax_inclusive' => 'boolean',
            'notify_low_stock' => 'boolean',
            'notify_daily_sales_email' => 'boolean',
            'loyalty_enabled' => 'boolean',
            'loyalty_spend_per_point' => 'decimal:2',
            'loyalty_point_value' => 'decimal:2',
            'last_exported_at' => 'datetime',
            'daily_summary_sent_for' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // Local keeps the store's timezone and currency for the request.
        static::saved(fn () => Local::forget());
        static::deleted(fn () => Local::forget());
    }

    /** The current store's settings, or unsaved defaults if it has never saved any. */
    public static function current(): self
    {
        return static::query()->first() ?? new static([
            'store_name' => CurrentStore::store()?->name ?? 'Store',
            'tax_inclusive' => false,
            'tax_classes' => self::DEFAULT_TAX_CLASSES,
            'currency_symbol' => '৳',
            'loyalty_enabled' => true,
            'loyalty_spend_per_point' => 100,
            'loyalty_point_value' => 1,
            'receipt_paper' => '80',
            'receipt_locale' => 'en',
            'receipt_bangla_digits' => false,
            // Same as the column defaults, so a store without a settings row
            // still gets the alerts it would get with one.
            'notify_low_stock' => true,
            'notify_daily_sales_email' => false,
        ]);
    }

    /** Tax rate (percent) for a product's tax class; an unknown class is untaxed. */
    public function taxRate(?string $class): float
    {
        $match = collect($this->tax_classes ?: self::DEFAULT_TAX_CLASSES)->firstWhere('name', $class);

        return (float) ($match['rate'] ?? 0);
    }
}
