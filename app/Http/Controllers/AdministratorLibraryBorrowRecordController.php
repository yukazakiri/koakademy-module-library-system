<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\BookFormat;
use Modules\LibrarySystem\Http\Requests\Administrators\LibraryBorrowRecordRequest;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Services\LibraryBorrowStockService;

final class AdministratorLibraryBorrowRecordController extends Controller
{
    public function __construct(
        private readonly LibraryBorrowStockService $stockService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $search = $request->input('search');
        $status = $request->input('status');
        $perPage = $request->integer('per_page', 20);
        $perPage = in_array($perPage, [10, 20, 50, 100], true) ? $perPage : 20;

        /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $records */
        $records = BorrowRecord::query()
            ->with(['book', 'bookCopy:id,accession_number,barcode', 'user'])
            ->when(is_string($search) && mb_trim($search) !== '', function ($query) use ($search): void {
                $term = mb_trim($search);
                $query->where(function ($nested) use ($term): void {
                    $nested->whereHas('book', fn ($bookQuery) => $bookQuery->whereLike('title', "%{$term}%"))
                        ->orWhereHas('bookCopy', fn ($copyQuery) => $copyQuery
                            ->whereLike('accession_number', "%{$term}%")
                            ->orWhereLike('barcode', "%{$term}%"))
                        ->orWhereHas('user', fn ($userQuery) => $userQuery
                            ->whereLike('name', "%{$term}%")
                            ->orWhereLike('email', "%{$term}%"));
                });
            })
            ->when(is_string($status) && $status !== '' && $status !== 'all', function ($query) use ($status): void {
                if ($status === 'overdue') {
                    $query->where('status', 'borrowed')->where('due_date', '<', now());

                    return;
                }

                $query->where('status', $status);
            })
            ->orderByDesc('borrowed_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (BorrowRecord $record): array => [
                'id' => $record->id,
                'book' => [
                    'id' => $record->book?->id,
                    'title' => $record->book?->title,
                ],
                'copy' => $record->bookCopy ? [
                    'id' => $record->bookCopy->id,
                    'accession_number' => $record->bookCopy->accession_number,
                    'barcode' => $record->bookCopy->barcode,
                ] : null,
                'borrower' => [
                    'name' => $record->user?->name,
                    'email' => $record->user?->email,
                ],
                'borrowed_at' => format_timestamp($record->borrowed_at),
                'due_date' => format_timestamp($record->due_date),
                'returned_at' => format_timestamp($record->returned_at),
                'status' => $record->status,
                'renewals_count' => (int) ($record->renewals_count ?? 0),
                'fine_amount' => $record->fine_amount,
                'notes' => $record->notes,
                'is_overdue' => $record->isOverdue(),
                'days_overdue' => $record->days_overdue,
            ]);

        $stats = [
            'total' => BorrowRecord::count(),
            'borrowed' => BorrowRecord::query()->where('status', 'borrowed')->count(),
            'returned' => BorrowRecord::query()->where('status', 'returned')->count(),
            'lost' => BorrowRecord::query()->where('status', 'lost')->count(),
            'overdue' => BorrowRecord::query()
                ->where('status', 'borrowed')
                ->where('due_date', '<', now())
                ->count(),
        ];

        return Inertia::render('administrators/library/borrow-records/index', [
            'user' => $this->getUserProps(),
            'records' => $records,
            'stats' => $stats,
            'filters' => [
                'search' => is_string($search) ? $search : null,
                'status' => is_string($status) ? $status : null,
            ],
            'options' => [
                'statuses' => [
                    ['value' => 'all', 'label' => 'All records'],
                    ['value' => 'borrowed', 'label' => 'Borrowed'],
                    ['value' => 'returned', 'label' => 'Returned'],
                    ['value' => 'lost', 'label' => 'Lost'],
                    ['value' => 'overdue', 'label' => 'Overdue'],
                ],
            ],
            'flash' => session('flash'),
        ]);
    }

    public function searchUsers(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $search = mb_trim((string) $request->query('search', ''));

        $options = User::query()
            ->select(['id', 'name', 'email'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('name', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->map(fn (User $user): array => [
                'value' => $user->id,
                'label' => $user->name,
                'email' => $user->email,
            ])
            ->values();

        return response()->json(['options' => $options]);
    }

    public function searchBooks(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $search = mb_trim((string) $request->query('search', ''));

        $options = Book::query()
            ->select(['id', 'title', 'isbn', 'call_number', 'accession_number', 'available_copies'])
            ->where('format', '!=', BookFormat::Ebook->value)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($nested) use ($search): void {
                    $nested->whereLike('title', "%{$search}%")
                        ->orWhereLike('isbn', "%{$search}%")
                        ->orWhereLike('call_number', "%{$search}%")
                        ->orWhereLike('accession_number', "%{$search}%");
                });
            })
            ->orderBy('title')
            ->limit(25)
            ->get()
            ->map(fn (Book $book): array => [
                'value' => $book->id,
                'label' => $book->title,
                'available_copies' => $book->available_copies,
            ])
            ->values();

        return response()->json(['options' => $options]);
    }

    public function create(): Response
    {
        Gate::authorize('create', BorrowRecord::class);

        return Inertia::render('administrators/library/borrow-records/edit', [
            'user' => $this->getUserProps(),
            'record' => null,
            'options' => $this->getBorrowOptions(),
        ]);
    }

    public function store(LibraryBorrowRecordRequest $request): RedirectResponse
    {
        Gate::authorize('create', BorrowRecord::class);

        $validated = $this->normalizeBorrowRecordData($request->validated());

        $created = DB::transaction(function () use ($validated): bool {
            $book = Book::query()
                ->whereKey($validated['book_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->stockService->canBorrow($book, $validated['status'])) {
                return false;
            }

            $record = BorrowRecord::create($validated);
            $record->setRelation('book', $book);
            $this->stockService->recordCreated($record);

            return true;
        });

        if (! $created) {
            return back()->with('flash', [
                'type' => 'error',
                'message' => 'This book has no available copies left.',
            ]);
        }

        return redirect()
            ->route('administrators.library.borrow-records.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Borrow record created successfully.',
            ]);
    }

    public function edit(BorrowRecord $borrowRecord): Response
    {
        Gate::authorize('update', $borrowRecord);

        return Inertia::render('administrators/library/borrow-records/edit', [
            'user' => $this->getUserProps(),
            'record' => [
                'id' => $borrowRecord->id,
                'book_id' => $borrowRecord->book_id,
                'user_id' => $borrowRecord->user_id,
                'borrowed_at' => $borrowRecord->borrowed_at?->toDateTimeString(),
                'due_date' => $borrowRecord->due_date?->toDateTimeString(),
                'returned_at' => $borrowRecord->returned_at?->toDateTimeString(),
                'status' => $borrowRecord->status,
                'fine_amount' => $borrowRecord->fine_amount,
                'notes' => $borrowRecord->notes,
            ],
            'options' => $this->getBorrowOptions($borrowRecord),
        ]);
    }

    public function update(LibraryBorrowRecordRequest $request, BorrowRecord $borrowRecord): RedirectResponse
    {
        Gate::authorize('update', $borrowRecord);

        $validated = $this->normalizeBorrowRecordData($request->validated());

        $updated = DB::transaction(function () use ($borrowRecord, $validated): bool {
            $lockedRecord = BorrowRecord::query()
                ->whereKey($borrowRecord->id)
                ->lockForUpdate()
                ->firstOrFail();

            $originalBookId = (int) $lockedRecord->book_id;
            $originalStatus = (string) $lockedRecord->status;
            $targetBookId = (int) $validated['book_id'];

            $bookIds = array_values(array_unique([$originalBookId, $targetBookId]));
            sort($bookIds);

            $lockedBooks = Book::query()
                ->whereIn('id', $bookIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $newBook = $lockedBooks->get($targetBookId);

            if (! $newBook instanceof Book) {
                return false;
            }

            if ($originalBook = $lockedBooks->get($originalBookId)) {
                $lockedRecord->setRelation('book', $originalBook);
            }

            if (! $this->stockService->canUpdateBorrow($lockedRecord, $newBook, $validated['status'])) {
                return false;
            }

            $lockedRecord->update($validated);
            $lockedRecord->setRelation('book', $newBook);
            $this->stockService->recordUpdated($lockedRecord, $originalBookId, $originalStatus);

            return true;
        });

        if (! $updated) {
            return back()->with('flash', [
                'type' => 'error',
                'message' => 'This book has no available copies left.',
            ]);
        }

        return redirect()
            ->route('administrators.library.borrow-records.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Borrow record updated.',
            ]);
    }

    public function destroy(BorrowRecord $borrowRecord): RedirectResponse
    {
        Gate::authorize('delete', $borrowRecord);

        DB::transaction(function () use ($borrowRecord): void {
            $lockedRecord = BorrowRecord::query()
                ->whereKey($borrowRecord->id)
                ->lockForUpdate()
                ->firstOrFail();

            $book = Book::query()
                ->whereKey($lockedRecord->book_id)
                ->lockForUpdate()
                ->first();

            if ($book instanceof Book) {
                $lockedRecord->setRelation('book', $book);
            }

            $lockedRecord->delete();
            $this->stockService->recordDeleted($lockedRecord);
        });

        return redirect()
            ->route('administrators.library.borrow-records.index')
            ->with('flash', [
                'type' => 'success',
                'message' => 'Borrow record deleted.',
            ]);
    }

    private function normalizeBorrowRecordData(array $validated): array
    {
        if ($validated['status'] === 'returned') {
            $validated['returned_at'] ??= now()->toDateTimeString();
        } else {
            $validated['returned_at'] = null;
        }

        return $validated;
    }

    private function getBorrowOptions(?BorrowRecord $record = null): array
    {
        $books = Book::query()
            ->select(['id', 'title', 'available_copies'])
            ->where('format', '!=', BookFormat::Ebook->value)
            ->orderBy('title')
            ->limit(50)
            ->get();

        if ($record instanceof BorrowRecord && ! $books->contains('id', $record->book_id)) {
            $selectedBook = Book::query()->select(['id', 'title', 'available_copies'])->find($record->book_id);
            if ($selectedBook instanceof Book) {
                $books->prepend($selectedBook);
            }
        }

        $users = User::query()
            ->select(['id', 'name', 'email'])
            ->orderBy('name')
            ->limit(50)
            ->get();

        if ($record instanceof BorrowRecord && ! $users->contains('id', $record->user_id)) {
            $selectedUser = User::query()->select(['id', 'name', 'email'])->find($record->user_id);
            if ($selectedUser instanceof User) {
                $users->prepend($selectedUser);
            }
        }

        return [
            'books' => $books
                ->map(fn (Book $book): array => [
                    'value' => $book->id,
                    'label' => $book->title,
                    'available_copies' => $book->available_copies,
                ])
                ->values()
                ->all(),
            'users' => $users
                ->map(fn (User $user): array => [
                    'value' => $user->id,
                    'label' => $user->name,
                    'email' => $user->email,
                ])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => 'borrowed', 'label' => 'Borrowed'],
                ['value' => 'returned', 'label' => 'Returned'],
                ['value' => 'lost', 'label' => 'Lost'],
            ],
        ];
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
