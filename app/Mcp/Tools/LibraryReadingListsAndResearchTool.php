<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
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
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ReadingList;
use Modules\LibrarySystem\Models\ReadingListItem;
use Modules\LibrarySystem\Models\ResearchIntegrityReport;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\ResearchIntegrityService;

#[Name('library-reading-lists-and-research-tool')]
#[Description('Browse or curate course reading lists, search the published campus research repository, and (Admin/Librarian) inspect or run research integrity reports within the active school.')]
#[IsDestructive]
#[ReadOnlyActions(['list_reading_lists', 'get_reading_list', 'search_research', 'get_integrity_report'])]
final class LibraryReadingListsAndResearchTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'list_reading_lists')));
        $isReadOnly = in_array($rawAction, ['list_reading_lists', 'get_reading_list', 'search_research', 'get_integrity_report'], true);

        if ($isReadOnly) {
            $caller = $this->requireRead($request);
            $school = $this->school();
        } else {
            $caller = $this->user($request);
            if ($caller->isFaculty()) {
                ['user' => $caller] = $this->requireFacultyWrite($request);
            } else {
                $caller = $this->requireAdminWrite($request);
            }
            $school = $this->school(forMutation: true);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in([
                'list_reading_lists', 'get_reading_list', 'create_reading_list',
                'add_reading_list_item', 'remove_reading_list_item',
                'search_research', 'get_integrity_report', 'trigger_integrity_analysis',
            ])],
            'reading_list_id' => ['nullable', 'integer', 'min:1'],
            'book_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'integer', 'min:1'],
            'research_paper_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'academic_term' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_published' => ['nullable', 'boolean'],
            'requirement' => ['nullable', 'string', Rule::in(['required', 'recommended', 'reserve'])],
            'faculty_notes' => ['nullable', 'string', 'max:1000'],
            'query' => ['nullable', 'string', 'max:150'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'list_reading_lists' => $this->listReadingLists($caller, $school->id, $validated),
            'get_reading_list' => $this->getReadingList($caller, $school->id, $validated),
            'create_reading_list' => $this->createReadingList($caller, $school->id, $validated),
            'add_reading_list_item' => $this->addReadingListItem($caller, $school->id, $validated),
            'remove_reading_list_item' => $this->removeReadingListItem($caller, $school->id, $validated),
            'search_research' => $this->searchResearch($school->id, $validated),
            'get_integrity_report' => $this->getIntegrityReport($caller, $school->id, $validated),
            'trigger_integrity_analysis' => $this->triggerIntegrityAnalysis($caller, $school->id, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum([
                'list_reading_lists', 'get_reading_list', 'create_reading_list',
                'add_reading_list_item', 'remove_reading_list_item',
                'search_research', 'get_integrity_report', 'trigger_integrity_analysis',
            ])->required(),
            'reading_list_id' => $schema->integer()->min(1),
            'book_id' => $schema->integer()->min(1),
            'item_id' => $schema->integer()->min(1),
            'research_paper_id' => $schema->integer()->min(1),
            'title' => $schema->string()->max(255),
            'academic_term' => $schema->string()->max(80),
            'description' => $schema->string()->max(2000),
            'is_published' => $schema->boolean(),
            'requirement' => $schema->string()->enum(['required', 'recommended', 'reserve']),
            'faculty_notes' => $schema->string()->max(1000),
            'query' => $schema->string()->max(150),
            'limit' => $schema->integer()->min(1)->max(40),
            'confirm' => $schema->boolean()->description('Set true after explicit user confirmation for mutating actions.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function listReadingLists(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        $query = ReadingList::query()
            ->where('school_id', $schoolId)
            ->withCount('items')
            ->latest('id');

        if ($caller->isStudentRole()) {
            $query->where('is_published', true);
        } elseif ($caller->isFaculty()) {
            $query->where(function (Builder $b) use ($caller): void {
                $b->where('is_published', true)->orWhere('created_by', $caller->id);
            });
        }

        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where('title', 'like', $like);
        }

        $lists = $query->limit((int) ($validated['limit'] ?? 20))->get()->map(static fn (ReadingList $list): array => [
            'id' => $list->id,
            'title' => $list->title,
            'academic_term' => $list->academic_term,
            'is_published' => (bool) $list->is_published,
            'items_count' => (int) $list->items_count,
        ])->values()->all();

        return Response::structured(['school_id' => $schoolId, 'count' => count($lists), 'reading_lists' => $lists]);
    }

    /** @param array<string, mixed> $validated */
    private function getReadingList(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        $list = $this->findReadingList($schoolId, (int) ($validated['reading_list_id'] ?? 0));
        if (! $list->is_published && ! $caller->isMcpAdmin() && (int) $list->created_by !== (int) $caller->id) {
            throw new AuthorizationException('This reading list is not published.');
        }

        $list->load(['items.book.author']);

        return Response::structured([
            'reading_list' => [
                'id' => $list->id,
                'title' => $list->title,
                'academic_term' => $list->academic_term,
                'description' => $list->description,
                'is_published' => (bool) $list->is_published,
                'items' => $list->items->sortBy('position')->map(static fn (ReadingListItem $item): array => [
                    'item_id' => $item->id,
                    'book_id' => $item->book_id,
                    'title' => $item->book?->title,
                    'author' => $item->book?->author?->name,
                    'available_copies' => (int) ($item->book?->available_copies ?? 0),
                    'requirement' => $item->requirement,
                    'faculty_notes' => $item->faculty_notes,
                ])->values()->all(),
            ],
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function createReadingList(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $caller->isMcpAdmin() && ! $caller->isFaculty()) {
            throw new AuthorizationException('Only faculty and administrators can create reading lists.');
        }
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Creating a reading list requires confirm=true.');
        }

        $title = mb_trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('A title is required to create a reading list.');
        }

        $faculty = $caller->isFaculty() ? $this->resolveFacultyForCaller($caller, $this->school()) : null;

        $list = ReadingList::query()->create([
            'school_id' => $schoolId,
            'title' => $title,
            'academic_term' => $validated['academic_term'] ?? null,
            'description' => $validated['description'] ?? null,
            'faculty_id' => $faculty?->id,
            'created_by' => $caller->id,
            'is_published' => (bool) ($validated['is_published'] ?? false),
        ]);

        return Response::structured(['created' => true, 'reading_list_id' => $list->id, 'title' => $list->title]);
    }

    /** @param array<string, mixed> $validated */
    private function addReadingListItem(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Adding a reading list item requires confirm=true.');
        }

        $list = $this->findOwnedReadingList($caller, $schoolId, (int) ($validated['reading_list_id'] ?? 0));
        $bookId = (int) ($validated['book_id'] ?? 0);
        if ($bookId <= 0 || ! Book::query()->where('school_id', $schoolId)->whereKey($bookId)->exists()) {
            throw new AuthorizationException("Book #{$bookId} was not found in the active school.");
        }

        $item = ReadingListItem::query()->create([
            'reading_list_id' => $list->id,
            'book_id' => $bookId,
            'requirement' => $validated['requirement'] ?? 'required',
            'position' => ((int) $list->items()->max('position')) + 1,
            'faculty_notes' => $validated['faculty_notes'] ?? null,
        ]);

        return Response::structured(['added' => true, 'item_id' => $item->id, 'reading_list_id' => $list->id, 'book_id' => $bookId]);
    }

    /** @param array<string, mixed> $validated */
    private function removeReadingListItem(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Removing a reading list item requires confirm=true.');
        }

        $list = $this->findOwnedReadingList($caller, $schoolId, (int) ($validated['reading_list_id'] ?? 0));
        $itemId = (int) ($validated['item_id'] ?? 0);
        $item = $list->items()->whereKey($itemId)->first();
        if (! $item instanceof ReadingListItem) {
            throw new AuthorizationException("Reading list item #{$itemId} was not found.");
        }

        $item->delete();

        return Response::structured(['removed' => true, 'item_id' => $itemId]);
    }

    /** @param array<string, mixed> $validated */
    private function searchResearch(int $schoolId, array $validated): ResponseFactory
    {
        $query = ResearchPaper::query()
            ->where('school_id', $schoolId)
            ->publishedForRepository();

        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where(function (Builder $b) use ($like): void {
                $b->where('title', 'like', $like)
                    ->orWhere('abstract', 'like', $like)
                    ->orWhere('advisor_name', 'like', $like);
            });
        }

        $papers = $query->latest('publication_year')->limit((int) ($validated['limit'] ?? 15))->get()->map(static fn (ResearchPaper $p): array => [
            'id' => $p->id,
            'title' => $p->title,
            'type' => $p->type,
            'advisor_name' => $p->advisor_name,
            'publication_year' => $p->publication_year,
            'keywords' => $p->keywords,
            'abstract' => $p->abstract,
        ])->values()->all();

        return Response::structured(['school_id' => $schoolId, 'count' => count($papers), 'papers' => $papers]);
    }

    /** @param array<string, mixed> $validated */
    private function getIntegrityReport(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $caller->isMcpAdmin()) {
            throw new AuthorizationException('Research integrity reports are restricted to administrators and librarians.');
        }
        $this->requireAnyPermission($caller, ['ViewAny:ResearchPaper', 'View:ResearchPaper'], 'You are not permitted to view research integrity reports.');

        $paper = $this->findSchoolPaper($schoolId, (int) ($validated['research_paper_id'] ?? 0));
        $report = ResearchIntegrityReport::query()
            ->where('school_id', $schoolId)
            ->where('research_paper_id', $paper->id)
            ->latest('scanned_at')
            ->first();

        return Response::structured([
            'research_paper_id' => $paper->id,
            'title' => $paper->title,
            'report' => app(ResearchIntegrityService::class)->serializeReport($report),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function triggerIntegrityAnalysis(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $caller->isMcpAdmin()) {
            throw new AuthorizationException('Triggering research integrity analysis is restricted to administrators and librarians.');
        }
        $this->requirePermission($caller, 'Update:ResearchPaper', 'You are not permitted to trigger research integrity scans.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Triggering research integrity analysis requires confirm=true.');
        }

        $paper = $this->findSchoolPaper($schoolId, (int) ($validated['research_paper_id'] ?? 0));
        $report = app(ResearchIntegrityService::class)->analyze($paper, $caller);

        return Response::structured([
            'analyzed' => true,
            'research_paper_id' => $paper->id,
            'report' => app(ResearchIntegrityService::class)->serializeReport($report),
        ]);
    }

    private function findReadingList(int $schoolId, int $id): ReadingList
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('A valid reading_list_id is required.');
        }

        $list = ReadingList::query()->where('school_id', $schoolId)->whereKey($id)->first();
        if (! $list instanceof ReadingList) {
            throw new AuthorizationException("Reading list #{$id} was not found in the active school.");
        }

        return $list;
    }

    private function findOwnedReadingList(User $caller, int $schoolId, int $id): ReadingList
    {
        $list = $this->findReadingList($schoolId, $id);
        if (! $caller->isMcpAdmin() && (int) $list->created_by !== (int) $caller->id) {
            throw new AuthorizationException('You can only modify your own reading lists.');
        }

        return $list;
    }

    private function findSchoolPaper(int $schoolId, int $id): ResearchPaper
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('A valid research_paper_id is required.');
        }

        $paper = ResearchPaper::query()->where('school_id', $schoolId)->whereKey($id)->first();
        if (! $paper instanceof ResearchPaper) {
            throw new AuthorizationException("Research paper #{$id} was not found in the active school.");
        }

        return $paper;
    }
}
