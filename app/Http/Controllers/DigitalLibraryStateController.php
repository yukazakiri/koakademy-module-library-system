<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\LibrarySystem\Http\Requests\StoreLibraryBookmarkRequest;
use Modules\LibrarySystem\Http\Requests\UpdateReadingProgressRequest;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\LibraryBookmark;
use Modules\LibrarySystem\Models\LibraryStudyNote;
use Modules\LibrarySystem\Models\UserBookState;

final class DigitalLibraryStateController extends Controller
{
    public function favorite(Book $book): RedirectResponse
    {
        $user = $this->authenticatedUser();

        UserBookState::query()->updateOrCreate(
            ['user_id' => $user->id, 'book_id' => $book->id],
            ['favorited_at' => now()]
        );

        return back();
    }

    public function unfavorite(Book $book): RedirectResponse
    {
        $user = $this->authenticatedUser();

        UserBookState::query()
            ->where('user_id', $user->id)
            ->where('book_id', $book->id)
            ->update(['favorited_at' => null]);

        return back();
    }

    public function progress(UpdateReadingProgressRequest $request, Book $book): JsonResponse
    {
        $user = $this->authenticatedUser();
        abort_unless($book->digitalEdition()->accessible()->exists(), 404);
        $validated = $request->validated();

        $state = UserBookState::query()->updateOrCreate(
            ['user_id' => $user->id, 'book_id' => $book->id],
            [
                'last_page' => $validated['last_page'],
                'total_pages' => $validated['total_pages'],
                'last_read_at' => now(),
            ]
        );

        return response()->json([
            'last_page' => $state->last_page,
            'total_pages' => $state->total_pages,
        ]);
    }

    public function bookmark(StoreLibraryBookmarkRequest $request, Book $book): JsonResponse
    {
        $user = $this->authenticatedUser();
        abort_unless($book->digitalEdition()->accessible()->exists(), 404);
        $validated = $request->validated();

        $bookmark = LibraryBookmark::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'book_id' => $book->id,
                'page' => $validated['page'],
            ],
            ['label' => $validated['label'] ?? null]
        );

        return response()->json([
            'id' => $bookmark->id,
            'page' => $bookmark->page,
            'label' => $bookmark->label,
        ]);
    }

    public function removeBookmark(Book $book, LibraryBookmark $bookmark): JsonResponse
    {
        $user = $this->authenticatedUser();

        abort_unless(
            $bookmark->user_id === $user->id && $bookmark->book_id === $book->id,
            404
        );

        $bookmark->delete();

        return response()->json(status: 204);
    }

    public function storeNote(Request $request, Book $book): JsonResponse
    {
        $user = $this->authenticatedUser();
        abort_unless($book->digitalEdition()->accessible()->exists(), 404);

        $validated = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'selected_text' => ['nullable', 'string', 'max:2000'],
            'note' => ['required', 'string', 'min:1', 'max:5000'],
            'color' => ['nullable', 'in:amber,sky,emerald,rose'],
        ]);

        $studyNote = LibraryStudyNote::query()->create([
            'school_id' => $book->school_id,
            'user_id' => $user->id,
            'book_id' => $book->id,
            'page' => (int) $validated['page'],
            'selected_text' => isset($validated['selected_text']) && mb_trim((string) $validated['selected_text']) !== ''
                ? mb_trim((string) $validated['selected_text'])
                : null,
            'note' => mb_trim((string) $validated['note']),
            'color' => $validated['color'] ?? 'amber',
        ]);

        return response()->json([
            'id' => $studyNote->id,
            'page' => $studyNote->page,
            'selected_text' => $studyNote->selected_text,
            'note' => $studyNote->note,
            'color' => $studyNote->color,
            'updated_at' => $studyNote->updated_at?->toIso8601String(),
        ], 201);
    }

    public function updateNote(Request $request, Book $book, LibraryStudyNote $note): JsonResponse
    {
        $user = $this->authenticatedUser();
        abort_unless((int) $note->user_id === (int) $user->id && (int) $note->book_id === (int) $book->id, 404);

        $validated = $request->validate([
            'note' => ['required', 'string', 'min:1', 'max:5000'],
            'color' => ['nullable', 'in:amber,sky,emerald,rose'],
        ]);

        $note->forceFill([
            'note' => mb_trim((string) $validated['note']),
            'color' => $validated['color'] ?? $note->color,
        ])->save();

        return response()->json([
            'id' => $note->id,
            'page' => $note->page,
            'selected_text' => $note->selected_text,
            'note' => $note->note,
            'color' => $note->color,
            'updated_at' => $note->updated_at?->toIso8601String(),
        ]);
    }

    public function removeNote(Book $book, LibraryStudyNote $note): JsonResponse
    {
        $user = $this->authenticatedUser();
        abort_unless((int) $note->user_id === (int) $user->id && (int) $note->book_id === (int) $book->id, 404);

        $note->delete();

        return response()->json(status: 204);
    }

    private function authenticatedUser(): User
    {
        $user = request()->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
