<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A unit of sale the store picks from on products (products keep the name in unit_type). */
class Unit extends Model
{
    use BelongsToStore;

    public const DEFAULTS = ['pcs', 'kg', 'litre', 'box', 'pack'];

    protected $fillable = ['name'];
}
