<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A shift is one person's session at the till. The drawer should hold:
 *   opening float + cash taken on sales − cash paid back on refunds
 *   + cash collected against dues + cash put in − cash taken out.
 * Closing records the count and the difference from that figure.
 */
class ShiftService
{
    public static function current(User $user): ?Shift
    {
        return Shift::open()->where('user_id', $user->id)->latest('opened_at')->first();
    }

    public static function open(User $user, int $branchId, float $openingFloat, ?string $notes = null): Shift
    {
        BranchAccess::authorize($branchId);

        return DB::transaction(function () use ($user, $branchId, $openingFloat, $notes) {
            // Lock the person so two tabs can't both open a shift.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($open = self::current($user)) {
                throw ValidationException::withMessages(['branch_id' => __('You already have a shift open at :branch. Close it first.', ['branch' => $open->branch->name])]);
            }

            return Shift::create([
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'opening_float' => round($openingFloat, 2),
                'opened_at' => now(),
                'notes' => $notes,
            ]);
        });
    }

    public static function moveCash(Shift $shift, string $type, float $amount, string $reason, User $user): CashMovement
    {
        return DB::transaction(function () use ($shift, $type, $amount, $reason, $user) {
            $shift = Shift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['amount' => __('This shift is closed.')]);
            }

            $paisa = SaleService::paisa($amount);
            if ($paisa <= 0) {
                throw ValidationException::withMessages(['amount' => __('Enter an amount.')]);
            }
            $inDrawer = SaleService::paisa(self::summary($shift)['expected_cash']);
            if ($type === 'out' && $paisa > $inDrawer) {
                throw ValidationException::withMessages(['amount' => __('Only :amount should be in the drawer.', ['amount' => SaleService::taka($inDrawer)])]);
            }

            return CashMovement::create([
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'type' => $type,
                'amount' => SaleService::taka($paisa),
                'reason' => $reason,
            ]);
        });
    }

    public static function close(Shift $shift, float $counted, ?string $notes, User $closer): Shift
    {
        return DB::transaction(function () use ($shift, $counted, $notes, $closer) {
            $shift = Shift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['counted_cash' => __('This shift is already closed.')]);
            }

            $expected = SaleService::paisa(self::summary($shift)['expected_cash']);
            $countedPaisa = SaleService::paisa($counted);

            $shift->update([
                'closed_at' => now(),
                'closed_by' => $closer->id,
                'expected_cash' => SaleService::taka($expected),
                'counted_cash' => SaleService::taka($countedPaisa),
                'difference' => SaleService::taka($countedPaisa - $expected),
                'notes' => trim(($shift->notes ? $shift->notes."\n" : '').($notes ?? '')) ?: null,
            ]);

            return $shift;
        });
    }

    /**
     * Everything that went through the shift, by payment method, plus what the
     * drawer should hold. Works on open and closed shifts alike.
     */
    public static function summary(Shift $shift): array
    {
        $saleIds = Sale::where('shift_id', $shift->id)->pluck('id');
        $sales = Sale::whereIn('id', $saleIds)->get(['id', 'status', 'total', 'refunded_total']);
        $taken = SalePayment::whereIn('sale_id', $saleIds)->get(['method', 'amount'])
            ->groupBy('method')->map(fn ($rows) => $rows->sum(fn ($p) => SaleService::paisa($p->amount)));

        $refunds = $shift->refunds()->get();
        $paidBack = [];
        foreach ($refunds as $refund) {
            foreach ($refund->payments as $payment) {
                $paidBack[$payment['method']] = ($paidBack[$payment['method']] ?? 0) + SaleService::paisa($payment['amount']);
            }
        }

        $collected = $shift->customerPayments()->get(['method', 'amount'])
            ->groupBy('method')->map(fn ($rows) => $rows->sum(fn ($p) => SaleService::paisa($p->amount)));

        $movements = $shift->cashMovements()->get(['type', 'amount']);
        $cashIn = $movements->where('type', 'in')->sum(fn ($m) => SaleService::paisa($m->amount));
        $cashOut = $movements->where('type', 'out')->sum(fn ($m) => SaleService::paisa($m->amount));

        $expected = SaleService::paisa($shift->opening_float)
            + ($taken['cash'] ?? 0) - ($paidBack['cash'] ?? 0) + ($collected['cash'] ?? 0)
            + $cashIn - $cashOut;

        $methods = collect(array_merge(array_keys($taken->all()), array_keys($paidBack), array_keys($collected->all())))
            ->unique()->sort()->values()
            ->map(fn ($method) => [
                'method' => $method,
                'taken' => SaleService::taka($taken[$method] ?? 0),
                'paid_back' => SaleService::taka($paidBack[$method] ?? 0),
                'collected' => SaleService::taka($collected[$method] ?? 0),
            ]);

        $kept = $sales->where('status', '!=', 'voided');

        return [
            'sales_count' => $kept->count(),
            'voided_count' => $sales->where('status', 'voided')->count(),
            'sales_total' => SaleService::taka($kept->sum(fn ($s) => SaleService::paisa($s->total))),
            'refunds_count' => $refunds->where('type', '!=', 'void')->count(),
            'refunds_total' => SaleService::taka($refunds->where('type', '!=', 'void')->sum(fn ($r) => SaleService::paisa($r->amount))),
            'methods' => $methods,
            'opening_float' => (float) $shift->opening_float,
            'cash_in' => SaleService::taka($cashIn),
            'cash_out' => SaleService::taka($cashOut),
            'expected_cash' => SaleService::taka($expected),
        ];
    }
}
