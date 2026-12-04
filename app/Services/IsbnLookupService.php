<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Illuminate\Support\Facades\Http;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Category;
use Throwable;

final class IsbnLookupService
{
    /**
     * Look up bibliographic metadata by ISBN-10 or ISBN-13 via Open Library with Google Books fallback.
     *
     * @return array<string, mixed>|null
     */
    public function lookup(string $rawIsbn): ?array
    {
        $isbn = preg_replace('/[^0-9Xx]/', '', mb_trim($rawIsbn)) ?? '';
        if (mb_strlen($isbn) !== 10 && mb_strlen($isbn) !== 13) {
            return null;
        }

        $isbn = mb_strtoupper($isbn);

        $metadata = $this->fromOpenLibrary($isbn) ?? $this->fromGoogleBooks($isbn);
        if ($metadata === null) {
            return null;
        }

        $primaryAuthorName = $metadata['authors'][0] ?? null;
        $matchedAuthor = is_string($primaryAuthorName) && $primaryAuthorName !== ''
            ? Author::query()->whereLike('name', $primaryAuthorName)->first()
            : null;

        $firstSubject = $metadata['subjects'][0] ?? null;
        $matchedCategory = is_string($firstSubject) && $firstSubject !== ''
            ? Category::query()->whereLike('name', "%{$firstSubject}%")->first()
            : null;

        return [
            ...$metadata,
            'matched_author_id' => $matchedAuthor?->id,
            'matched_category_id' => $matchedCategory?->id,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromOpenLibrary(string $isbn): ?array
    {
        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->get('https://openlibrary.org/api/books', [
                    'bibkeys' => 'ISBN:'.$isbn,
                    'format' => 'json',
                    'jscmd' => 'data',
                ]);

            if (! $response->successful()) {
                return null;
            }

            $payload = $response->json();
            $entry = is_array($payload) ? ($payload['ISBN:'.$isbn] ?? null) : null;
            if (! is_array($entry) || empty($entry['title'])) {
                return null;
            }

            $authors = collect($entry['authors'] ?? [])
                ->map(fn ($item): ?string => is_array($item) && is_string($item['name'] ?? null) ? mb_trim($item['name']) : null)
                ->filter()
                ->values()
                ->all();

            $publishers = collect($entry['publishers'] ?? [])
                ->map(fn ($item): ?string => is_array($item) && is_string($item['name'] ?? null) ? mb_trim($item['name']) : null)
                ->filter()
                ->values()
                ->all();

            $subjects = collect($entry['subjects'] ?? [])
                ->map(fn ($item): ?string => is_array($item) && is_string($item['name'] ?? null) ? mb_trim($item['name']) : null)
                ->filter()
                ->take(5)
                ->values()
                ->all();

            $year = $this->extractYear((string) ($entry['publish_date'] ?? ''));

            $coverUrl = is_array($entry['cover'] ?? null)
                ? ($entry['cover']['large'] ?? $entry['cover']['medium'] ?? $entry['cover']['small'] ?? null)
                : null;

            return [
                'source' => 'open_library',
                'isbn' => $isbn,
                'title' => mb_trim((string) $entry['title']),
                'authors' => $authors,
                'publisher' => $publishers[0] ?? null,
                'publication_year' => $year,
                'pages' => isset($entry['number_of_pages']) ? (int) $entry['number_of_pages'] : null,
                'description' => is_string($entry['notes'] ?? null) ? mb_trim($entry['notes']) : null,
                'subjects' => $subjects,
                'cover_image_url' => is_string($coverUrl) ? $coverUrl : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromGoogleBooks(string $isbn): ?array
    {
        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->get('https://www.googleapis.com/books/v1/volumes', [
                    'q' => 'isbn:'.$isbn,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $items = $response->json('items');
            if (! is_array($items) || ! isset($items[0]['volumeInfo']) || ! is_array($items[0]['volumeInfo'])) {
                return null;
            }

            $info = $items[0]['volumeInfo'];
            if (empty($info['title'])) {
                return null;
            }

            $authors = collect($info['authors'] ?? [])
                ->filter(fn ($name): bool => is_string($name) && mb_trim($name) !== '')
                ->map(fn (string $name): string => mb_trim($name))
                ->values()
                ->all();

            $subjects = collect($info['categories'] ?? [])
                ->filter(fn ($cat): bool => is_string($cat) && mb_trim($cat) !== '')
                ->map(fn (string $cat): string => mb_trim($cat))
                ->values()
                ->all();

            $coverUrl = is_array($info['imageLinks'] ?? null)
                ? ($info['imageLinks']['thumbnail'] ?? $info['imageLinks']['smallThumbnail'] ?? null)
                : null;

            if (is_string($coverUrl) && str_starts_with($coverUrl, 'http://')) {
                $coverUrl = 'https://'.mb_substr($coverUrl, 7);
            }

            return [
                'source' => 'google_books',
                'isbn' => $isbn,
                'title' => mb_trim((string) $info['title']),
                'authors' => $authors,
                'publisher' => is_string($info['publisher'] ?? null) ? mb_trim($info['publisher']) : null,
                'publication_year' => $this->extractYear((string) ($info['publishedDate'] ?? '')),
                'pages' => isset($info['pageCount']) ? (int) $info['pageCount'] : null,
                'description' => is_string($info['description'] ?? null) ? mb_trim($info['description']) : null,
                'subjects' => $subjects,
                'cover_image_url' => is_string($coverUrl) ? $coverUrl : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function extractYear(string $rawDate): ?int
    {
        if (preg_match('/\b(1[5-9]\d{2}|20\d{2}|2100)\b/', $rawDate, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }
}
