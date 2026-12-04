<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\LibrarySystem\Models\BorrowRecord;

final class LibraryLoanOverdueNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly BorrowRecord $record,
        public readonly int $daysOverdue,
        public readonly float $estimatedFine,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $title = $this->record->book?->title ?? 'Library Book';

        return (new MailMessage)
            ->subject(sprintf('Overdue Library Notice: "%s" (%d day(s) overdue)', $title, $this->daysOverdue))
            ->line(sprintf('Your loan for "%s" is now %d day(s) overdue.', $title, $this->daysOverdue))
            ->line(sprintf('Current estimated overdue fine: %.2f.', $this->estimatedFine))
            ->line('Please return the item promptly to avoid additional fines or a library enrollment clearance hold.')
            ->action('View My Library', url('/library/my-library'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $title = $this->record->book?->title ?? 'Library Book';

        return [
            'category' => 'library_overdue',
            'title' => 'Overdue Library Book',
            'body' => sprintf('"%s" is %d day(s) overdue (est. fine %.2f). Return at the circulation desk.', $title, $this->daysOverdue, $this->estimatedFine),
            'action_url' => '/library/my-library',
            'borrow_record_id' => $this->record->id,
            'book_id' => $this->record->book_id,
            'days_overdue' => $this->daysOverdue,
            'estimated_fine' => $this->estimatedFine,
        ];
    }
}
