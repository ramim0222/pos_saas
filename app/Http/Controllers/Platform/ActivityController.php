<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The platform audit log: sign-ins, payment reviews, subscription and plan
 * changes, team changes, and every session signed in as a store owner.
 */
class ActivityController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'admin' => ['nullable', 'integer'],
            'store' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:64'],
        ]);

        $logs = PlatformAuditLog::with(['admin:id,name', 'store:id,name'])
            ->when($filters['admin'] ?? null, fn ($q, $id) => $q->where('platform_admin_id', $id))
            ->when($filters['store'] ?? null, fn ($q, $id) => $q->where('store_id', $id))
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', 'like', "{$action}%"))
            ->latest('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (PlatformAuditLog $log) => self::row($log));

        return Inertia::render('Platform/Activity/Index', [
            'logs' => $logs,
            'filters' => [
                'admin' => $filters['admin'] ?? '',
                'store' => $filters['store'] ?? '',
                'action' => $filters['action'] ?? '',
            ],
            'admins' => PlatformAdmin::orderBy('name')->get(['id', 'name']),
            'actions' => [
                'login' => 'Sign-ins',
                'impersonation' => 'Support sessions',
                'payment' => 'Payment reviews',
                'subscription' => 'Subscription changes',
                'plan' => 'Plan changes',
                'team' => 'Team changes',
            ],
        ]);
    }

    public static function row(PlatformAuditLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'description' => $log->description,
            'admin' => $log->admin?->name ?? 'Removed account',
            'store' => $log->store_id ? ['id' => $log->store_id, 'name' => $log->store?->name] : null,
            'ip' => $log->ip_address,
            'time' => $log->created_at?->format('d M Y H:i'),
            'ago' => $log->created_at?->diffForHumans(),
        ];
    }
}
