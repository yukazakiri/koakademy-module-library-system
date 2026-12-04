<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\StocktakingScan;
use Modules\LibrarySystem\Models\StocktakingSession;
use RuntimeException;

final class StocktakingService
{
    public function startSession(User $actor, string $name, ?string $shelfLocation = null, ?string $notes = null): StocktakingSession
    {
        return StocktakingSession::query()->create([
            'school_id' => $actor->school_id,
            'name' => mb_trim($name),
            'shelf_location' => $shelfLocation !== null && mb_trim($shelfLocation) !== '' ? mb_trim($shelfLocation) : null,
            'status' => 'in_progress',
            'started_by' => $actor->id,
            'started_at' => now(),
            'notes' => $notes !== null && mb_trim($notes) !== '' ? mb_trim($notes) : null,
        ]);
    }

    /**
     * @return array{scan: StocktakingScan, copy: BookCopy|null, result: string, message: string}
     */
    public function scanCode(StocktakingSession $session, string $rawCode, User $actor): array
    {
        if ($session->status !== 'in_progress') {
            throw new RuntimeException('This stocktaking session is already completed.');
        }

        $code = mb_trim($rawCode);
        if ($code === '') {
            throw new RuntimeException('Scan a barcode or accession number.');
        }

        $copy = BookCopy::query()
            ->with('book:id,title,location,call_number')
            ->where('barcode', $code)
            ->orWhere('accession_number', $code)
            ->first();

        $result = 'unknown';
        $message = sprintf('Barcode "%s" does not match any catalog copy.', $code);

        if ($copy instanceof BookCopy) {
            $copyLocation = mb_trim((string) ($copy->shelf_location ?? $copy->book?->location ?? ''));
            $scopeLocation = mb_trim((string) ($session->shelf_location ?? ''));

            if (in_array($copy->resolvedStatus(), [CopyStatus::Borrowed, CopyStatus::Lost], true)) {
                $result = 'borrowed_on_shelf';
                $message = sprintf(
                    'Discrepancy: "%s" (%s) is marked %s in the system but was found on the shelf!',
                    $copy->book?->title ?? 'Copy',
                    $copy->accession_number,
                    $copy->resolvedStatus()->label(),
                );
            } elseif ($scopeLocation !== '' && mb_strtolower($copyLocation) !== mb_strtolower($scopeLocation)) {
                $result = 'wrong_location';
                $message = sprintf(
                    'Misplaced copy: "%s" (%s) belongs in "%s", not "%s".',
                    $copy->book?->title ?? 'Copy',
                    $copy->accession_number,
                    $copyLocation !== '' ? $copyLocation : 'Unassigned',
                    $scopeLocation,
                );
            } else {
                $result = 'matched';
                $message = sprintf('Verified on shelf: "%s" (%s).', $copy->book?->title ?? 'Copy', $copy->accession_number);
            }
        }

        $scan = StocktakingScan::query()->updateOrCreate(
            [
                'session_id' => $session->id,
                'scanned_code' => $code,
            ],
            [
                'book_copy_id' => $copy?->id,
                'result' => $result,
                'scanned_by' => $actor->id,
                'scanned_at' => now(),
            ],
        );

        return [
            'scan' => $scan->fresh(['bookCopy.book']),
            'copy' => $copy,
            'result' => $result,
            'message' => $message,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionSummary(StocktakingSession $session): array
    {
        $expectedQuery = BookCopy::query()
            ->with('book:id,title,call_number,location')
            ->where('status', CopyStatus::Available->value);

        if (filled($session->shelf_location)) {
            $loc = mb_trim((string) $session->shelf_location);
            $expectedQuery->where(function ($q) use ($loc): void {
                $q->where('shelf_location', $loc)
                    ->orWhere(function ($nested) use ($loc): void {
                        $nested->whereNull('shelf_location')
                            ->whereHas('book', fn ($b) => $b->where('location', $loc));
                    });
            });
        }

        $expectedCopies = $expectedQuery->orderBy('accession_number')->get();
        $scans = $session->scans()->with(['bookCopy.book:id,title,call_number'])->orderByDesc('scanned_at')->get();
        $scannedCopyIds = $scans->pluck('book_copy_id')->filter()->map(fn ($id): int => (int) $id)->unique()->all();

        $missingCopies = $expectedCopies
            ->reject(fn (BookCopy $copy): bool => in_array((int) $copy->id, $scannedCopyIds, true))
            ->values();

        return [
            'id' => $session->id,
            'name' => $session->name,
            'shelf_location' => $session->shelf_location,
            'status' => $session->status,
            'started_at' => format_timestamp($session->started_at),
            'completed_at' => format_timestamp($session->completed_at),
            'stats' => [
                'expected' => $expectedCopies->count(),
                'scanned' => $scans->count(),
                'matched' => $scans->where('result', 'matched')->count(),
                'discrepancies' => $scans->where('result', '!=', 'matched')->count(),
                'missing' => $missingCopies->count(),
            ],
            'missing_copies' => $missingCopies->take(100)->map(fn (BookCopy $copy): array => [
                'id' => $copy->id,
                'book_id' => $copy->book_id,
                'book_title' => $copy->book?->title ?? 'Unknown',
                'accession_number' => $copy->accession_number,
                'barcode' => $copy->barcode,
                'call_number' => $copy->call_number ?? $copy->book?->call_number,
                'shelf_location' => $copy->shelf_location ?? $copy->book?->location,
            ])->all(),
            'recent_scans' => $scans->take(50)->map(fn (StocktakingScan $scan): array => [
                'id' => $scan->id,
                'scanned_code' => $scan->scanned_code,
                'result' => $scan->result,
                'book_title' => $scan->bookCopy?->book?->title,
                'accession_number' => $scan->bookCopy?->accession_number,
                'scanned_at' => format_timestamp($scan->scanned_at),
            ])->all(),
        ];
    }

    /**
     * @return array{marked_lost: int}
     */
    public function completeSession(StocktakingSession $session, User $actor, bool $markMissingAsLost = false): array
    {
        return DB::transaction(function () use ($session, $actor, $markMissingAsLost): array {
            $summary = $this->sessionSummary($session);
            $markedLost = 0;

            if ($markMissingAsLost && $summary['missing_copies'] !== []) {
                $missingIds = array_column($summary['missing_copies'], 'id');
                $copies = BookCopy::query()->with('book')->whereIn('id', $missingIds)->lockForUpdate()->get();
                $touchedBooks = [];

                foreach ($copies as $copy) {
                    if ($copy->resolvedStatus() === CopyStatus::Available) {
                        $copy->forceFill(['status' => CopyStatus::Lost])->save();
                        $markedLost++;
                        if ($copy->book) {
                            $touchedBooks[$copy->book->id] = $copy->book;
                        }
                    }
                }

                foreach ($touchedBooks as $book) {
                    $book->syncInventoryCountsFromCopies();
                }
            }

            $session->forceFill([
                'status' => 'completed',
                'completed_by' => $actor->id,
                'completed_at' => now(),
            ])->save();

            return ['marked_lost' => $markedLost];
        });
    }
}
