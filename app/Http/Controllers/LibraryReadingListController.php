<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Models\DigitalEdition;
use Modules\LibrarySystem\Models\ReadingList;
use Modules\LibrarySystem\Models\ReadingListItem;

final class LibraryReadingListController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $authenticatedUser = $user instanceof User ? $user : null;
        $search = mb_trim((string) $request->query('search', ''));

        $lists = ReadingList::query()
            ->published()
            ->with([
                'course:id,code,title',
                'subject:id,code,title',
                'createdBy:id,name',
                'items.book' => fn ($q) => $q->with([
                    'author:id,name',
                    'digitalEdition' => fn ($eq) => $eq->catalogVisibleFor($authenticatedUser)->select(['id', 'book_id', 'visibility']),
                ]),
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('title', "%{$search}%")
                        ->orWhereLike('academic_term', "%{$search}%")
                        ->orWhereLike('description', "%{$search}%")
                        ->orWhereHas('subject', fn ($sq) => $sq->whereLike('code', "%{$search}%")->orWhereLike('title', "%{$search}%"))
                        ->orWhereHas('course', fn ($cq) => $cq->whereLike('code', "%{$search}%")->orWhereLike('title', "%{$search}%"));
                });
            })
            ->orderByDesc('updated_at')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (ReadingList $list): array => [
                'id' => $list->id,
                'title' => $list->title,
                'academic_term' => $list->academic_term,
                'description' => $list->description,
                'course' => $list->course ? $list->course->code.' — '.$list->course->title : null,
                'subject' => $list->subject ? $list->subject->code.' — '.$list->subject->title : null,
                'instructor' => $list->createdBy?->name,
                'items' => $list->items->map(fn (ReadingListItem $item): array => [
                    'id' => $item->id,
                    'book_id' => $item->book_id,
                    'title' => $item->book?->title ?? 'Untitled',
                    'author' => $item->book?->author?->name,
                    'call_number' => $item->book?->call_number,
                    'location' => $item->book?->location,
                    'available_copies' => (int) ($item->book?->available_copies ?? 0),
                    'total_copies' => (int) ($item->book?->total_copies ?? 0),
                    'available_online' => $item->book?->digitalEdition instanceof DigitalEdition,
                    'requirement' => $item->requirement,
                    'faculty_notes' => $item->faculty_notes,
                ])->values()->all(),
            ]);

        return Inertia::render('library/reading-lists/index', [
            'lists' => $lists,
            'filters' => ['search' => $search],
            'access' => [
                'is_authenticated' => $authenticatedUser instanceof User,
                'login_url' => Route::has('login') ? route('login') : '/login',
                'signup_url' => Route::has('signup') ? route('signup') : '/signup',
            ],
        ]);
    }
}
