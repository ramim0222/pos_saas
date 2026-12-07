<?php

namespace Database\Factories;

use App\Models\Store;
use App\Models\User;
use App\Support\CurrentStore;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * A new user owns a new store unless a store is current or given with forStore().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => fn () => CurrentStore::id() ?: Store::factory(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'role' => 'owner',
            'staff_status' => 'active',
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            if ($user->role === 'owner' && $user->store && ! $user->store->owner_id) {
                $user->store->update(['owner_id' => $user->id]);
            }
        });
    }

    public function forStore(Store $store): static
    {
        return $this->state(fn () => ['store_id' => $store->id]);
    }

    public function role(string $role): static
    {
        return $this->state(fn () => ['role' => $role]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
