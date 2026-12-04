<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\LibrarySystem\Models\BookHold;

final class LibraryHoldReadyNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly BookHold $hold,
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
        $title = $this->hold->book?->title ?? 'Reserved Book';
        $expiresText = $this->hold->expires_at?->toFormattedDateString() ?? 'the pickup deadline';
        $copyRef = $this->hold->bookCopy?->accession_number ? ' (Copy '.$this->hold->bookCopy->accession_number.')' : '';

        return (new MailMessage)
            ->subject(sprintf('Ready for Pickup: "%s"', $title))
            ->line(sprintf('Your reserved copy of "%s"%s is ready at the library circulation desk.', $title, $copyRef))
            ->line(sprintf('Please claim your hold before %s; unclaimed holds expire automatically.', $expiresText))
            ->action('View Hold Details', url('/library/my-library'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $title = $this->hold->book?->title ?? 'Reserved Book';
        $expiresText = $this->hold->expires_at?->toFormattedDateString() ?? 'the pickup deadline';

        return [
            'category' => 'library_hold_ready',
            'title' => 'Reserved Book Ready for Pickup',
            'body' => sprintf('"%s" is ready at the circulation desk. Claim by %s.', $title, $expiresText),
            'action_url' => '/library/my-library',
            'hold_id' => $this->hold->id,
            'book_id' => $this->hold->book_id,
            'accession_number' => $this->hold->bookCopy?->accession_number,
            'expires_at' => $this->hold->expires_at?->toIso8601String(),
        ];
    }
}
