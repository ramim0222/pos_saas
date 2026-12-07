<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SaleItem;
use Illuminate\Support\Collection;

/**
 * Cost of a sold line: the cost recorded on the sale item, else the
 * product's (or variant's) current average cost, else null (unknown).
 * Unknown stays unknown; reports show it rather than guessing.
 */
class ItemCosts
{
    private Collection $products;

    private Collection $variants;

    public function __construct()
    {
        $this->products = Product::withTrashed()->whereNotNull('cost_price')->pluck('cost_price', 'id');
        $this->variants = ProductVariant::whereNotNull('cost_price')->pluck('cost_price', 'id');
    }

    public function of(SaleItem $item): ?float
    {
        $cost = $item->unit_cost
            ?? ($item->variant_id ? $this->variants->get($item->variant_id) : null)
            ?? $this->products->get($item->product_id);

        return $cost === null ? null : (float) $cost;
    }
}
