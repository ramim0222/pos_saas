<?php

namespace App\Http\Middleware;

use App\Models\ContactMessage;
use App\Models\ManualPaymentSubmission;
use App\Models\Subscription;
use App\Platform\Impersonation;
use App\Support\Local;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        if ($request->routeIs('platform.*')) {
            return $this->sharePlatform($request);
        }

        return [
            ...parent::share($request),
            // Set while a platform admin is signed in as this store's owner.
            'impersonation' => fn () => $this->impersonation(),
            'auth' => [
                'user' => fn () => $request->user()?->only([
                    'id', 'name', 'email', 'phone', 'role', 'staff_status', 'email_verified_at', 'store_id',
                ]),
                'store' => fn () => $request->user()?->store?->only(['id', 'name']),
                // Drives the trial / grace / read-only banner in the admin layout.
                'subscription' => fn () => $this->subscription($request),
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
            // The store's currency, date format and timezone (B41).
            'locale' => fn () => $request->user()?->store_id ? Local::forFrontend() : null,
            // Each person's own language: 'en' or 'bn' (Phase 7).
            'language' => fn () => SetLocale::for($request),
            // Dokan's own contact details for the public site; empty ones are hidden.
            'contact' => fn () => self::contact(),
            // The bell in the top bar.
            'notifications' => fn () => $request->user()?->store_id ? $this->notifications($request) : null,
            'ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
        ];
    }

    /** Unread count and the latest few, newest first. */
    private function notifications(Request $request): array
    {
        $user = $request->user();

        return [
            'unread' => $user->unreadNotifications()->count(),
            'recent' => $user->notifications()->latest()->limit(8)->get()->map(fn ($n) => [
                'id' => $n->id,
                'title' => $n->data['title'] ?? 'Notice',
                'body' => $n->data['body'] ?? null,
                'url' => $n->data['url'] ?? null,
                'kind' => $n->data['kind'] ?? 'info',
                'read' => $n->read_at !== null,
                'ago' => $n->created_at->diffForHumans(),
            ]),
        ];
    }

    /** The platform admin: its own user and counters, no store abilities. */
    private function sharePlatform(Request $request): array
    {
        return [
            ...parent::share($request),
            // The platform area is English only, whatever was chosen on the website.
            'language' => 'en',
            'auth' => [
                'user' => fn () => Auth::guard('platform')->user()?->only(['id', 'name', 'email', 'role']),
            ],
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
            ],
            'platform' => fn () => Auth::guard('platform')->check() ? [
                'pendingPayments' => ManualPaymentSubmission::acrossStores()->where('status', 'pending')->count(),
                'unreadMessages' => ContactMessage::whereNull('read_at')->whereNull('archived_at')->count(),
            ] : null,
            'ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
        ];
    }

    private function impersonation(): ?array
    {
        $session = Impersonation::current();

        return $session ? [
            'admin' => $session['admin_name'],
            'store' => $session['store_name'],
            'minutes_left' => max(0, (int) ceil(($session['expires_at'] - now()->timestamp) / 60)),
        ] : null;
    }

    private function subscription(Request $request): ?array
    {
        if (! $request->user()?->store_id) {
            return null;
        }

        $subscription = $request->attributes->get('subscription') ?? Subscription::current();

        return [
            'plan' => $subscription->plan,
            'status' => $subscription->status,
            'days_left' => $subscription->daysLeft(),
            'read_only' => $subscription->isReadOnly(),
            'grace_days' => Plans::GRACE_DAYS,
        ];
    }

    /** Phone numbers come with a dialable form for tel: and wa.me links. */
    public static function contact(): array
    {
        $digits = fn (?string $number) => $number ? preg_replace('/\D+/', '', $number) : null;
        $c = config('contact');

        return [
            'email' => $c['email'] ?: null,
            'phone' => $c['phone'] ?: null,
            'phone_href' => $c['phone'] ? 'tel:+'.$digits($c['phone']) : null,
            'whatsapp' => $c['whatsapp'] ?: null,
            'whatsapp_href' => $c['whatsapp'] ? 'https://wa.me/'.$digits($c['whatsapp']) : null,
            'address' => $c['address'] ? array_map('trim', explode('|', $c['address'])) : [],
            'hours' => $c['hours'] ?: null,
            'company' => $c['company'] ?: 'Dokan',
        ];
    }
}
