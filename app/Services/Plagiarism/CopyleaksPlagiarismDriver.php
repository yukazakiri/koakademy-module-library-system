<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Services\Plagiarism;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\LibrarySystem\Contracts\ExternalPlagiarismDriver;
use Modules\LibrarySystem\Models\ResearchPaper;
use RuntimeException;

final class CopyleaksPlagiarismDriver implements ExternalPlagiarismDriver
{
    public function name(): string
    {
        return 'copyleaks';
    }

    public function isConfigured(): bool
    {
        $email = config('librarysystem.research_integrity.copyleaks.email');
        $key = config('librarysystem.research_integrity.copyleaks.api_key');

        return is_string($email) && mb_trim($email) !== '' && is_string($key) && mb_trim($key) !== '';
    }

    public function scan(ResearchPaper $paper, string $text, ?string $webhookBaseUrl = null): array
    {
        if (! $this->isConfigured()) {
            return [
                'similarity_percent' => null,
                'matches' => [],
                'external_scan_id' => null,
                'async_pending' => false,
            ];
        }

        $email = (string) config('librarysystem.research_integrity.copyleaks.email');
        $apiKey = (string) config('librarysystem.research_integrity.copyleaks.api_key');
        $sandbox = (bool) config('librarysystem.research_integrity.copyleaks.sandbox', false);
        $webhookSecret = (string) config('librarysystem.research_integrity.copyleaks.webhook_secret', '');

        $login = Http::timeout(10)
            ->acceptJson()
            ->post('https://id.copyleaks.com/v3/account/login/api', [
                'email' => $email,
                'key' => $apiKey,
            ]);

        if (! $login->successful() || ! is_string($login->json('access_token'))) {
            throw new RuntimeException('Copyleaks authentication failed.');
        }

        $accessToken = (string) $login->json('access_token');
        $scanId = 'koa-rp-'.$paper->id.'-'.Str::lower(Str::random(8));
        $baseWebhook = rtrim($webhookBaseUrl ?? url('/api/v1/library/webhooks/copyleaks'), '/');
        $statusWebhook = $baseWebhook.'/{STATUS}/'.$scanId;

        $headers = [];
        if ($webhookSecret !== '') {
            $headers[] = ['X-Copyleaks-Secret', $webhookSecret];
        }

        $submit = Http::timeout(15)
            ->withToken($accessToken)
            ->acceptJson()
            ->put("https://api.copyleaks.com/v3/scans/submit/file/{$scanId}", [
                'base64' => base64_encode($text),
                'filename' => (Str::slug($paper->title) ?: 'manuscript').'.txt',
                'properties' => [
                    'sandbox' => $sandbox,
                    'webhooks' => [
                        'status' => $statusWebhook,
                        'statusHeaders' => $headers,
                    ],
                ],
            ]);

        if (! $submit->successful()) {
            throw new RuntimeException('Copyleaks scan submission failed with status '.$submit->status().'.');
        }

        return [
            'similarity_percent' => null,
            'matches' => [],
            'external_scan_id' => $scanId,
            'async_pending' => true,
        ];
    }
}
