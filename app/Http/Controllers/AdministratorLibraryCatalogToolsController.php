<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\StocktakingSession;
use Modules\LibrarySystem\Services\CatalogImportExportService;
use Modules\LibrarySystem\Services\IsbnLookupService;
use Modules\LibrarySystem\Services\StocktakingService;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class AdministratorLibraryCatalogToolsController extends Controller
{
    public function __construct(
        private readonly IsbnLookupService $isbnLookup,
        private readonly CatalogImportExportService $importExport,
        private readonly StocktakingService $stocktaking,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Book::class);

        $activeSession = Schema::hasTable('library_stocktaking_sessions')
            ? StocktakingSession::query()->where('status', 'in_progress')->latest('started_at')->first()
            : null;

        $recentSessions = Schema::hasTable('library_stocktaking_sessions')
            ? StocktakingSession::query()
                ->withCount('scans')
                ->orderByDesc('started_at')
                ->limit(10)
                ->get()
                ->map(fn (StocktakingSession $s): array => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'shelf_location' => $s->shelf_location,
                    'status' => $s->status,
                    'scans_count' => (int) $s->scans_count,
                    'started_at' => format_timestamp($s->started_at),
                    'completed_at' => format_timestamp($s->completed_at),
                ])
                ->values()
            : collect();

        $shelfLocations = Book::query()
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location')
            ->values();

        return Inertia::render('administrators/library/tools/index', [
            'user' => $this->getUserProps(),
            'stats' => [
                'total_books' => Book::count(),
                'total_copies' => Schema::hasTable('library_book_copies')
                    ? BookCopy::query()->where('status', '!=', CopyStatus::Weeded->value)->count()
                    : 0,
            ],
            'active_session' => $activeSession instanceof StocktakingSession
                ? $this->stocktaking->sessionSummary($activeSession)
                : null,
            'recent_sessions' => $recentSessions,
            'shelf_locations' => $shelfLocations,
            'flash' => session('flash'),
        ]);
    }

    public function lookupIsbn(Request $request): JsonResponse
    {
        Gate::authorize('create', Book::class);

        $isbn = mb_trim((string) $request->query('isbn', ''));
        if ($isbn === '') {
            return response()->json(['message' => 'Enter an ISBN-10 or ISBN-13 to look up.'], 422);
        }

        $result = $this->isbnLookup->lookup($isbn);
        if ($result === null) {
            return response()->json(['message' => 'No bibliographic record found for this ISBN on Open Library or Google Books.'], 404);
        }

        return response()->json(['book' => $result]);
    }

    public function exportCsv(): HttpResponse
    {
        Gate::authorize('viewAny', Book::class);

        $csv = $this->importExport->buildCsvContent();
        $filename = 'koakademy-library-catalog-'.now()->format('Y-m-d').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function exportMarc21(): HttpResponse
    {
        Gate::authorize('viewAny', Book::class);

        $mrc = $this->importExport->buildMarc21Content();
        $filename = 'koakademy-library-catalog-'.now()->format('Y-m-d').'.mrc';

        return response($mrc, 200, [
            'Content-Type' => 'application/marc',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function importCsv(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', Book::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
            'generate_copies' => ['boolean'],
        ]);

        $summary = $this->importExport->importCsv(
            file: $request->file('file'),
            schoolId: $user->school_id,
            generateCopies: $request->has('generate_copies') ? $request->boolean('generate_copies') : true,
        );

        $message = sprintf(
            'CSV import complete: %d book(s) created, %d copy/copies generated, %d skipped.',
            $summary['created'],
            $summary['copies_created'],
            $summary['skipped'],
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                ...$summary,
            ]);
        }

        return back()->with('flash', [
            'type' => $summary['errors'] !== [] && $summary['created'] === 0 ? 'error' : 'success',
            'message' => $message,
        ]);
    }

    public function labels(Request $request): Response
    {
        Gate::authorize('viewAny', Book::class);

        $bookId = $request->filled('book_id') ? $request->integer('book_id') : null;
        $location = mb_trim((string) $request->query('location', ''));
        $limit = min(200, max(10, $request->integer('limit', 60)));

        $copies = Schema::hasTable('library_book_copies')
            ? BookCopy::query()
                ->with(['book.author:id,name'])
                ->where('status', '!=', CopyStatus::Weeded->value)
                ->when($bookId !== null, fn ($q) => $q->where('book_id', $bookId))
                ->when($location !== '', fn ($q) => $q->where('shelf_location', $location))
                ->orderBy('accession_number')
                ->limit($limit)
                ->get()
                ->map(fn (BookCopy $copy): array => [
                    'id' => $copy->id,
                    'book_id' => $copy->book_id,
                    'title' => $copy->book?->title ?? 'Untitled',
                    'author' => $copy->book?->author?->name,
                    'accession_number' => $copy->accession_number,
                    'barcode' => $copy->barcode ?: $copy->accession_number,
                    'call_number' => $copy->call_number ?? $copy->book?->call_number,
                    'shelf_location' => $copy->shelf_location ?? $copy->book?->location,
                ])
                ->values()
            : collect();

        return Inertia::render('administrators/library/tools/labels', [
            'user' => $this->getUserProps(),
            'labels' => $copies,
            'filters' => [
                'book_id' => $bookId,
                'location' => $location,
                'limit' => $limit,
            ],
        ]);
    }

    public function startStocktaking(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'shelf_location' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $session = $this->stocktaking->startSession(
            actor: $user,
            name: (string) $validated['name'],
            shelfLocation: $validated['shelf_location'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Stocktaking session started.',
                'session' => $this->stocktaking->sessionSummary($session),
            ], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Stocktaking session started.']);
    }

    public function scanStocktaking(Request $request, StocktakingSession $session): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:128'],
        ]);

        try {
            $outcome = $this->stocktaking->scanCode($session, (string) $validated['code'], $user);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'result' => $outcome['result'],
                'message' => $outcome['message'],
                'session' => $this->stocktaking->sessionSummary($session),
            ]);
        }

        return back()->with('flash', [
            'type' => $outcome['result'] === 'matched' ? 'success' : 'error',
            'message' => $outcome['message'],
        ]);
    }

    public function completeStocktaking(Request $request, StocktakingSession $session): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $markMissingAsLost = $request->boolean('mark_missing_as_lost', false);
        $outcome = $this->stocktaking->completeSession($session, $user, $markMissingAsLost);

        $message = 'Stocktaking session completed.';
        if ($outcome['marked_lost'] > 0) {
            $message .= sprintf(' %d unscanned copy/copies marked as Lost.', $outcome['marked_lost']);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'marked_lost' => $outcome['marked_lost'],
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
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
