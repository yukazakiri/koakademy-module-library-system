<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\Category;
use Modules\LibrarySystem\Services\IsbnLookupService;

#[Name('library-manage-catalog-tool')]
#[Description('Lookup ISBN metadata, inspect books/copies, list categories/authors, or create/update library books and copies within the active school (Admin/Librarian only).')]
#[IsDestructive]
#[ReadOnlyActions(['lookup_isbn', 'get_book', 'list_categories', 'list_authors'])]
final class LibraryManageCatalogTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:Book', 'Create:Book', 'Update:Book']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'get_book')));
        $isReadOnly = in_array($rawAction, ['lookup_isbn', 'get_book', 'list_categories', 'list_authors'], true);

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnly);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['lookup_isbn', 'get_book', 'list_categories', 'list_authors', 'create_book', 'update_book', 'add_copy'])],
            'isbn' => ['nullable', 'string', 'max:40'],
            'book_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'author_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'call_number' => ['nullable', 'string', 'max:100'],
            'publisher' => ['nullable', 'string', 'max:255'],
            'publication_year' => ['nullable', 'integer', 'min:1400', 'max:2100'],
            'pages' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'format' => ['nullable', 'string', Rule::in(['physical', 'ebook', 'hybrid'])],
            'material_type' => ['nullable', 'string', Rule::in(['general', 'reference', 'reserve', 'periodical', 'media'])],
            'barcode' => ['nullable', 'string', 'max:100'],
            'accession_number' => ['nullable', 'string', 'max:100'],
            'shelf_location' => ['nullable', 'string', 'max:255'],
            'condition' => ['nullable', 'string', Rule::in(['new', 'good', 'fair', 'poor', 'damaged'])],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'lookup_isbn' => $this->lookupIsbn($user, $validated),
            'get_book' => $this->getBook($user, $school->id, $validated),
            'list_categories' => $this->listCategories($user, $school->id),
            'list_authors' => $this->listAuthors($user, $school->id),
            'create_book' => $this->createBook($user, $school->id, $validated),
            'update_book' => $this->updateBook($user, $school->id, $validated),
            'add_copy' => $this->addCopy($user, $school->id, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['lookup_isbn', 'get_book', 'list_categories', 'list_authors', 'create_book', 'update_book', 'add_copy'])->required(),
            'isbn' => $schema->string()->max(40)->description('ISBN-10 or ISBN-13 for lookup_isbn or book create/update.'),
            'book_id' => $schema->integer()->min(1)->description('Book ID for get_book, update_book, or add_copy.'),
            'title' => $schema->string()->max(255)->description('Book title.'),
            'author_id' => $schema->integer()->min(1)->description('Author ID in the active school.'),
            'category_id' => $schema->integer()->min(1)->description('Category ID in the active school.'),
            'call_number' => $schema->string()->max(100)->description('Catalog call number.'),
            'publisher' => $schema->string()->max(255)->description('Publisher name.'),
            'publication_year' => $schema->integer()->min(1400)->max(2100)->description('Publication year.'),
            'pages' => $schema->integer()->min(1)->max(50000)->description('Page count.'),
            'description' => $schema->string()->max(5000)->description('Book synopsis/description.'),
            'location' => $schema->string()->max(255)->description('Shelf or section location.'),
            'format' => $schema->string()->enum(['physical', 'ebook', 'hybrid']),
            'material_type' => $schema->string()->enum(['general', 'reference', 'reserve', 'periodical', 'media']),
            'barcode' => $schema->string()->max(100)->description('Copy barcode for add_copy.'),
            'accession_number' => $schema->string()->max(100)->description('Copy accession number for add_copy.'),
            'shelf_location' => $schema->string()->max(255)->description('Copy shelf location.'),
            'condition' => $schema->string()->enum(['new', 'good', 'fair', 'poor', 'damaged']),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for create_book, update_book, or add_copy.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function lookupIsbn(\App\Models\User $user, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, ['ViewAny:Book', 'Create:Book'], 'You are not permitted to look up ISBN records.');
        $isbn = mb_trim((string) ($validated['isbn'] ?? ''));
        if ($isbn === '') {
            throw new InvalidArgumentException('An isbn parameter is required for lookup_isbn.');
        }

        $metadata = app(IsbnLookupService::class)->lookup($isbn);

        return Response::structured([
            'isbn' => $isbn,
            'found' => $metadata !== null,
            'metadata' => $metadata,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function getBook(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, ['ViewAny:Book', 'View:Book'], 'You are not permitted to view library books.');
        $book = $this->findSchoolBook($schoolId, $validated['book_id'] ?? null);
        $book->load(['author', 'category', 'copies']);

        return Response::structured([
            'book' => [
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
                'total_copies' => (int) $book->total_copies,
                'available_copies' => (int) $book->available_copies,
                'copies' => $book->copies->map(static fn (BookCopy $copy): array => [
                    'id' => $copy->id,
                    'barcode' => $copy->barcode,
                    'accession_number' => $copy->accession_number,
                    'status' => $copy->status,
                    'condition' => $copy->condition,
                    'shelf_location' => $copy->shelf_location,
                ])->values()->all(),
            ],
        ]);
    }

    private function listCategories(\App\Models\User $user, int $schoolId): ResponseFactory
    {
        $this->requireAnyPermission($user, ['ViewAny:Category', 'ViewAny:Book'], 'You are not permitted to list library categories.');

        $categories = Category::query()
            ->where('school_id', $schoolId)
            ->orderBy('name')
            ->get(['id', 'name', 'description'])
            ->map(static fn (Category $c): array => ['id' => $c->id, 'name' => $c->name, 'description' => $c->description])
            ->values()
            ->all();

        return Response::structured(['school_id' => $schoolId, 'count' => count($categories), 'categories' => $categories]);
    }

    private function listAuthors(\App\Models\User $user, int $schoolId): ResponseFactory
    {
        $this->requireAnyPermission($user, ['ViewAny:Author', 'ViewAny:Book'], 'You are not permitted to list library authors.');

        $authors = Author::query()
            ->where('school_id', $schoolId)
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'nationality'])
            ->map(static fn (Author $a): array => ['id' => $a->id, 'name' => $a->name, 'nationality' => $a->nationality])
            ->values()
            ->all();

        return Response::structured(['school_id' => $schoolId, 'count' => count($authors), 'authors' => $authors]);
    }

    /** @param array<string, mixed> $validated */
    private function createBook(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requirePermission($user, 'Create:Book', 'You are not permitted to create library books.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Creating a book requires confirm=true.');
        }

        $title = mb_trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('A title is required to create a book.');
        }

        if (isset($validated['author_id']) && ! Author::query()->where('school_id', $schoolId)->whereKey((int) $validated['author_id'])->exists()) {
            throw new AuthorizationException('Specified author_id does not belong to the active school.');
        }
        if (isset($validated['category_id']) && ! Category::query()->where('school_id', $schoolId)->whereKey((int) $validated['category_id'])->exists()) {
            throw new AuthorizationException('Specified category_id does not belong to the active school.');
        }

        $book = Book::query()->create([
            'school_id' => $schoolId,
            'title' => $title,
            'isbn' => $validated['isbn'] ?? null,
            'call_number' => $validated['call_number'] ?? null,
            'author_id' => $validated['author_id'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'publisher' => $validated['publisher'] ?? null,
            'publication_year' => $validated['publication_year'] ?? null,
            'pages' => $validated['pages'] ?? null,
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'format' => $validated['format'] ?? 'physical',
            'material_type' => $validated['material_type'] ?? 'general',
            'total_copies' => 0,
            'available_copies' => 0,
            'status' => 'available',
        ]);

        return Response::structured(['created' => true, 'book_id' => $book->id, 'title' => $book->title]);
    }

    /** @param array<string, mixed> $validated */
    private function updateBook(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requirePermission($user, 'Update:Book', 'You are not permitted to update library books.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Updating a book requires confirm=true.');
        }

        $book = $this->findSchoolBook($schoolId, $validated['book_id'] ?? null);
        $fields = ['title', 'isbn', 'call_number', 'author_id', 'category_id', 'publisher', 'publication_year', 'pages', 'description', 'location', 'format', 'material_type'];
        $changes = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $validated[$field];
            }
        }

        if ($changes === []) {
            throw new InvalidArgumentException('Provide at least one updatable book field.');
        }

        if (isset($changes['author_id']) && ! Author::query()->where('school_id', $schoolId)->whereKey((int) $changes['author_id'])->exists()) {
            throw new AuthorizationException('Specified author_id does not belong to the active school.');
        }
        if (isset($changes['category_id']) && ! Category::query()->where('school_id', $schoolId)->whereKey((int) $changes['category_id'])->exists()) {
            throw new AuthorizationException('Specified category_id does not belong to the active school.');
        }

        $book->update($changes);

        return Response::structured(['updated' => true, 'book_id' => $book->id, 'title' => $book->title]);
    }

    /** @param array<string, mixed> $validated */
    private function addCopy(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, ['Create:Book', 'Update:Book'], 'You are not permitted to add book copies.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Adding a book copy requires confirm=true.');
        }

        $book = $this->findSchoolBook($schoolId, $validated['book_id'] ?? null);

        $copy = BookCopy::query()->create([
            'school_id' => $schoolId,
            'book_id' => $book->id,
            'barcode' => $validated['barcode'] ?? null,
            'accession_number' => $validated['accession_number'] ?? null,
            'call_number' => $validated['call_number'] ?? $book->call_number,
            'shelf_location' => $validated['shelf_location'] ?? $book->location,
            'material_type' => $validated['material_type'] ?? $book->material_type ?? 'general',
            'status' => 'available',
            'condition' => $validated['condition'] ?? 'good',
        ]);

        $book->increment('total_copies');
        $book->increment('available_copies');

        return Response::structured([
            'created' => true,
            'copy_id' => $copy->id,
            'book_id' => $book->id,
            'barcode' => $copy->barcode,
            'status' => $copy->status,
        ]);
    }

    private function findSchoolBook(int $schoolId, mixed $rawId): Book
    {
        $id = is_numeric($rawId) ? (int) $rawId : 0;
        if ($id <= 0) {
            throw new InvalidArgumentException('A valid book_id is required.');
        }

        $book = Book::query()->where('school_id', $schoolId)->whereKey($id)->first();
        if (! $book instanceof Book) {
            throw new AuthorizationException("Book #{$id} was not found in the active school.");
        }

        return $book;
    }
}
