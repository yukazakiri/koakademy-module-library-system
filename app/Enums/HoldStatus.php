<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Enums;

enum HoldStatus: string
{
    case Queued = 'queued';
    case Ready = 'ready';
    case Fulfilled = 'fulfilled';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Waitlisted',
            self::Ready => 'Ready for Pickup',
            self::Fulfilled => 'Fulfilled',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
        };
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Ready], true);
    }
}
