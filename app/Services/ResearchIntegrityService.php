<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use App\Models\User;
use Modules\LibrarySystem\Contracts\ExternalPlagiarismDriver;
use Modules\LibrarySystem\Models\ResearchIntegrityReport;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\Plagiarism\CopyleaksPlagiarismDriver;
use Modules\LibrarySystem\Services\Plagiarism\CoreApiPlagiarismDriver;
use Modules\LibrarySystem\Services\Plagiarism\NullPlagiarismDriver;
use Throwable;

final class ResearchIntegrityService
{
    public function __construct(
        private readonly ResearchTextExtractorService $extractor,
        private readonly CampusSimilarityService $campusSimilarity,
        private readonly ScholarlyCitationVerificationService $citations,
        private readonly NullPlagiarismDriver $nullDriver,
        private readonly CoreApiPlagiarismDriver $coreDriver,
        private readonly CopyleaksPlagiarismDriver $copyleaksDriver,
    ) {}

    public function resolveDriver(): ExternalPlagiarismDriver
    {
        $configured = mb_strtolower((string) config('librarysystem.research_integrity.external_driver', 'none'));

        return match ($configured) {
            'core' => $this->coreDriver->isConfigured() ? $this->coreDriver : $this->nullDriver,
            'copyleaks' => $this->copyleaksDriver->isConfigured() ? $this->copyleaksDriver : $this->nullDriver,
            default => $this->nullDriver,
        };
    }

    public function analyze(ResearchPaper $paper, ?User $actor = null, bool $forceReparse = false): ResearchIntegrityReport
    {
        $driver = $this->resolveDriver();

        $report = ResearchIntegrityReport::query()->create([
            'school_id' => $paper->school_id,
            'research_paper_id' => $paper->id,
            'status' => 'pending',
            'provider' => $driver->name(),
            'triggered_by' => $actor?->id,
        ]);

        try {
            $text = $this->extractor->extractAndCache($paper, $forceReparse);
            $wordCount = $this->extractor->countWords($text);

            // 1. Always-on Campus Repository Similarity Check
            $campusResult = $this->campusSimilarity->compareAgainstCampus($paper, $text);

            // 2. Always-on Crossref & OpenAlex Reference Verification + Related Literature
            $maxRefs = max(1, (int) config('librarysystem.research_integrity.max_references_to_verify', 15));
            $extractedRefs = $this->extractor->extractReferences($text, $maxRefs);
            $citationsResult = $this->citations->verifyReferences($extractedRefs);
            $relatedLiterature = $this->citations->findRelatedLiterature($paper, 5);

            // 3. Optional External Plagiarism Driver (CORE or Copyleaks)
            $externalResult = $driver->scan($paper, $text);
            $externalPercent = $externalResult['similarity_percent'];

            $overallPercent = max(
                $campusResult['similarity_percent'],
                $externalPercent ?? 0.0,
            );

            $report->forceFill([
                'status' => $externalResult['async_pending'] ? 'pending' : 'completed',
                'provider' => $driver->name(),
                'overall_similarity_percent' => round($overallPercent, 2),
                'campus_similarity_percent' => round($campusResult['similarity_percent'], 2),
                'external_similarity_percent' => $externalPercent !== null ? round($externalPercent, 2) : null,
                'word_count' => $wordCount,
                'total_references_found' => $citationsResult['total'],
                'verified_references_count' => $citationsResult['verified'],
                'unverified_references_count' => $citationsResult['unverified'],
                'retracted_references_count' => $citationsResult['retracted'],
                'campus_matches' => $campusResult['matches'],
                'external_matches' => $externalResult['matches'],
                'citations_report' => $citationsResult['items'],
                'related_literature' => $relatedLiterature,
                'external_scan_id' => $externalResult['external_scan_id'],
                'scanned_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            $report->forceFill([
                'status' => 'failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'scanned_at' => now(),
            ])->save();
        }

        return $report->fresh();
    }

    /**
     * Ingest an asynchronous Copyleaks completion webhook payload into an existing report.
     *
     * @param  array<string, mixed>  $payload
     */
    public function applyCopyleaksWebhook(string $scanId, string $status, array $payload): ?ResearchIntegrityReport
    {
        $report = ResearchIntegrityReport::query()
            ->withoutGlobalScopes()
            ->where('external_scan_id', $scanId)
            ->latest('id')
            ->first();

        if (! $report instanceof ResearchIntegrityReport) {
            return null;
        }

        if (mb_strtolower($status) === 'error') {
            $report->forceFill([
                'status' => 'failed',
                'error_message' => (string) ($payload['error']['message'] ?? 'Copyleaks scan reported an error.'),
                'scanned_at' => now(),
            ])->save();

            return ResearchIntegrityReport::query()->withoutGlobalScopes()->find($report->id);
        }

        $aggregatedScore = (float) ($payload['results']['score']['aggregatedScore'] ?? 0.0);
        $internetMatches = collect($payload['results']['internet'] ?? [])
            ->filter(fn ($m): bool => is_array($m))
            ->take(10)
            ->map(fn (array $m): array => [
                'source' => 'copyleaks',
                'title' => (string) ($m['title'] ?? 'Matched Web Source'),
                'url' => is_string($m['url'] ?? null) ? $m['url'] : null,
                'similarity_score' => isset($m['matchedWords']) ? (float) $m['matchedWords'] : $aggregatedScore,
                'matched_excerpt' => is_string($m['introduction'] ?? null) ? $m['introduction'] : null,
            ])
            ->values()
            ->all();

        $overall = max((float) $report->campus_similarity_percent, round($aggregatedScore, 2));

        $report->forceFill([
            'status' => 'completed',
            'external_similarity_percent' => round($aggregatedScore, 2),
            'overall_similarity_percent' => $overall,
            'external_matches' => $internetMatches,
            'scanned_at' => now(),
        ])->save();

        return ResearchIntegrityReport::query()->withoutGlobalScopes()->find($report->id);
    }

    /**
     * @return array{configured_driver: string, active_driver: string, external_configured: bool}
     */
    public function driverInfo(): array
    {
        $configured = mb_strtolower((string) config('librarysystem.research_integrity.external_driver', 'none'));
        $active = $this->resolveDriver();

        return [
            'configured_driver' => $configured,
            'active_driver' => $active->name(),
            'external_configured' => $active->name() !== 'builtin',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function summaryForList(?ResearchIntegrityReport $report): ?array
    {
        if (! $report instanceof ResearchIntegrityReport) {
            return null;
        }

        return [
            'id' => $report->id,
            'status' => $report->status,
            'provider' => $report->provider,
            'overall_similarity_percent' => (float) $report->overall_similarity_percent,
            'campus_similarity_percent' => (float) $report->campus_similarity_percent,
            'external_similarity_percent' => $report->external_similarity_percent !== null ? (float) $report->external_similarity_percent : null,
            'total_references_found' => $report->total_references_found,
            'verified_references_count' => $report->verified_references_count,
            'unverified_references_count' => $report->unverified_references_count,
            'retracted_references_count' => $report->retracted_references_count,
            'scanned_at' => format_timestamp($report->scanned_at),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function serializeReport(?ResearchIntegrityReport $report): ?array
    {
        if (! $report instanceof ResearchIntegrityReport) {
            return null;
        }

        return [
            'id' => $report->id,
            'status' => $report->status,
            'provider' => $report->provider,
            'overall_similarity_percent' => (float) $report->overall_similarity_percent,
            'campus_similarity_percent' => (float) $report->campus_similarity_percent,
            'external_similarity_percent' => $report->external_similarity_percent !== null ? (float) $report->external_similarity_percent : null,
            'word_count' => $report->word_count,
            'total_references_found' => $report->total_references_found,
            'verified_references_count' => $report->verified_references_count,
            'unverified_references_count' => $report->unverified_references_count,
            'retracted_references_count' => $report->retracted_references_count,
            'campus_matches' => $report->campus_matches ?? [],
            'external_matches' => $report->external_matches ?? [],
            'citations_report' => $report->citations_report ?? [],
            'related_literature' => $report->related_literature ?? [],
            'external_scan_id' => $report->external_scan_id,
            'error_message' => $report->error_message,
            'scanned_at' => format_timestamp($report->scanned_at),
        ];
    }
}
