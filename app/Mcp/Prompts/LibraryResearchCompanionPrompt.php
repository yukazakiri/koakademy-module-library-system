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

#[Name('library-research-companion-prompt')]
#[Description('Help students or faculty discover library books, formatted citations, course reading lists, and published campus research.')]
final class LibraryResearchCompanionPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('topic', 'Research topic, subject, or course title.', required: true),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $this->requireRead($request);
        $topic = is_scalar($request->get('topic')) ? mb_trim((string) $request->get('topic')) : 'general research';

        return [
            Response::text(
                "Assist the caller with research on: {$topic}.\n"
                ."1. Call `library-search-catalog-tool` with `include_citations: true` to find relevant books and availability.\n"
                ."2. Call `library-reading-lists-and-research-tool` (`action: \"search_research\"` and `action: \"list_reading_lists\"`) for published campus theses and reading lists.\n"
                .'3. Never invent ISBNs, citations, or availability counts — report only what the tools return.'
            )->asAssistant(),
        ];
    }
}
