<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'sale_id',
        'product_id',
        'variant_id',
        'quantity',
        'unit_price',
        'unit_cost',
        'discount',
        'tax',
        'tax_rate',
        'line_total',
        'refunded_quantity',
        'refunded_amount',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'line_total' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
        ];
    }

    /** What this line cost the customer, tax included. */
    public function gross(): float
    {
        return round((float) $this->line_total + (float) $this->tax, 2);
    }

    public function refundableQuantity(): int
    {
        return (int) $this->quantity - (int) $this->refunded_quantity;
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
