<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class LibraryFine extends Model
{
    use BelongsToSchool;

    public const string StatusUnpaid = 'unpaid';

    public const string StatusPartial = 'partial';

    public const string StatusPaid = 'paid';

    public const string StatusWaived = 'waived';

    protected $table = 'library_fines';

    protected $fillable = [
        'school_id',
        'borrow_record_id',
        'user_id',
        'reason',
        'amount',
        'amount_paid',
        'status',
        'assessed_by',
        'assessed_at',
        'settled_by',
        'settled_at',
        'payment_reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'assessed_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function borrowRecord(): BelongsTo
    {
        return $this->belongsTo(BorrowRecord::class, 'borrow_record_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assessedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [self::StatusUnpaid, self::StatusPartial]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::StatusUnpaid, self::StatusPartial], true);
    }

    public function balance(): float
    {
        if (! $this->isOpen()) {
            return 0.0;
        }

        return round(max(0.0, (float) $this->amount - (float) $this->amount_paid), 2);
    }
}
