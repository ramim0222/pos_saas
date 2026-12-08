<?php

namespace App\Models;

use App\Support\Plans;
use Illuminate\Database\Eloquent\Model;

/**
 * A subscription plan. Prices are whole taka; a null price is agreed with
 * sales, and a null limit means unlimited. Not store data: every store
 * reads the same plans.
 */
class Plan extends Model
{
    protected $fillable = [
        'name',
        'description',
        'monthly_price',
        'yearly_price',
        'max_branches',
        'max_staff',
        'features',
        'self_serve',
        'featured',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'integer',
            'yearly_price' => 'integer',
            'max_branches' => 'integer',
            'max_staff' => 'integer',
            'features' => 'array',
            'self_serve' => 'boolean',
            'featured' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Plans::flush());
        static::deleted(fn () => Plans::flush());
    }

    /** The shape the pricing pages and the billing screen use. */
    public function toPublicArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'monthly' => $this->monthly_price,
            'yearly' => $this->yearly_price,
            'branches' => $this->max_branches,
            'staff' => $this->max_staff,
            'features' => $this->features ?? [],
            'custom' => ! $this->self_serve,
            'featured' => $this->featured,
        ];
    }
}
