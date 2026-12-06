<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services\Plagiarism;

use Illuminate\Support\Facades\Http;
use Modules\LibrarySystem\Contracts\ExternalPlagiarismDriver;
use Modules\LibrarySystem\Models\ResearchPaper;
use Throwable;

final class CoreApiPlagiarismDriver implements ExternalPlagiarismDriver
{
    public function name(): string
    {
        return 'core';
    }

    public function isConfigured(): bool
    {
        $key = config('librarysystem.research_integrity.core.api_key');

        return is_string($key) && mb_trim($key) !== '';
    }

    public function scan(ResearchPaper $paper, string $text, ?string $webhookBaseUrl = null): array
    {
        if (! $this->isConfigured()) {
            return [
                'similarity_percent' => null,
                'matches' => [],
                'external_scan_id' => null,
                'async_pending' => false,
            ];
        }

        $passages = $this->selectProbePassages($text);
        if ($passages === []) {
            return [
                'similarity_percent' => 0.0,
                'matches' => [],
                'external_scan_id' => null,
                'async_pending' => false,
            ];
        }

        $apiKey = (string) config('librarysystem.research_integrity.core.api_key');
        $baseUrl = rtrim((string) config('librarysystem.research_integrity.core.base_url', 'https://api.core.ac.uk/v3'), '/');

        $matchesById = [];
        $matchedPassages = 0;

        foreach ($passages as $passage) {
            try {
                $response = Http::timeout(10)
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->get("{$baseUrl}/search/works", [
                        'q' => '"'.str_replace('"', '', $passage).'"',
                        'limit' => 3,
                    ]);

                if (! $response->successful()) {
                    continue;
                }

                $results = $response->json('results');
                if (! is_array($results) || $results === []) {
                    continue;
                }

                $passageMatched = false;
                foreach ($results as $work) {
                    if (! is_array($work) || empty($work['title'])) {
                        continue;
                    }

                    $haystack = mb_strtolower(implode(' ', array_filter([
                        is_string($work['title'] ?? null) ? $work['title'] : '',
                        is_string($work['abstract'] ?? null) ? $work['abstract'] : '',
                        is_string($work['fullText'] ?? null) ? mb_substr($work['fullText'], 0, 8000) : '',
                    ])));

                    $overlapScore = $this->phraseOverlapScore($passage, $haystack);
                    if ($overlapScore < 0.45) {
                        continue;
                    }

                    $passageMatched = true;
                    $workKey = (string) ($work['id'] ?? $work['doi'] ?? md5((string) $work['title']));
                    $authors = collect($work['authors'] ?? [])
                        ->map(fn ($a): ?string => is_array($a) ? ($a['name'] ?? null) : (is_string($a) ? $a : null))
                        ->filter()
                        ->take(4)
                        ->values()
                        ->all();

                    $candidate = [
                        'source' => 'core',
                        'title' => (string) $work['title'],
                        'authors' => $authors,
                        'year' => isset($work['yearPublished']) ? (int) $work['yearPublished'] : null,
                        'doi' => is_string($work['doi'] ?? null) ? $work['doi'] : null,
                        'url' => is_string($work['downloadUrl'] ?? null)
                            ? $work['downloadUrl']
                            : (is_string($work['links'][0]['url'] ?? null) ? $work['links'][0]['url'] : null),
                        'similarity_score' => round($overlapScore * 100, 1),
                        'matched_excerpt' => $passage,
                    ];

                    if (! isset($matchesById[$workKey]) || $candidate['similarity_score'] > $matchesById[$workKey]['similarity_score']) {
                        $matchesById[$workKey] = $candidate;
                    }
                }

                if ($passageMatched) {
                    $matchedPassages++;
                }
            } catch (Throwable) {
                continue;
            }
        }

        $matches = array_values($matchesById);
        usort($matches, fn (array $a, array $b): int => $b['similarity_score'] <=> $a['similarity_score']);

        $similarity = round(($matchedPassages / count($passages)) * 100, 2);

        return [
            'similarity_percent' => min(100.0, $similarity),
            'matches' => array_slice($matches, 0, 10),
            'external_scan_id' => null,
            'async_pending' => false,
        ];
    }

    /**
     * Pick up to 4 distinctive long sentences across the manuscript to probe CORE.
     *
     * @return list<string>
     */
    private function selectProbePassages(string $text): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+/', mb_trim($text)) ?: [];
        $candidates = [];

        foreach ($sentences as $sentence) {
            $clean = mb_trim(preg_replace('/\s+/', ' ', $sentence) ?? '');
            $words = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) >= 10 && count($words) <= 45) {
                $candidates[] = mb_substr($clean, 0, 220);
            }
        }

        if ($candidates === []) {
            $words = preg_split('/\s+/', mb_trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) >= 8) {
                return [implode(' ', array_slice($words, 0, 18))];
            }

            return [];
        }

        $total = count($candidates);
        if ($total <= 4) {
            return $candidates;
        }

        $step = max(1, (int) floor($total / 4));
        $picked = [];
        for ($i = 0; $i < $total && count($picked) < 4; $i += $step) {
            $picked[] = $candidates[$i];
        }

        return $picked;
    }

    private function phraseOverlapScore(string $passage, string $haystack): float
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($passage), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $significant = array_values(array_unique(array_filter($tokens, fn (string $t): bool => mb_strlen($t) >= 4)));
        if ($significant === []) {
            return 0.0;
        }

        $hits = 0;
        foreach ($significant as $word) {
            if (str_contains($haystack, $word)) {
                $hits++;
            }
        }

        return $hits / count($significant);
    }
}
