<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Modules\LibrarySystem\Enums\DigitalEditionVisibility;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryStudyNote;
use Modules\LibrarySystem\Models\ReadingList;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\CirculationDeskService;
use Modules\LibrarySystem\Services\DigitalCatalogService;
use Modules\LibrarySystem\Services\HoldReservationService;
use Modules\LibrarySystem\Services\LibraryClearanceHoldService;
use RuntimeException;

final class LibraryApiController extends Controller
{
    public function __construct(
        private readonly DigitalCatalogService $catalog,
        private readonly HoldReservationService $holds,
        private readonly CirculationDeskService $desk,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $authenticatedUser = $user instanceof User ? $user : null;

        $books = $this->catalog->paginateCatalog($authenticatedUser, [
            'search' => (string) $request->query('search', ''),
            'category_id' => $request->filled('category_id') ? $request->integer('category_id') : null,
            'year' => $request->filled('year') ? $request->integer('year') : null,
            'availability' => (string) $request->query('availability', 'all'),
            'collection' => $authenticatedUser instanceof User ? (string) $request->query('collection', 'all') : 'all',
            'sort' => (string) $request->query('sort', 'title'),
        ]);

        return response()->json([
            'data' => $books->items(),
            'meta' => [
                'current_page' => $books->currentPage(),
                'last_page' => $books->lastPage(),
                'per_page' => $books->perPage(),
                'total' => $books->total(),
            ],
            'stats' => $this->catalog->catalogStats($authenticatedUser),
        ]);
    }

    public function showBook(Request $request, Book $book): JsonResponse
    {
        $user = $request->user('sanctum');
        $authenticatedUser = $user instanceof User ? $user : null;

        if (! $authenticatedUser instanceof User
            && $book->isEbookOnly()
            && $book->digitalEdition()
                ->accessible()
                ->where('visibility', DigitalEditionVisibility::MembersOnly->value)
                ->exists()) {
            return response()->json(['message' => 'Authentication required to view this members-only eBook.'], 401);
        }

        $book->load([
            'author:id,name,biography',
            'authors:id,name',
            'category:id,name,color,description',
            'copies' => fn ($q) => $q->orderBy('accession_number'),
            'digitalEdition' => fn ($q) => $q->catalogVisibleFor($authenticatedUser),
        ]);

        return response()->json([
            'book' => $this->catalog->bookDetailData($book),
            'hold_info' => $this->holds->patronHoldSummaryForBook($book, $authenticatedUser),
        ]);
    }

    public function research(Request $request): JsonResponse
    {
        $search = mb_trim((string) $request->query('search', ''));
        $type = (string) $request->query('type', 'all');

        $papers = ResearchPaper::query()
            ->publishedForRepository()
            ->with(['students:id,first_name,last_name', 'student:id,first_name,last_name', 'course:id,code,title'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('title', "%{$search}%")
                        ->orWhereLike('abstract', "%{$search}%")
                        ->orWhereLike('keywords', "%{$search}%")
                        ->orWhereLike('advisor_name', "%{$search}%");
                });
            })
            ->when(in_array($type, ['capstone', 'thesis', 'research'], true), fn ($q) => $q->where('type', $type))
            ->orderByDesc('publication_year')
            ->paginate(20)
            ->through(fn (ResearchPaper $paper): array => [
                'id' => $paper->id,
                'title' => $paper->title,
                'type' => $paper->type,
                'publication_year' => $paper->publication_year,
                'advisor_name' => $paper->advisor_name,
                'course_code' => $paper->course?->code,
                'abstract' => $paper->abstract,
                'document_url' => $paper->document_path ? route('library.research.document', $paper) : $paper->document_url,
            ]);

        return response()->json($papers);
    }

    public function readingLists(Request $request): JsonResponse
    {
        if (! Schema::hasTable('library_reading_lists')) {
            return response()->json(['data' => []]);
        }

        $lists = ReadingList::query()
            ->published()
            ->with(['course:id,code,title', 'subject:id,code,title', 'items.book:id,title,call_number,available_copies,total_copies'])
            ->orderByDesc('updated_at')
            ->limit(30)
            ->get()
            ->map(fn (ReadingList $list): array => [
                'id' => $list->id,
                'title' => $list->title,
                'academic_term' => $list->academic_term,
                'course' => $list->course?->code,
                'subject' => $list->subject?->code,
                'items' => $list->items->map(fn ($item): array => [
                    'book_id' => $item->book_id,
                    'title' => $item->book?->title,
                    'requirement' => $item->requirement,
                    'available_copies' => (int) ($item->book?->available_copies ?? 0),
                    'total_copies' => (int) ($item->book?->total_copies ?? 0),
                    'faculty_notes' => $item->faculty_notes,
                ])->values()->all(),
            ])
            ->values();

        return response()->json(['data' => $lists]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json([
            'patron' => $this->desk->buildPatronDossier($user),
        ]);
    }

    public function placeHold(Request $request, Book $book): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $hold = $this->holds->placeHold($user, $book, $request->input('notes'));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'hold' => [
                'id' => $hold->id,
                'book_id' => $hold->book_id,
                'status' => $hold->resolvedStatus()->value,
                'queue_position' => $hold->queue_position,
                'expires_at' => format_timestamp($hold->expires_at),
                'accession_number' => $hold->bookCopy?->accession_number,
            ],
        ], 201);
    }

    public function cancelHold(Request $request, BookHold $hold): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless((int) $hold->user_id === (int) $user->id, 403);

        try {
            $this->holds->cancelHold($hold, $user, 'Cancelled via Mobile API.');
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['message' => 'Hold cancelled.']);
    }

    public function renewLoan(Request $request, BorrowRecord $borrowRecord): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless((int) $borrowRecord->user_id === (int) $user->id, 403);

        if ($borrowRecord->isOverdue()) {
            return response()->json(['message' => 'Overdue loans cannot be self-renewed online.'], 422);
        }

        if ($this->clearanceHoldService->activeLibraryHoldsForUser($user) !== []) {
            return response()->json(['message' => 'Active library clearance hold prevents renewal.'], 422);
        }

        try {
            $updated = $this->desk->renew($borrowRecord, $user, overridePolicy: false);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'due_date' => format_timestamp($updated->due_date),
            'renewals_count' => (int) $updated->renewals_count,
        ]);
    }

    public function notes(Request $request, Book $book): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $notes = LibraryStudyNote::query()
            ->where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->orderBy('page')
            ->orderByDesc('updated_at')
            ->get(['id', 'page', 'selected_text', 'note', 'color', 'updated_at']);

        return response()->json(['data' => $notes]);
    }

    public function storeNote(Request $request, Book $book): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'selected_text' => ['nullable', 'string', 'max:2000'],
            'note' => ['required', 'string', 'min:1', 'max:5000'],
            'color' => ['nullable', 'in:amber,sky,emerald,rose'],
        ]);

        $note = LibraryStudyNote::query()->create([
            'school_id' => $book->school_id,
            'user_id' => $user->id,
            'book_id' => $book->id,
            'page' => (int) $validated['page'],
            'selected_text' => $validated['selected_text'] ?? null,
            'note' => mb_trim((string) $validated['note']),
            'color' => $validated['color'] ?? 'amber',
        ]);

        return response()->json(['data' => $note], 201);
    }

    public function destroyNote(Request $request, Book $book, LibraryStudyNote $note): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless((int) $note->user_id === (int) $user->id && (int) $note->book_id === (int) $book->id, 404);

        $note->delete();

        return response()->json(status: 204);
    }
}
