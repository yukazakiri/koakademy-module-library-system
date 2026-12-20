<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\LibraryClearanceHoldService;
use Modules\LibrarySystem\Services\LibraryFineService;

#[Name('library-my-account-tool')]
#[Description('View active library loans, overdue status, holds, open fines, and library clearance holds. Students and faculty strictly see their own account; librarians/admins may inspect a patron in the active school.')]
#[IsReadOnly]
final class LibraryMyAccountTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $caller = $this->requireRead($request);
        $school = $this->school();

        $validated = $request->validate([
            'patron_user_id' => ['nullable', 'integer', 'min:1'],
            'include_history' => ['nullable', 'boolean'],
        ]);

        $targetUser = $caller;
        if (isset($validated['patron_user_id']) && (int) $validated['patron_user_id'] !== (int) $caller->id) {
            if (! $caller->isMcpAdmin()) {
                throw new AuthorizationException('You can only inspect your own library account.');
            }

            $targetUser = $this->resolveSchoolPatron((int) $validated['patron_user_id'], $school);
        }

        $includeHistory = $this->parseBoolean($validated['include_history'] ?? false);

        $loansQuery = BorrowRecord::query()
            ->where('school_id', $school->id)
            ->where('user_id', $targetUser->id)
            ->with(['book', 'bookCopy'])
            ->latest('borrowed_at');

        if (! $includeHistory) {
            $loansQuery->whereNull('returned_at');
        }

        $loans = $loansQuery->limit(30)->get()->map(static fn (BorrowRecord $record): array => [
            'borrow_record_id' => $record->id,
            'book_id' => $record->book_id,
            'book_title' => $record->book?->title,
            'copy_barcode' => $record->bookCopy?->barcode,
            'status' => $record->status,
            'borrowed_at' => $record->borrowed_at?->toIso8601String(),
            'due_date' => $record->due_date?->toIso8601String(),
            'returned_at' => $record->returned_at?->toIso8601String(),
            'is_overdue' => $record->returned_at === null && $record->due_date !== null && $record->due_date->isPast(),
            'renewals_count' => (int) $record->renewals_count,
            'fine_amount' => (float) ($record->fine_amount ?? 0),
        ])->values()->all();

        $holds = BookHold::query()
            ->where('school_id', $school->id)
            ->where('user_id', $targetUser->id)
            ->whereIn('status', ['queued', 'ready'])
            ->with('book')
            ->orderBy('queue_position')
            ->get()
            ->map(static fn (BookHold $hold): array => [
                'hold_id' => $hold->id,
                'book_id' => $hold->book_id,
                'book_title' => $hold->book?->title,
                'status' => $hold->status,
                'queue_position' => $hold->queue_position,
                'placed_at' => $hold->placed_at?->toIso8601String(),
                'ready_at' => $hold->ready_at?->toIso8601String(),
                'expires_at' => $hold->expires_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $openFines = LibraryFine::query()
            ->where('school_id', $school->id)
            ->where('user_id', $targetUser->id)
            ->open()
            ->get()
            ->map(static fn (LibraryFine $fine): array => [
                'fine_id' => $fine->id,
                'borrow_record_id' => $fine->borrow_record_id,
                'reason' => $fine->reason,
                'amount' => (float) $fine->amount,
                'amount_paid' => (float) $fine->amount_paid,
                'balance' => round(max(0.0, (float) $fine->amount - (float) $fine->amount_paid), 2),
                'status' => $fine->status,
                'assessed_at' => $fine->assessed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $clearanceHolds = app(LibraryClearanceHoldService::class)->activeLibraryHoldsForUser($targetUser);

        return Response::structured([
            'school_id' => $school->id,
            'patron' => [
                'user_id' => $targetUser->id,
                'name' => $targetUser->name,
                'role' => $targetUser->role->value,
            ],
            'loans_count' => count($loans),
            'loans' => $loans,
            'active_holds_count' => count($holds),
            'active_holds' => $holds,
            'open_fines_balance' => round(app(LibraryFineService::class)->openBalanceForUser($targetUser), 2),
            'open_fines' => $openFines,
            'clearance_holds' => $clearanceHolds,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'patron_user_id' => $schema->integer()->min(1)->description('Optional patron user ID within the active school (Librarians/Admins only; ignored/denied for self-scoped personas).'),
            'include_history' => $schema->boolean()->description('Include returned borrow records (defaults to false).'),
        ];
    }

    private function resolveSchoolPatron(int $userId, School $school): User
    {
        $patron = User::query()
            ->whereKey($userId)
            ->where('school_id', $school->id)
            ->first();

        if (! $patron instanceof User) {
            throw new AuthorizationException("Patron user #{$userId} was not found in the active school.");
        }

        return $patron;
    }
}
