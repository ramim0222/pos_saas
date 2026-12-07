<?php

namespace App\Providers;

use App\Listeners\RecordLogin;
use App\Models\User;
use App\Support\CurrentStore;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Role abilities from config/permissions.php, checked with `can:` middleware.
        foreach (config('permissions.abilities') as $ability => $roles) {
            Gate::define($ability, fn (User $user) => $user->store_id !== null && in_array($user->role, $roles, true));
        }

        // Users have no global store scope (login and password reset must find them),
        // so staff route bindings are limited to the current store by hand.
        Route::bind('staff', fn (string $value) => User::query()
            ->where('store_id', CurrentStore::id() ?? 0)
            ->findOrFail($value));

        Event::listen(Login::class, RecordLogin::class);
    }
}
