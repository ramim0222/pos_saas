<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Notifications\PlatformPasswordLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Dokan team's platform accounts. New members get an email link to set
 * their password, then connect an authenticator app at first sign-in.
 * Nobody can change their own role or access, and there is always at least
 * one active admin.
 */
class TeamController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/Team/Index', [
            'members' => PlatformAdmin::orderByDesc('is_active')->orderBy('name')->get()->map(fn (PlatformAdmin $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'role' => $m->role,
                'active' => $m->is_active,
                'two_factor' => $m->hasTwoFactor(),
                'last_login' => $m->last_login_at?->diffForHumans(),
                'added' => $m->created_at?->format('d M Y'),
            ]),
            'roles' => PlatformAdmin::ROLES,
            'canManage' => Auth::guard('platform')->user()->isAdmin(),
            'me' => Auth::guard('platform')->id(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('platform_admins', 'email')],
            'role' => ['required', Rule::in(PlatformAdmin::ROLES)],
        ]);

        $member = PlatformAdmin::create([...$data, 'password' => Str::random(64), 'is_active' => true]);
        $member->notify(new PlatformPasswordLink(Password::broker('platform_admins')->createToken($member), invite: true));

        PlatformAuditLog::record('team.added', "Added {$member->name} ({$member->email}) as {$member->role}", meta: ['member_id' => $member->id]);

        return back()->with('status', "{$member->name} added. They've been emailed a link to set a password.");
    }

    public function update(Request $request, PlatformAdmin $member): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(PlatformAdmin::ROLES)],
            'active' => ['required', 'boolean'],
        ]);

        $this->guardChange($member, $data['role'], $data['active']);

        $before = ['role' => $member->role, 'active' => $member->is_active];
        $member->update(['role' => $data['role'], 'is_active' => $data['active']]);

        $changes = [];
        if ($before['role'] !== $member->role) {
            $changes[] = "role {$before['role']} → {$member->role}";
        }
        if ($before['active'] !== $member->is_active) {
            $changes[] = $member->is_active ? 'enabled' : 'disabled';
        }

        if ($changes) {
            PlatformAuditLog::record('team.updated', "Changed {$member->name}: ".implode(', ', $changes), meta: ['member_id' => $member->id, 'before' => $before, 'after' => $data]);
        }

        return back()->with('status', "{$member->name} updated");
    }

    public function sendPasswordLink(PlatformAdmin $member): RedirectResponse
    {
        abort_if(! $member->is_active, 422, 'Enable the account first.');

        $member->notify(new PlatformPasswordLink(Password::broker('platform_admins')->createToken($member), invite: $member->last_login_at === null));
        PlatformAuditLog::record('team.password_link', "Sent {$member->name} a link to set a password", meta: ['member_id' => $member->id]);

        return back()->with('status', "Password link sent to {$member->email}");
    }

    public function resetTwoFactor(PlatformAdmin $member): RedirectResponse
    {
        if ($member->id === Auth::guard('platform')->id()) {
            throw ValidationException::withMessages(['status' => 'You can\'t reset your own authenticator app here.']);
        }

        $member->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        PlatformAuditLog::record('team.two_factor_reset', "Reset {$member->name}'s authenticator app; they must connect one again at next sign-in", meta: ['member_id' => $member->id]);

        return back()->with('status', "{$member->name} will connect a new authenticator app at next sign-in");
    }

    private function guardChange(PlatformAdmin $member, string $role, bool $active): void
    {
        if ($member->id === Auth::guard('platform')->id() && ($role !== $member->role || ! $active)) {
            throw ValidationException::withMessages(['status' => 'You can\'t change your own role or disable yourself. Ask another admin.']);
        }

        $losesAdmin = $member->isAdmin() && $member->is_active && ($role !== 'admin' || ! $active);
        if ($losesAdmin && PlatformAdmin::where('role', 'admin')->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['status' => 'There must be at least one active admin.']);
        }
    }
}
