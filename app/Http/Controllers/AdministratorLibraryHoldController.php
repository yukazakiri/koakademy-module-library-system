<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Services\CirculationDeskService;
use Modules\LibrarySystem\Services\HoldReservationService;
use RuntimeException;

final class AdministratorLibraryHoldController extends Controller
{
    public function __construct(
        private readonly HoldReservationService $holds,
        private readonly CirculationDeskService $desk,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', BorrowRecord::class);

        $search = mb_trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'active');

        $query = BookHold::query()
            ->with([
                'book:id,title,isbn,call_number',
                'bookCopy:id,accession_number,barcode,shelf_location',
                'user:id,name,email',
            ])
            ->when($status === 'active', fn ($q) => $q->active())
            ->when(
                $status !== 'active' && $status !== 'all' && HoldStatus::tryFrom($status) !== null,
                fn ($q) => $q->where('status', $status),
            )
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($nested) use ($search): void {
                    $nested
                        ->whereHas('book', fn ($b) => $b->whereLike('title', "%{$search}%")->orWhereLike('isbn', "%{$search}%"))
                        ->orWhereHas('user', fn ($u) => $u->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%"))
                        ->orWhereHas('bookCopy', fn ($c) => $c->whereLike('accession_number', "%{$search}%")->orWhereLike('barcode', "%{$search}%"));
                });
            })
            ->orderByRaw("CASE WHEN status = 'ready' THEN 0 WHEN status = 'queued' THEN 1 ELSE 2 END")
            ->orderBy('placed_at');

        $paginated = $query->paginate(20)->withQueryString()->through(fn (BookHold $hold): array => [
            'id' => $hold->id,
            'book_id' => $hold->book_id,
            'book_title' => $hold->book?->title ?? 'Unknown Title',
            'book_call_number' => $hold->book?->call_number,
            'book_copy_id' => $hold->book_copy_id,
            'accession_number' => $hold->bookCopy?->accession_number,
            'barcode' => $hold->bookCopy?->barcode,
            'user_id' => $hold->user_id,
            'patron_name' => $hold->user?->name ?? 'Unknown Patron',
            'patron_email' => $hold->user?->email,
            'status' => $hold->resolvedStatus()->value,
            'status_label' => $hold->resolvedStatus()->label(),
            'queue_position' => $hold->queue_position,
            'placed_at' => format_timestamp($hold->placed_at),
            'ready_at' => format_timestamp($hold->ready_at),
            'expires_at' => format_timestamp($hold->expires_at),
            'is_pickup_expired' => $hold->isPickupExpired(),
            'fulfilled_at' => format_timestamp($hold->fulfilled_at),
            'cancelled_at' => format_timestamp($hold->cancelled_at),
            'notes' => $hold->notes,
        ]);

        $stats = [
            'ready' => BookHold::query()->ready()->count(),
            'queued' => BookHold::query()->queued()->count(),
            'expired_ready' => BookHold::query()->ready()->whereNotNull('expires_at')->where('expires_at', '<=', now())->count(),
            'fulfilled_today' => BookHold::query()->where('status', HoldStatus::Fulfilled->value)->whereDate('fulfilled_at', today())->count(),
        ];

        return Inertia::render('administrators/library/holds/index', [
            'user' => $this->getUserProps(),
            'holds' => $paginated,
            'stats' => $stats,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'flash' => session('flash'),
        ]);
    }

    public function fulfill(Request $request, BookHold $hold): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BorrowRecord::class);

        $librarian = $request->user();
        abort_unless($librarian instanceof User, 401);

        $hold->loadMissing(['user', 'book', 'bookCopy']);
        if (! $hold->user instanceof User || ! $hold->book) {
            $msg = 'Unable to resolve patron or book for this hold.';

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $msg], 422)
                : back()->with('flash', ['type' => 'error', 'message' => $msg]);
        }

        if ($hold->resolvedStatus() !== HoldStatus::Ready) {
            $msg = 'Only holds marked Ready for Pickup can be fulfilled directly.';

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $msg], 422)
                : back()->with('flash', ['type' => 'error', 'message' => $msg]);
        }

        try {
            $record = $this->desk->checkout(
                patron: $hold->user,
                book: $hold->book,
                copy: $hold->bookCopy,
                librarian: $librarian,
                overridePolicy: (bool) $request->boolean('override_policy', false),
                overrideReason: $request->input('override_reason'),
                notes: 'Fulfilled from pickup hold #'.$hold->id,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = sprintf('Pickup fulfilled! Checked out "%s" to %s.', $hold->book->title, $hold->user->name);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'record_id' => $record->id,
                'message' => $message,
                'patron' => $this->desk->buildPatronDossier($hold->user),
            ], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function cancel(Request $request, BookHold $hold): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->holds->cancelHold($hold, $actor, $validated['notes'] ?? 'Cancelled by librarian.');
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = 'Hold cancelled.';
        if ($result['reassigned_hold'] instanceof BookHold) {
            $message .= sprintf(' Copy reassigned to next waiting patron (%s).', $result['reassigned_hold']->user?->name ?? 'Patron');
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'reassigned_hold_id' => $result['reassigned_hold']?->id,
                'patron' => $hold->user instanceof User ? $this->desk->buildPatronDossier($hold->user) : null,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function expireOverdue(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $summary = $this->holds->expireOverduePickupHolds();
        $message = sprintf(
            'Expired %d overdue pickup hold(s) and reassigned %d copy/copies to waiting patrons.',
            $summary['expired_count'],
            $summary['reassigned_count'],
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'expired_count' => $summary['expired_count'],
                'reassigned_count' => $summary['reassigned_count'],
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
