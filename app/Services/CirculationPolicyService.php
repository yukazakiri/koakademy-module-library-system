<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Enums\UserRole;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\CirculationPolicy;
use Modules\LibrarySystem\Models\LibraryFine;

final class CirculationPolicyService
{
    public function resolvePatronGroup(User $user): string
    {
        $role = $user->role;

        if (! $role instanceof UserRole) {
            return 'default';
        }

        if ($role === UserRole::ShsStudent) {
            return 'shs_student';
        }

        if ($role === UserRole::GraduateStudent) {
            return 'graduate_student';
        }

        if ($role === UserRole::Student || $role === UserRole::User) {
            return 'student';
        }

        if (in_array($role, UserRole::facultyRanks(), true)) {
            return 'faculty';
        }

        return 'staff';
    }

    public function policyFor(User $user, ?string $materialType = null): CirculationPolicy
    {
        $patronGroup = $this->resolvePatronGroup($user);
        $resolvedMaterial = $materialType && $materialType !== '' ? $materialType : 'default';

        if (Schema::hasTable('library_circulation_policies')) {
            $candidates = [
                [$patronGroup, $resolvedMaterial],
                [$patronGroup, 'default'],
                ['default', $resolvedMaterial],
                ['default', 'default'],
            ];

            $policies = CirculationPolicy::query()
                ->where('is_active', true)
                ->whereIn('patron_group', array_values(array_unique([$patronGroup, 'default'])))
                ->whereIn('material_type', array_values(array_unique([$resolvedMaterial, 'default'])))
                ->get();

            foreach ($candidates as [$group, $type]) {
                $match = $policies->first(
                    fn (CirculationPolicy $policy): bool => $policy->patron_group === $group && $policy->material_type === $type
                );
                if ($match instanceof CirculationPolicy) {
                    return $match;
                }
            }
        }

        return new CirculationPolicy(CirculationPolicy::defaultsForPatronGroup($patronGroup));
    }

    /**
     * @return array{days_overdue: int, billable_days: int, daily_rate: float, amount: float}
     */
    public function calculateOverdueFine(BorrowRecord $record, ?CarbonInterface $asOf = null): array
    {
        $reference = $asOf ?? now();

        if (! $record->due_date || ! $record->due_date->isBefore($reference)) {
            return [
                'days_overdue' => 0,
                'billable_days' => 0,
                'daily_rate' => 0.0,
                'amount' => 0.0,
            ];
        }

        $daysOverdue = max(0, (int) floor($record->due_date->diffInDays($reference)));

        $patron = $record->user;
        $materialType = $record->bookCopy?->resolvedMaterialType()->value
            ?? $record->book?->resolvedMaterialType()->value
            ?? 'default';

        $policy = $patron instanceof User
            ? $this->policyFor($patron, $materialType)
            : new CirculationPolicy(CirculationPolicy::defaultsForPatronGroup('default'));

        $billableDays = max(0, $daysOverdue - $policy->grace_period_days);
        $dailyRate = (float) $policy->daily_fine_rate;
        $rawAmount = round($billableDays * $dailyRate, 2);

        if ($policy->max_fine_amount !== null && (float) $policy->max_fine_amount > 0) {
            $rawAmount = min($rawAmount, (float) $policy->max_fine_amount);
        }

        return [
            'days_overdue' => $daysOverdue,
            'billable_days' => $billableDays,
            'daily_rate' => $dailyRate,
            'amount' => round($rawAmount, 2),
        ];
    }

    /**
     * @return array{
     *     eligible: bool,
     *     blockers: list<string>,
     *     warnings: list<string>,
     *     policy: array<string, mixed>,
     *     active_loans: int,
     *     overdue_count: int,
     *     unpaid_fines: float
     * }
     */
    public function evaluateBorrowerEligibility(
        User $patron,
        Book $book,
        ?BookCopy $copy = null,
        bool $fulfillingPatronHold = false,
    ): array
    {
        $materialType = $copy?->resolvedMaterialType()->value ?? $book->resolvedMaterialType()->value;
        $policy = $this->policyFor($patron, $materialType);

        $blockers = [];
        $warnings = [];

        if (! $book->hasPhysicalInventory()) {
            $blockers[] = 'This title is digital-only (eBook) and has no physical inventory to borrow.';
        }

        if ($copy instanceof BookCopy) {
            if (! $copy->resolvedMaterialType()->isLoanable()) {
                $blockers[] = 'Reference copies are room-use only and cannot be checked out.';
            } elseif (! $fulfillingPatronHold && ! $copy->resolvedStatus()->isAvailableForLoan()) {
                $blockers[] = sprintf('Copy %s is currently %s.', $copy->accession_number, $copy->resolvedStatus()->label());
            }
        } elseif (! $book->resolvedMaterialType()->isLoanable()) {
            $blockers[] = 'Reference titles are room-use only and cannot be checked out.';
        } elseif (! $fulfillingPatronHold && $book->available_copies <= 0) {
            $blockers[] = 'No physical copies are currently available on the shelf.';
        }

        $activeRecords = BorrowRecord::query()
            ->where('user_id', $patron->id)
            ->where('status', 'borrowed')
            ->get(['id', 'book_id', 'due_date']);

        $activeLoans = $activeRecords->count();
        $overdueCount = $activeRecords->filter(fn (BorrowRecord $r): bool => $r->due_date !== null && $r->due_date->isPast())->count();

        if ($activeRecords->contains('book_id', $book->id)) {
            $blockers[] = 'Patron already has an active loan for this title.';
        }

        if ($activeLoans >= $policy->max_active_loans) {
            $blockers[] = sprintf('Patron reached the maximum active loan limit (%d of %d).', $activeLoans, $policy->max_active_loans);
        }

        if ($policy->block_on_overdue && $overdueCount > 0) {
            $blockers[] = sprintf('Patron has %d overdue item(s) that must be returned first.', $overdueCount);
        } elseif ($overdueCount > 0) {
            $warnings[] = sprintf('Patron has %d overdue item(s).', $overdueCount);
        }

        $unpaidFines = Schema::hasTable('library_fines')
            ? round((float) LibraryFine::query()
                ->where('user_id', $patron->id)
                ->open()
                ->get(['status', 'amount', 'amount_paid'])
                ->sum(fn (LibraryFine $fine): float => $fine->balance()), 2)
            : 0.0;

        $maxUnpaid = (float) $policy->max_unpaid_fines;
        if ($unpaidFines > 0 && $unpaidFines >= $maxUnpaid) {
            $blockers[] = sprintf('Unpaid library fines (%.2f) exceed the allowed threshold (%.2f).', $unpaidFines, $maxUnpaid);
        } elseif ($unpaidFines > 0) {
            $warnings[] = sprintf('Patron has %.2f in unpaid library fines.', $unpaidFines);
        }

        return [
            'eligible' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'policy' => [
                'patron_group' => $policy->patron_group,
                'material_type' => $policy->material_type,
                'max_active_loans' => $policy->max_active_loans,
                'loan_days' => $policy->loan_days,
                'max_renewals' => $policy->max_renewals,
                'renewal_days' => $policy->renewal_days,
                'grace_period_days' => $policy->grace_period_days,
                'daily_fine_rate' => (float) $policy->daily_fine_rate,
                'max_fine_amount' => $policy->max_fine_amount !== null ? (float) $policy->max_fine_amount : null,
                'block_on_overdue' => $policy->block_on_overdue,
                'max_unpaid_fines' => (float) $policy->max_unpaid_fines,
            ],
            'active_loans' => $activeLoans,
            'overdue_count' => $overdueCount,
            'unpaid_fines' => $unpaidFines,
        ];
    }
}
