<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Services\ShiftService;
use App\Support\Activity;
use App\Support\BranchAccess;
use App\Support\Local;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ShiftController extends Controller
{
    public function index(Request $request): Response
    {
        $shifts = BranchAccess::apply(Shift::query())
            ->with(['branch:id,name', 'user:id,name', 'closer:id,name'])
            ->latest('opened_at')
            ->limit(100)
            ->get()
            ->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'branch' => $shift->branch?->name,
                'user' => $shift->user?->name,
                'opened_at' => Local::at($shift->opened_at)->format('d M, g:i A'),
                'closed_at' => Local::at($shift->closed_at)?->format('d M, g:i A'),
                'closed_by' => $shift->closer?->name,
                'opening_float' => (float) $shift->opening_float,
                'expected_cash' => $shift->isOpen() ? ShiftService::summary($shift)['expected_cash'] : (float) $shift->expected_cash,
                'counted_cash' => $shift->counted_cash !== null ? (float) $shift->counted_cash : null,
                'difference' => $shift->difference !== null ? (float) $shift->difference : null,
            ]);

        return Inertia::render('Admin/Shifts/Index', ['shifts' => $shifts]);
    }

    /** Printable shift (Z) report. Cashiers can open their own; managers any in their branches. */
    public function report(Request $request, Shift $shift): Response
    {
        $this->authorizeShift($request, $shift);
        $shift->load(['branch:id,name', 'user:id,name', 'closer:id,name', 'cashMovements.user:id,name']);
        $settings = StoreSetting::current();

        return Inertia::render('Admin/Shifts/Report', [
            'shift' => [
                'id' => $shift->id,
                'branch' => $shift->branch?->name,
                'user' => $shift->user?->name,
                'opened_at' => Local::dateTime($shift->opened_at),
                'closed_at' => Local::dateTime($shift->closed_at),
                'closed_by' => $shift->closer?->name,
                'counted_cash' => $shift->counted_cash !== null ? (float) $shift->counted_cash : null,
                'difference' => $shift->difference !== null ? (float) $shift->difference : null,
                'notes' => $shift->notes,
                'summary' => ShiftService::summary($shift),
                'movements' => $shift->cashMovements->map(fn ($m) => [
                    'type' => $m->type,
                    'amount' => (float) $m->amount,
                    'reason' => $m->reason,
                    'user' => $m->user?->name,
                    'at' => Local::time($m->created_at),
                ]),
            ],
            'store' => ['name' => $settings->store_name, 'currency' => $settings->currency_symbol ?: '৳'],
            'canClose' => $shift->isOpen() && Gate::allows('shifts.manage'),
        ]);
    }

    /** A manager closes someone else's shift, e.g. a cashier who left without closing. */
    public function close(Request $request, Shift $shift): RedirectResponse
    {
        BranchAccess::authorize($shift->branch_id);
        $validated = $request->validate([
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        ShiftService::close($shift, (float) $validated['counted_cash'], $validated['notes'] ?? null, $request->user());
        Activity::log('shift.close', "Closed shift #{$shift->id} for {$shift->user?->name}");

        return back()->with('status', __('Shift closed.'));
    }

    private function authorizeShift(Request $request, Shift $shift): void
    {
        BranchAccess::authorize($shift->branch_id);
        abort_unless($shift->user_id === $request->user()->id || Gate::allows('shifts.view'), 404);
    }
}
