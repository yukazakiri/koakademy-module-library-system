<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Http\Requests\Administrators\LibraryAuthorRequest;
use Modules\LibrarySystem\Models\Author;

final class AdministratorLibraryAuthorController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Author::class);

        $search = $request->input('search');
        $perPage = $request->integer('per_page', 20);
        $perPage = in_array($perPage, [10, 20, 50, 100], true) ? $perPage : 20;

        /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $authors */
        $authors = Author::query()
            ->withCount('books')
            ->when(is_string($search) && mb_trim($search) !== '', function ($query) use ($search): void {
                $term = mb_trim($search);
                $query->where(function ($nested) use ($term): void {
                    $nested->whereLike('name', "%{$term}%")
                        ->orWhereLike('nationality', "%{$term}%");
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Author $author): array => [
                'id' => $author->id,
                'name' => $author->name,
                'nationality' => $author->nationality,
                'birth_date' => $author->birth_date?->toDateString(),
                'books_count' => $author->books_count,
            ]);

        return Inertia::render('administrators/library/authors/index', [
            'user' => $this->getUserProps(),
            'authors' => $authors,
            'filters' => [
                'search' => is_string($search) ? $search : null,
            ],
            'flash' => session('flash'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Author::class);

        return Inertia::render('administrators/library/authors/edit', [
            'user' => $this->getUserProps(),
            'author' => null,
        ]);
    }

    public function store(LibraryAuthorRequest $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', Author::class);

        $author = Author::create($request->validated());

        if ($request->expectsJson()) {
            return response()->json([
                'author' => [
                    'id' => $author->id,
                    'name' => $author->name,
                ],
            ], 201);
        }

        return redirect()
            ->route('administrators.library.authors.index')
            ->with('flash', [
                'type' => 'success',
                'message' => "Author {$author->name} added.",
            ]);
    }

    public function edit(Author $author): Response
    {
        Gate::authorize('update', $author);

        return Inertia::render('administrators/library/authors/edit', [
            'user' => $this->getUserProps(),
            'author' => [
                'id' => $author->id,
                'name' => $author->name,
                'biography' => $author->biography,
                'birth_date' => $author->birth_date?->toDateString(),
                'nationality' => $author->nationality,
            ],
        ]);
    }

    public function update(LibraryAuthorRequest $request, Author $author): RedirectResponse
    {
        Gate::authorize('update', $author);

        $author->update($request->validated());

        return redirect()
            ->route('administrators.library.authors.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Author details updated.',
            ]);
    }

    public function destroy(Author $author): RedirectResponse
    {
        Gate::authorize('delete', $author);

        $author->delete();

        return redirect()
            ->route('administrators.library.authors.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Author removed from the library system.',
            ]);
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
