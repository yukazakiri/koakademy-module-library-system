<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\LibrarySystem\Models\DigitalEdition;

final class LibraryDigitalLicenseExpiringNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly DigitalEdition $edition,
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
        $title = $this->edition->book?->title ?? 'Digital Edition';
        $expiryText = $this->edition->rights_expires_at?->toFormattedDateString() ?? 'soon';

        return (new MailMessage)
            ->subject(sprintf('Digital License Expiring Soon: "%s"', $title))
            ->line(sprintf('The digital rights license for "%s" expires on %s.', $title, $expiryText))
            ->line('Review licensing terms or renew permission before the edition becomes inaccessible to patrons.')
            ->action('Manage Book & License', url('/administrators/library/books/'.$this->edition->book_id.'/edit'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $title = $this->edition->book?->title ?? 'Digital Edition';
        $expiryText = $this->edition->rights_expires_at?->toFormattedDateString() ?? 'soon';

        return [
            'category' => 'library_license_expiring',
            'title' => 'Digital eBook License Expiring',
            'body' => sprintf('Digital license for "%s" expires on %s.', $title, $expiryText),
            'action_url' => '/administrators/library/books/'.$this->edition->book_id.'/edit',
            'digital_edition_id' => $this->edition->id,
            'book_id' => $this->edition->book_id,
            'rights_expires_at' => $this->edition->rights_expires_at?->toIso8601String(),
        ];
    }
}
