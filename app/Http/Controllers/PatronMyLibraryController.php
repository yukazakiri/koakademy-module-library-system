<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\CirculationDeskService;
use Modules\LibrarySystem\Services\CirculationPolicyService;
use Modules\LibrarySystem\Services\HoldReservationService;
use Modules\LibrarySystem\Services\LibraryClearanceHoldService;
use Modules\LibrarySystem\Services\LibraryFineService;
use RuntimeException;

final class PatronMyLibraryController extends Controller
{
    public function __construct(
        private readonly CirculationDeskService $desk,
        private readonly CirculationPolicyService $policyService,
        private readonly LibraryFineService $fineService,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
        private readonly HoldReservationService $holdService,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $policy = $this->policyService->policyFor($user);
        $unpaidFines = $this->fineService->openBalanceForUser($user);
        $clearanceHolds = $this->clearanceHoldService->activeLibraryHoldsForUser($user);

        $activeLoans = BorrowRecord::query()
            ->with([
                'book:id,title,isbn,call_number,material_type',
                'bookCopy:id,accession_number,barcode,shelf_location,material_type',
            ])
            ->where('user_id', $user->id)
            ->where('status', 'borrowed')
            ->orderBy('due_date')
            ->get()
            ->map(function (BorrowRecord $record) use ($user, $policy, $unpaidFines, $clearanceHolds): array {
                $record->setRelation('user', $user);
                $materialType = $record->bookCopy?->resolvedMaterialType()->value
                    ?? $record->book?->resolvedMaterialType()->value
                    ?? 'default';
                $loanPolicy = $this->policyService->policyFor($user, $materialType);
                $finePreview = $this->policyService->calculateOverdueFine($record);
                $hasHoldQueue = $record->book instanceof Book
                    && $this->holdService->hasActiveHoldBlockingRenewal($record->book, $user->id);

                $blockReason = null;
                if ($record->isOverdue()) {
                    $blockReason = 'Overdue loans must be renewed or returned at the circulation desk.';
                } elseif ((int) $record->renewals_count >= $loanPolicy->max_renewals) {
                    $blockReason = sprintf('Maximum renewals reached (%d of %d).', (int) $record->renewals_count, $loanPolicy->max_renewals);
                } elseif ($hasHoldQueue) {
                    $blockReason = 'Another patron is waiting in the hold queue for this title.';
                } elseif ($unpaidFines > 0 && $unpaidFines >= (float) $loanPolicy->max_unpaid_fines) {
                    $blockReason = sprintf('Unpaid fines (%.2f) exceed the self-renewal threshold.', $unpaidFines);
                } elseif ($clearanceHolds !== []) {
                    $blockReason = 'Active library clearance hold prevents self-service renewal.';
                }

                return [
                    'id' => $record->id,
                    'book_id' => $record->book_id,
                    'book_title' => $record->book?->title ?? 'Unknown Title',
                    'call_number' => $record->book?->call_number,
                    'accession_number' => $record->bookCopy?->accession_number,
                    'borrowed_at' => format_timestamp($record->borrowed_at),
                    'due_date' => format_timestamp($record->due_date),
                    'is_overdue' => $record->isOverdue(),
                    'days_overdue' => $record->days_overdue,
                    'accrued_fine' => $finePreview['amount'],
                    'renewals_count' => (int) $record->renewals_count,
                    'max_renewals' => $loanPolicy->max_renewals,
                    'renewal_days' => $loanPolicy->renewal_days,
                    'has_hold_queue' => $hasHoldQueue,
                    'can_self_renew' => $blockReason === null,
                    'renew_block_reason' => $blockReason,
                ];
            })
            ->values();

        $holds = Schema::hasTable('library_book_holds')
            ? BookHold::query()
                ->with(['book:id,title,call_number,location', 'bookCopy:id,accession_number,shelf_location'])
                ->where('user_id', $user->id)
                ->orderByRaw("CASE WHEN status = 'ready' THEN 0 WHEN status = 'queued' THEN 1 ELSE 2 END")
                ->orderByDesc('placed_at')
                ->limit(30)
                ->get()
                ->map(fn (BookHold $hold): array => [
                    'id' => $hold->id,
                    'book_id' => $hold->book_id,
                    'book_title' => $hold->book?->title ?? 'Unknown Title',
                    'call_number' => $hold->book?->call_number,
                    'accession_number' => $hold->bookCopy?->accession_number,
                    'shelf_location' => $hold->bookCopy?->shelf_location ?? $hold->book?->location,
                    'status' => $hold->resolvedStatus()->value,
                    'status_label' => $hold->resolvedStatus()->label(),
                    'is_active' => $hold->isActive(),
                    'queue_position' => $hold->queue_position,
                    'placed_at' => format_timestamp($hold->placed_at),
                    'ready_at' => format_timestamp($hold->ready_at),
                    'expires_at' => format_timestamp($hold->expires_at),
                    'fulfilled_at' => format_timestamp($hold->fulfilled_at),
                    'cancelled_at' => format_timestamp($hold->cancelled_at),
                ])
                ->values()
            : collect();

        $fines = Schema::hasTable('library_fines')
            ? LibraryFine::query()
                ->with(['borrowRecord.book:id,title'])
                ->where('user_id', $user->id)
                ->orderByRaw("CASE WHEN status IN ('unpaid', 'partial') THEN 0 ELSE 1 END")
                ->orderByDesc('assessed_at')
                ->limit(30)
                ->get()
                ->map(fn (LibraryFine $fine): array => [
                    'id' => $fine->id,
                    'borrow_record_id' => $fine->borrow_record_id,
                    'book_title' => $fine->borrowRecord?->book?->title,
                    'reason' => $fine->reason,
                    'amount' => (float) $fine->amount,
                    'amount_paid' => (float) $fine->amount_paid,
                    'balance' => $fine->balance(),
                    'status' => $fine->status,
                    'assessed_at' => format_timestamp($fine->assessed_at),
                    'paid_at' => format_timestamp($fine->paid_at),
                    'notes' => $fine->notes,
                ])
                ->values()
            : collect();

        $history = BorrowRecord::query()
            ->with(['book:id,title,call_number', 'bookCopy:id,accession_number'])
            ->where('user_id', $user->id)
            ->where('status', '!=', 'borrowed')
            ->orderByDesc('returned_at')
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get()
            ->map(fn (BorrowRecord $record): array => [
                'id' => $record->id,
                'book_id' => $record->book_id,
                'book_title' => $record->book?->title ?? 'Unknown Title',
                'accession_number' => $record->bookCopy?->accession_number,
                'borrowed_at' => format_timestamp($record->borrowed_at),
                'due_date' => format_timestamp($record->due_date),
                'returned_at' => format_timestamp($record->returned_at),
                'status' => $record->status,
                'renewals_count' => (int) $record->renewals_count,
            ])
            ->values();

        return Inertia::render('library/my-library', [
            'policy' => [
                'patron_group' => $policy->patron_group,
                'max_active_loans' => $policy->max_active_loans,
                'loan_days' => $policy->loan_days,
                'max_renewals' => $policy->max_renewals,
                'renewal_days' => $policy->renewal_days,
                'daily_fine_rate' => (float) $policy->daily_fine_rate,
                'max_unpaid_fines' => (float) $policy->max_unpaid_fines,
            ],
            'stats' => [
                'active_loans' => $activeLoans->count(),
                'overdue_count' => $activeLoans->where('is_overdue', true)->count(),
                'ready_pickups' => $holds->where('status', HoldStatus::Ready->value)->count(),
                'queued_holds' => $holds->where('status', HoldStatus::Queued->value)->count(),
                'unpaid_fines' => $unpaidFines,
                'history_count' => BorrowRecord::query()->where('user_id', $user->id)->where('status', '!=', 'borrowed')->count(),
                'clearance_holds' => count($clearanceHolds),
            ],
            'active_loans' => $activeLoans->all(),
            'holds' => $holds->all(),
            'fines' => $fines->all(),
            'history' => $history->all(),
            'clearance_holds' => $clearanceHolds,
            'flash' => session('flash'),
        ]);
    }

    public function renew(Request $request, BorrowRecord $borrowRecord): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless((int) $borrowRecord->user_id === (int) $user->id, 403, 'You can only renew your own loans.');

        if ($borrowRecord->isOverdue()) {
            $msg = 'Overdue loans cannot be self-renewed online. Please visit the circulation desk.';

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $msg], 422)
                : back()->with('flash', ['type' => 'error', 'message' => $msg]);
        }

        if ($this->clearanceHoldService->activeLibraryHoldsForUser($user) !== []) {
            $msg = 'Your account has an active library clearance hold and cannot self-renew loans.';

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => $msg], 422)
                : back()->with('flash', ['type' => 'error', 'message' => $msg]);
        }

        try {
            $updated = $this->desk->renew(
                record: $borrowRecord,
                librarian: $user,
                overridePolicy: false,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = sprintf('Loan renewed! New due date: %s.', $updated->due_date?->toFormattedDateString() ?? '');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'due_date' => format_timestamp($updated->due_date),
                'renewals_count' => (int) $updated->renewals_count,
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }
}
