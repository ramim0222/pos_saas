<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $request->user()?->only([
                    'id', 'name', 'email', 'phone', 'role', 'staff_status', 'email_verified_at', 'store_id',
                ]),
                'store' => fn () => $request->user()?->store?->only(['id', 'name']),
                // Abilities the frontend uses to hide what the user can't open.
                'can' => fn () => $request->user()
                    ? collect(array_keys(config('permissions.abilities')))
                        ->filter(fn (string $ability) => Gate::forUser($request->user())->allows($ability))
                        ->values()
                    : [],
            ],
            // Controllers flash a short slug or a full sentence as 'status';
            // the admin layout turns it into a toast.
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
            ],
            'ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
        ];
    }
}
