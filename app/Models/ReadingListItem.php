<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ReadingListItem extends Model
{
    protected $table = 'library_reading_list_items';

    protected $fillable = [
        'reading_list_id',
        'book_id',
        'requirement',
        'position',
        'faculty_notes',
    ];

    protected $attributes = [
        'requirement' => 'required',
        'position' => 1,
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    public function readingList(): BelongsTo
    {
        return $this->belongsTo(ReadingList::class, 'reading_list_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
