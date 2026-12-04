<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ReadingList;
use Modules\LibrarySystem\Models\ReadingListItem;

final class AdministratorLibraryReadingListController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Book::class);

        $search = mb_trim((string) $request->query('search', ''));

        $lists = ReadingList::query()
            ->with([
                'course:id,code,title',
                'subject:id,code,title',
                'createdBy:id,name',
                'items.book:id,title,isbn,call_number,available_copies,total_copies,material_type',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('title', "%{$search}%")
                        ->orWhereLike('academic_term', "%{$search}%")
                        ->orWhereHas('subject', fn ($sq) => $sq->whereLike('code', "%{$search}%")->orWhereLike('title', "%{$search}%"))
                        ->orWhereHas('course', fn ($cq) => $cq->whereLike('code', "%{$search}%")->orWhereLike('title', "%{$search}%"));
                });
            })
            ->orderByDesc('updated_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (ReadingList $list): array => [
                'id' => $list->id,
                'title' => $list->title,
                'course_id' => $list->course_id,
                'course_label' => $list->course ? $list->course->code.' — '.$list->course->title : null,
                'subject_id' => $list->subject_id,
                'subject_label' => $list->subject ? $list->subject->code.' — '.$list->subject->title : null,
                'academic_term' => $list->academic_term,
                'description' => $list->description,
                'is_published' => (bool) $list->is_published,
                'created_by' => $list->createdBy?->name,
                'items' => $list->items->map(fn (ReadingListItem $item): array => [
                    'id' => $item->id,
                    'book_id' => $item->book_id,
                    'book_title' => $item->book?->title ?? 'Untitled',
                    'call_number' => $item->book?->call_number,
                    'available_copies' => (int) ($item->book?->available_copies ?? 0),
                    'total_copies' => (int) ($item->book?->total_copies ?? 0),
                    'requirement' => $item->requirement,
                    'faculty_notes' => $item->faculty_notes,
                ])->values()->all(),
            ]);

        $courses = Schema::hasTable('courses')
            ? Course::query()->orderBy('code')->get(['id', 'code', 'title'])->map(fn (Course $c): array => [
                'id' => $c->id,
                'label' => $c->code.' — '.$c->title,
            ])->values()
            : collect();

        $subjects = Schema::hasTable('subject')
            ? Subject::query()->orderBy('code')->limit(200)->get(['id', 'code', 'title'])->map(fn (Subject $s): array => [
                'id' => $s->id,
                'label' => $s->code.' — '.$s->title,
            ])->values()
            : collect();

        $books = Book::query()
            ->orderBy('title')
            ->limit(150)
            ->get(['id', 'title', 'call_number'])
            ->map(fn (Book $b): array => [
                'id' => $b->id,
                'label' => $b->title.($b->call_number ? ' ('.$b->call_number.')' : ''),
            ])
            ->values();

        return Inertia::render('administrators/library/reading-lists/index', [
            'user' => $this->getUserProps(),
            'lists' => $lists,
            'filters' => ['search' => $search],
            'options' => [
                'courses' => $courses,
                'subjects' => $subjects,
                'books' => $books,
            ],
            'flash' => session('flash'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', Book::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subject,id'],
            'academic_term' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1500'],
            'is_published' => ['boolean'],
        ]);

        $list = ReadingList::query()->create([
            'school_id' => $user->school_id,
            'title' => mb_trim((string) $validated['title']),
            'course_id' => $validated['course_id'] ?? null,
            'subject_id' => $validated['subject_id'] ?? null,
            'created_by' => $user->id,
            'academic_term' => $validated['academic_term'] ?? null,
            'description' => $validated['description'] ?? null,
            'is_published' => $request->has('is_published') ? $request->boolean('is_published') : true,
        ]);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['id' => $list->id, 'message' => 'Reading list created.'], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Reading list created.']);
    }

    public function update(Request $request, ReadingList $readingList): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'min:3', 'max:200'],
            'academic_term' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1500'],
            'is_published' => ['boolean'],
        ]);

        $readingList->update($validated);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Reading list updated.']);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Reading list updated.']);
    }

    public function destroy(Request $request, ReadingList $readingList): JsonResponse|RedirectResponse
    {
        Gate::authorize('delete', Book::class);

        $readingList->delete();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Reading list deleted.']);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Reading list deleted.']);
    }

    public function storeItem(Request $request, ReadingList $readingList): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validate([
            'book_id' => ['required', 'integer', 'exists:library_books,id'],
            'requirement' => ['required', 'in:required,recommended,reserve'],
            'faculty_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $item = ReadingListItem::query()->updateOrCreate(
            [
                'reading_list_id' => $readingList->id,
                'book_id' => (int) $validated['book_id'],
            ],
            [
                'requirement' => $validated['requirement'],
                'position' => $readingList->items()->count() + 1,
                'faculty_notes' => $validated['faculty_notes'] ?? null,
            ],
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['id' => $item->id, 'message' => 'Book added to reading list.'], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Book added to reading list.']);
    }

    public function destroyItem(Request $request, ReadingList $readingList, ReadingListItem $item): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);
        abort_unless((int) $item->reading_list_id === (int) $readingList->id, 404);

        $item->delete();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Item removed from reading list.']);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Item removed from reading list.']);
    }

    private function getUserProps(): array
    {
        $user = request()->user();

        if (! $user) {
            return [];
        }

        return [
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar_url ?? null,
            'role' => $user->role?->getLabel() ?? 'Administrator',
        ];
    }
}
