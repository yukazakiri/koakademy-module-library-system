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
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\ResearchIntegrityService;

final class AdministratorLibraryResearchIntegrityController extends Controller
{
    public function __construct(
        private readonly ResearchIntegrityService $integrity,
    ) {}

    public function show(ResearchPaper $researchPaper): JsonResponse
    {
        Gate::authorize('view', $researchPaper);

        $report = Schema::hasTable('library_research_integrity_reports')
            ? $researchPaper->latestIntegrityReport()->first()
            : null;

        return response()->json([
            'report' => $this->integrity->serializeReport($report),
            'driver' => $this->integrity->driverInfo(),
        ]);
    }

    public function scan(Request $request, ResearchPaper $researchPaper): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $researchPaper);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $forceReparse = $request->boolean('force_reparse', false);
        $report = $this->integrity->analyze($researchPaper, $actor, $forceReparse);
        $serialized = $this->integrity->serializeReport($report);

        $message = match ($report->status) {
            'pending' => 'Integrity check started. Campus similarity and citations are ready; awaiting external scan webhook.',
            'failed' => $report->error_message ?: 'Integrity scan failed.',
            default => sprintf(
                'Integrity check complete: %.1f%% similarity, %d/%d citations verified.',
                (float) $report->overall_similarity_percent,
                $report->verified_references_count,
                $report->total_references_found,
            ),
        };

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'report' => $serialized,
                'driver' => $this->integrity->driverInfo(),
            ]);
        }

        return back()->with('flash', [
            'type' => $report->status === 'failed' ? 'error' : 'success',
            'message' => $message,
        ]);
    }
}
