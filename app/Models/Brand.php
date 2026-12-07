<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A brand name the store picks from on products (products keep the name as text). */
class Brand extends Model
{
    use BelongsToStore;

    protected $fillable = ['name'];
}
