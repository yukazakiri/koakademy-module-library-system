<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\LibrarySystem\Models\ResearchPaper;
use Modules\LibrarySystem\Services\ResearchIntegrityService;

final class AnalyzeResearchPaperIntegrityJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public readonly int $researchPaperId,
        public readonly ?int $triggeredByUserId = null,
    ) {}

    public function handle(ResearchIntegrityService $integrityService): void
    {
        $paper = ResearchPaper::query()->find($this->researchPaperId);
        if (! $paper instanceof ResearchPaper) {
            return;
        }

        $actor = $this->triggeredByUserId !== null
            ? User::query()->find($this->triggeredByUserId)
            : null;

        $integrityService->analyze($paper, $actor);
    }
}
