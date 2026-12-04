<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\LibrarySystem\Enums\HoldStatus;

final class BookHold extends Model
{
    use BelongsToSchool;

    protected $table = 'library_book_holds';

    protected $fillable = [
        'school_id',
        'book_id',
        'book_copy_id',
        'user_id',
        'status',
        'queue_position',
        'placed_at',
        'ready_at',
        'expires_at',
        'fulfilled_at',
        'cancelled_at',
        'fulfilled_borrow_record_id',
        'cancelled_by',
        'notified_ready_at',
        'notes',
    ];

    protected $attributes = [
        'status' => 'queued',
        'queue_position' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => HoldStatus::class,
            'queue_position' => 'integer',
            'placed_at' => 'datetime',
            'ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'notified_ready_at' => 'datetime',
        ];
    }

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

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function fulfilledBorrowRecord(): BelongsTo
    {
        return $this->belongsTo(BorrowRecord::class, 'fulfilled_borrow_record_id');
    }

    public function resolvedStatus(): HoldStatus
    {
        return $this->status instanceof HoldStatus ? $this->status : HoldStatus::Queued;
    }

    public function isActive(): bool
    {
        return $this->resolvedStatus()->isActive();
    }

    public function isPickupExpired(): bool
    {
        return $this->resolvedStatus() === HoldStatus::Ready
            && $this->expires_at !== null
            && $this->expires_at->isPast();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [HoldStatus::Queued->value, HoldStatus::Ready->value]);
    }

    public function scopeQueued(Builder $query): Builder
    {
        return $query->where('status', HoldStatus::Queued->value);
    }

    public function scopeReady(Builder $query): Builder
    {
        return $query->where('status', HoldStatus::Ready->value);
    }
}
