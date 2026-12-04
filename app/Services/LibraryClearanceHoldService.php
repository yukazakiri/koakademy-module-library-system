<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\Student;
use App\Models\StudentHold;
use App\Models\User;
use App\Services\StudentHoldService;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Models\BorrowRecord;
use RuntimeException;

final class LibraryClearanceHoldService
{
    public const string HoldTypeDelinquency = 'library_delinquency';

    public function __construct(
        private readonly LibraryFineService $fineService,
    ) {}

    public function resolveStudentForUser(User $user): ?Student
    {
        if (! class_exists(Student::class) || ! Schema::hasTable('students')) {
            return null;
        }

        $query = Student::query();

        if (Schema::hasColumn('students', 'user_id')) {
            $query->where('user_id', $user->id)
                ->orWhere('email', $user->email);
        } else {
            $query->where('email', $user->email);
        }

        return $query->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeLibraryHoldsForUser(User $user): array
    {
        if (! class_exists(StudentHold::class) || ! Schema::hasTable('student_holds')) {
            return [];
        }

        $student = $this->resolveStudentForUser($user);
        if (! $student instanceof Student) {
            return [];
        }

        return StudentHold::query()
            ->with(['placedBy:id,name'])
            ->where('student_id', $student->id)
            ->where('office', 'library')
            ->active()
            ->orderByDesc('placed_at')
            ->get()
            ->map(fn (StudentHold $hold): array => [
                'id' => $hold->id,
                'title' => $hold->title,
                'reason' => $hold->reason,
                'hold_type' => $hold->hold_type,
                'severity' => $hold->severity,
                'blocks_enrollment' => $hold->blocks_enrollment,
                'blocks_add_drop' => $hold->blocks_add_drop,
                'blocks_grade_release' => $hold->blocks_grade_release,
                'placed_at' => $hold->placed_at?->toIso8601String(),
                'placed_by' => $hold->placedBy?->name,
            ])
            ->values()
            ->all();
    }

    public function placeLibraryHoldForUser(
        User $patron,
        User $actor,
        string $reason,
        ?string $title = null,
        bool $blocksEnrollment = true,
        bool $blocksAddDrop = false,
        bool $blocksGradeRelease = false,
    ): StudentHold {
        if (! class_exists(StudentHoldService::class) || ! Schema::hasTable('student_holds')) {
            throw new RuntimeException('Student hold management is not available in this host installation.');
        }

        $student = $this->resolveStudentForUser($patron);
        if (! $student instanceof Student) {
            throw new RuntimeException('No linked student record was found for this patron.');
        }

        $existing = StudentHold::query()
            ->where('student_id', $student->id)
            ->where('office', 'library')
            ->where('hold_type', self::HoldTypeDelinquency)
            ->active()
            ->first();

        if ($existing instanceof StudentHold) {
            $existing->forceFill([
                'title' => $title !== null && mb_trim($title) !== '' ? mb_trim($title) : $existing->title,
                'reason' => mb_trim($reason),
                'blocks_enrollment' => $blocksEnrollment,
                'blocks_add_drop' => $blocksAddDrop,
                'blocks_grade_release' => $blocksGradeRelease,
            ])->save();

            return $existing->fresh();
        }

        return app(StudentHoldService::class)->placeHold($student, [
            'office' => 'library',
            'hold_type' => self::HoldTypeDelinquency,
            'severity' => StudentHold::SeverityBlocking,
            'title' => $title !== null && mb_trim($title) !== '' ? mb_trim($title) : 'Unsettled Library Obligation',
            'reason' => mb_trim($reason),
            'blocks_enrollment' => $blocksEnrollment,
            'blocks_add_drop' => $blocksAddDrop,
            'blocks_grade_release' => $blocksGradeRelease,
        ], $actor);
    }

    public function releaseLibraryHoldsForUser(User $patron, User $actor, ?string $notes = null): int
    {
        if (! class_exists(StudentHoldService::class) || ! Schema::hasTable('student_holds')) {
            return 0;
        }

        $student = $this->resolveStudentForUser($patron);
        if (! $student instanceof Student) {
            return 0;
        }

        $activeHolds = StudentHold::query()
            ->where('student_id', $student->id)
            ->where('office', 'library')
            ->active()
            ->get();

        $holdService = app(StudentHoldService::class);
        $released = 0;

        foreach ($activeHolds as $hold) {
            $holdService->releaseHold($hold, $actor, $notes ?? 'Released by Library Services.');
            $released++;
        }

        return $released;
    }

    public function autoReleaseIfSettled(User $patron, User $actor): int
    {
        if (! class_exists(StudentHoldService::class) || ! Schema::hasTable('student_holds')) {
            return 0;
        }

        $hasOverdueOrLost = BorrowRecord::query()
            ->where('user_id', $patron->id)
            ->where(function ($query): void {
                $query->where('status', 'lost')
                    ->orWhere(function ($overdue): void {
                        $overdue->where('status', 'borrowed')
                            ->where('due_date', '<', now());
                    });
            })
            ->exists();

        if ($hasOverdueOrLost) {
            return 0;
        }

        if ($this->fineService->openBalanceForUser($patron) > 0.0) {
            return 0;
        }

        $student = $this->resolveStudentForUser($patron);
        if (! $student instanceof Student) {
            return 0;
        }

        $delinquencyHolds = StudentHold::query()
            ->where('student_id', $student->id)
            ->where('office', 'library')
            ->where('hold_type', self::HoldTypeDelinquency)
            ->active()
            ->get();

        $holdService = app(StudentHoldService::class);
        $released = 0;

        foreach ($delinquencyHolds as $hold) {
            $holdService->releaseHold($hold, $actor, 'Library obligations settled (all overdue items returned and fines cleared).');
            $released++;
        }

        return $released;
    }
}
