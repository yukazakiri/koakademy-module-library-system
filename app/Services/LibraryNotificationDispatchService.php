<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\DigitalEdition;
use Modules\LibrarySystem\Notifications\LibraryDigitalLicenseExpiringNotification;
use Modules\LibrarySystem\Notifications\LibraryHoldReadyNotification;
use Modules\LibrarySystem\Notifications\LibraryLoanDueSoonNotification;
use Modules\LibrarySystem\Notifications\LibraryLoanOverdueNotification;

final class LibraryNotificationDispatchService
{
    public function __construct(
        private readonly CirculationPolicyService $policyService,
        private readonly HoldReservationService $holdService,
    ) {}

    /**
     * @return array{
     *     due_soon_sent: int,
     *     overdue_sent: int,
     *     holds_expired: int,
     *     holds_reassigned: int,
     *     hold_ready_sent: int,
     *     license_expiry_sent: int
     * }
     */
    public function dispatchAll(
        ?int $dueSoonDays = null,
        int $overdueCooldownDays = 3,
        ?int $licenseExpiryDays = null,
    ): array {
        $dueSoonSent = $this->sendDueSoonReminders($dueSoonDays);
        $overdueSent = $this->sendOverdueNotices($overdueCooldownDays);
        $holdSummary = $this->processHoldNotificationsAndExpirations();
        $licenseExpirySent = $this->sendDigitalLicenseExpiryAlerts($licenseExpiryDays);

        return [
            'due_soon_sent' => $dueSoonSent,
            'overdue_sent' => $overdueSent,
            'holds_expired' => $holdSummary['expired'],
            'holds_reassigned' => $holdSummary['reassigned'],
            'hold_ready_sent' => $holdSummary['ready_notified'],
            'license_expiry_sent' => $licenseExpirySent,
        ];
    }

    public function sendDueSoonReminders(?int $daysAhead = null): int
    {
        if (! Schema::hasTable('library_borrow_records') || ! Schema::hasColumn('library_borrow_records', 'due_soon_notified_at')) {
            return 0;
        }

        $windowDays = max(1, $daysAhead ?? (int) config('librarysystem.notifications.due_soon_days', 2));
        $now = now();
        $cutoff = $now->copy()->addDays($windowDays);

        $records = BorrowRecord::query()
            ->with(['book:id,title', 'user'])
            ->where('status', 'borrowed')
            ->whereNotNull('due_date')
            ->whereBetween('due_date', [$now, $cutoff])
            ->whereNull('due_soon_notified_at')
            ->get();

        $sent = 0;
        foreach ($records as $record) {
            if (! $record->user instanceof User) {
                continue;
            }

            $record->user->notify(new LibraryLoanDueSoonNotification($record));
            $record->forceFill(['due_soon_notified_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }

    public function sendOverdueNotices(int $cooldownDays = 3): int
    {
        if (! Schema::hasTable('library_borrow_records') || ! Schema::hasColumn('library_borrow_records', 'last_overdue_notified_at')) {
            return 0;
        }

        $cooldownCutoff = now()->subDays(max(1, $cooldownDays));

        $records = BorrowRecord::query()
            ->with(['book:id,title,material_type', 'bookCopy:id,material_type', 'user'])
            ->where('status', 'borrowed')
            ->whereNotNull('due_date')
            ->where('due_date', '<', now())
            ->where(function ($query) use ($cooldownCutoff): void {
                $query->whereNull('last_overdue_notified_at')
                    ->orWhere('last_overdue_notified_at', '<=', $cooldownCutoff);
            })
            ->get();

        $sent = 0;
        foreach ($records as $record) {
            if (! $record->user instanceof User) {
                continue;
            }

            $fineCalc = $this->policyService->calculateOverdueFine($record);
            $record->user->notify(new LibraryLoanOverdueNotification(
                record: $record,
                daysOverdue: max(1, $fineCalc['days_overdue']),
                estimatedFine: $fineCalc['amount'],
            ));
            $record->forceFill(['last_overdue_notified_at' => now()])->save();
            $sent++;
        }

        return $sent;
    }

    /**
     * @return array{expired: int, reassigned: int, ready_notified: int}
     */
    public function processHoldNotificationsAndExpirations(): array
    {
        if (! Schema::hasTable('library_book_holds')) {
            return ['expired' => 0, 'reassigned' => 0, 'ready_notified' => 0];
        }

        $expiredSummary = $this->holdService->expireOverduePickupHolds();

        $readyHolds = BookHold::query()
            ->with(['book:id,title', 'bookCopy:id,accession_number', 'user'])
            ->ready()
            ->whereNull('notified_ready_at')
            ->get();

        $readyNotified = 0;
        foreach ($readyHolds as $hold) {
            if (! $hold->user instanceof User) {
                continue;
            }

            $hold->user->notify(new LibraryHoldReadyNotification($hold));
            $hold->forceFill(['notified_ready_at' => now()])->save();
            $readyNotified++;
        }

        return [
            'expired' => $expiredSummary['expired_count'],
            'reassigned' => $expiredSummary['reassigned_count'],
            'ready_notified' => $readyNotified,
        ];
    }

    public function sendDigitalLicenseExpiryAlerts(?int $daysAhead = null): int
    {
        if (! Schema::hasTable('library_book_digital_editions') || ! Schema::hasColumn('library_book_digital_editions', 'expiry_notified_at')) {
            return 0;
        }

        $windowDays = max(1, $daysAhead ?? (int) config('librarysystem.notifications.license_expiry_days', 30));
        $now = now();
        $cutoff = $now->copy()->addDays($windowDays);

        $editions = DigitalEdition::query()
            ->with(['book:id,title'])
            ->whereNotNull('rights_expires_at')
            ->whereBetween('rights_expires_at', [$now, $cutoff])
            ->whereNull('expiry_notified_at')
            ->get();

        if ($editions->isEmpty()) {
            return 0;
        }

        $recipients = User::query()
            ->whereIn('role', [
                UserRole::Librarian->value,
                UserRole::Admin->value,
                UserRole::SuperAdmin->value,
            ])
            ->get();

        if ($recipients->isEmpty()) {
            return 0;
        }

        $notifiedEditions = 0;
        foreach ($editions as $edition) {
            Notification::send($recipients, new LibraryDigitalLicenseExpiringNotification($edition));
            $edition->forceFill(['expiry_notified_at' => now()])->save();
            $notifiedEditions++;
        }

        return $notifiedEditions;
    }
}
