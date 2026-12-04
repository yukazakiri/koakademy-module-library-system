<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\LibrarySystem\Database\Factories\BookFactory;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;

final class Book extends Model
{
    use BelongsToSchool;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'library_books';

    protected $fillable = [
        'school_id',
        'title',
        'isbn',
        'call_number',
        'accession_number',
        'author_id',
        'category_id',
        'publisher',
        'publication_year',
        'pages',
        'description',
        'cover_image',
        'cover_image_path',
        'total_copies',
        'available_copies',
        'location',
        'status',
        'format',
        'material_type',
    ];

    protected $attributes = [
        'format' => 'physical',
        'material_type' => 'general',
    ];

    protected $casts = [
        'publication_year' => 'integer',
        'pages' => 'integer',
        'total_copies' => 'integer',
        'available_copies' => 'integer',
        'format' => BookFormat::class,
        'material_type' => MaterialType::class,
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class, 'library_author_book')
            ->withPivot(['role', 'position'])
            ->withTimestamps()
            ->orderBy('library_author_book.position');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function copies(): HasMany
    {
        return $this->hasMany(BookCopy::class);
    }

    public function borrowRecords(): HasMany
    {
        return $this->hasMany(BorrowRecord::class);
    }

    public function holds(): HasMany
    {
        return $this->hasMany(BookHold::class);
    }

    public function digitalEdition(): HasOne
    {
        return $this->hasOne(DigitalEdition::class);
    }

    public function userStates(): HasMany
    {
        return $this->hasMany(UserBookState::class);
    }

    public function bookmarks(): HasMany
    {
        return $this->hasMany(LibraryBookmark::class);
    }

    public function studyNotes(): HasMany
    {
        return $this->hasMany(LibraryStudyNote::class);
    }

    public function resolvedFormat(): BookFormat
    {
        return $this->format instanceof BookFormat ? $this->format : BookFormat::Physical;
    }

    public function resolvedMaterialType(): MaterialType
    {
        return $this->material_type instanceof MaterialType ? $this->material_type : MaterialType::General;
    }

    public function isLoanable(): bool
    {
        return $this->hasPhysicalInventory() && $this->resolvedMaterialType()->isLoanable();
    }

    public function syncInventoryCountsFromCopies(): void
    {
        $activeCopies = $this->copies()
            ->where('status', '!=', CopyStatus::Weeded->value)
            ->get(['status']);

        if ($activeCopies->isEmpty()) {
            return;
        }

        $total = $activeCopies->count();
        $available = $activeCopies
            ->filter(fn (BookCopy $copy): bool => $copy->resolvedStatus() === CopyStatus::Available)
            ->count();

        $this->total_copies = $total;
        $this->available_copies = $available;

        if ($this->status !== 'maintenance') {
            $this->status = $available > 0 ? 'available' : 'borrowed';
        }

        $this->save();
    }

    public function isEbookOnly(): bool
    {
        return $this->resolvedFormat() === BookFormat::Ebook;
    }

    public function hasPhysicalInventory(): bool
    {
        return $this->resolvedFormat()->hasPhysicalInventory();
    }

    public function isAvailable(): bool
    {
        return $this->hasPhysicalInventory() && $this->available_copies > 0 && $this->status === 'available';
    }

    public function getStatusBadgeColorAttribute(): string
    {
        return match ($this->status) {
            'available' => 'success',
            'borrowed' => 'warning',
            'maintenance' => 'danger',
            default => 'gray',
        };
    }

    protected static function newFactory(): BookFactory
    {
        return BookFactory::new();
    }
}
