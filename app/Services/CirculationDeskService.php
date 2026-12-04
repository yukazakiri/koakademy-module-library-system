<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\Faculty;
use App\Models\Student;
use App\Models\User;
use App\Services\DigitalIdCardService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use RuntimeException;

final class CirculationDeskService
{
    public function __construct(
        private readonly LibraryBorrowStockService $stockService,
        private readonly CirculationPolicyService $policyService,
        private readonly LibraryFineService $fineService,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
        private readonly HoldReservationService $holdService,
    ) {}

    /**
     * Resolve a patron by Digital ID QR URL/token, Student ID, LRN, Faculty ID, email, or name.
     *
     * @return array<string, mixed>|null
     */
    public function lookupPatron(string $query): ?array
    {
        $raw = mb_trim($query);
        if ($raw === '') {
            return null;
        }

        $user = $this->resolveUserFromQrToken($raw)
            ?? $this->resolveUserFromIdentifiers($raw);

        if (! $user instanceof User) {
            return null;
        }

        return $this->buildPatronDossier($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPatronDossier(User $patron): array
    {
        $policy = $this->policyService->policyFor($patron);
        $student = $this->clearanceHoldService->resolveStudentForUser($patron);

        $activeLoans = BorrowRecord::query()
            ->with(['book:id,title,isbn,call_number,material_type', 'bookCopy:id,accession_number,barcode,condition,material_type'])
            ->where('user_id', $patron->id)
            ->where('status', 'borrowed')
            ->orderBy('due_date')
            ->get()
            ->map(function (BorrowRecord $record) use ($patron, $policy): array {
                $record->setRelation('user', $patron);
                $finePreview = $this->policyService->calculateOverdueFine($record);
                $hasHoldBlocker = $record->book instanceof Book
                    && $this->holdService->hasActiveHoldBlockingRenewal($record->book, $patron->id);

                return [
                    'id' => $record->id,
                    'book_id' => $record->book_id,
                    'book_title' => $record->book?->title ?? 'Unknown Title',
                    'copy_id' => $record->book_copy_id,
                    'accession_number' => $record->bookCopy?->accession_number,
                    'barcode' => $record->bookCopy?->barcode,
                    'borrowed_at' => format_timestamp($record->borrowed_at),
                    'due_date' => format_timestamp($record->due_date),
                    'is_overdue' => $record->isOverdue(),
                    'days_overdue' => $record->days_overdue,
                    'accrued_fine' => $finePreview['amount'],
                    'renewals_count' => (int) $record->renewals_count,
                    'max_renewals' => $policy->max_renewals,
                    'has_hold_queue' => $hasHoldBlocker,
                    'can_renew' => (int) $record->renewals_count < $policy->max_renewals && ! $hasHoldBlocker,
                ];
            })
            ->values();

        $openFines = Schema::hasTable('library_fines')
            ? LibraryFine::query()
                ->with(['borrowRecord.book:id,title'])
                ->where('user_id', $patron->id)
                ->open()
                ->orderByDesc('assessed_at')
                ->get()
                ->map(fn (LibraryFine $fine): array => [
                    'id' => $fine->id,
                    'borrow_record_id' => $fine->borrow_record_id,
                    'book_title' => $fine->borrowRecord?->book?->title,
                    'reason' => $fine->reason,
                    'amount' => (float) $fine->amount,
                    'amount_paid' => (float) $fine->amount_paid,
                    'balance' => $fine->balance(),
                    'status' => $fine->status,
                    'assessed_at' => format_timestamp($fine->assessed_at),
                    'notes' => $fine->notes,
                ])
                ->values()
            : collect();

        $libraryHolds = $this->clearanceHoldService->activeLibraryHoldsForUser($patron);
        $bookHolds = Schema::hasTable('library_book_holds')
            ? BookHold::query()
                ->with(['book:id,title,call_number', 'bookCopy:id,accession_number,barcode,shelf_location'])
                ->where('user_id', $patron->id)
                ->active()
                ->orderByRaw("CASE WHEN status = 'ready' THEN 0 ELSE 1 END")
                ->orderBy('placed_at')
                ->get()
                ->map(fn (BookHold $hold): array => [
                    'id' => $hold->id,
                    'book_id' => $hold->book_id,
                    'book_title' => $hold->book?->title ?? 'Unknown Title',
                    'book_copy_id' => $hold->book_copy_id,
                    'accession_number' => $hold->bookCopy?->accession_number,
                    'barcode' => $hold->bookCopy?->barcode,
                    'status' => $hold->resolvedStatus()->value,
                    'status_label' => $hold->resolvedStatus()->label(),
                    'queue_position' => $hold->queue_position,
                    'placed_at' => format_timestamp($hold->placed_at),
                    'ready_at' => format_timestamp($hold->ready_at),
                    'expires_at' => format_timestamp($hold->expires_at),
                ])
                ->values()
            : collect();
        $overdueCount = $activeLoans->where('is_overdue', true)->count();
        $unpaidFines = round((float) $openFines->sum('balance'), 2);

        return [
            'user' => [
                'id' => $patron->id,
                'name' => $patron->name,
                'email' => $patron->email,
                'role' => $patron->role?->getLabel() ?? 'Member',
                'patron_group' => $this->policyService->resolvePatronGroup($patron),
                'student_id' => $student?->student_id,
                'has_student_record' => $student instanceof Student,
            ],
            'policy' => [
                'patron_group' => $policy->patron_group,
                'max_active_loans' => $policy->max_active_loans,
                'loan_days' => $policy->loan_days,
                'max_renewals' => $policy->max_renewals,
                'renewal_days' => $policy->renewal_days,
                'grace_period_days' => $policy->grace_period_days,
                'daily_fine_rate' => (float) $policy->daily_fine_rate,
                'block_on_overdue' => $policy->block_on_overdue,
                'max_unpaid_fines' => (float) $policy->max_unpaid_fines,
            ],
            'stats' => [
                'active_loans' => $activeLoans->count(),
                'overdue_count' => $overdueCount,
                'unpaid_fines' => $unpaidFines,
                'active_holds_count' => count($libraryHolds),
                'book_holds_count' => $bookHolds->count(),
                'ready_pickups_count' => $bookHolds->where('status', HoldStatus::Ready->value)->count(),
            ],
            'active_loans' => $activeLoans->all(),
            'open_fines' => $openFines->all(),
            'library_holds' => $libraryHolds,
            'book_holds' => $bookHolds->all(),
        ];
    }

    /**
     * Resolve a physical copy or book by barcode, accession number, ISBN, call number, or title.
     *
     * @return array<string, mixed>|null
     */
    public function lookupItem(string $query): ?array
    {
        $raw = mb_trim($query);
        if ($raw === '') {
            return null;
        }

        $copy = null;
        $book = null;

        if (Schema::hasTable('library_book_copies')) {
            $copy = BookCopy::query()
                ->with(['book.author:id,name', 'activeBorrowRecord.user:id,name,email'])
                ->where('barcode', $raw)
                ->orWhere('accession_number', $raw)
                ->first();

            if ($copy instanceof BookCopy) {
                $book = $copy->book;
            }
        }

        if (! $book instanceof Book) {
            $book = Book::query()
                ->with(['author:id,name', 'copies' => fn ($q) => $q->with('activeBorrowRecord.user:id,name,email')->orderBy('accession_number')])
                ->where('format', '!=', BookFormat::Ebook->value)
                ->where(function ($q) use ($raw): void {
                    $q->where('isbn', $raw)
                        ->orWhere('accession_number', $raw)
                        ->orWhere('call_number', $raw)
                        ->orWhereLike('title', "%{$raw}%");
                })
                ->first();

            if ($book instanceof Book && $book->copies->isNotEmpty()) {
                $copy = $book->copies->first(fn (BookCopy $c): bool => $c->isAvailableForLoan())
                    ?? $book->copies->first();
            }
        }

        if (! $book instanceof Book) {
            return null;
        }

        $activeBorrow = $copy?->activeBorrowRecord;
        $reservedHold = $copy instanceof BookCopy
            && $copy->resolvedStatus() === CopyStatus::Reserved
            && Schema::hasTable('library_book_holds')
            ? BookHold::query()
                ->with('user:id,name,email')
                ->where('book_copy_id', $copy->id)
                ->ready()
                ->first()
            : null;

        return [
            'book' => [
                'id' => $book->id,
                'title' => $book->title,
                'author' => $book->author?->name,
                'isbn' => $book->isbn,
                'call_number' => $book->call_number,
                'location' => $book->location,
                'material_type' => $book->resolvedMaterialType()->value,
                'material_type_label' => $book->resolvedMaterialType()->label(),
                'is_loanable' => $book->isLoanable(),
                'total_copies' => $book->total_copies,
                'available_copies' => $book->available_copies,
            ],
            'copy' => $copy instanceof BookCopy ? [
                'id' => $copy->id,
                'accession_number' => $copy->accession_number,
                'barcode' => $copy->barcode,
                'shelf_location' => $copy->shelf_location,
                'material_type' => $copy->resolvedMaterialType()->value,
                'status' => $copy->resolvedStatus()->value,
                'status_label' => $copy->resolvedStatus()->label(),
                'condition' => $copy->resolvedCondition()->value,
                'replacement_cost' => $copy->replacement_cost,
                'is_available_for_loan' => $copy->isAvailableForLoan(),
            ] : null,
            'active_borrow' => $activeBorrow instanceof BorrowRecord ? [
                'id' => $activeBorrow->id,
                'borrower_id' => $activeBorrow->user_id,
                'borrower_name' => $activeBorrow->user?->name,
                'borrower_email' => $activeBorrow->user?->email,
                'borrowed_at' => format_timestamp($activeBorrow->borrowed_at),
                'due_date' => format_timestamp($activeBorrow->due_date),
                'is_overdue' => $activeBorrow->isOverdue(),
                'days_overdue' => $activeBorrow->days_overdue,
            ] : null,
            'reserved_for_hold' => $reservedHold instanceof BookHold ? [
                'id' => $reservedHold->id,
                'patron_id' => $reservedHold->user_id,
                'patron_name' => $reservedHold->user?->name,
                'patron_email' => $reservedHold->user?->email,
                'expires_at' => format_timestamp($reservedHold->expires_at),
            ] : null,
        ];
    }

    public function checkout(
        User $patron,
        Book $book,
        ?BookCopy $copy,
        User $librarian,
        bool $overridePolicy = false,
        ?string $overrideReason = null,
        ?CarbonInterface $customDueDate = null,
        ?string $notes = null,
    ): BorrowRecord {
        return DB::transaction(function () use (
            $patron,
            $book,
            $copy,
            $librarian,
            $overridePolicy,
            $overrideReason,
            $customDueDate,
            $notes
        ): BorrowRecord {
            $lockedBook = Book::query()->whereKey($book->id)->lockForUpdate()->firstOrFail();

            if (! $lockedBook->hasPhysicalInventory()) {
                throw new RuntimeException('Digital-only eBooks cannot be checked out as physical loans.');
            }

            $patronHold = Schema::hasTable('library_book_holds')
                ? BookHold::query()
                    ->where('book_id', $lockedBook->id)
                    ->where('user_id', $patron->id)
                    ->active()
                    ->orderByRaw("CASE WHEN status = 'ready' THEN 0 ELSE 1 END")
                    ->lockForUpdate()
                    ->first()
                : null;

            $fulfillingReadyHold = $patronHold instanceof BookHold
                && $patronHold->resolvedStatus() === HoldStatus::Ready;

            $lockedCopy = null;
            if ($copy instanceof BookCopy) {
                $lockedCopy = BookCopy::query()
                    ->whereKey($copy->id)
                    ->where('book_id', $lockedBook->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            } elseif ($fulfillingReadyHold && $patronHold->book_copy_id !== null) {
                $lockedCopy = BookCopy::query()
                    ->whereKey($patronHold->book_copy_id)
                    ->where('book_id', $lockedBook->id)
                    ->lockForUpdate()
                    ->first();
            } elseif (Schema::hasTable('library_book_copies') && $lockedBook->copies()->exists()) {
                $lockedCopy = BookCopy::query()
                    ->where('book_id', $lockedBook->id)
                    ->where('status', CopyStatus::Available->value)
                    ->orderBy('accession_number')
                    ->lockForUpdate()
                    ->first();

                if (! $lockedCopy instanceof BookCopy) {
                    throw new RuntimeException('No available physical copies remain for this title.');
                }
            }

            $copyMatchesPatronReadyHold = $fulfillingReadyHold
                && $lockedCopy instanceof BookCopy
                && $lockedCopy->resolvedStatus() === CopyStatus::Reserved
                && (int) $patronHold->book_copy_id === (int) $lockedCopy->id;

            $legacyReadyHoldWithoutCopies = $fulfillingReadyHold
                && ! $lockedCopy instanceof BookCopy
                && $patronHold->book_copy_id === null;

            // Physical/reference hard blocks cannot be overridden
            if ($lockedCopy instanceof BookCopy) {
                if (! $copyMatchesPatronReadyHold && ! $lockedCopy->resolvedStatus()->isAvailableForLoan()) {
                    if ($lockedCopy->resolvedStatus() === CopyStatus::Reserved) {
                        throw new RuntimeException(sprintf('Copy %s is reserved on hold for another patron.', $lockedCopy->accession_number));
                    }
                    throw new RuntimeException(sprintf('Copy %s is not available (status: %s).', $lockedCopy->accession_number, $lockedCopy->resolvedStatus()->label()));
                }
            } elseif (! $legacyReadyHoldWithoutCopies && $lockedBook->available_copies <= 0) {
                throw new RuntimeException('This book has no available copies left.');
            }

            $eligibility = $this->policyService->evaluateBorrowerEligibility(
                $patron,
                $lockedBook,
                $lockedCopy,
                $copyMatchesPatronReadyHold || $legacyReadyHoldWithoutCopies,
            );
            $libraryHolds = $this->clearanceHoldService->activeLibraryHoldsForUser($patron);
            $blockers = $eligibility['blockers'];

            if ($libraryHolds !== []) {
                $blockers[] = sprintf('Patron has %d active Library clearance hold(s).', count($libraryHolds));
            }

            if ($blockers !== []) {
                $cleanReason = mb_trim((string) $overrideReason);
                if (! $overridePolicy || $cleanReason === '') {
                    throw new RuntimeException(implode(' ', $blockers));
                }

                activity('library')
                    ->causedBy($librarian)
                    ->performedOn($lockedBook)
                    ->withProperties([
                        'patron_id' => $patron->id,
                        'blockers' => $blockers,
                        'override_reason' => $cleanReason,
                    ])
                    ->log('Overrode circulation policy during checkout');
            }

            $loanDays = (int) ($eligibility['policy']['loan_days'] ?? 7);
            $dueDate = $customDueDate ?? now()->addDays($loanDays);

            $record = BorrowRecord::query()->create([
                'school_id' => $lockedBook->school_id,
                'book_id' => $lockedBook->id,
                'book_copy_id' => $lockedCopy?->id,
                'user_id' => $patron->id,
                'borrowed_at' => now(),
                'due_date' => $dueDate,
                'status' => 'borrowed',
                'renewals_count' => 0,
                'fine_amount' => 0.00,
                'notes' => $notes,
                'checked_out_by' => $librarian->id,
            ]);

            $record->setRelation('book', $lockedBook);
            if ($lockedCopy instanceof BookCopy) {
                $record->setRelation('bookCopy', $lockedCopy);
            }

            if ($legacyReadyHoldWithoutCopies) {
                // Available copy was already decremented when hold became ready.
            } else {
                $this->stockService->recordCreated($record);
            }

            if ($patronHold instanceof BookHold) {
                $this->holdService->fulfillHoldOnCheckout($patronHold, $record);
            }

            return $record->fresh(['book', 'bookCopy', 'user']);
        });
    }

    /**
     * @return array{record: BorrowRecord, fine: LibraryFine|null, holds_released: int}
     */
    public function checkin(
        BorrowRecord $record,
        User $librarian,
        ?string $condition = null,
        bool $assessOverdueFine = true,
        ?string $notes = null,
    ): array {
        $result = DB::transaction(function () use ($record, $librarian, $condition, $assessOverdueFine, $notes): array {
            $lockedRecord = BorrowRecord::query()
                ->with(['user', 'bookCopy'])
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRecord->status === 'returned') {
                throw new RuntimeException('This loan has already been returned.');
            }

            $lockedBook = Book::query()->whereKey($lockedRecord->book_id)->lockForUpdate()->first();
            $originalStatus = (string) $lockedRecord->status;
            $originalBookId = (int) $lockedRecord->book_id;
            $originalCopyId = $lockedRecord->book_copy_id ? (int) $lockedRecord->book_copy_id : null;

            if ($lockedBook instanceof Book) {
                $lockedRecord->setRelation('book', $lockedBook);
            }

            $fine = null;
            if ($assessOverdueFine && $lockedRecord->isOverdue()) {
                $fineCalc = $this->policyService->calculateOverdueFine($lockedRecord);
                if ($fineCalc['amount'] > 0) {
                    $fine = $this->fineService->assessFine(
                        record: $lockedRecord,
                        reason: 'overdue',
                        amount: $fineCalc['amount'],
                        actor: $librarian,
                        notes: sprintf('Auto-assessed on return (%d overdue day(s), %d billable).', $fineCalc['days_overdue'], $fineCalc['billable_days']),
                    );
                }
            }

            $updatedNotes = $notes !== null && mb_trim($notes) !== ''
                ? mb_trim(($lockedRecord->notes ? $lockedRecord->notes."\n" : '').mb_trim($notes))
                : $lockedRecord->notes;

            $lockedRecord->update([
                'status' => 'returned',
                'returned_at' => now(),
                'returned_by' => $librarian->id,
                'notes' => $updatedNotes,
            ]);

            $this->stockService->recordUpdated($lockedRecord, $originalBookId, $originalStatus, $originalCopyId);

            $assignedHold = null;
            $returnedCopy = $lockedRecord->bookCopy instanceof BookCopy
                ? BookCopy::query()->whereKey($lockedRecord->bookCopy->id)->lockForUpdate()->first()
                : null;

            if ($condition !== null && $returnedCopy instanceof BookCopy && CopyCondition::tryFrom($condition) !== null) {
                $copyUpdate = ['condition' => $condition];
                if ($condition === CopyCondition::Damaged->value) {
                    $copyUpdate['status'] = CopyStatus::Damaged->value;
                }
                $returnedCopy->forceFill($copyUpdate)->save();
                $lockedBook?->syncInventoryCountsFromCopies();
            }

            if ($lockedBook instanceof Book && $condition !== CopyCondition::Damaged->value) {
                $assignedHold = $this->holdService->assignNextQueuedHoldForBook($lockedBook, $returnedCopy);
            }

            return [
                'record' => $lockedRecord->fresh(['book', 'bookCopy', 'user']),
                'fine' => $fine,
                'assigned_hold' => $assignedHold,
            ];
        });

        $holdsReleased = 0;
        if ($result['record']->user instanceof User) {
            $holdsReleased = $this->clearanceHoldService->autoReleaseIfSettled($result['record']->user, $librarian);
        }

        return [
            ...$result,
            'holds_released' => $holdsReleased,
        ];
    }

    public function renew(
        BorrowRecord $record,
        User $librarian,
        bool $overridePolicy = false,
        ?string $overrideReason = null,
    ): BorrowRecord {
        return DB::transaction(function () use ($record, $librarian, $overridePolicy, $overrideReason): BorrowRecord {
            $lockedRecord = BorrowRecord::query()
                ->with(['user', 'book', 'bookCopy'])
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRecord->status !== 'borrowed') {
                throw new RuntimeException('Only active borrowed loans can be renewed.');
            }

            $patron = $lockedRecord->user;
            if (! $patron instanceof User) {
                throw new RuntimeException('Borrower record could not be resolved.');
            }

            $materialType = $lockedRecord->bookCopy?->resolvedMaterialType()->value
                ?? $lockedRecord->book?->resolvedMaterialType()->value
                ?? 'default';
            $policy = $this->policyService->policyFor($patron, $materialType);

            $blockers = [];
            if ((int) $lockedRecord->renewals_count >= $policy->max_renewals) {
                $blockers[] = sprintf('Maximum renewals reached (%d of %d).', (int) $lockedRecord->renewals_count, $policy->max_renewals);
            }

            if ($lockedRecord->book instanceof Book && $this->holdService->hasActiveHoldBlockingRenewal($lockedRecord->book, $patron->id)) {
                $blockers[] = 'Another patron is waiting in the hold queue for this title.';
            }

            $unpaid = $this->fineService->openBalanceForUser($patron);
            if ($unpaid > 0 && $unpaid >= (float) $policy->max_unpaid_fines) {
                $blockers[] = sprintf('Unpaid fines (%.2f) exceed the renewal threshold.', $unpaid);
            }

            if ($blockers !== []) {
                $cleanReason = mb_trim((string) $overrideReason);
                if (! $overridePolicy || $cleanReason === '') {
                    throw new RuntimeException(implode(' ', $blockers));
                }

                activity('library')
                    ->causedBy($librarian)
                    ->performedOn($lockedRecord)
                    ->withProperties([
                        'blockers' => $blockers,
                        'override_reason' => $cleanReason,
                    ])
                    ->log('Overrode renewal policy');
            }

            $baseDate = $lockedRecord->due_date && $lockedRecord->due_date->isFuture()
                ? $lockedRecord->due_date->copy()
                : now();

            $lockedRecord->forceFill([
                'due_date' => $baseDate->addDays($policy->renewal_days),
                'renewals_count' => (int) $lockedRecord->renewals_count + 1,
            ])->save();

            return $lockedRecord->fresh(['book', 'bookCopy', 'user']);
        });
    }

    /**
     * @return array{record: BorrowRecord, fine: LibraryFine|null}
     */
    public function markLost(
        BorrowRecord $record,
        User $librarian,
        ?float $feeAmount = null,
        ?string $notes = null,
    ): array {
        return DB::transaction(function () use ($record, $librarian, $feeAmount, $notes): array {
            $lockedRecord = BorrowRecord::query()
                ->with(['user', 'bookCopy'])
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRecord->status === 'returned') {
                throw new RuntimeException('A returned loan cannot be marked lost.');
            }

            $lockedBook = Book::query()->whereKey($lockedRecord->book_id)->lockForUpdate()->first();
            $originalStatus = (string) $lockedRecord->status;
            $originalBookId = (int) $lockedRecord->book_id;
            $originalCopyId = $lockedRecord->book_copy_id ? (int) $lockedRecord->book_copy_id : null;

            if ($lockedBook instanceof Book) {
                $lockedRecord->setRelation('book', $lockedBook);
            }

            $updatedNotes = $notes !== null && mb_trim($notes) !== ''
                ? mb_trim(($lockedRecord->notes ? $lockedRecord->notes."\n" : '').mb_trim($notes))
                : $lockedRecord->notes;

            $lockedRecord->update([
                'status' => 'lost',
                'returned_at' => null,
                'notes' => $updatedNotes,
            ]);

            $this->stockService->recordUpdated($lockedRecord, $originalBookId, $originalStatus, $originalCopyId);

            $resolvedFee = $feeAmount;
            if ($resolvedFee === null) {
                $copyCost = $lockedRecord->bookCopy?->replacement_cost;
                if ($copyCost !== null && (float) $copyCost > 0) {
                    $resolvedFee = (float) $copyCost;
                } elseif ($lockedRecord->user instanceof User) {
                    $resolvedFee = (float) $this->policyService->policyFor($lockedRecord->user)->lost_item_fee;
                }
            }

            $fine = null;
            if ($resolvedFee !== null && $resolvedFee > 0) {
                $fine = $this->fineService->assessFine(
                    record: $lockedRecord,
                    reason: 'lost',
                    amount: $resolvedFee,
                    actor: $librarian,
                    notes: $notes ?? 'Lost item replacement fee.',
                );
            }

            return [
                'record' => $lockedRecord->fresh(['book', 'bookCopy', 'user']),
                'fine' => $fine,
            ];
        });
    }

    private function resolveUserFromQrToken(string $raw): ?User
    {
        if (! class_exists(DigitalIdCardService::class)) {
            return null;
        }

        $token = $raw;
        if (preg_match('#/id-card/verify/([^/?\#]+)#', $raw, $matches) === 1) {
            $token = urldecode($matches[1]);
        }

        $verified = app(DigitalIdCardService::class)->verifyToken($token);
        if (! is_array($verified) || ! is_array($verified['data'] ?? null)) {
            return null;
        }

        $email = $verified['data']['email'] ?? null;
        if (is_string($email) && $email !== '') {
            $user = User::query()->where('email', $email)->first();
            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    private function resolveUserFromIdentifiers(string $raw): ?User
    {
        if (class_exists(Student::class) && Schema::hasTable('students')) {
            $student = Student::query()
                ->where('student_id', $raw)
                ->orWhere('lrn', $raw)
                ->first();

            if ($student instanceof Student) {
                $user = null;
                if (Schema::hasColumn('students', 'user_id') && $student->user_id) {
                    $user = User::query()->find($student->user_id);
                }
                if (! $user instanceof User && $student->email) {
                    $user = User::query()->where('email', $student->email)->first();
                }
                if ($user instanceof User) {
                    return $user;
                }
            }
        }

        if (class_exists(Faculty::class) && Schema::hasTable('faculty')) {
            $faculty = Faculty::query()->where('faculty_id_number', $raw)->first();
            if ($faculty instanceof Faculty && $faculty->email) {
                $user = User::query()->where('email', $faculty->email)->first();
                if ($user instanceof User) {
                    return $user;
                }
            }
        }

        $byEmail = User::query()->where('email', $raw)->first();
        if ($byEmail instanceof User) {
            return $byEmail;
        }

        if (ctype_digit($raw)) {
            $byId = User::query()->find((int) $raw);
            if ($byId instanceof User) {
                return $byId;
            }
        }

        return User::query()->whereLike('name', "%{$raw}%")->orderBy('name')->first();
    }
}
