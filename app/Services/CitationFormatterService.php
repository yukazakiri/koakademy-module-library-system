<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Illuminate\Support\Str;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ResearchPaper;

final class CitationFormatterService
{
    /**
     * @return array{apa: string, mla: string, chicago: string, bibtex: string}
     */
    public function forBook(Book $book): array
    {
        $authors = $this->resolveBookAuthors($book);
        $title = mb_trim($book->title);
        $year = $book->publication_year ? (string) $book->publication_year : 'n.d.';
        $publisher = filled($book->publisher) ? mb_trim((string) $book->publisher) : null;
        $isbn = filled($book->isbn) ? mb_trim((string) $book->isbn) : null;

        $apaAuthor = $this->formatAuthorsApa($authors);
        $mlaAuthor = $this->formatAuthorsMla($authors);
        $chicagoAuthor = $this->formatAuthorsChicago($authors);

        $apa = mb_trim(sprintf(
            '%s (%s). %s.%s',
            $apaAuthor,
            $year,
            $title,
            $publisher !== null ? ' '.$publisher.'.' : ''
        ));

        $mlaParts = array_filter([
            $mlaAuthor.'.',
            $title.'.',
            $publisher !== null && $book->publication_year
                ? "{$publisher}, {$book->publication_year}."
                : ($publisher !== null ? "{$publisher}." : ($book->publication_year ? "{$book->publication_year}." : null)),
        ]);
        $mla = implode(' ', $mlaParts);

        $chicagoPub = match (true) {
            $publisher !== null && $book->publication_year !== null => "{$publisher}, {$book->publication_year}.",
            $publisher !== null => "{$publisher}.",
            $book->publication_year !== null => "{$book->publication_year}.",
            default => '',
        };
        $chicago = mb_trim(sprintf('%s. %s. %s', $chicagoAuthor, $title, $chicagoPub));

        $bibtexKey = $this->buildBibtexKey($authors[0] ?? 'library', $book->publication_year, $title);
        $bibtexLines = [
            "@book{{$bibtexKey},",
            sprintf('  author = {%s},', implode(' and ', $authors)),
            sprintf('  title = {%s},', $this->escapeBibtex($title)),
        ];
        if ($publisher !== null) {
            $bibtexLines[] = sprintf('  publisher = {%s},', $this->escapeBibtex($publisher));
        }
        if ($book->publication_year !== null) {
            $bibtexLines[] = sprintf('  year = {%d},', $book->publication_year);
        }
        if ($isbn !== null) {
            $bibtexLines[] = sprintf('  isbn = {%s},', $this->escapeBibtex($isbn));
        }
        $bibtexLines[] = '}';

        return [
            'apa' => $apa,
            'mla' => $mla,
            'chicago' => $chicago,
            'bibtex' => implode("\n", $bibtexLines),
        ];
    }

    /**
     * @return array{apa: string, mla: string, chicago: string, bibtex: string}
     */
    public function forResearchPaper(ResearchPaper $paper, ?string $institution = null): array
    {
        $authors = $this->resolveResearchAuthors($paper);
        $title = mb_trim($paper->title);
        $year = $paper->publication_year ? (string) $paper->publication_year : 'n.d.';
        $typeLabel = ucfirst(str_replace('_', ' ', (string) ($paper->type ?: 'Research paper')));
        $school = filled($institution) ? mb_trim((string) $institution) : (string) config('app.name', 'KoAkademy');

        $apaAuthor = $this->formatAuthorsApa($authors);
        $mlaAuthor = $this->formatAuthorsMla($authors);
        $chicagoAuthor = $this->formatAuthorsChicago($authors);

        $apa = mb_trim(sprintf(
            '%s (%s). %s [%s, %s].',
            $apaAuthor,
            $year,
            $title,
            $typeLabel,
            $school
        ));

        $mla = mb_trim(sprintf(
            '%s. "%s." %s, %s%s.',
            $mlaAuthor,
            $title,
            $typeLabel,
            $school,
            $paper->publication_year ? ', '.$paper->publication_year : ''
        ));

        $chicago = mb_trim(sprintf(
            '%s. "%s." %s, %s%s.',
            $chicagoAuthor,
            $title,
            $typeLabel,
            $school,
            $paper->publication_year ? ', '.$paper->publication_year : ''
        ));

        $bibtexKey = $this->buildBibtexKey($authors[0] ?? 'research', $paper->publication_year, $title);
        $bibtexLines = [
            "@misc{{$bibtexKey},",
            sprintf('  author = {%s},', implode(' and ', $authors)),
            sprintf('  title = {%s},', $this->escapeBibtex($title)),
            sprintf('  howpublished = {%s, %s},', $this->escapeBibtex($typeLabel), $this->escapeBibtex($school)),
        ];
        if ($paper->publication_year !== null) {
            $bibtexLines[] = sprintf('  year = {%d},', $paper->publication_year);
        }
        $bibtexLines[] = '}';

        return [
            'apa' => $apa,
            'mla' => $mla,
            'chicago' => $chicago,
            'bibtex' => implode("\n", $bibtexLines),
        ];
    }

    /**
     * @return list<string>
     */
    private function resolveBookAuthors(Book $book): array
    {
        $names = [];

        if ($book->relationLoaded('authors') && $book->authors->isNotEmpty()) {
            foreach ($book->authors as $author) {
                $name = mb_trim((string) $author->name);
                if ($name !== '' && ! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        if ($names === [] && filled($book->author?->name)) {
            $names[] = mb_trim((string) $book->author->name);
        }

        return $names !== [] ? $names : ['Unknown Author'];
    }

    /**
     * @return list<string>
     */
    private function resolveResearchAuthors(ResearchPaper $paper): array
    {
        $names = [];

        if ($paper->relationLoaded('students') && $paper->students->isNotEmpty()) {
            foreach ($paper->students as $student) {
                $fullName = mb_trim((string) ($student->full_name ?? trim(($student->first_name ?? '').' '.($student->last_name ?? ''))));
                if ($fullName !== '' && ! in_array($fullName, $names, true)) {
                    $names[] = $fullName;
                }
            }
        }

        if ($names === [] && filled($paper->student?->full_name)) {
            $names[] = mb_trim((string) $paper->student->full_name);
        }

        if ($names === [] && filled($paper->contributors)) {
            foreach (explode(',', (string) $paper->contributors) as $contributor) {
                $clean = mb_trim($contributor);
                if ($clean !== '' && ! in_array($clean, $names, true)) {
                    $names[] = $clean;
                }
            }
        }

        if ($names === [] && filled($paper->advisor_name)) {
            $names[] = mb_trim((string) $paper->advisor_name);
        }

        return $names !== [] ? $names : ['Unknown Author'];
    }

    /**
     * @param  list<string>  $authors
     */
    private function formatAuthorsApa(array $authors): string
    {
        $formatted = array_map(fn (string $name): string => $this->toApaName($name), $authors);
        $count = count($formatted);

        if ($count === 1) {
            return $formatted[0];
        }

        if ($count === 2) {
            return $formatted[0].', & '.$formatted[1];
        }

        $last = array_pop($formatted);

        return implode(', ', $formatted).', & '.$last;
    }

    /**
     * @param  list<string>  $authors
     */
    private function formatAuthorsMla(array $authors): string
    {
        $count = count($authors);

        if ($count === 1) {
            return $this->invertName($authors[0]);
        }

        if ($count === 2) {
            return $this->invertName($authors[0]).', and '.$authors[1];
        }

        return $this->invertName($authors[0]).', et al';
    }

    /**
     * @param  list<string>  $authors
     */
    private function formatAuthorsChicago(array $authors): string
    {
        $count = count($authors);

        if ($count === 1) {
            return $this->invertName($authors[0]);
        }

        if ($count === 2) {
            return $this->invertName($authors[0]).', and '.$authors[1];
        }

        $first = $this->invertName(array_shift($authors));
        $last = array_pop($authors);

        return $first.', '.implode(', ', $authors).', and '.$last;
    }

    private function toApaName(string $fullName): string
    {
        $parts = preg_split('/\s+/', mb_trim($fullName)) ?: [];
        if (count($parts) <= 1) {
            return $fullName;
        }

        $surname = array_pop($parts);
        $initials = array_map(
            fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)).'.',
            $parts
        );

        return $surname.', '.implode(' ', $initials);
    }

    private function invertName(string $fullName): string
    {
        $parts = preg_split('/\s+/', mb_trim($fullName)) ?: [];
        if (count($parts) <= 1) {
            return $fullName;
        }

        $surname = array_pop($parts);

        return $surname.', '.implode(' ', $parts);
    }

    private function buildBibtexKey(string $firstAuthor, ?int $year, string $title): string
    {
        $parts = preg_split('/\s+/', mb_trim($firstAuthor)) ?: ['library'];
        $surname = Str::slug((string) end($parts), '');
        $firstWord = Str::slug(Str::before($title, ' '), '');

        return ($surname !== '' ? $surname : 'item')
            .($year ?? 'nd')
            .($firstWord !== '' ? $firstWord : 'work');
    }

    private function escapeBibtex(string $value): string
    {
        return str_replace(['{', '}'], ['\{', '\}'], $value);
    }
}
