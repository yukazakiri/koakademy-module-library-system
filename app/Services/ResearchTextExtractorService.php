<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\LibrarySystem\Models\ResearchPaper;
use Smalot\PdfParser\Parser;
use Throwable;

final class ResearchTextExtractorService
{
    /**
     * Resolve or extract text from a ResearchPaper's PDF (falling back to metadata if PDF is absent/unparseable).
     */
    public function extractAndCache(ResearchPaper $paper, bool $forceReparse = false): string
    {
        if (! $forceReparse && is_string($paper->extracted_text) && mb_trim($paper->extracted_text) !== '') {
            return $paper->extracted_text;
        }

        $text = $this->extractFromDocument($paper);

        if ($text === '') {
            $fallbackParts = array_filter([
                $paper->title,
                $paper->abstract,
                $paper->keywords,
            ], fn ($v): bool => is_string($v) && mb_trim($v) !== '');
            $text = implode("\n\n", $fallbackParts);
        }

        $normalized = $this->normalizeWhitespace($text);

        if (
            $normalized !== ''
            && Schema::hasColumn('library_research_papers', 'extracted_text')
            && Schema::hasColumn('library_research_papers', 'text_fingerprint_sha256')
        ) {
            $paper->forceFill([
                'extracted_text' => mb_substr($normalized, 0, 500000),
                'text_fingerprint_sha256' => hash('sha256', mb_strtolower(preg_replace('/\s+/', ' ', $normalized) ?? $normalized)),
            ])->saveQuietly();
        }

        return $normalized;
    }

    /**
     * Extract candidate DOIs and reference entries from manuscript text.
     *
     * @return list<array{raw: string, doi: string|null}>
     */
    public function extractReferences(string $text, int $limit = 15): array
    {
        if (mb_trim($text) === '') {
            return [];
        }

        $references = [];
        $seenKeys = [];

        // 1. Always capture explicit DOIs anywhere in the manuscript or references section
        if (preg_match_all('/\b(10\.\d{4,9}\/[-._;()\/:A-Za-z0-9]+)\b/', $text, $doiMatches)) {
            foreach ($doiMatches[1] as $rawDoi) {
                $doi = rtrim($rawDoi, '.,;:)]>');
                $key = 'doi:'.mb_strtolower($doi);
                if (isset($seenKeys[$key])) {
                    continue;
                }
                $seenKeys[$key] = true;
                $references[] = [
                    'raw' => $doi,
                    'doi' => $doi,
                ];
                if (count($references) >= $limit) {
                    return $references;
                }
            }
        }

        // 2. Parse lines following a References / Bibliography / Works Cited heading
        if (preg_match('/(?:^|\n)\s*(?:references|bibliography|works\s+cited|literature\s+cited)\s*(?:\n|$)(.*)$/is', $text, $sectionMatch) === 1) {
            $section = mb_trim($sectionMatch[1]);
            $lines = preg_split('/\n+/', $section) ?: [];

            foreach ($lines as $line) {
                $clean = mb_trim(preg_replace('/^\s*(?:\[\d+\]|\d+\.)\s*/', '', $line) ?? '');
                if (mb_strlen($clean) < 25 || mb_strlen($clean) > 600) {
                    continue;
                }
                // Skip if a DOI from this line was already captured
                if (preg_match('/\b(10\.\d{4,9}\/[-._;()\/:A-Za-z0-9]+)\b/', $clean, $inlineDoi) === 1) {
                    $doi = rtrim($inlineDoi[1], '.,;:)]>');
                    if (isset($seenKeys['doi:'.mb_strtolower($doi)])) {
                        continue;
                    }
                }
                // Reference lines typically contain a 4-digit year (19xx / 20xx)
                if (preg_match('/\b(?:19|20)\d{2}\b/', $clean) !== 1) {
                    continue;
                }

                $key = 'raw:'.mb_strtolower(mb_substr($clean, 0, 120));
                if (isset($seenKeys[$key])) {
                    continue;
                }
                $seenKeys[$key] = true;

                $references[] = [
                    'raw' => $clean,
                    'doi' => null,
                ];

                if (count($references) >= $limit) {
                    break;
                }
            }
        }

        return $references;
    }

    /**
     * Count words in extracted manuscript text.
     */
    public function countWords(string $text): int
    {
        $tokens = preg_split('/\s+/u', mb_trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens) ? count($tokens) : 0;
    }

    private function extractFromDocument(ResearchPaper $paper): string
    {
        $path = $paper->document_path;
        if (! is_string($path) || $path === '') {
            return '';
        }

        $privateDisk = (string) config('librarysystem.ebooks.disk', 'library');
        $diskName = match (true) {
            Storage::disk($privateDisk)->exists($path) => $privateDisk,
            Storage::disk('public')->exists($path) => 'public',
            default => null,
        };

        if ($diskName === null) {
            return '';
        }

        try {
            $bytes = Storage::disk($diskName)->get($path);
            if (! is_string($bytes) || $bytes === '') {
                return '';
            }

            if (class_exists(Parser::class)) {
                $parser = new Parser;
                $pdf = $parser->parseContent($bytes);
                $parsed = mb_trim($pdf->getText());
                if ($parsed !== '') {
                    return $parsed;
                }
            }
        } catch (Throwable) {
            return '';
        }

        return '';
    }

    private function normalizeWhitespace(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return mb_trim($text);
    }
}
