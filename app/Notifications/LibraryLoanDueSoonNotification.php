<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\LibrarySystem\Models\BorrowRecord;

final class LibraryLoanDueSoonNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly BorrowRecord $record,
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
        $dueText = $this->record->due_date?->toFormattedDateString() ?? 'soon';

        return (new MailMessage)
            ->subject(sprintf('Library Reminder: "%s" is due on %s', $title, $dueText))
            ->line(sprintf('Your borrowed copy of "%s" is due on %s.', $title, $dueText))
            ->line('Return it to the circulation desk on time or renew it online in My Library if eligible.')
            ->action('Open My Library', url('/library/my-library'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $title = $this->record->book?->title ?? 'Library Book';
        $dueText = $this->record->due_date?->toFormattedDateString() ?? 'soon';

        return [
            'category' => 'library_due_soon',
            'title' => 'Book Due Soon',
            'body' => sprintf('"%s" is due on %s. Renew online or return at the circulation desk.', $title, $dueText),
            'action_url' => '/library/my-library',
            'borrow_record_id' => $this->record->id,
            'book_id' => $this->record->book_id,
            'due_date' => $this->record->due_date?->toIso8601String(),
        ];
    }
}
