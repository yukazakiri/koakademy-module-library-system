<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use RuntimeException;

final class LibraryFineService
{
    public function assessFine(
        BorrowRecord $record,
        string $reason,
        float $amount,
        ?User $actor = null,
        ?string $notes = null,
    ): LibraryFine {
        $rounded = round(max(0.0, $amount), 2);
        if ($rounded <= 0) {
            throw new RuntimeException('Fine amount must be greater than zero.');
        }

        return DB::transaction(function () use ($record, $reason, $rounded, $actor, $notes): LibraryFine {
            $fine = LibraryFine::query()->create([
                'school_id' => $record->school_id,
                'borrow_record_id' => $record->id,
                'user_id' => $record->user_id,
                'reason' => $reason,
                'amount' => $rounded,
                'amount_paid' => 0.00,
                'status' => LibraryFine::StatusUnpaid,
                'assessed_by' => $actor?->id,
                'assessed_at' => now(),
                'notes' => $notes,
            ]);

            $this->syncBorrowRecordFineTotal($record);

            return $fine;
        });
    }

    public function recordPayment(
        LibraryFine $fine,
        float $amount,
        User $actor,
        ?string $reference = null,
        ?string $notes = null,
    ): LibraryFine {
        if (! $fine->isOpen()) {
            throw new RuntimeException('This fine has already been settled.');
        }

        $payment = round($amount, 2);
        $balance = $fine->balance();

        if ($payment <= 0) {
            throw new RuntimeException('Payment amount must be greater than zero.');
        }

        if ($payment > $balance + 0.001) {
            throw new RuntimeException(sprintf('Payment amount (%.2f) exceeds remaining balance (%.2f).', $payment, $balance));
        }

        return DB::transaction(function () use ($fine, $payment, $actor, $reference, $notes): LibraryFine {
            $locked = LibraryFine::query()->whereKey($fine->id)->lockForUpdate()->firstOrFail();
            $newPaid = round((float) $locked->amount_paid + $payment, 2);
            $isSettled = $newPaid >= round((float) $locked->amount, 2) - 0.001;

            $locked->forceFill([
                'amount_paid' => min($newPaid, (float) $locked->amount),
                'status' => $isSettled ? LibraryFine::StatusPaid : LibraryFine::StatusPartial,
                'settled_by' => $isSettled ? $actor->id : $locked->settled_by,
                'settled_at' => $isSettled ? now() : $locked->settled_at,
                'payment_reference' => $reference !== null && mb_trim($reference) !== ''
                    ? mb_trim($reference)
                    : $locked->payment_reference,
                'notes' => $notes !== null && mb_trim($notes) !== ''
                    ? mb_trim(($locked->notes ? $locked->notes."\n" : '').$notes)
                    : $locked->notes,
            ])->save();

            if ($locked->borrowRecord instanceof BorrowRecord) {
                $this->syncBorrowRecordFineTotal($locked->borrowRecord);
            }

            activity('library')
                ->causedBy($actor)
                ->performedOn($locked)
                ->withProperties([
                    'amount_paid' => $payment,
                    'status' => $locked->status,
                    'payment_reference' => $locked->payment_reference,
                ])
                ->log('Recorded library fine payment');

            return $locked->fresh();
        });
    }

    public function waiveFine(LibraryFine $fine, User $actor, string $reason): LibraryFine
    {
        if (! $fine->isOpen()) {
            throw new RuntimeException('Only unpaid or partially paid fines can be waived.');
        }

        $cleanReason = mb_trim($reason);
        if ($cleanReason === '') {
            throw new RuntimeException('A reason is required to waive a library fine.');
        }

        return DB::transaction(function () use ($fine, $actor, $cleanReason): LibraryFine {
            $locked = LibraryFine::query()->whereKey($fine->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'status' => LibraryFine::StatusWaived,
                'settled_by' => $actor->id,
                'settled_at' => now(),
                'notes' => mb_trim(($locked->notes ? $locked->notes."\n" : '')."Waived: {$cleanReason}"),
            ])->save();

            if ($locked->borrowRecord instanceof BorrowRecord) {
                $this->syncBorrowRecordFineTotal($locked->borrowRecord);
            }

            activity('library')
                ->causedBy($actor)
                ->performedOn($locked)
                ->withProperties([
                    'waive_reason' => $cleanReason,
                    'waived_balance' => round(max(0.0, (float) $locked->amount - (float) $locked->amount_paid), 2),
                ])
                ->log('Waived library fine');

            return $locked->fresh();
        });
    }

    public function openBalanceForUser(User $user): float
    {
        if (! Schema::hasTable('library_fines')) {
            return 0.0;
        }

        return round((float) LibraryFine::query()
            ->where('user_id', $user->id)
            ->open()
            ->get(['status', 'amount', 'amount_paid'])
            ->sum(fn (LibraryFine $fine): float => $fine->balance()), 2);
    }

    public function syncBorrowRecordFineTotal(BorrowRecord $record): void
    {
        if (! Schema::hasTable('library_fines')) {
            return;
        }

        $totalAssessed = (float) LibraryFine::query()
            ->where('borrow_record_id', $record->id)
            ->where('status', '!=', LibraryFine::StatusWaived)
            ->sum('amount');

        $record->forceFill(['fine_amount' => round($totalAssessed, 2)])->save();
    }
}
