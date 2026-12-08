<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Support\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Prices, limits and the features list shown on the website. Plan names are
 * fixed because subscriptions refer to them. A new price applies to each
 * store from its next renewal; what was already paid is untouched.
 */
class PlanController extends Controller
{
    public function index(): Response
    {
        $counts = Subscription::acrossStores()->where('status', '!=', 'suspended')
            ->selectRaw('plan, count(*) as total')->groupBy('plan')->pluck('total', 'plan');

        return Inertia::render('Platform/Plans/Index', [
            'plans' => Plan::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'description' => $plan->description,
                'monthly_price' => $plan->monthly_price,
                'yearly_price' => $plan->yearly_price,
                'max_branches' => $plan->max_branches,
                'max_staff' => $plan->max_staff,
                'features' => $plan->features ?? [],
                'self_serve' => $plan->self_serve,
                'featured' => $plan->featured,
                'sort_order' => $plan->sort_order,
                'stores' => (int) ($counts[$plan->name] ?? 0),
                'is_trial_plan' => $plan->name === Plans::TRIAL_PLAN,
            ]),
            'canManage' => Auth::guard('platform')->user()->isAdmin(),
        ]);
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:255'],
            'self_serve' => ['required', 'boolean'],
            'featured' => ['required', 'boolean'],
            'monthly_price' => ['required_if_accepted:self_serve', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'yearly_price' => ['required_if_accepted:self_serve', 'nullable', 'integer', 'min:1', 'max:10000000'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'max_staff' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'features' => ['array', 'max:20'],
            'features.*' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000'],
        ], [
            'monthly_price.required_if_accepted' => 'Plans owners buy themselves need a monthly price.',
            'yearly_price.required_if_accepted' => 'Plans owners buy themselves need a yearly price.',
        ]);

        if ($plan->name === Plans::TRIAL_PLAN && ! $data['self_serve']) {
            throw ValidationException::withMessages(['self_serve' => "New stores start their trial on {$plan->name}, so it must stay self-serve."]);
        }

        $data['features'] = array_values(array_filter(array_map(fn ($f) => trim((string) $f), $data['features'] ?? []), 'strlen'));

        $before = $plan->only(array_keys($data));
        $plan->update($data);
        $changes = collect($plan->getChanges())->except('updated_at');

        if ($changes->isNotEmpty()) {
            PlatformAuditLog::record(
                'plan.updated',
                "Changed the {$plan->name} plan: ".$changes->keys()->map(fn ($key) => str_replace('_', ' ', $key))->implode(', ').'.',
                meta: ['plan' => $plan->name, 'before' => collect($before)->only($changes->keys())->all(), 'after' => $changes->all()],
            );
        }

        return back()->with('status', "{$plan->name} plan saved");
    }
}
