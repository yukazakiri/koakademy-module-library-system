<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\CirculationDeskService;
use Modules\LibrarySystem\Services\LibraryClearanceHoldService;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class AdministratorLibraryCirculationController extends Controller
{
    public function __construct(
        private readonly CirculationDeskService $desk,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $stats = [
            'active_loans' => BorrowRecord::query()->where('status', 'borrowed')->count(),
            'due_today' => BorrowRecord::query()
                ->where('status', 'borrowed')
                ->whereDate('due_date', today())
                ->count(),
            'overdue' => BorrowRecord::query()
                ->where('status', 'borrowed')
                ->where('due_date', '<', now())
                ->count(),
            'open_fines_total' => round((float) LibraryFine::query()
                ->open()
                ->get(['status', 'amount', 'amount_paid'])
                ->sum(fn (LibraryFine $fine): float => $fine->balance()), 2),
            'ready_pickups' => Schema::hasTable('library_book_holds')
                ? BookHold::query()->ready()->count()
                : 0,
        ];

        $recentActivity = BorrowRecord::query()
            ->with(['book:id,title', 'bookCopy:id,accession_number,barcode', 'user:id,name,email'])
            ->orderByDesc('updated_at')
            ->limit(12)
            ->get()
            ->map(fn (BorrowRecord $record): array => [
                'id' => $record->id,
                'book_title' => $record->book?->title ?? 'Unknown',
                'accession_number' => $record->bookCopy?->accession_number,
                'borrower_name' => $record->user?->name ?? 'Unknown',
                'status' => $record->status,
                'is_overdue' => $record->isOverdue(),
                'days_overdue' => $record->days_overdue,
                'due_date' => format_timestamp($record->due_date),
                'returned_at' => format_timestamp($record->returned_at),
            ])
            ->values();

        return Inertia::render('administrators/library/circulation/index', [
            'user' => $this->getUserProps(),
            'stats' => $stats,
            'recent_activity' => $recentActivity,
            'conditions' => collect(CopyCondition::cases())
                ->map(fn (CopyCondition $condition): array => ['value' => $condition->value, 'label' => $condition->label()])
                ->values()
                ->all(),
            'flash' => session('flash'),
        ]);
    }

    public function lookupPatron(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $query = mb_trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json(['message' => 'Enter a Student ID, Digital ID QR, email, or name.'], 422);
        }

        $dossier = $this->desk->lookupPatron($query);
        if ($dossier === null) {
            return response()->json(['message' => 'No matching patron found.'], 404);
        }

        return response()->json(['patron' => $dossier]);
    }

    public function lookupItem(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $query = mb_trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json(['message' => 'Scan a copy barcode, accession number, ISBN, or enter a title.'], 422);
        }

        $item = $this->desk->lookupItem($query);
        if ($item === null) {
            return response()->json(['message' => 'No matching physical book or copy found.'], 404);
        }

        return response()->json(['item' => $item]);
    }

    public function checkout(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BorrowRecord::class);

        $librarian = $request->user();
        abort_unless($librarian instanceof User, 401);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'book_id' => ['required', 'integer', 'exists:library_books,id'],
            'book_copy_id' => ['nullable', 'integer', 'exists:library_book_copies,id'],
            'due_date' => ['nullable', 'date', 'after:now'],
            'override_policy' => ['boolean'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $patron = User::query()->findOrFail($validated['user_id']);
        $book = Book::query()->findOrFail($validated['book_id']);
        $copy = isset($validated['book_copy_id']) ? BookCopy::query()->find($validated['book_copy_id']) : null;

        try {
            $record = $this->desk->checkout(
                patron: $patron,
                book: $book,
                copy: $copy,
                librarian: $librarian,
                overridePolicy: (bool) ($validated['override_policy'] ?? false),
                overrideReason: $validated['override_reason'] ?? null,
                customDueDate: isset($validated['due_date']) ? Carbon::parse((string) $validated['due_date']) : null,
                notes: $validated['notes'] ?? null,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'record_id' => $record->id,
                'due_date' => format_timestamp($record->due_date),
                'patron' => $this->desk->buildPatronDossier($patron),
                'message' => sprintf('Checked out "%s" to %s.', $book->title, $patron->name),
            ], 201);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => sprintf('Checked out "%s" to %s.', $book->title, $patron->name),
        ]);
    }

    public function checkin(Request $request, BorrowRecord $borrowRecord): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $borrowRecord);

        $librarian = $request->user();
        abort_unless($librarian instanceof User, 401);

        $validated = $request->validate([
            'condition' => ['nullable', Rule::enum(CopyCondition::class)],
            'assess_overdue_fine' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->desk->checkin(
                record: $borrowRecord,
                librarian: $librarian,
                condition: $validated['condition'] ?? null,
                assessOverdueFine: $request->has('assess_overdue_fine') ? $request->boolean('assess_overdue_fine') : true,
                notes: $validated['notes'] ?? null,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $fineMessage = $result['fine'] !== null
            ? sprintf(' Overdue fine of %.2f assessed.', (float) $result['fine']->amount)
            : '';
        $holdMessage = $result['holds_released'] > 0
            ? sprintf(' %d clearance hold(s) auto-released.', $result['holds_released'])
            : '';
        $assignedHold = $result['assigned_hold'] ?? null;
        $assignedMessage = $assignedHold instanceof BookHold
            ? sprintf(
                ' Hold assigned! Set aside for %s (pickup until %s).',
                $assignedHold->user?->name ?? 'waiting patron',
                $assignedHold->expires_at?->toFormattedDateString() ?? 'pickup deadline',
            )
            : '';
        $message = 'Book checked in successfully.'.$fineMessage.$holdMessage.$assignedMessage;

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'fine' => $result['fine'] ? [
                    'id' => $result['fine']->id,
                    'amount' => (float) $result['fine']->amount,
                ] : null,
                'holds_released' => $result['holds_released'],
                'assigned_hold' => $assignedHold instanceof BookHold ? [
                    'id' => $assignedHold->id,
                    'patron_id' => $assignedHold->user_id,
                    'patron_name' => $assignedHold->user?->name,
                    'accession_number' => $assignedHold->bookCopy?->accession_number,
                    'expires_at' => format_timestamp($assignedHold->expires_at),
                ] : null,
                'patron' => $result['record']->user instanceof User
                    ? $this->desk->buildPatronDossier($result['record']->user)
                    : null,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function renew(Request $request, BorrowRecord $borrowRecord): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $borrowRecord);

        $librarian = $request->user();
        abort_unless($librarian instanceof User, 401);

        $validated = $request->validate([
            'override_policy' => ['boolean'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $this->desk->renew(
                record: $borrowRecord,
                librarian: $librarian,
                overridePolicy: (bool) ($validated['override_policy'] ?? false),
                overrideReason: $validated['override_reason'] ?? null,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = sprintf('Loan renewed. New due date: %s.', $updated->due_date?->toFormattedDateString() ?? '');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'due_date' => format_timestamp($updated->due_date),
                'renewals_count' => $updated->renewals_count,
                'patron' => $updated->user instanceof User
                    ? $this->desk->buildPatronDossier($updated->user)
                    : null,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function markLost(Request $request, BorrowRecord $borrowRecord): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $borrowRecord);

        $librarian = $request->user();
        abort_unless($librarian instanceof User, 401);

        $validated = $request->validate([
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->desk->markLost(
                record: $borrowRecord,
                librarian: $librarian,
                feeAmount: isset($validated['fee_amount']) ? (float) $validated['fee_amount'] : null,
                notes: $validated['notes'] ?? null,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = 'Loan marked as lost.';
        if ($result['fine'] !== null) {
            $message .= sprintf(' Replacement fee of %.2f assessed.', (float) $result['fine']->amount);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'patron' => $result['record']->user instanceof User
                    ? $this->desk->buildPatronDossier($result['record']->user)
                    : null,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function placeHold(Request $request, User $patron): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'blocks_enrollment' => ['boolean'],
            'blocks_add_drop' => ['boolean'],
            'blocks_grade_release' => ['boolean'],
        ]);

        try {
            $hold = $this->clearanceHoldService->placeLibraryHoldForUser(
                patron: $patron,
                actor: $actor,
                reason: (string) $validated['reason'],
                title: $validated['title'] ?? null,
                blocksEnrollment: $request->has('blocks_enrollment') ? $request->boolean('blocks_enrollment') : true,
                blocksAddDrop: (bool) ($validated['blocks_add_drop'] ?? false),
                blocksGradeRelease: (bool) ($validated['blocks_grade_release'] ?? false),
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = sprintf('Library clearance hold placed on %s.', $patron->name);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'hold_id' => $hold->id,
                'message' => $message,
                'patron' => $this->desk->buildPatronDossier($patron),
            ], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function releaseHolds(Request $request, User $patron): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $count = $this->clearanceHoldService->releaseLibraryHoldsForUser(
            patron: $patron,
            actor: $actor,
            notes: $validated['notes'] ?? null,
        );

        $message = $count > 0
            ? sprintf('Released %d active library hold(s) for %s.', $count, $patron->name)
            : 'No active library holds found for this patron.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'released_count' => $count,
                'message' => $message,
                'patron' => $this->desk->buildPatronDossier($patron),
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
