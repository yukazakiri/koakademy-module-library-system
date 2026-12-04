<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use RuntimeException;

final class HoldReservationService
{
    public function __construct(
        private readonly CirculationPolicyService $policyService,
        private readonly LibraryFineService $fineService,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
    ) {}

    public function pickupWindowDays(): int
    {
        return max(1, (int) config('librarysystem.holds.pickup_window_days', 3));
    }

    public function maxActiveHoldsPerPatron(): int
    {
        return max(1, (int) config('librarysystem.holds.max_active_holds_per_patron', 5));
    }

    public function placeHold(User $patron, Book $book, ?string $notes = null): BookHold
    {
        if (! Schema::hasTable('library_book_holds')) {
            throw new RuntimeException('Library holds table is not available yet.');
        }

        return DB::transaction(function () use ($patron, $book, $notes): BookHold {
            $lockedBook = Book::query()->whereKey($book->id)->lockForUpdate()->firstOrFail();

            if (! $lockedBook->isLoanable()) {
                throw new RuntimeException('This title is not eligible for physical holds or reservations.');
            }

            $alreadyHolding = BookHold::query()
                ->where('book_id', $lockedBook->id)
                ->where('user_id', $patron->id)
                ->active()
                ->exists();

            if ($alreadyHolding) {
                throw new RuntimeException('You already have an active hold or reservation for this book.');
            }

            $alreadyBorrowing = BorrowRecord::query()
                ->where('book_id', $lockedBook->id)
                ->where('user_id', $patron->id)
                ->where('status', 'borrowed')
                ->exists();

            if ($alreadyBorrowing) {
                throw new RuntimeException('You already have this title checked out.');
            }

            $activeHoldsCount = BookHold::query()
                ->where('user_id', $patron->id)
                ->active()
                ->count();

            $maxHolds = $this->maxActiveHoldsPerPatron();
            if ($activeHoldsCount >= $maxHolds) {
                throw new RuntimeException(sprintf('You have reached the maximum of %d active holds.', $maxHolds));
            }

            $policy = $this->policyService->policyFor($patron, $lockedBook->resolvedMaterialType()->value);
            $unpaid = $this->fineService->openBalanceForUser($patron);
            if ($unpaid > 0 && $unpaid >= (float) $policy->max_unpaid_fines) {
                throw new RuntimeException(sprintf('Unpaid library fines (%.2f) must be settled before placing new holds.', $unpaid));
            }

            $libraryHolds = $this->clearanceHoldService->activeLibraryHoldsForUser($patron);
            if ($libraryHolds !== []) {
                throw new RuntimeException('Your account currently has an active library clearance hold.');
            }

            $hasExistingQueue = BookHold::query()
                ->where('book_id', $lockedBook->id)
                ->queued()
                ->exists();

            $assignedCopy = null;
            $status = HoldStatus::Queued;
            $readyAt = null;
            $expiresAt = null;

            if (! $hasExistingQueue) {
                if (Schema::hasTable('library_book_copies') && $lockedBook->copies()->exists()) {
                    $availableCopy = BookCopy::query()
                        ->where('book_id', $lockedBook->id)
                        ->where('status', CopyStatus::Available->value)
                        ->orderBy('accession_number')
                        ->lockForUpdate()
                        ->first();

                    if ($availableCopy instanceof BookCopy && $availableCopy->resolvedMaterialType()->isLoanable()) {
                        $availableCopy->forceFill(['status' => CopyStatus::Reserved])->save();
                        $lockedBook->syncInventoryCountsFromCopies();
                        $assignedCopy = $availableCopy;
                        $status = HoldStatus::Ready;
                        $readyAt = now();
                        $expiresAt = now()->addDays($this->pickupWindowDays());
                    }
                } elseif ((int) $lockedBook->available_copies > 0) {
                    $lockedBook->available_copies = max(0, (int) $lockedBook->available_copies - 1);
                    if ($lockedBook->status !== 'maintenance') {
                        $lockedBook->status = $lockedBook->available_copies > 0 ? 'available' : 'borrowed';
                    }
                    $lockedBook->save();
                    $status = HoldStatus::Ready;
                    $readyAt = now();
                    $expiresAt = now()->addDays($this->pickupWindowDays());
                }
            }

            $queuePosition = $status === HoldStatus::Ready
                ? 1
                : BookHold::query()->where('book_id', $lockedBook->id)->queued()->count() + 1;

            $hold = BookHold::query()->create([
                'school_id' => $lockedBook->school_id,
                'book_id' => $lockedBook->id,
                'book_copy_id' => $assignedCopy?->id,
                'user_id' => $patron->id,
                'status' => $status,
                'queue_position' => $queuePosition,
                'placed_at' => now(),
                'ready_at' => $readyAt,
                'expires_at' => $expiresAt,
                'notes' => $notes !== null && mb_trim($notes) !== '' ? mb_trim($notes) : null,
            ]);

            $this->resequenceQueue($lockedBook->id);

            return $hold->fresh(['book', 'bookCopy', 'user']);
        });
    }

    /**
     * @return array{hold: BookHold, reassigned_hold: BookHold|null}
     */
    public function cancelHold(BookHold $hold, User $actor, ?string $notes = null): array
    {
        return DB::transaction(function () use ($hold, $actor, $notes): array {
            $lockedHold = BookHold::query()
                ->with(['book', 'bookCopy'])
                ->whereKey($hold->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedHold->isActive()) {
                throw new RuntimeException('Only active or ready holds can be cancelled.');
            }

            $wasReady = $lockedHold->resolvedStatus() === HoldStatus::Ready;
            $lockedBook = Book::query()->whereKey($lockedHold->book_id)->lockForUpdate()->first();
            $releasedCopy = null;

            if ($wasReady && $lockedHold->book_copy_id !== null) {
                $releasedCopy = BookCopy::query()
                    ->whereKey($lockedHold->book_copy_id)
                    ->lockForUpdate()
                    ->first();

                if ($releasedCopy instanceof BookCopy && $releasedCopy->resolvedStatus() === CopyStatus::Reserved) {
                    $releasedCopy->forceFill(['status' => CopyStatus::Available])->save();
                }
            } elseif ($wasReady && $lockedBook instanceof Book && ! $lockedBook->copies()->exists()) {
                $lockedBook->available_copies = min((int) $lockedBook->total_copies, (int) $lockedBook->available_copies + 1);
                if ($lockedBook->status !== 'maintenance') {
                    $lockedBook->status = $lockedBook->available_copies > 0 ? 'available' : 'borrowed';
                }
                $lockedBook->save();
            }

            $updatedNotes = $notes !== null && mb_trim($notes) !== ''
                ? mb_trim(($lockedHold->notes ? $lockedHold->notes."\n" : '').mb_trim($notes))
                : $lockedHold->notes;

            $lockedHold->forceFill([
                'status' => HoldStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'notes' => $updatedNotes,
            ])->save();

            $reassignedHold = null;
            if ($wasReady && $lockedBook instanceof Book) {
                $reassignedHold = $this->assignNextQueuedHoldForBook($lockedBook, $releasedCopy);
                if (! $reassignedHold instanceof BookHold && $releasedCopy instanceof BookCopy) {
                    $lockedBook->syncInventoryCountsFromCopies();
                }
            }

            $this->resequenceQueue($lockedHold->book_id);

            return [
                'hold' => $lockedHold->fresh(['book', 'bookCopy', 'user']),
                'reassigned_hold' => $reassignedHold,
            ];
        });
    }

    /**
     * Assign a newly available physical copy (or legacy stock slot) to the oldest queued hold in FIFO order.
     * Caller should hold the Book/BookCopy row locks inside an active DB transaction.
     */
    public function assignNextQueuedHoldForBook(Book $lockedBook, ?BookCopy $lockedCopy = null): ?BookHold
    {
        if (! Schema::hasTable('library_book_holds')) {
            return null;
        }

        if ($lockedCopy instanceof BookCopy && ! $lockedCopy->isAvailableForLoan()) {
            return null;
        }

        if (! $lockedCopy instanceof BookCopy && (int) $lockedBook->available_copies <= 0) {
            return null;
        }

        $nextHold = BookHold::query()
            ->with('user')
            ->where('book_id', $lockedBook->id)
            ->queued()
            ->orderBy('placed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if (! $nextHold instanceof BookHold) {
            return null;
        }

        if ($lockedCopy instanceof BookCopy) {
            $lockedCopy->forceFill(['status' => CopyStatus::Reserved])->save();
            $lockedBook->syncInventoryCountsFromCopies();
        } else {
            $lockedBook->available_copies = max(0, (int) $lockedBook->available_copies - 1);
            if ($lockedBook->status !== 'maintenance') {
                $lockedBook->status = $lockedBook->available_copies > 0 ? 'available' : 'borrowed';
            }
            $lockedBook->save();
        }

        $nextHold->forceFill([
            'status' => HoldStatus::Ready,
            'book_copy_id' => $lockedCopy?->id,
            'queue_position' => 1,
            'ready_at' => now(),
            'expires_at' => now()->addDays($this->pickupWindowDays()),
        ])->save();

        $this->resequenceQueue($lockedBook->id);

        return $nextHold->fresh(['book', 'bookCopy', 'user']);
    }

    public function fulfillHoldOnCheckout(BookHold $lockedHold, BorrowRecord $record): BookHold
    {
        $lockedHold->forceFill([
            'status' => HoldStatus::Fulfilled,
            'fulfilled_at' => now(),
            'fulfilled_borrow_record_id' => $record->id,
        ])->save();

        $this->resequenceQueue($lockedHold->book_id);

        return $lockedHold->fresh(['book', 'bookCopy', 'user']);
    }

    /**
     * Expire all ready holds whose pickup window has passed and cascade copies to the next FIFO patron.
     *
     * @return array{expired_count: int, reassigned_count: int, expired_holds: list<BookHold>, newly_ready_holds: list<BookHold>}
     */
    public function expireOverduePickupHolds(): array
    {
        if (! Schema::hasTable('library_book_holds')) {
            return [
                'expired_count' => 0,
                'reassigned_count' => 0,
                'expired_holds' => [],
                'newly_ready_holds' => [],
            ];
        }

        $expiredIds = BookHold::query()
            ->ready()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->pluck('id');

        $expiredHolds = [];
        $newlyReadyHolds = [];

        foreach ($expiredIds as $holdId) {
            $outcome = DB::transaction(function () use ($holdId): ?array {
                $lockedHold = BookHold::query()
                    ->whereKey($holdId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedHold instanceof BookHold || ! $lockedHold->isPickupExpired()) {
                    return null;
                }

                $lockedBook = Book::query()->whereKey($lockedHold->book_id)->lockForUpdate()->first();
                $releasedCopy = null;

                if ($lockedHold->book_copy_id !== null) {
                    $releasedCopy = BookCopy::query()
                        ->whereKey($lockedHold->book_copy_id)
                        ->lockForUpdate()
                        ->first();

                    if ($releasedCopy instanceof BookCopy && $releasedCopy->resolvedStatus() === CopyStatus::Reserved) {
                        $releasedCopy->forceFill(['status' => CopyStatus::Available])->save();
                    }
                } elseif ($lockedBook instanceof Book && ! $lockedBook->copies()->exists()) {
                    $lockedBook->available_copies = min((int) $lockedBook->total_copies, (int) $lockedBook->available_copies + 1);
                    if ($lockedBook->status !== 'maintenance') {
                        $lockedBook->status = $lockedBook->available_copies > 0 ? 'available' : 'borrowed';
                    }
                    $lockedBook->save();
                }

                $lockedHold->forceFill([
                    'status' => HoldStatus::Expired,
                ])->save();

                $reassigned = null;
                if ($lockedBook instanceof Book) {
                    $reassigned = $this->assignNextQueuedHoldForBook($lockedBook, $releasedCopy);
                    if (! $reassigned instanceof BookHold && $releasedCopy instanceof BookCopy) {
                        $lockedBook->syncInventoryCountsFromCopies();
                    }
                }

                $this->resequenceQueue($lockedHold->book_id);

                return [
                    'expired' => $lockedHold->fresh(['book', 'bookCopy', 'user']),
                    'reassigned' => $reassigned,
                ];
            });

            if (is_array($outcome)) {
                $expiredHolds[] = $outcome['expired'];
                if ($outcome['reassigned'] instanceof BookHold) {
                    $newlyReadyHolds[] = $outcome['reassigned'];
                }
            }
        }

        return [
            'expired_count' => count($expiredHolds),
            'reassigned_count' => count($newlyReadyHolds),
            'expired_holds' => $expiredHolds,
            'newly_ready_holds' => $newlyReadyHolds,
        ];
    }

    public function hasActiveHoldBlockingRenewal(Book $book, int $borrowerUserId): bool
    {
        if (! Schema::hasTable('library_book_holds')) {
            return false;
        }

        return BookHold::query()
            ->where('book_id', $book->id)
            ->queued()
            ->where('user_id', '!=', $borrowerUserId)
            ->exists();
    }

    public function resequenceQueue(int $bookId): void
    {
        if (! Schema::hasTable('library_book_holds')) {
            return;
        }

        $queuedIds = BookHold::query()
            ->where('book_id', $bookId)
            ->queued()
            ->orderBy('placed_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($queuedIds->values() as $index => $id) {
            BookHold::query()
                ->whereKey($id)
                ->update(['queue_position' => $index + 1]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function patronHoldSummaryForBook(Book $book, ?User $user): array
    {
        if (! Schema::hasTable('library_book_holds')) {
            return [
                'queue_count' => 0,
                'ready_count' => 0,
                'can_place_hold' => false,
                'cannot_place_reason' => null,
                'pickup_window_days' => $this->pickupWindowDays(),
                'user_hold' => null,
            ];
        }

        $queueCount = BookHold::query()->where('book_id', $book->id)->queued()->count();
        $readyCount = BookHold::query()->where('book_id', $book->id)->ready()->count();

        $userHold = null;
        $canPlaceHold = false;
        $cannotPlaceReason = null;

        if (! $book->isLoanable()) {
            $cannotPlaceReason = $book->hasPhysicalInventory()
                ? 'Reference and room-use items cannot be placed on hold.'
                : 'Digital-only titles do not require physical holds.';
        } elseif ($user instanceof User) {
            $existing = BookHold::query()
                ->with('bookCopy:id,accession_number,shelf_location')
                ->where('book_id', $book->id)
                ->where('user_id', $user->id)
                ->active()
                ->first();

            if ($existing instanceof BookHold) {
                $userHold = [
                    'id' => $existing->id,
                    'status' => $existing->resolvedStatus()->value,
                    'status_label' => $existing->resolvedStatus()->label(),
                    'queue_position' => $existing->queue_position,
                    'placed_at' => format_timestamp($existing->placed_at),
                    'ready_at' => format_timestamp($existing->ready_at),
                    'expires_at' => format_timestamp($existing->expires_at),
                    'accession_number' => $existing->bookCopy?->accession_number,
                    'shelf_location' => $existing->bookCopy?->shelf_location ?? $book->location,
                ];
            } else {
                $alreadyBorrowing = BorrowRecord::query()
                    ->where('book_id', $book->id)
                    ->where('user_id', $user->id)
                    ->where('status', 'borrowed')
                    ->exists();

                if ($alreadyBorrowing) {
                    $cannotPlaceReason = 'You currently have this book checked out.';
                } else {
                    $canPlaceHold = true;
                }
            }
        }

        return [
            'queue_count' => $queueCount,
            'ready_count' => $readyCount,
            'can_place_hold' => $canPlaceHold,
            'cannot_place_reason' => $cannotPlaceReason,
            'pickup_window_days' => $this->pickupWindowDays(),
            'user_hold' => $userHold,
        ];
    }
}
