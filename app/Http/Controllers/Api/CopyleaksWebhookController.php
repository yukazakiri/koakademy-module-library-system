<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LibrarySystem\Services\ResearchIntegrityService;

final class CopyleaksWebhookController extends Controller
{
    public function __construct(
        private readonly ResearchIntegrityService $integrity,
    ) {}

    public function __invoke(Request $request, string $status, string $scanId): JsonResponse
    {
        $configuredSecret = (string) config('librarysystem.research_integrity.copyleaks.webhook_secret', '');
        $providedSecret = (string) $request->header('X-Copyleaks-Secret', '');

        if ($configuredSecret === '' || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json([
                'error' => true,
                'message' => 'Invalid or unconfigured Copyleaks webhook signature.',
            ], 403);
        }

        $normalizedStatus = mb_strtolower($status);
        if (! in_array($normalizedStatus, ['completed', 'error'], true)) {
            return response()->json([
                'error' => true,
                'message' => 'Unsupported Copyleaks webhook status.',
            ], 400);
        }

        $report = $this->integrity->applyCopyleaksWebhook($scanId, $normalizedStatus, $request->all());

        if ($report === null) {
            return response()->json([
                'error' => true,
                'message' => 'Scan report not found.',
            ], 404);
        }

        return response()->json([
            'received' => true,
            'status' => $report->status,
            'overall_similarity_percent' => (float) $report->overall_similarity_percent,
        ]);
    }
}
