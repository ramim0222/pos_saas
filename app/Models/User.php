<?php

namespace App\Models;

use App\Http\Middleware\SetLocale;
use App\Support\CurrentStore;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'locale',
        'password',
        'role',
        'staff_status',
        'invited_at',
        'last_login_at',
    ];

    /**
     * Users are not globally scoped (sign-in and password reset look them up
     * before any store is known). New users join the current store, and store
     * screens query them through inCurrentStore().
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->store_id) && CurrentStore::id()) {
                $user->store_id = CurrentStore::id();
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'staff_branches');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function scopeInCurrentStore(Builder $query): Builder
    {
        return $query->where('store_id', CurrentStore::id() ?? 0);
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    /**
     * Branch IDs this user may see and act on, or null for every branch.
     * Owners see the whole store; everyone else only their assigned branches.
     */
    public function accessibleBranchIds(): ?array
    {
        if ($this->isOwner()) {
            return null;
        }

        return $this->branchIdsCache ??= $this->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
    }

    private ?array $branchIdsCache = null;

    public function canAccessBranch(int|string|null $branchId): bool
    {
        $ids = $this->accessibleBranchIds();

        return $ids === null || in_array((int) $branchId, $ids, true);
    }

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'invited_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** Notifications (mail and bell) are written in this person's language. */
    public function preferredLocale(): string
    {
        return in_array($this->locale, SetLocale::SUPPORTED, true) ? $this->locale : 'en';
    }
}
