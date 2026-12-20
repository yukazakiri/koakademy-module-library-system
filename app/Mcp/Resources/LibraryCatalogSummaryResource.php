<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\Category;

#[Name('library-catalog-summary')]
#[Uri('module://library-system/catalog-summary')]
#[MimeType('application/json')]
#[Description('School-scoped summary of library categories, book availability, and (for admins/librarians) active circulation counts.')]
final class LibraryCatalogSummaryResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $payload = [
            'school_id' => $school->id,
            'school_name' => $school->name,
            'total_titles' => Book::query()->where('school_id', $school->id)->count(),
            'available_titles' => Book::query()->where('school_id', $school->id)->where('available_copies', '>', 0)->count(),
            'categories' => Category::query()
                ->where('school_id', $school->id)
                ->withCount('books')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Category $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'books_count' => (int) $c->books_count,
                ])
                ->values()
                ->all(),
        ];

        if ($user->isMcpAdmin()) {
            $payload['circulation'] = [
                'active_loans' => BorrowRecord::query()->where('school_id', $school->id)->whereNull('returned_at')->count(),
                'overdue_loans' => BorrowRecord::query()->where('school_id', $school->id)->whereNull('returned_at')->where('due_date', '<', now())->count(),
                'active_holds' => BookHold::query()->where('school_id', $school->id)->whereIn('status', ['queued', 'ready'])->count(),
            ];
        }

        return Response::text((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
