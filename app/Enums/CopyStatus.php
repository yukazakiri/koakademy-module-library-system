<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Enums;

enum CopyStatus: string
{
    case Available = 'available';
    case Borrowed = 'borrowed';
    case Reserved = 'reserved';
    case Maintenance = 'maintenance';
    case Lost = 'lost';
    case Damaged = 'damaged';
    case Weeded = 'weeded';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available',
            self::Borrowed => 'Borrowed',
            self::Reserved => 'Reserved',
            self::Maintenance => 'Maintenance',
            self::Lost => 'Lost',
            self::Damaged => 'Damaged',
            self::Weeded => 'Weeded / Withdrawn',
        };
    }

    public function isAvailableForLoan(): bool
    {
        return $this === self::Available;
    }

    public function countsTowardActiveInventory(): bool
    {
        return ! in_array($this, [self::Weeded], true);
    }
}
