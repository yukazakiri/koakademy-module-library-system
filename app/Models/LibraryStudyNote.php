<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class LibraryStudyNote extends Model
{
    use BelongsToSchool;

    protected $table = 'library_study_notes';

    protected $fillable = [
        'school_id',
        'user_id',
        'book_id',
        'page',
        'selected_text',
        'note',
        'color',
    ];

    protected $attributes = [
        'color' => 'amber',
    ];

    protected function casts(): array
    {
        return [
            'page' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
