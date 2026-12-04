<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Console;

use Illuminate\Console\Command;
use Modules\LibrarySystem\Services\LibraryNotificationDispatchService;

final class ProcessLibraryNotificationsCommand extends Command
{
    protected $signature = 'library:process-notifications
        {--due-soon-days= : Override due-soon reminder lead window in days}
        {--overdue-cooldown-days=3 : Minimum days between repeated overdue reminders}
        {--license-expiry-days= : Override digital license expiry lead window in days}';

    protected $description = 'Expire overdue pickup holds and dispatch due-soon, overdue, hold-ready, and digital license expiry notifications.';

    public function handle(LibraryNotificationDispatchService $dispatcher): int
    {
        $dueSoonOpt = $this->option('due-soon-days');
        $licenseOpt = $this->option('license-expiry-days');
        $cooldown = max(1, (int) $this->option('overdue-cooldown-days'));

        $summary = $dispatcher->dispatchAll(
            dueSoonDays: $dueSoonOpt !== null && $dueSoonOpt !== '' ? (int) $dueSoonOpt : null,
            overdueCooldownDays: $cooldown,
            licenseExpiryDays: $licenseOpt !== null && $licenseOpt !== '' ? (int) $licenseOpt : null,
        );

        $this->info(sprintf(
            'Library notifications processed: %d due-soon, %d overdue, %d hold-ready, %d holds expired (%d reassigned), %d expiring digital licenses.',
            $summary['due_soon_sent'],
            $summary['overdue_sent'],
            $summary['hold_ready_sent'],
            $summary['holds_expired'],
            $summary['holds_reassigned'],
            $summary['license_expiry_sent'],
        ));

        return self::SUCCESS;
    }
}
