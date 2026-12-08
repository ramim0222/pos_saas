<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * What the platform team did, and to which store. Rows are only ever added.
 */
class PlatformAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'platform_admin_id',
        'store_id',
        'action',
        'description',
        'meta',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'platform_admin_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public static function record(string $action, string $description, Store|int|null $store = null, array $meta = [], ?PlatformAdmin $admin = null): self
    {
        $admin ??= Auth::guard('platform')->user();

        return static::create([
            'platform_admin_id' => $admin?->id,
            'store_id' => $store instanceof Store ? $store->id : $store,
            'action' => $action,
            'description' => $description,
            'meta' => $meta ?: null,
            'ip_address' => request()?->ip(),
        ]);
    }
}
