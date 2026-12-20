<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('library-circulation-triage-prompt')]
#[Description('Daily librarian workflow to triage overdue loans, ready holds, unpaid fines, and pending research reviews.')]
final class LibraryCirculationTriagePrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['ViewAny:BorrowRecord', 'ViewAny:Book']);
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('focus', 'Optional focus area (overdue, holds, fines, research).', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $this->requireAdmin($request);
        $focus = is_scalar($request->get('focus')) ? mb_trim((string) $request->get('focus')) : 'all areas';

        return [
            Response::text(
                "Run a school-scoped library operations triage (focus: {$focus}):\n"
                ."1. Call `library-circulation-overview-tool` for live catalog, overdue, hold, fine, and research review counts.\n"
                ."2. Call `library-manage-holds-tool` (`action: \"list\"`) to inspect ready-for-pickup or queued holds.\n"
                .'3. Summarize priority actions cleanly and preview any checkout, checkin, or fine adjustment before requesting `confirm: true`.'
            )->asAssistant(),
        ];
    }
}
