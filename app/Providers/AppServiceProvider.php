<?php

namespace App\Providers;

use Illuminate\Validation\Rules\Password;
use App\Billing\BkashGateway;
use App\Billing\BkashTokenizedGateway;
use App\Billing\FakeBkashGateway;
use App\Listeners\RecordLogin;
use App\Models\Plan;
use App\Models\User;
use App\Support\CurrentStore;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // Plans, loaded once per request or queued job (see App\Support\Plans).
        $this->app->scoped('plans.all', fn () => Plan::query()->orderBy('sort_order')->orderBy('id')->get()->keyBy('name'));

        $this->app->singleton(BkashGateway::class, function ($app) {
            $config = $app['config']['services.bkash'];

            return match ($config['driver'] ?? null) {
                'tokenized' => new BkashTokenizedGateway($config),
                'fake' => $app->isProduction()
                    ? throw new \RuntimeException('The fake bKash driver cannot run in production.')
                    : new FakeBkashGateway,
                default => throw new \RuntimeException('Online bKash checkout is not configured (BKASH_DRIVER).'),
            };
        });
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

        // Passwords: 8 characters at least; in production also not one known from a breach
        // (checked against Have I Been Pwned by hash prefix, so the password never leaves).
        Password::defaults(fn () => app()->isProduction() ? Password::min(8)->uncompromised() : Password::min(8));

        // The public contact form (B48): a few messages a minute per visitor, and a daily cap.
        RateLimiter::for('contact', fn (Request $request) => [
            Limit::perMinute(3)->by($request->ip())->response($this->contactLimitResponse(...)),
            Limit::perDay(20)->by($request->ip())->response($this->contactLimitResponse(...)),
        ]);

        // Launch hardening: sign-ups per visitor, and the heavy or money-moving actions per person.
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perDay(20)->by($request->ip()),
        ]);
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('billing', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));
    }

    private function contactLimitResponse(): RedirectResponse
    {
        return back()->withInput()->withErrors(['message' => 'You have sent several messages already. Please wait a while and try again, or email us.']);
    }
}
