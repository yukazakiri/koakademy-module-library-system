<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\Category;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\LibraryBorrowStockService;

final class AdministratorLibraryTrashController extends Controller
{
    public function __construct(
        private readonly LibraryBorrowStockService $stockService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Book::class);

        $books = Book::onlyTrashed()
            ->with('author:id,name')
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get()
            ->map(fn (Book $b): array => [
                'id' => $b->id,
                'title' => $b->title,
                'subtitle' => implode(' · ', array_filter([$b->author?->name, $b->isbn])),
                'deleted_at' => format_timestamp($b->deleted_at),
            ])->values();

        $authors = Author::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get()
            ->map(fn (Author $a): array => [
                'id' => $a->id,
                'title' => $a->name,
                'subtitle' => $a->nationality ?? 'Author',
                'deleted_at' => format_timestamp($a->deleted_at),
            ])->values();

        $categories = Category::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get()
            ->map(fn (Category $c): array => [
                'id' => $c->id,
                'title' => $c->name,
                'subtitle' => $c->description ?? 'Category',
                'deleted_at' => format_timestamp($c->deleted_at),
            ])->values();

        $borrowRecords = BorrowRecord::onlyTrashed()
            ->with(['book:id,title', 'user:id,name'])
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get()
            ->map(fn (BorrowRecord $r): array => [
                'id' => $r->id,
                'title' => $r->book?->title ?? 'Deleted Book Loan #'.$r->id,
                'subtitle' => ($r->user?->name ?? 'Unknown Patron').' · '.$r->status,
                'deleted_at' => format_timestamp($r->deleted_at),
            ])->values();

        $researchPapers = ResearchPaper::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get()
            ->map(fn (ResearchPaper $p): array => [
                'id' => $p->id,
                'title' => $p->title,
                'subtitle' => ucfirst((string) $p->type).($p->publication_year ? ' · '.$p->publication_year : ''),
                'deleted_at' => format_timestamp($p->deleted_at),
            ])->values();

        return Inertia::render('administrators/library/trash/index', [
            'user' => $this->getUserProps(),
            'trash' => [
                'books' => $books,
                'authors' => $authors,
                'categories' => $categories,
                'borrow_records' => $borrowRecords,
                'research_papers' => $researchPapers,
            ],
            'flash' => session('flash'),
        ]);
    }

    public function restore(Request $request, string $type, int $id): JsonResponse|RedirectResponse
    {
        $record = $this->findTrashedOrFail($type, $id);
        Gate::authorize('restore', $record);

        $record->restore();

        if ($record instanceof BorrowRecord) {
            $this->stockService->recordRestored($record);
        }

        $message = 'Record restored successfully.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function forceDestroy(Request $request, string $type, int $id): JsonResponse|RedirectResponse
    {
        $record = $this->findTrashedOrFail($type, $id);
        Gate::authorize('forceDelete', $record);

        $this->cleanupPermanentFiles($record);
        $record->forceDelete();

        $message = 'Record permanently deleted.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    private function findTrashedOrFail(string $type, int $id): Model
    {
        return match ($type) {
            'books' => Book::onlyTrashed()->findOrFail($id),
            'authors' => Author::onlyTrashed()->findOrFail($id),
            'categories' => Category::onlyTrashed()->findOrFail($id),
            'borrow_records' => BorrowRecord::onlyTrashed()->findOrFail($id),
            'research_papers' => ResearchPaper::onlyTrashed()->findOrFail($id),
            default => abort(404),
        };
    }

    private function cleanupPermanentFiles(Model $record): void
    {
        if ($record instanceof Book) {
            if (is_string($record->cover_image_path) && $record->cover_image_path !== '') {
                Storage::disk('public')->delete($record->cover_image_path);
            }
            $edition = $record->digitalEdition()->first();
            if ($edition && is_string($edition->path) && $edition->path !== '') {
                Storage::disk($edition->disk ?: 'library')->delete($edition->path);
            }
        }

        if ($record instanceof ResearchPaper) {
            if (is_string($record->cover_image_path) && $record->cover_image_path !== '') {
                Storage::disk('public')->delete($record->cover_image_path);
            }
            if (is_string($record->document_path) && $record->document_path !== '') {
                $privateDisk = (string) config('librarysystem.ebooks.disk', 'library');
                Storage::disk($privateDisk)->delete($record->document_path);
                if ($privateDisk !== 'public') {
                    Storage::disk('public')->delete($record->document_path);
                }
            }
        }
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
