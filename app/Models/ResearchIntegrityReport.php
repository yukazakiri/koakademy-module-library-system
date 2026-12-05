<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ResearchIntegrityReport extends Model
{
    use BelongsToSchool;

    protected $table = 'library_research_integrity_reports';

    protected $fillable = [
        'school_id',
        'research_paper_id',
        'status',
        'provider',
        'overall_similarity_percent',
        'campus_similarity_percent',
        'external_similarity_percent',
        'word_count',
        'total_references_found',
        'verified_references_count',
        'unverified_references_count',
        'retracted_references_count',
        'campus_matches',
        'external_matches',
        'citations_report',
        'related_literature',
        'external_scan_id',
        'error_message',
        'triggered_by',
        'scanned_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'provider' => 'builtin',
        'overall_similarity_percent' => 0,
        'campus_similarity_percent' => 0,
    ];

    protected function casts(): array
    {
        return [
            'overall_similarity_percent' => 'float',
            'campus_similarity_percent' => 'float',
            'external_similarity_percent' => 'float',
            'word_count' => 'integer',
            'total_references_found' => 'integer',
            'verified_references_count' => 'integer',
            'unverified_references_count' => 'integer',
            'retracted_references_count' => 'integer',
            'campus_matches' => 'array',
            'external_matches' => 'array',
            'citations_report' => 'array',
            'related_literature' => 'array',
            'scanned_at' => 'datetime',
        ];
    }

    public function researchPaper(): BelongsTo
    {
        return $this->belongsTo(ResearchPaper::class, 'research_paper_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
