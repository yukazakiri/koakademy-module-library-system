<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\LibrarySystem\Database\Factories\BorrowRecordFactory;

final class BorrowRecord extends Model
{
    use BelongsToSchool;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'library_borrow_records';

    protected $fillable = [
        'school_id',
        'book_id',
        'book_copy_id',
        'user_id',
        'borrowed_at',
        'due_date',
        'returned_at',
        'status',
        'renewals_count',
        'fine_amount',
        'notes',
        'checked_out_by',
        'returned_by',
        'due_soon_notified_at',
        'last_overdue_notified_at',
    ];

    protected $casts = [
        'borrowed_at' => 'datetime',
        'due_date' => 'datetime',
        'returned_at' => 'datetime',
        'due_soon_notified_at' => 'datetime',
        'last_overdue_notified_at' => 'datetime',
        'renewals_count' => 'integer',
        'fine_amount' => 'decimal:2',
    ];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function bookCopy(): BelongsTo
    {
        return $this->belongsTo(BookCopy::class, 'book_copy_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkedOutBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_out_by');
    }

    public function returnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function fines(): HasMany
    {
        return $this->hasMany(LibraryFine::class, 'borrow_record_id');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'borrowed' && $this->due_date < now();
    }

    public function getDaysOverdueAttribute(): int
    {
        if (! $this->isOverdue()) {
            return 0;
        }

        return max(0, (int) floor($this->due_date->diffInDays(now())));
    }

    public function getStatusBadgeColorAttribute(): string
    {
        return match ($this->status) {
            'borrowed' => $this->isOverdue() ? 'danger' : 'warning',
            'returned' => 'success',
            'lost' => 'danger',
            default => 'gray',
        };
    }

    // protected static function newFactory()
    // {
    //     return BorrowRecordFactory::new();
    // }
}
