<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services\Plagiarism;

use Modules\LibrarySystem\Contracts\ExternalPlagiarismDriver;
use Modules\LibrarySystem\Models\ResearchPaper;

final class NullPlagiarismDriver implements ExternalPlagiarismDriver
{
    public function name(): string
    {
        return 'builtin';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function scan(ResearchPaper $paper, string $text, ?string $webhookBaseUrl = null): array
    {
        return [
            'similarity_percent' => null,
            'matches' => [],
            'external_scan_id' => null,
            'async_pending' => false,
        ];
    }
}
