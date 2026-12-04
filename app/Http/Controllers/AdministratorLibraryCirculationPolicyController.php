<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\MaterialType;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\CirculationPolicy;

final class AdministratorLibraryCirculationPolicyController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $policies = CirculationPolicy::query()
            ->orderBy('patron_group')
            ->orderBy('material_type')
            ->get()
            ->map(fn (CirculationPolicy $policy): array => [
                'id' => $policy->id,
                'patron_group' => $policy->patron_group,
                'patron_group_label' => CirculationPolicy::PATRON_GROUPS[$policy->patron_group] ?? ucfirst($policy->patron_group),
                'material_type' => $policy->material_type,
                'max_active_loans' => $policy->max_active_loans,
                'loan_days' => $policy->loan_days,
                'max_renewals' => $policy->max_renewals,
                'renewal_days' => $policy->renewal_days,
                'grace_period_days' => $policy->grace_period_days,
                'daily_fine_rate' => (float) $policy->daily_fine_rate,
                'max_fine_amount' => $policy->max_fine_amount !== null ? (float) $policy->max_fine_amount : null,
                'lost_item_fee' => (float) $policy->lost_item_fee,
                'block_on_overdue' => $policy->block_on_overdue,
                'max_unpaid_fines' => (float) $policy->max_unpaid_fines,
                'is_active' => $policy->is_active,
            ])
            ->values();

        return Inertia::render('administrators/library/policies/index', [
            'user' => $this->getUserProps(),
            'policies' => $policies,
            'defaults' => collect(array_keys(CirculationPolicy::PATRON_GROUPS))
                ->map(fn (string $group): array => CirculationPolicy::defaultsForPatronGroup($group))
                ->values(),
            'options' => [
                'patron_groups' => collect(CirculationPolicy::PATRON_GROUPS)
                    ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
                    ->values()
                    ->all(),
                'material_types' => [
                    ['value' => 'default', 'label' => 'All Material Types (Default)'],
                    ...collect(MaterialType::cases())
                        ->filter(fn (MaterialType $t): bool => $t->isLoanable())
                        ->map(fn (MaterialType $t): array => ['value' => $t->value, 'label' => $t->label()])
                        ->values()
                        ->all(),
                ],
            ],
            'flash' => session('flash'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', BorrowRecord::class);

        $validated = $this->validatePolicy($request);

        CirculationPolicy::query()->updateOrCreate(
            [
                'patron_group' => $validated['patron_group'],
                'material_type' => $validated['material_type'],
            ],
            $validated
        );

        return redirect()
            ->route('administrators.library.policies.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Circulation policy saved.',
            ]);
    }

    public function update(Request $request, CirculationPolicy $policy): RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $policy->update($this->validatePolicy($request));

        return redirect()
            ->route('administrators.library.policies.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Circulation policy updated.',
            ]);
    }

    public function destroy(CirculationPolicy $policy): RedirectResponse
    {
        Gate::authorize('delete', BorrowRecord::class);

        $policy->delete();

        return redirect()
            ->route('administrators.library.policies.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Circulation policy removed; built-in defaults will apply.',
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePolicy(Request $request): array
    {
        return $request->validate([
            'patron_group' => ['required', 'string', Rule::in(array_keys(CirculationPolicy::PATRON_GROUPS))],
            'material_type' => ['required', 'string', Rule::in(['default', 'general', 'reserve', 'periodical', 'media'])],
            'max_active_loans' => ['required', 'integer', 'min:1', 'max:100'],
            'loan_days' => ['required', 'integer', 'min:1', 'max:365'],
            'max_renewals' => ['required', 'integer', 'min:0', 'max:20'],
            'renewal_days' => ['required', 'integer', 'min:1', 'max:365'],
            'grace_period_days' => ['required', 'integer', 'min:0', 'max:30'],
            'daily_fine_rate' => ['required', 'numeric', 'min:0', 'max:10000'],
            'max_fine_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'lost_item_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'block_on_overdue' => ['boolean'],
            'max_unpaid_fines' => ['required', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['boolean'],
        ]);
    }

    private function getUserProps(): array
    {
        $user = request()->user();

        if (! $user) {
            return [];
        }

        return [
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar_url ?? null,
            'role' => $user->role?->getLabel() ?? 'Administrator',
        ];
    }
}
