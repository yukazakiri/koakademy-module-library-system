<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;

final class BookCopy extends Model
{
    use BelongsToSchool;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'library_book_copies';

    protected $fillable = [
        'school_id',
        'book_id',
        'accession_number',
        'barcode',
        'call_number',
        'shelf_location',
        'material_type',
        'status',
        'condition',
        'acquisition_source',
        'acquisition_date',
        'replacement_cost',
        'notes',
    ];

    protected $attributes = [
        'material_type' => 'general',
        'status' => 'available',
        'condition' => 'good',
    ];

    protected function casts(): array
    {
        return [
            'material_type' => MaterialType::class,
            'status' => CopyStatus::class,
            'condition' => CopyCondition::class,
            'acquisition_date' => 'date',
            'replacement_cost' => 'decimal:2',
        ];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function borrowRecords(): HasMany
    {
        return $this->hasMany(BorrowRecord::class, 'book_copy_id');
    }

    public function activeBorrowRecord(): HasOne
    {
        return $this->hasOne(BorrowRecord::class, 'book_copy_id')
            ->where('status', 'borrowed')
            ->latestOfMany('borrowed_at');
    }

    public function resolvedStatus(): CopyStatus
    {
        return $this->status instanceof CopyStatus ? $this->status : CopyStatus::Available;
    }

    public function resolvedCondition(): CopyCondition
    {
        return $this->condition instanceof CopyCondition ? $this->condition : CopyCondition::Good;
    }

    public function resolvedMaterialType(): MaterialType
    {
        return $this->material_type instanceof MaterialType ? $this->material_type : MaterialType::General;
    }

    public function isAvailableForLoan(): bool
    {
        return $this->resolvedStatus()->isAvailableForLoan()
            && $this->resolvedMaterialType()->isLoanable();
    }
}
