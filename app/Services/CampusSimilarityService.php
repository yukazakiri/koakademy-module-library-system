<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Modules\LibrarySystem\Models\ResearchPaper;

final class CampusSimilarityService
{
    private const int SHINGLE_SIZE = 5;

    public function __construct(
        private readonly ResearchTextExtractorService $extractor,
    ) {}

    /**
     * Compare the target paper against all other papers in the campus repository.
     *
     * @return array{
     *     similarity_percent: float,
     *     matches: list<array{
     *         paper_id: int,
     *         title: string,
     *         publication_year: int|null,
     *         similarity_percent: float,
     *         matched_shingles: int,
     *         sample_excerpts: list<string>
     *     }>
     * }
     */
    public function compareAgainstCampus(ResearchPaper $paper, string $targetText): array
    {
        $targetTokens = $this->tokenize($targetText);
        if (count($targetTokens) < self::SHINGLE_SIZE) {
            return ['similarity_percent' => 0.0, 'matches' => []];
        }

        $targetShingles = $this->buildShingles($targetTokens);
        $totalTargetShingles = count($targetShingles);
        if ($totalTargetShingles === 0) {
            return ['similarity_percent' => 0.0, 'matches' => []];
        }

        $coveredShingles = [];
        $matches = [];

        $candidates = ResearchPaper::query()
            ->whereKeyNot($paper->id)
            ->when($paper->school_id !== null, fn ($q) => $q->where('school_id', $paper->school_id))
            ->get(['id', 'school_id', 'title', 'abstract', 'keywords', 'publication_year', 'document_path', 'extracted_text', 'text_fingerprint_sha256']);

        foreach ($candidates as $candidate) {
            $candidateText = is_string($candidate->extracted_text) && mb_trim($candidate->extracted_text) !== ''
                ? $candidate->extracted_text
                : $this->extractor->extractAndCache($candidate);

            if ($candidateText === '') {
                continue;
            }

            $candidateTokens = $this->tokenize($candidateText);
            if (count($candidateTokens) < self::SHINGLE_SIZE) {
                continue;
            }

            $candidateShingles = $this->buildShingles($candidateTokens);
            $overlap = array_intersect_key($targetShingles, $candidateShingles);
            $matchedCount = count($overlap);

            if ($matchedCount === 0) {
                continue;
            }

            $containment = round(($matchedCount / $totalTargetShingles) * 100, 2);
            if ($containment < 2.0 && $matchedCount < 3) {
                continue;
            }

            foreach (array_keys($overlap) as $shingleKey) {
                $coveredShingles[$shingleKey] = true;
            }

            $matches[] = [
                'paper_id' => $candidate->id,
                'title' => $candidate->title,
                'publication_year' => $candidate->publication_year,
                'similarity_percent' => min(100.0, $containment),
                'matched_shingles' => $matchedCount,
                'sample_excerpts' => $this->extractSampleExcerpts($targetTokens, $overlap),
            ];
        }

        usort($matches, fn (array $a, array $b): int => $b['similarity_percent'] <=> $a['similarity_percent']);
        $matches = array_slice($matches, 0, 10);

        $overall = $totalTargetShingles > 0
            ? min(100.0, round((count($coveredShingles) / $totalTargetShingles) * 100, 2))
            : 0.0;

        return [
            'similarity_percent' => $overall,
            'matches' => $matches,
        ];
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        $clean = mb_strtolower($text);
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean) ?? '';
        $tokens = preg_split('/\s+/u', mb_trim($clean), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens) ? array_values($tokens) : [];
    }

    /**
     * Map each 5-word shingle string => first token index in the document.
     *
     * @param  list<string>  $tokens
     * @return array<string, int>
     */
    private function buildShingles(array $tokens): array
    {
        $shingles = [];
        $max = count($tokens) - self::SHINGLE_SIZE;

        for ($i = 0; $i <= $max; $i++) {
            $gram = implode(' ', array_slice($tokens, $i, self::SHINGLE_SIZE));
            if (! isset($shingles[$gram])) {
                $shingles[$gram] = $i;
            }
        }

        return $shingles;
    }

    /**
     * Merge adjacent matching shingle indices into readable verbatim excerpts.
     *
     * @param  list<string>  $tokens
     * @param  array<string, int>  $overlap
     * @return list<string>
     */
    private function extractSampleExcerpts(array $tokens, array $overlap): array
    {
        $indices = array_values($overlap);
        sort($indices);

        $spans = [];
        foreach ($indices as $start) {
            $end = $start + self::SHINGLE_SIZE;
            if ($spans === []) {
                $spans[] = [$start, $end];

                continue;
            }

            $lastIdx = count($spans) - 1;
            if ($start <= $spans[$lastIdx][1] + 2) {
                $spans[$lastIdx][1] = max($spans[$lastIdx][1], $end);
            } else {
                $spans[] = [$start, $end];
            }
        }

        usort($spans, fn (array $a, array $b): int => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));

        $excerpts = [];
        foreach (array_slice($spans, 0, 3) as [$start, $end]) {
            $slice = array_slice($tokens, $start, min(40, $end - $start));
            if ($slice !== []) {
                $excerpts[] = '…'.implode(' ', $slice).'…';
            }
        }

        return $excerpts;
    }
}
