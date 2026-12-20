<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Services\HoldReservationService;

#[Name('library-manage-holds-tool')]
#[Description('List, place, or cancel library book holds within the active school. Students and faculty strictly manage their own holds (student mutations require opt-in student self-service); admins/librarians can manage any in-school patron hold.')]
#[IsDestructive]
#[ReadOnlyActions(['list'])]
final class LibraryManageHoldsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'list')));

        if ($rawAction === 'list') {
            $caller = $this->requireRead($request);
            $school = $this->school();
        } else {
            $caller = $this->user($request);
            if ($caller->isStudentRole()) {
                ['user' => $caller] = $this->requireStudentSelfService($request);
            } elseif ($caller->isFaculty()) {
                ['user' => $caller] = $this->requireFacultyWrite($request);
            } else {
                $caller = $this->requireAdminWrite($request);
            }
            $school = $this->school(forMutation: true);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['list', 'place', 'cancel'])],
            'book_id' => ['nullable', 'integer', 'min:1'],
            'hold_id' => ['nullable', 'integer', 'min:1'],
            'patron_user_id' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:500'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'list' => $this->listHolds($caller, $school->id, $validated),
            'place' => $this->placeHold($caller, $school->id, $validated),
            'cancel' => $this->cancelHold($caller, $school->id, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'place', 'cancel'])->required(),
            'book_id' => $schema->integer()->min(1)->description('Book ID in the active school (required for place; optional filter for list).'),
            'hold_id' => $schema->integer()->min(1)->description('Hold ID to cancel (required for cancel).'),
            'patron_user_id' => $schema->integer()->min(1)->description('Optional patron user ID in the active school (Admin/Librarian only).'),
            'notes' => $schema->string()->max(500)->description('Optional notes for placing or cancelling a hold.'),
            'confirm' => $schema->boolean()->description('Set true after user confirmation for place or cancel.'),
        ];
    }

    /** @param array<string, mixed> $validated */
    private function listHolds(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        $query = BookHold::query()
            ->where('school_id', $schoolId)
            ->whereIn('status', ['queued', 'ready'])
            ->with('book')
            ->orderBy('queue_position');

        if (! $caller->isMcpAdmin()) {
            $query->where('user_id', $caller->id);
        } elseif (isset($validated['patron_user_id'])) {
            $query->where('user_id', (int) $validated['patron_user_id']);
        }

        if (isset($validated['book_id'])) {
            $query->where('book_id', (int) $validated['book_id']);
        }

        $holds = $query->limit(50)->get()->map(static fn (BookHold $h): array => [
            'hold_id' => $h->id,
            'book_id' => $h->book_id,
            'book_title' => $h->book?->title,
            'user_id' => $h->user_id,
            'status' => $h->status,
            'queue_position' => $h->queue_position,
            'placed_at' => $h->placed_at?->toIso8601String(),
            'ready_at' => $h->ready_at?->toIso8601String(),
            'expires_at' => $h->expires_at?->toIso8601String(),
        ])->values()->all();

        return Response::structured([
            'school_id' => $schoolId,
            'count' => count($holds),
            'holds' => $holds,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function placeHold(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Placing a library hold requires confirm=true.');
        }

        $bookId = (int) ($validated['book_id'] ?? 0);
        if ($bookId <= 0) {
            throw new InvalidArgumentException('A valid book_id is required to place a hold.');
        }

        $book = Book::query()->where('school_id', $schoolId)->whereKey($bookId)->first();
        if (! $book instanceof Book) {
            throw new AuthorizationException("Book #{$bookId} was not found in the active school.");
        }

        $patron = $caller;
        if (isset($validated['patron_user_id']) && (int) $validated['patron_user_id'] !== (int) $caller->id) {
            if (! $caller->isMcpAdmin()) {
                throw new AuthorizationException('You can only place holds on your own account.');
            }
            $patron = User::query()->whereKey((int) $validated['patron_user_id'])->where('school_id', $schoolId)->first();
            if (! $patron instanceof User) {
                throw new AuthorizationException('Specified patron was not found in the active school.');
            }
        }

        $hold = app(HoldReservationService::class)->placeHold($patron, $book, $validated['notes'] ?? null);

        return Response::structured([
            'placed' => true,
            'hold_id' => $hold->id,
            'book_id' => $hold->book_id,
            'status' => $hold->status,
            'queue_position' => $hold->queue_position,
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function cancelHold(User $caller, int $schoolId, array $validated): ResponseFactory
    {
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Cancelling a library hold requires confirm=true.');
        }

        $holdId = (int) ($validated['hold_id'] ?? 0);
        if ($holdId <= 0) {
            throw new InvalidArgumentException('A valid hold_id is required to cancel a hold.');
        }

        $hold = BookHold::query()->where('school_id', $schoolId)->whereKey($holdId)->first();
        if (! $hold instanceof BookHold) {
            throw new AuthorizationException("Hold #{$holdId} was not found in the active school.");
        }

        if (! $caller->isMcpAdmin() && (int) $hold->user_id !== (int) $caller->id) {
            throw new AuthorizationException('You can only cancel your own library holds.');
        }

        app(HoldReservationService::class)->cancelHold($hold, $caller, $validated['notes'] ?? null);

        return Response::structured([
            'cancelled' => true,
            'hold_id' => $hold->id,
        ]);
    }
}
