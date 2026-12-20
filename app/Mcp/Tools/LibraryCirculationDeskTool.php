<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\CirculationDeskService;
use Modules\LibrarySystem\Services\CirculationPolicyService;
use Modules\LibrarySystem\Services\LibraryFineService;

#[Name('library-circulation-desk-tool')]
#[Description('School-scoped library circulation desk: lookup patrons/items, preview checkout eligibility or overdue fines, checkout, checkin, renew, or settle/waive fines (Admin/Librarian only).')]
#[IsDestructive]
#[ReadOnlyActions(['lookup_patron', 'lookup_item', 'preview_checkout', 'preview_checkin'])]
final class LibraryCirculationDeskTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:BorrowRecord', 'Create:BorrowRecord', 'Update:BorrowRecord']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'lookup_patron')));
        $isReadOnly = in_array($rawAction, ['lookup_patron', 'lookup_item', 'preview_checkout', 'preview_checkin'], true);

        $librarian = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnly);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in([
                'lookup_patron', 'lookup_item', 'preview_checkout', 'checkout',
                'preview_checkin', 'checkin', 'renew', 'record_fine_payment', 'waive_fine',
            ])],
            'query' => ['nullable', 'string', 'max:150'],
            'patron_user_id' => ['nullable', 'integer', 'min:1'],
            'book_id' => ['nullable', 'integer', 'min:1'],
            'copy_id' => ['nullable', 'integer', 'min:1'],
            'borrow_record_id' => ['nullable', 'integer', 'min:1'],
            'fine_id' => ['nullable', 'integer', 'min:1'],
            'condition' => ['nullable', 'string', Rule::in(['new', 'good', 'fair', 'poor', 'damaged'])],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:100000'],
            'reference' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'override_policy' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'lookup_patron' => $this->lookupPatron($librarian, $school, $validated),
            'lookup_item' => $this->lookupItem($librarian, $school, $validated),
            'preview_checkout' => $this->previewCheckout($librarian, $school, $validated),
            'checkout' => $this->checkout($librarian, $school, $validated),
            'preview_checkin' => $this->previewCheckin($librarian, $school, $validated),
            'checkin' => $this->checkin($librarian, $school, $validated),
            'renew' => $this->renew($librarian, $school, $validated),
            'record_fine_payment' => $this->recordFinePayment($librarian, $school, $validated),
            'waive_fine' => $this->waiveFine($librarian, $school, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum([
                'lookup_patron', 'lookup_item', 'preview_checkout', 'checkout',
                'preview_checkin', 'checkin', 'renew', 'record_fine_payment', 'waive_fine',
            ])->required(),
            'query' => $schema->string()->max(150)->description('Patron name/email/ID or item barcode/accession/ISBN.'),
            'patron_user_id' => $schema->integer()->min(1)->description('Patron user ID in the active school.'),
            'book_id' => $schema->integer()->min(1)->description('Book ID in the active school.'),
            'copy_id' => $schema->integer()->min(1)->description('Optional specific copy ID in the active school.'),
            'borrow_record_id' => $schema->integer()->min(1)->description('Borrow record ID for checkin/renew.'),
            'fine_id' => $schema->integer()->min(1)->description('LibraryFine ID for payment/waive.'),
            'condition' => $schema->string()->enum(['new', 'good', 'fair', 'poor', 'damaged'])->description('Returned copy condition for checkin.'),
            'amount' => $schema->number()->description('Fine payment amount for record_fine_payment.'),
            'reference' => $schema->string()->max(100)->description('Payment receipt/reference number.'),
            'reason' => $schema->string()->max(500)->description('Reason for fine waiver or policy override.'),
            'notes' => $schema->string()->max(1000)->description('Optional circulation desk notes.'),
            'override_policy' => $schema->boolean()->description('Override circulation policy limit when explicitly approved.'),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for all mutating actions.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function lookupPatron(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($librarian, ['ViewAny:BorrowRecord', 'Create:BorrowRecord'], 'You are not permitted to look up library patrons.');

        $patron = isset($validated['patron_user_id'])
            ? $this->findSchoolPatron((int) $validated['patron_user_id'], $school)
            : $this->searchSchoolPatron((string) ($validated['query'] ?? ''), $school);

        $dossier = app(CirculationDeskService::class)->buildPatronDossier($patron);

        return Response::structured([
            'school_id' => $school->id,
            'patron' => [
                'user_id' => $patron->id,
                'name' => $patron->name,
                'role' => $patron->role->value,
            ],
            'dossier' => $dossier,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function lookupItem(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($librarian, ['ViewAny:Book', 'ViewAny:BorrowRecord'], 'You are not permitted to look up library items.');
        $q = mb_trim((string) ($validated['query'] ?? ''));
        if ($q === '') {
            throw new InvalidArgumentException('A query (barcode, accession number, or ISBN) is required.');
        }

        $copy = BookCopy::query()
            ->where('school_id', $school->id)
            ->with(['book', 'activeBorrowRecord.user'])
            ->where(function (Builder $b) use ($q): void {
                $b->where('barcode', $q)->orWhere('accession_number', $q);
            })
            ->first();

        if ($copy instanceof BookCopy) {
            return Response::structured([
                'found' => true,
                'match_type' => 'copy',
                'copy' => [
                    'id' => $copy->id,
                    'book_id' => $copy->book_id,
                    'book_title' => $copy->book?->title,
                    'barcode' => $copy->barcode,
                    'accession_number' => $copy->accession_number,
                    'status' => $copy->status,
                    'condition' => $copy->condition,
                    'active_borrow_record_id' => $copy->activeBorrowRecord?->id,
                ],
            ]);
        }

        $book = Book::query()
            ->where('school_id', $school->id)
            ->where(function (Builder $b) use ($q): void {
                $b->where('isbn', $q)->orWhere('accession_number', $q)->orWhere('call_number', $q);
            })
            ->first();

        return Response::structured([
            'found' => $book instanceof Book,
            'match_type' => $book instanceof Book ? 'book' : null,
            'book' => $book instanceof Book ? [
                'id' => $book->id,
                'title' => $book->title,
                'isbn' => $book->isbn,
                'available_copies' => (int) $book->available_copies,
                'total_copies' => (int) $book->total_copies,
            ] : null,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function previewCheckout(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($librarian, ['Create:BorrowRecord', 'ViewAny:BorrowRecord'], 'You are not permitted to preview checkouts.');
        $patron = $this->findSchoolPatron((int) ($validated['patron_user_id'] ?? 0), $school);
        $book = $this->findSchoolBook($school->id, (int) ($validated['book_id'] ?? 0));
        $copy = isset($validated['copy_id']) ? $this->findSchoolCopy($school->id, $book->id, (int) $validated['copy_id']) : null;

        $eligibility = app(CirculationPolicyService::class)->evaluateBorrowerEligibility($patron, $book, $copy);

        return Response::structured([
            'preview' => true,
            'requires_confirmation' => true,
            'patron' => ['user_id' => $patron->id, 'name' => $patron->name],
            'book' => ['id' => $book->id, 'title' => $book->title, 'available_copies' => (int) $book->available_copies],
            'copy_id' => $copy?->id,
            'eligibility' => $eligibility,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function checkout(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requirePermission($librarian, 'Create:BorrowRecord', 'You are not permitted to check out books.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Checkout requires confirm=true after running preview_checkout.');
        }

        $patron = $this->findSchoolPatron((int) ($validated['patron_user_id'] ?? 0), $school);
        $book = $this->findSchoolBook($school->id, (int) ($validated['book_id'] ?? 0));
        $copy = isset($validated['copy_id']) ? $this->findSchoolCopy($school->id, $book->id, (int) $validated['copy_id']) : null;

        $record = app(CirculationDeskService::class)->checkout(
            patron: $patron,
            book: $book,
            copy: $copy,
            librarian: $librarian,
            overridePolicy: $this->parseBoolean($validated['override_policy'] ?? false),
            overrideReason: $validated['reason'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        return Response::structured([
            'checked_out' => true,
            'borrow_record_id' => $record->id,
            'book_id' => $record->book_id,
            'copy_id' => $record->book_copy_id,
            'patron_user_id' => $record->user_id,
            'due_date' => $record->due_date?->toIso8601String(),
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function previewCheckin(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($librarian, ['Update:BorrowRecord', 'ViewAny:BorrowRecord'], 'You are not permitted to preview check-ins.');
        $record = $this->findSchoolBorrowRecord($school->id, (int) ($validated['borrow_record_id'] ?? 0));
        $fineEstimate = app(CirculationPolicyService::class)->calculateOverdueFine($record);

        return Response::structured([
            'preview' => true,
            'requires_confirmation' => true,
            'borrow_record_id' => $record->id,
            'book_title' => $record->book?->title,
            'due_date' => $record->due_date?->toIso8601String(),
            'already_returned' => $record->returned_at !== null,
            'overdue_fine_estimate' => $fineEstimate,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function checkin(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requirePermission($librarian, 'Update:BorrowRecord', 'You are not permitted to check in books.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Check-in requires confirm=true.');
        }

        $record = $this->findSchoolBorrowRecord($school->id, (int) ($validated['borrow_record_id'] ?? 0));
        $result = app(CirculationDeskService::class)->checkin(
            record: $record,
            librarian: $librarian,
            condition: $validated['condition'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        return Response::structured([
            'checked_in' => true,
            'borrow_record_id' => $record->id,
            'result' => [
                'fine_assessed' => isset($result['fine']) ? (float) $result['fine']->amount : 0.0,
                'assigned_hold_id' => isset($result['assigned_hold']) ? $result['assigned_hold']->id : null,
            ],
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function renew(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requirePermission($librarian, 'Update:BorrowRecord', 'You are not permitted to renew loans.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Loan renewal requires confirm=true.');
        }

        $record = $this->findSchoolBorrowRecord($school->id, (int) ($validated['borrow_record_id'] ?? 0));
        $renewed = app(CirculationDeskService::class)->renew(
            record: $record,
            librarian: $librarian,
            overridePolicy: $this->parseBoolean($validated['override_policy'] ?? false),
            overrideReason: $validated['reason'] ?? null,
        );

        return Response::structured([
            'renewed' => true,
            'borrow_record_id' => $renewed->id,
            'new_due_date' => $renewed->due_date?->toIso8601String(),
            'renewals_count' => (int) $renewed->renewals_count,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function recordFinePayment(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requirePermission($librarian, 'Update:BorrowRecord', 'You are not permitted to settle library fines.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Recording a fine payment requires confirm=true.');
        }

        $fine = $this->findSchoolFine($school->id, (int) ($validated['fine_id'] ?? 0));
        $amount = (float) ($validated['amount'] ?? 0);
        if (! $this->isNonNegativeFiniteNumber($amount) || $amount <= 0) {
            throw new InvalidArgumentException('A positive payment amount is required.');
        }

        $updated = app(LibraryFineService::class)->recordPayment(
            fine: $fine,
            amount: $amount,
            actor: $librarian,
            reference: $validated['reference'] ?? null,
            notes: $validated['notes'] ?? null,
        );

        return Response::structured([
            'payment_recorded' => true,
            'fine_id' => $updated->id,
            'status' => $updated->status,
            'amount' => (float) $updated->amount,
            'amount_paid' => (float) $updated->amount_paid,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function waiveFine(User $librarian, School $school, array $validated): ResponseFactory
    {
        $this->requirePermission($librarian, 'Update:BorrowRecord', 'You are not permitted to waive library fines.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Waiving a fine requires confirm=true.');
        }

        $fine = $this->findSchoolFine($school->id, (int) ($validated['fine_id'] ?? 0));
        $reason = mb_trim((string) ($validated['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('A waiver reason is required.');
        }

        $updated = app(LibraryFineService::class)->waiveFine($fine, $librarian, $reason);

        return Response::structured([
            'waived' => true,
            'fine_id' => $updated->id,
            'status' => $updated->status,
        ]);
    }

    private function findSchoolPatron(int $userId, School $school): User
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A valid patron_user_id is required.');
        }

        $patron = User::query()->whereKey($userId)->where('school_id', $school->id)->first();
        if (! $patron instanceof User) {
            throw new AuthorizationException("Patron #{$userId} was not found in the active school.");
        }

        return $patron;
    }

    private function searchSchoolPatron(string $query, School $school): User
    {
        $trimmed = mb_trim($query);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Provide either patron_user_id or query.');
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $trimmed).'%';
        $patron = User::query()
            ->where('school_id', $school->id)
            ->where(function (Builder $b) use ($trimmed, $like): void {
                if (ctype_digit($trimmed)) {
                    $b->orWhereKey((int) $trimmed);
                }
                $b->orWhere('email', $trimmed)->orWhere('name', 'like', $like);
            })
            ->first();

        if (! $patron instanceof User) {
            throw new AuthorizationException('No matching patron was found in the active school.');
        }

        return $patron;
    }

    private function findSchoolBook(int $schoolId, int $bookId): Book
    {
        if ($bookId <= 0) {
            throw new InvalidArgumentException('A valid book_id is required.');
        }

        $book = Book::query()->where('school_id', $schoolId)->whereKey($bookId)->first();
        if (! $book instanceof Book) {
            throw new AuthorizationException("Book #{$bookId} was not found in the active school.");
        }

        return $book;
    }

    private function findSchoolCopy(int $schoolId, int $bookId, int $copyId): BookCopy
    {
        $copy = BookCopy::query()->where('school_id', $schoolId)->where('book_id', $bookId)->whereKey($copyId)->first();
        if (! $copy instanceof BookCopy) {
            throw new AuthorizationException("Book copy #{$copyId} was not found for book #{$bookId} in the active school.");
        }

        return $copy;
    }

    private function findSchoolBorrowRecord(int $schoolId, int $borrowRecordId): BorrowRecord
    {
        if ($borrowRecordId <= 0) {
            throw new InvalidArgumentException('A valid borrow_record_id is required.');
        }

        $record = BorrowRecord::query()->where('school_id', $schoolId)->with('book')->whereKey($borrowRecordId)->first();
        if (! $record instanceof BorrowRecord) {
            throw new AuthorizationException("Borrow record #{$borrowRecordId} was not found in the active school.");
        }

        return $record;
    }

    private function findSchoolFine(int $schoolId, int $fineId): LibraryFine
    {
        if ($fineId <= 0) {
            throw new InvalidArgumentException('A valid fine_id is required.');
        }

        $fine = LibraryFine::query()->where('school_id', $schoolId)->whereKey($fineId)->first();
        if (! $fine instanceof LibraryFine) {
            throw new AuthorizationException("Library fine #{$fineId} was not found in the active school.");
        }

        return $fine;
    }
}
