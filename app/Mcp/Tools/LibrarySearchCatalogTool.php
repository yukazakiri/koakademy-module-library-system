<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Services\CitationFormatterService;

#[Name('library-search-catalog-tool')]
#[Description('Search the active school\'s library book catalog by title, ISBN, author, category, format, material type, or availability, with optional formatted citations.')]
#[IsReadOnly]
final class LibrarySearchCatalogTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:150'],
            'isbn' => ['nullable', 'string', 'max:40'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'format' => ['nullable', 'string', Rule::in(['physical', 'ebook', 'hybrid'])],
            'material_type' => ['nullable', 'string', Rule::in(['general', 'reference', 'reserve', 'periodical', 'media'])],
            'available_only' => ['nullable', 'boolean'],
            'include_citations' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $limit = (int) ($validated['limit'] ?? 15);
        $includeCitations = $this->parseBoolean($validated['include_citations'] ?? false);

        $query = Book::query()
            ->where('school_id', $school->id)
            ->with(['author', 'category', 'digitalEdition']);

        if (isset($validated['isbn']) && mb_trim((string) $validated['isbn']) !== '') {
            $isbn = preg_replace('/[^0-9Xx]/', '', (string) $validated['isbn']) ?? '';
            $query->where('isbn', 'like', '%'.$isbn.'%');
        }

        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where(function (Builder $builder) use ($like): void {
                $builder->where('title', 'like', $like)
                    ->orWhere('isbn', 'like', $like)
                    ->orWhere('call_number', 'like', $like)
                    ->orWhere('publisher', 'like', $like)
                    ->orWhereHas('author', static fn (Builder $a): Builder => $a->where('name', 'like', $like));
            });
        }

        if (isset($validated['category_id'])) {
            $query->where('category_id', (int) $validated['category_id']);
        }

        if (isset($validated['format'])) {
            $query->where('format', $validated['format']);
        }

        if (isset($validated['material_type'])) {
            $query->where('material_type', $validated['material_type']);
        }

        if ($this->parseBoolean($validated['available_only'] ?? false)) {
            $query->where('available_copies', '>', 0);
        }

        $citations = $includeCitations ? app(CitationFormatterService::class) : null;

        $books = $query->orderBy('title')->limit($limit)->get()->map(static function (Book $book) use ($user, $citations): array {
            $digital = $book->digitalEdition;
            $hasAccessibleDigital = $digital !== null
                && $digital->status === 'published'
                && ($digital->visibility !== 'members_only' || $user->isMcpAdmin() || $user->isFaculty() || $user->isStudentRole());

            $row = [
                'id' => $book->id,
                'title' => $book->title,
                'isbn' => $book->isbn,
                'call_number' => $book->call_number,
                'author' => $book->author?->name,
                'category' => $book->category?->name,
                'publisher' => $book->publisher,
                'publication_year' => $book->publication_year,
                'format' => $book->format,
                'material_type' => $book->material_type,
                'location' => $book->location,
                'total_copies' => (int) $book->total_copies,
                'available_copies' => (int) $book->available_copies,
                'has_digital_edition' => $hasAccessibleDigital,
                'downloads_allowed' => $hasAccessibleDigital ? (bool) $digital->downloads_allowed : false,
            ];

            if ($citations !== null) {
                $row['citations'] = $citations->forBook($book);
            }

            return $row;
        })->values()->all();

        return Response::structured([
            'school_id' => $school->id,
            'count' => count($books),
            'books' => $books,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(150)->description('Search title, author, ISBN, call number, or publisher.'),
            'isbn' => $schema->string()->max(40)->description('Optional exact or partial ISBN filter.'),
            'category_id' => $schema->integer()->min(1)->description('Optional library category ID filter.'),
            'format' => $schema->string()->enum(['physical', 'ebook', 'hybrid'])->description('Optional format filter.'),
            'material_type' => $schema->string()->enum(['general', 'reference', 'reserve', 'periodical', 'media'])->description('Optional material type filter.'),
            'available_only' => $schema->boolean()->description('When true, only return titles with available copies > 0.'),
            'include_citations' => $schema->boolean()->description('When true, include formatted APA/MLA/Chicago citations.'),
            'limit' => $schema->integer()->min(1)->max(40)->description('Maximum books to return (1-40, default 15).'),
        ];
    }
}
