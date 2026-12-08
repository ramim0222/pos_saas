<?php

namespace App\Models;

use App\Notifications\PlatformPasswordLink;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A member of the Dokan team. Signs in at /platform with the "platform" guard
 * and must use an authenticator app.
 *
 * Roles: "admin" can also change plans, subscriptions and the team;
 * "support" can see everything, review payments, answer the inbox and sign in
 * as a store owner.
 */
class PlatformAdmin extends Authenticatable
{
    use Notifiable;

    public const ROLES = ['admin', 'support'];

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new PlatformPasswordLink($token));
    }
}
