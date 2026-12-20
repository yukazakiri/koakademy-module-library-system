<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Models\StocktakingSession;

#[Name('library-circulation-overview-tool')]
#[Description('Get live school-scoped library operational analytics: catalog inventory, active/overdue loans, holds queue, open fines, research repository review queue, and stocktaking sessions (Admin/Librarian only).')]
#[IsReadOnly]
final class LibraryCirculationOverviewTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:BorrowRecord', 'ViewAny:Book']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['ViewAny:BorrowRecord', 'ViewAny:Book'], 'You are not permitted to view library circulation analytics.');

        $school = $this->school();

        $totalTitles = Book::query()->where('school_id', $school->id)->count();
        $totalCopies = BookCopy::query()->where('school_id', $school->id)->count();
        $availableCopies = BookCopy::query()->where('school_id', $school->id)->where('status', 'available')->count();
        $borrowedCopies = BookCopy::query()->where('school_id', $school->id)->where('status', 'borrowed')->count();
        $lostOrDamagedCopies = BookCopy::query()->where('school_id', $school->id)->whereIn('status', ['lost', 'damaged'])->count();

        $activeLoans = BorrowRecord::query()->where('school_id', $school->id)->whereNull('returned_at')->count();
        $overdueLoans = BorrowRecord::query()
            ->where('school_id', $school->id)
            ->whereNull('returned_at')
            ->whereNotNull('due_date')
            ->where('due_date', '<', now())
            ->count();

        $queuedHolds = BookHold::query()->where('school_id', $school->id)->where('status', 'queued')->count();
        $readyHolds = BookHold::query()->where('school_id', $school->id)->where('status', 'ready')->count();

        $openFines = LibraryFine::query()->where('school_id', $school->id)->open()->get(['amount', 'amount_paid']);
        $openFineCount = $openFines->count();
        $openFineTotal = round((float) $openFines->sum(static fn (LibraryFine $f): float => max(0.0, (float) $f->amount - (float) $f->amount_paid)), 2);

        $pendingResearchPapers = ResearchPaper::query()
            ->where('school_id', $school->id)
            ->where('review_status', 'pending')
            ->count();

        $recentStocktaking = StocktakingSession::query()
            ->where('school_id', $school->id)
            ->latest('started_at')
            ->limit(5)
            ->get(['id', 'name', 'shelf_location', 'status', 'started_at', 'completed_at'])
            ->map(static fn (StocktakingSession $s): array => [
                'id' => $s->id,
                'name' => $s->name,
                'shelf_location' => $s->shelf_location,
                'status' => $s->status,
                'started_at' => $s->started_at?->toIso8601String(),
                'completed_at' => $s->completed_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'catalog' => [
                'total_titles' => $totalTitles,
                'total_copies' => $totalCopies,
                'available_copies' => $availableCopies,
                'borrowed_copies' => $borrowedCopies,
                'lost_or_damaged_copies' => $lostOrDamagedCopies,
            ],
            'circulation' => [
                'active_loans' => $activeLoans,
                'overdue_loans' => $overdueLoans,
                'queued_holds' => $queuedHolds,
                'ready_for_pickup_holds' => $readyHolds,
            ],
            'fines' => [
                'open_fines_count' => $openFineCount,
                'open_fines_balance' => $openFineTotal,
            ],
            'research_repository' => [
                'pending_review_count' => $pendingResearchPapers,
            ],
            'recent_stocktaking_sessions' => $recentStocktaking,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
