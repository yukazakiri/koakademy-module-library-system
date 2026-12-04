<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\Category;

final class CatalogImportExportService
{
    public function buildCsvContent(): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        fputcsv($handle, [
            'title',
            'isbn',
            'call_number',
            'accession_number',
            'author',
            'category',
            'publisher',
            'publication_year',
            'pages',
            'format',
            'material_type',
            'total_copies',
            'available_copies',
            'location',
            'status',
            'description',
        ]);

        Book::query()
            ->with(['author:id,name', 'category:id,name'])
            ->orderBy('title')
            ->chunk(200, function ($books) use ($handle): void {
                foreach ($books as $book) {
                    fputcsv($handle, [
                        $this->safeCsvCell($book->title),
                        $this->safeCsvCell($book->isbn),
                        $this->safeCsvCell($book->call_number),
                        $this->safeCsvCell($book->accession_number),
                        $this->safeCsvCell($book->author?->name),
                        $this->safeCsvCell($book->category?->name),
                        $this->safeCsvCell($book->publisher),
                        $book->publication_year ?? '',
                        $book->pages ?? '',
                        $book->resolvedFormat()->value,
                        $book->resolvedMaterialType()->value,
                        (int) $book->total_copies,
                        (int) $book->available_copies,
                        $this->safeCsvCell($book->location),
                        $book->status,
                        $this->safeCsvCell($book->description),
                    ]);
                }
            });

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }

    /**
     * Generate valid ISO 2709 MARC21 binary records for all catalog books.
     */
    public function buildMarc21Content(): string
    {
        $output = '';

        Book::query()
            ->with(['author:id,name', 'category:id,name'])
            ->orderBy('id')
            ->chunk(200, function ($books) use (&$output): void {
                foreach ($books as $book) {
                    $output .= $this->encodeMarc21Record($book);
                }
            });

        return $output;
    }

    /**
     * @return array{created: int, skipped: int, copies_created: int, errors: list<string>}
     */
    public function importCsv(UploadedFile $file, ?int $schoolId = null, bool $generateCopies = true): array
    {
        $created = 0;
        $skipped = 0;
        $copiesCreated = 0;
        $errors = [];

        $path = $file->getRealPath();
        if (! is_string($path) || ! is_readable($path)) {
            return ['created' => 0, 'skipped' => 0, 'copies_created' => 0, 'errors' => ['Uploaded CSV file is unreadable.']];
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            return ['created' => 0, 'skipped' => 0, 'copies_created' => 0, 'errors' => ['Unable to open CSV stream.']];
        }

        $rawHeaders = fgetcsv($handle);
        if (! is_array($rawHeaders) || $rawHeaders === []) {
            fclose($handle);

            return ['created' => 0, 'skipped' => 0, 'copies_created' => 0, 'errors' => ['CSV file has no header row.']];
        }

        $headers = array_map(
            fn ($h): string => Str::snake(mb_trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h) ?? '')),
            $rawHeaders,
        );

        $rowNum = 1;
        while (($values = fgetcsv($handle)) !== false) {
            $rowNum++;
            if ($values === [null] || count(array_filter($values, fn ($v): bool => mb_trim((string) $v) !== '')) === 0) {
                continue;
            }

            $row = [];
            foreach ($headers as $idx => $key) {
                if ($key !== '') {
                    $row[$key] = isset($values[$idx]) ? mb_trim((string) $values[$idx]) : '';
                }
            }

            $title = $row['title'] ?? '';
            if ($title === '') {
                $errors[] = "Row {$rowNum}: Missing required title.";
                $skipped++;

                continue;
            }

            $isbn = ($row['isbn'] ?? '') !== '' ? $row['isbn'] : null;
            if ($isbn !== null && Book::query()->where('isbn', $isbn)->where('title', $title)->exists()) {
                $skipped++;

                continue;
            }

            DB::transaction(function () use ($row, $title, $isbn, $schoolId, $generateCopies, &$created, &$copiesCreated): void {
                $authorId = null;
                if (($row['author'] ?? '') !== '') {
                    $author = Author::query()->firstOrCreate(
                        ['name' => $row['author']],
                        ['school_id' => $schoolId],
                    );
                    $authorId = $author->id;
                }

                $categoryId = null;
                if (($row['category'] ?? '') !== '') {
                    $category = Category::query()->firstOrCreate(
                        ['name' => $row['category']],
                        ['school_id' => $schoolId],
                    );
                    $categoryId = $category->id;
                }

                $format = BookFormat::tryFrom((string) ($row['format'] ?? '')) ?? BookFormat::Physical;
                $materialType = MaterialType::tryFrom((string) ($row['material_type'] ?? '')) ?? MaterialType::General;
                $totalCopies = $format === BookFormat::Ebook ? 0 : max(1, (int) ($row['total_copies'] ?? 1));
                $year = isset($row['publication_year']) && ctype_digit($row['publication_year']) ? (int) $row['publication_year'] : null;
                $pages = isset($row['pages']) && ctype_digit($row['pages']) ? (int) $row['pages'] : null;

                $book = Book::query()->create([
                    'school_id' => $schoolId,
                    'title' => $title,
                    'isbn' => $isbn,
                    'call_number' => ($row['call_number'] ?? '') !== '' ? $row['call_number'] : null,
                    'accession_number' => ($row['accession_number'] ?? '') !== '' ? $row['accession_number'] : null,
                    'author_id' => $authorId,
                    'category_id' => $categoryId,
                    'publisher' => ($row['publisher'] ?? '') !== '' ? $row['publisher'] : null,
                    'publication_year' => $year,
                    'pages' => $pages,
                    'format' => $format,
                    'material_type' => $materialType,
                    'total_copies' => $totalCopies,
                    'available_copies' => $totalCopies,
                    'location' => ($row['location'] ?? '') !== '' ? $row['location'] : null,
                    'status' => 'available',
                    'description' => ($row['description'] ?? '') !== '' ? $row['description'] : null,
                ]);

                if ($authorId !== null && Schema::hasTable('library_author_book')) {
                    $book->authors()->syncWithoutDetaching([$authorId => ['role' => 'primary', 'position' => 1]]);
                }

                if ($generateCopies && $totalCopies > 0 && Schema::hasTable('library_book_copies')) {
                    $prefix = $book->accession_number ?: sprintf('BK-%d', $book->id);
                    for ($i = 1; $i <= $totalCopies; $i++) {
                        $acc = sprintf('%s-C%02d', $prefix, $i);
                        $book->copies()->create([
                            'school_id' => $schoolId,
                            'accession_number' => $acc,
                            'barcode' => sprintf('LIB-%d-%03d', $book->id, $i),
                            'call_number' => $book->call_number,
                            'shelf_location' => $book->location,
                            'material_type' => $materialType,
                            'status' => CopyStatus::Available,
                            'condition' => CopyCondition::Good,
                        ]);
                        $copiesCreated++;
                    }
                    $book->syncInventoryCountsFromCopies();
                }

                $created++;
            });
        }

        fclose($handle);

        return [
            'created' => $created,
            'skipped' => $skipped,
            'copies_created' => $copiesCreated,
            'errors' => $errors,
        ];
    }

    private function encodeMarc21Record(Book $book): string
    {
        $sf = "\x1F";
        $ft = "\x1E";
        $rt = "\x1D";

        $fields = [
            ['001', 'KOA-LIB-'.$book->id],
        ];

        if (filled($book->isbn)) {
            $fields[] = ['020', '  '.$sf.'a'.mb_trim((string) $book->isbn)];
        }
        if (filled($book->call_number)) {
            $fields[] = ['050', ' 4'.$sf.'a'.mb_trim((string) $book->call_number)];
        }
        if (filled($book->author?->name)) {
            $fields[] = ['100', '1 '.$sf.'a'.mb_trim((string) $book->author->name)];
        }

        $fields[] = ['245', '10'.$sf.'a'.mb_trim((string) $book->title)];

        if (filled($book->publisher) || $book->publication_year) {
            $pub = ' 1';
            if (filled($book->publisher)) {
                $pub .= $sf.'b'.mb_trim((string) $book->publisher);
            }
            if ($book->publication_year) {
                $pub .= $sf.'c'.(string) $book->publication_year;
            }
            $fields[] = ['264', $pub];
        }

        if ($book->pages) {
            $fields[] = ['300', '  '.$sf.'a'.$book->pages.' pages'];
        }
        if (filled($book->description)) {
            $fields[] = ['520', '  '.$sf.'a'.Str::limit(strip_tags((string) $book->description), 400, '')];
        }
        if (filled($book->category?->name)) {
            $fields[] = ['650', ' 0'.$sf.'a'.mb_trim((string) $book->category->name)];
        }
        if (filled($book->location)) {
            $fields[] = ['852', '  '.$sf.'b'.mb_trim((string) $book->location)];
        }

        $directory = '';
        $dataSection = '';
        $offset = 0;

        foreach ($fields as [$tag, $content]) {
            $encoded = $content.$ft;
            $len = strlen($encoded);
            $directory .= sprintf('%03s%04d%05d', $tag, $len, $offset);
            $dataSection .= $encoded;
            $offset += $len;
        }

        $directory .= $ft;
        $baseAddress = 24 + strlen($directory);
        $recordLength = $baseAddress + strlen($dataSection) + 1;

        $leader = sprintf('%05dnam a22%05d4500', $recordLength, $baseAddress);

        return $leader.$directory.$dataSection.$rt;
    }

    private function safeCsvCell(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = str_replace(["\r\n", "\r", "\n"], ' ', $value);
        if ($clean !== '' && in_array($clean[0], ['=', '+', '-', '@'], true)) {
            return "'".$clean;
        }

        return $clean;
    }
}
