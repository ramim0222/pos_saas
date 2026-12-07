<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToStore, SoftDeletes;

    protected $fillable = [
        'name',
        'sku',
        'barcode',
        'category_id',
        'brand',
        'unit_type',
        'tax_class',
        'description',
        'status',
        'price',
        'branch_stocks',
        'reorder_point',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'branch_stocks' => 'array',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function stockLevels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ProductBatch::class);
    }

    public function getTotalStockAttribute(): int
    {
        // stock_levels is the only source of truth. The legacy
        // products.branch_stocks and product_variants.stock columns are not read.
        if ($this->relationLoaded('stockLevels')) {
            return (int) $this->stockLevels->sum('quantity');
        }

        return (int) $this->stockLevels()->sum('quantity');
    }

    public function getIsLowStockAttribute(): bool
    {
        return $this->total_stock > 0 && $this->total_stock <= $this->reorder_point;
    }

    public function getIsOutOfStockAttribute(): bool
    {
        return $this->total_stock <= 0;
    }
}
