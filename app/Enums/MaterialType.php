<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Enums;

enum MaterialType: string
{
    case General = 'general';
    case Reference = 'reference';
    case Reserve = 'reserve';
    case Periodical = 'periodical';
    case Media = 'media';

    public function label(): string
    {
        return match ($this) {
            self::General => 'General Circulation',
            self::Reference => 'Reference (Room-Use Only)',
            self::Reserve => 'Course Reserve',
            self::Periodical => 'Periodical / Journal',
            self::Media => 'Audio-Visual / Media',
        };
    }

    public function isLoanable(): bool
    {
        return $this !== self::Reference;
    }
}
