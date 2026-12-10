<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\StaffInvitation;
use App\Support\Activity;
use App\Support\Local;
use App\Support\Plans;
use App\Support\StoreRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StaffController extends Controller
{
    private const ROLE_LABELS = [
        'owner' => 'Owner',
        'manager' => 'Manager',
        'cashier' => 'Cashier',
        'inventory_staff' => 'Inventory Staff',
    ];

    public function index(Request $request): Response
    {
        $filterUser = $request->integer('user');

        $staff = User::inCurrentStore()
            ->with('branches')
            ->orderByRaw("case role when 'owner' then 0 when 'manager' then 1 when 'cashier' then 2 when 'inventory_staff' then 3 else 4 end")
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => $this->transform($u));

        $logs = ActivityLog::with('user:id,name')
            ->when($filterUser, fn ($q) => $q->where('user_id', $filterUser))
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'user' => $log->user?->name ?? 'Former staff member',
                'user_id' => $log->user_id,
                'action' => $log->action,
                'description' => $log->description,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at->diffForHumans(),
            ]);

        return Inertia::render('Admin/Staff/Index', [
            'staff' => $staff,
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'usage' => $this->usage(),
            'activityLogs' => $logs,
            'filterUser' => $filterUser,
            'canManage' => $request->user()->can('staff.manage'),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            // Email is the sign-in name, so it must be unique across every store.
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'name' => ['required', 'string', 'max:150'],
            'role' => ['required', 'in:manager,cashier,inventory_staff'],
            'branch_ids' => ['array'],
            'branch_ids.*' => [StoreRule::exists('branches')],
        ], [
            'email.unique' => 'This email already has a Dokan account.',
        ]);

        ['used' => $used, 'limit' => $limit, 'plan' => $plan] = $this->usage();

        if ($limit !== null && $used >= $limit) {
            throw ValidationException::withMessages(['email' => __('You\'ve reached your :plan plan\'s staff limit (:limit). Upgrade to invite more team members.', ['plan' => $plan, 'limit' => $limit])]);
        }

        $staff = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            // Unusable until the invitee sets their own password from the email link.
            'password' => Hash::make(Str::random(40)),
            'role' => $validated['role'],
            'staff_status' => 'invited',
            'invited_at' => now(),
            'locale' => $request->user()->locale ?: 'en',
        ]);

        $staff->branches()->sync($validated['branch_ids'] ?? []);
        $staff->notify(new StaffInvitation($request->user()));

        Activity::log('staff.invite', "Invited {$staff->name} as ".self::ROLE_LABELS[$validated['role']]);

        return back()->with('status', __('Invitation sent to :email.', ['email' => $staff->email]));
    }

    public function resendInvite(Request $request, User $staff): RedirectResponse
    {
        if ($staff->staff_status !== 'invited') {
            throw ValidationException::withMessages(['status' => __(':name has already joined.', ['name' => $staff->name])]);
        }

        $staff->update(['invited_at' => now()]);
        $staff->notify(new StaffInvitation($request->user()));

        Activity::log('staff.invite', "Resent the invitation to {$staff->name}");

        return back()->with('status', __('Invitation sent again to :email.', ['email' => $staff->email]));
    }

    public function updateRole(Request $request, User $staff): RedirectResponse
    {
        $this->guardStaff($staff);

        $validated = $request->validate([
            'role' => ['required', 'in:manager,cashier,inventory_staff'],
        ]);

        $staff->update(['role' => $validated['role']]);
        Activity::log('staff.role', "Changed {$staff->name}'s role to ".self::ROLE_LABELS[$validated['role']]);

        return back()->with('status', 'role-updated');
    }

    public function reassignBranches(Request $request, User $staff): RedirectResponse
    {
        $this->guardStaff($staff);

        $validated = $request->validate([
            'branch_ids' => ['array'],
            'branch_ids.*' => [StoreRule::exists('branches')],
        ]);

        $staff->branches()->sync($validated['branch_ids'] ?? []);
        Activity::log('staff.branches', "Updated {$staff->name}'s branch assignment");

        return back()->with('status', 'branches-updated');
    }

    public function suspend(Request $request, User $staff): RedirectResponse
    {
        $this->guardStaff($staff);

        $staff->update(['staff_status' => 'suspended']);
        Activity::log('staff.suspend', "Suspended {$staff->name}");

        return back()->with('status', 'staff-suspended');
    }

    public function reactivate(Request $request, User $staff): RedirectResponse
    {
        $this->guardStaff($staff);

        if ($staff->staff_status !== 'suspended') {
            throw ValidationException::withMessages(['status' => __(':name is not suspended.', ['name' => $staff->name])]);
        }

        ['used' => $used, 'limit' => $limit, 'plan' => $plan] = $this->usage();
        if ($limit !== null && $used >= $limit) {
            throw ValidationException::withMessages(['status' => __('You\'ve reached your :plan plan\'s staff limit (:limit).', ['plan' => $plan, 'limit' => $limit])]);
        }

        $staff->update(['staff_status' => 'active']);
        Activity::log('staff.reactivate', "Reactivated {$staff->name}");

        return back()->with('status', 'staff-reactivated');
    }

    public function remove(Request $request, User $staff): RedirectResponse
    {
        $this->guardStaff($staff);

        $name = $staff->name;
        $staff->delete();
        Activity::log('staff.remove', "Removed {$name} from the team");

        return back()->with('status', 'staff-removed');
    }

    /**
     * Staff seats in use against the store's plan. Suspended staff don't count.
     *
     * @return array{used: int, limit: ?int, plan: string}
     */
    private function usage(): array
    {
        $plan = Subscription::current()->plan;

        return [
            'used' => User::inCurrentStore()->where('staff_status', '!=', 'suspended')->count(),
            'limit' => Plans::limit($plan, 'staff'),
            'plan' => $plan,
        ];
    }

    private function guardStaff(User $staff): void
    {
        if ($staff->isOwner()) {
            throw ValidationException::withMessages(['role' => __('The store owner account cannot be modified here.')]);
        }
    }

    private function transform(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role,
            'role_label' => self::ROLE_LABELS[$u->role] ?? $u->role,
            'status' => $u->staff_status,
            'branches' => $u->branches->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name]),
            'last_login_at' => $u->last_login_at?->diffForHumans(),
            'invited_at' => Local::date($u->invited_at),
        ];
    }
}
