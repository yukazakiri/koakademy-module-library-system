<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Course;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\LibrarySystem\Database\Factories\ResearchPaperFactory;
use Spatie\Tags\HasTags;

final class ResearchPaper extends Model
{
    use BelongsToSchool;
    use HasFactory;
    use HasTags;
    use SoftDeletes;

    protected $table = 'library_research_papers';

    protected $fillable = [
        'school_id',
        'title',
        'type',
        'student_id',
        'submitted_by_user_id',
        'course_id',
        'advisor_name',
        'contributors',
        'abstract',
        'keywords',
        'publication_year',
        'document_url',
        'document_path',
        'cover_image_path',
        'status',
        'review_status',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'is_public',
        'notes',
        'extracted_text',
        'text_fingerprint_sha256',
    ];

    protected $attributes = [
        'review_status' => 'approved',
    ];

    protected $casts = [
        'publication_year' => 'integer',
        'is_public' => 'boolean',
        'reviewed_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'library_research_paper_student')
            ->withTimestamps();
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function integrityReports(): HasMany
    {
        return $this->hasMany(ResearchIntegrityReport::class, 'research_paper_id');
    }

    public function latestIntegrityReport(): HasOne
    {
        return $this->hasOne(ResearchIntegrityReport::class, 'research_paper_id')->latestOfMany();
    }

    public function isPublishedInRepository(): bool
    {
        return (bool) $this->is_public
            && ($this->review_status ?? 'approved') === 'approved'
            && $this->status !== 'draft';
    }

    public function scopePublishedForRepository(Builder $query): Builder
    {
        return $query
            ->where('is_public', true)
            ->where('status', '!=', 'draft')
            ->where(function (Builder $nested): void {
                $nested->where('review_status', 'approved')->orWhereNull('review_status');
            });
    }

    protected static function newFactory(): ResearchPaperFactory
    {
        return ResearchPaperFactory::new();
    }
}
