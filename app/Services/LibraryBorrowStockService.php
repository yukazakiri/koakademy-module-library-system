<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BorrowRecord;

final class LibraryBorrowStockService
{
    public function borrowImpact(string $status): int
    {
        return in_array($status, ['borrowed', 'lost'], true) ? -1 : 0;
    }

    public function applyAvailabilityDelta(Book $book, int $delta): void
    {
        $book->available_copies = max(0, min($book->total_copies, $book->available_copies + $delta));

        if ($book->status !== 'maintenance') {
            $book->status = $book->available_copies > 0 ? 'available' : 'borrowed';
        }

        $book->save();
    }

    public function canBorrow(Book $book, string $status): bool
    {
        $impact = $this->borrowImpact($status);

        if ($impact < 0 && ! $book->hasPhysicalInventory()) {
            return false;
        }

        return ! ($impact < 0 && $book->available_copies <= 0);
    }

    public function canUpdateBorrow(BorrowRecord $record, Book $newBook, string $newStatus): bool
    {
        $originalBook = $record->book ?? Book::find($record->book_id);
        $originalImpact = $this->borrowImpact($record->status);
        $newImpact = $this->borrowImpact($newStatus);

        if ($newImpact < 0 && ! $newBook->hasPhysicalInventory()) {
            return false;
        }

        $availableCopies = $newBook->available_copies;

        if ($originalBook && $newBook->is($originalBook) && $originalImpact < 0) {
            $availableCopies += 1;
        }

        return ! ($newImpact < 0 && $availableCopies <= 0);
    }

    public function syncCopyStatusForRecord(BorrowRecord $record, ?CopyStatus $explicitStatus = null): void
    {
        if (! $record->book_copy_id) {
            return;
        }

        $copy = $record->relationLoaded('bookCopy')
            ? $record->bookCopy
            : BookCopy::query()->find($record->book_copy_id);

        if (! $copy instanceof BookCopy) {
            return;
        }

        $targetStatus = $explicitStatus ?? match ($record->status) {
            'borrowed' => CopyStatus::Borrowed,
            'lost' => CopyStatus::Lost,
            default => CopyStatus::Available,
        };

        if ($copy->resolvedStatus() !== $targetStatus) {
            $copy->forceFill(['status' => $targetStatus])->save();
        }
    }

    public function recordCreated(BorrowRecord $record): void
    {
        $book = $record->book ?? Book::find($record->book_id);

        if ($record->book_copy_id) {
            $this->syncCopyStatusForRecord($record);
            $book?->syncInventoryCountsFromCopies();

            return;
        }

        $impact = $this->borrowImpact($record->status);

        if ($impact !== 0 && $book) {
            $this->applyAvailabilityDelta($book, $impact);
        }
    }

    public function recordUpdated(BorrowRecord $record, ?int $originalBookId = null, ?string $originalStatus = null, ?int $originalCopyId = null): void
    {
        $originalStatus = $originalStatus ?? (string) $record->getOriginal('status', $record->status);
        $originalBookId = $originalBookId ?? (int) $record->getOriginal('book_id', $record->book_id);
        $originalCopyId = $originalCopyId ?? ($record->getOriginal('book_copy_id') ? (int) $record->getOriginal('book_copy_id') : null);
        $currentBookId = (int) $record->book_id;
        $currentCopyId = $record->book_copy_id ? (int) $record->book_copy_id : null;

        if ($originalCopyId !== null && $originalCopyId !== $currentCopyId) {
            $previousCopy = BookCopy::query()->find($originalCopyId);
            if ($previousCopy instanceof BookCopy && $previousCopy->resolvedStatus() === CopyStatus::Borrowed) {
                $previousCopy->forceFill(['status' => CopyStatus::Available])->save();
                $previousCopy->book?->syncInventoryCountsFromCopies();
            }
        }

        if ($currentCopyId !== null) {
            $this->syncCopyStatusForRecord($record);
            $book = $record->book ?? Book::find($currentBookId);
            $book?->syncInventoryCountsFromCopies();

            if ($originalBookId !== $currentBookId) {
                $originalBook = Book::find($originalBookId);
                if ($originalBook && $originalCopyId === null && $this->borrowImpact($originalStatus) !== 0) {
                    $this->applyAvailabilityDelta($originalBook, -$this->borrowImpact($originalStatus));
                }
            }

            return;
        }

        $originalImpact = $this->borrowImpact($originalStatus);
        $newImpact = $this->borrowImpact($record->status);

        if ($originalBookId === $currentBookId) {
            $delta = $newImpact - $originalImpact;

            if ($delta !== 0) {
                $book = $record->book ?? Book::find($currentBookId);

                if ($book) {
                    $this->applyAvailabilityDelta($book, $delta);
                }
            }

            return;
        }

        if ($originalImpact !== 0) {
            $originalBook = Book::find($originalBookId);

            if ($originalBook) {
                $this->applyAvailabilityDelta($originalBook, -$originalImpact);
            }
        }

        if ($newImpact !== 0) {
            $newBook = $record->book ?? Book::find($currentBookId);

            if ($newBook) {
                $this->applyAvailabilityDelta($newBook, $newImpact);
            }
        }
    }

    public function recordDeleted(BorrowRecord $record): void
    {
        $book = $record->book ?? Book::find($record->book_id);

        if ($record->book_copy_id) {
            $this->syncCopyStatusForRecord($record, CopyStatus::Available);
            $book?->syncInventoryCountsFromCopies();

            return;
        }

        $impact = $this->borrowImpact($record->status);

        if ($impact !== 0 && $book) {
            $this->applyAvailabilityDelta($book, -$impact);
        }
    }

    public function recordRestored(BorrowRecord $record): void
    {
        $book = $record->book ?? Book::find($record->book_id);

        if ($record->book_copy_id) {
            $this->syncCopyStatusForRecord($record);
            $book?->syncInventoryCountsFromCopies();

            return;
        }

        $impact = $this->borrowImpact($record->status);

        if ($impact !== 0 && $book) {
            $this->applyAvailabilityDelta($book, $impact);
        }
    }
}
