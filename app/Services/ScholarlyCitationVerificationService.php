<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Illuminate\Support\Facades\Http;
use Modules\LibrarySystem\Models\ResearchPaper;
use Throwable;

final class ScholarlyCitationVerificationService
{
    /**
     * Verify extracted DOIs and bibliographic reference strings via Crossref & OpenAlex.
     *
     * @param  list<array{raw: string, doi: string|null}>  $references
     * @return array{
     *     total: int,
     *     verified: int,
     *     unverified: int,
     *     retracted: int,
     *     items: list<array<string, mixed>>
     * }
     */
    public function verifyReferences(array $references): array
    {
        if (! $this->externalLookupEnabled()) {
            return [
                'total' => count($references),
                'verified' => 0,
                'unverified' => 0,
                'retracted' => 0,
                'items' => [],
            ];
        }

        $items = [];
        $verified = 0;
        $unverified = 0;
        $retracted = 0;

        foreach ($references as $ref) {
            $result = $ref['doi'] !== null
                ? $this->verifyByDoi($ref['doi'], $ref['raw'])
                : $this->verifyByBibliographicQuery($ref['raw']);

            $items[] = $result;

            match ($result['status']) {
                'verified' => $verified++,
                'retracted' => $retracted++,
                default => $unverified++,
            };
        }

        return [
            'total' => count($items),
            'verified' => $verified,
            'unverified' => $unverified,
            'retracted' => $retracted,
            'items' => $items,
        ];
    }

    /**
     * Discover top related academic works from OpenAlex based on the paper's title & keywords.
     *
     * @return list<array<string, mixed>>
     */
    public function findRelatedLiterature(ResearchPaper $paper, int $limit = 5): array
    {
        if (! $this->externalLookupEnabled()) {
            return [];
        }

        $query = mb_trim($paper->title);
        if ($query === '') {
            return [];
        }

        try {
            $params = [
                'search' => $query,
                'per-page' => $limit,
                'select' => 'id,doi,display_name,publication_year,cited_by_count,authorships,open_access,primary_location',
            ];

            $mailto = $this->mailto();
            if ($mailto !== null) {
                $params['mailto'] = $mailto;
            }

            $response = Http::timeout(8)
                ->withHeaders($this->politeHeaders())
                ->acceptJson()
                ->get('https://api.openalex.org/works', $params);

            if (! $response->successful()) {
                return [];
            }

            $results = $response->json('results');
            if (! is_array($results)) {
                return [];
            }

            return collect($results)
                ->filter(fn ($work): bool => is_array($work) && ! empty($work['display_name']))
                ->map(function (array $work): array {
                    $authors = collect($work['authorships'] ?? [])
                        ->map(fn ($a): ?string => is_array($a) ? ($a['author']['display_name'] ?? null) : null)
                        ->filter()
                        ->take(4)
                        ->values()
                        ->all();

                    $doi = is_string($work['doi'] ?? null) ? $work['doi'] : null;
                    $landingUrl = $work['primary_location']['landing_page_url'] ?? null;
                    $oaUrl = $work['open_access']['oa_url'] ?? null;

                    return [
                        'title' => (string) $work['display_name'],
                        'authors' => $authors,
                        'year' => isset($work['publication_year']) ? (int) $work['publication_year'] : null,
                        'doi' => $doi,
                        'url' => is_string($landingUrl) ? $landingUrl : ($doi ?: (string) ($work['id'] ?? '')),
                        'open_access_url' => is_string($oaUrl) ? $oaUrl : null,
                        'cited_by_count' => isset($work['cited_by_count']) ? (int) $work['cited_by_count'] : 0,
                        'source' => 'openalex',
                    ];
                })
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyByDoi(string $doi, string $raw): array
    {
        try {
            $response = Http::timeout(8)
                ->withHeaders($this->politeHeaders())
                ->acceptJson()
                ->get('https://api.crossref.org/works/'.rawurlencode($doi));

            if ($response->successful() && is_array($response->json('message'))) {
                $msg = $response->json('message');
                $title = is_array($msg['title'] ?? null) ? (string) ($msg['title'][0] ?? '') : '';
                $authors = $this->extractCrossrefAuthors($msg['author'] ?? []);
                $year = $this->extractCrossrefYear($msg);
                $isRetracted = $this->detectCrossrefRetraction($msg, $title);

                return [
                    'raw' => $raw,
                    'doi' => $doi,
                    'status' => $isRetracted ? 'retracted' : 'verified',
                    'matched_title' => $title !== '' ? $title : null,
                    'matched_authors' => $authors,
                    'matched_year' => $year,
                    'cited_by_count' => isset($msg['is-referenced-by-count']) ? (int) $msg['is-referenced-by-count'] : null,
                    'url' => is_string($msg['URL'] ?? null) ? $msg['URL'] : 'https://doi.org/'.$doi,
                    'provider' => 'crossref',
                ];
            }
        } catch (Throwable) {
            // Fall through to OpenAlex
        }

        // Fallback: OpenAlex DOI lookup
        try {
            $params = ['select' => 'id,doi,display_name,publication_year,cited_by_count,authorships,is_retracted'];
            if ($this->mailto() !== null) {
                $params['mailto'] = $this->mailto();
            }

            $oa = Http::timeout(8)
                ->withHeaders($this->politeHeaders())
                ->acceptJson()
                ->get('https://api.openalex.org/works/https://doi.org/'.rawurlencode($doi), $params);

            if ($oa->successful() && is_array($oa->json()) && ! empty($oa->json('display_name'))) {
                $work = $oa->json();
                $authors = collect($work['authorships'] ?? [])
                    ->map(fn ($a): ?string => is_array($a) ? ($a['author']['display_name'] ?? null) : null)
                    ->filter()
                    ->take(4)
                    ->values()
                    ->all();

                return [
                    'raw' => $raw,
                    'doi' => $doi,
                    'status' => ! empty($work['is_retracted']) ? 'retracted' : 'verified',
                    'matched_title' => (string) $work['display_name'],
                    'matched_authors' => $authors,
                    'matched_year' => isset($work['publication_year']) ? (int) $work['publication_year'] : null,
                    'cited_by_count' => isset($work['cited_by_count']) ? (int) $work['cited_by_count'] : null,
                    'url' => 'https://doi.org/'.$doi,
                    'provider' => 'openalex',
                ];
            }
        } catch (Throwable) {
            // Mark unverified below
        }

        return [
            'raw' => $raw,
            'doi' => $doi,
            'status' => 'unverified',
            'matched_title' => null,
            'matched_authors' => [],
            'matched_year' => null,
            'cited_by_count' => null,
            'url' => null,
            'provider' => 'crossref',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyByBibliographicQuery(string $rawReference): array
    {
        try {
            $response = Http::timeout(8)
                ->withHeaders($this->politeHeaders())
                ->acceptJson()
                ->get('https://api.crossref.org/works', [
                    'query.bibliographic' => mb_substr($rawReference, 0, 300),
                    'rows' => 1,
                ]);

            if ($response->successful()) {
                $items = $response->json('message.items');
                if (is_array($items) && isset($items[0]) && is_array($items[0])) {
                    $msg = $items[0];
                    $title = is_array($msg['title'] ?? null) ? (string) ($msg['title'][0] ?? '') : '';
                    if ($title !== '' && $this->titlesMatchReference($rawReference, $title)) {
                        $isRetracted = $this->detectCrossrefRetraction($msg, $title);

                        return [
                            'raw' => $rawReference,
                            'doi' => is_string($msg['DOI'] ?? null) ? $msg['DOI'] : null,
                            'status' => $isRetracted ? 'retracted' : 'verified',
                            'matched_title' => $title,
                            'matched_authors' => $this->extractCrossrefAuthors($msg['author'] ?? []),
                            'matched_year' => $this->extractCrossrefYear($msg),
                            'cited_by_count' => isset($msg['is-referenced-by-count']) ? (int) $msg['is-referenced-by-count'] : null,
                            'url' => is_string($msg['URL'] ?? null) ? $msg['URL'] : null,
                            'provider' => 'crossref',
                        ];
                    }
                }
            }
        } catch (Throwable) {
            // Unverified fallback
        }

        return [
            'raw' => $rawReference,
            'doi' => null,
            'status' => 'unverified',
            'matched_title' => null,
            'matched_authors' => [],
            'matched_year' => null,
            'cited_by_count' => null,
            'url' => null,
            'provider' => 'crossref',
        ];
    }

    private function titlesMatchReference(string $rawReference, string $candidateTitle): bool
    {
        $refWords = $this->significantWords($rawReference);
        $titleWords = $this->significantWords($candidateTitle);

        if (count($titleWords) < 2) {
            return false;
        }

        $matched = count(array_intersect($titleWords, $refWords));

        return ($matched / count($titleWords)) >= 0.6;
    }

    /**
     * @return list<string>
     */
    private function significantWords(string $text): array
    {
        $clean = mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '');
        $parts = preg_split('/\s+/u', mb_trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($parts, fn (string $w): bool => mb_strlen($w) >= 4)));
    }

    /**
     * @param  mixed  $authors
     * @return list<string>
     */
    private function extractCrossrefAuthors(mixed $authors): array
    {
        if (! is_array($authors)) {
            return [];
        }

        return collect($authors)
            ->map(function ($a): ?string {
                if (! is_array($a)) {
                    return null;
                }
                $name = mb_trim(trim((string) ($a['given'] ?? '')).' '.trim((string) ($a['family'] ?? '')));

                return $name !== '' ? $name : null;
            })
            ->filter()
            ->take(4)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $msg
     */
    private function extractCrossrefYear(array $msg): ?int
    {
        foreach (['published-print', 'published-online', 'issued', 'created'] as $field) {
            $year = $msg[$field]['date-parts'][0][0] ?? null;
            if (is_numeric($year)) {
                return (int) $year;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $msg
     */
    private function detectCrossrefRetraction(array $msg, string $title): bool
    {
        if (str_contains(mb_strtolower($title), 'retracted:') || str_contains(mb_strtolower($title), 'retraction notice')) {
            return true;
        }

        foreach ($msg['update-to'] ?? [] as $update) {
            if (is_array($update) && str_contains(mb_strtolower((string) ($update['type'] ?? '')), 'retract')) {
                return true;
            }
        }

        if (isset($msg['relation']['is-retracted-by']) && is_array($msg['relation']['is-retracted-by']) && $msg['relation']['is-retracted-by'] !== []) {
            return true;
        }

        return false;
    }

    private function externalLookupEnabled(): bool
    {
        return config('librarysystem.research_integrity.external_citation_lookup', false) === true;
    }

    private function mailto(): ?string
    {
        $email = config('librarysystem.research_integrity.mailto');

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * @return array<string, string>
     */
    private function politeHeaders(): array
    {
        $mailto = $this->mailto();
        $ua = $mailto !== null
            ? "KoAkademy-LibrarySystem/1.7 (mailto:{$mailto})"
            : 'KoAkademy-LibrarySystem/1.7';

        return ['User-Agent' => $ua];
    }
}
