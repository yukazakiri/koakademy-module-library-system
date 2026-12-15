<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Contracts;

use Modules\LibrarySystem\Models\ResearchPaper;

interface ExternalPlagiarismDriver
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Run a synchronous or async external similarity check for the given manuscript text.
     *
     * @return array{
     *     similarity_percent: float|null,
     *     matches: list<array<string, mixed>>,
     *     external_scan_id: string|null,
     *     async_pending: bool
     * }
     */
    public function scan(ResearchPaper $paper, string $text, ?string $webhookBaseUrl = null): array;
}
