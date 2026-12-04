<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\LibraryFine;
use Modules\LibrarySystem\Services\LibraryClearanceHoldService;
use Modules\LibrarySystem\Services\LibraryFineService;
use RuntimeException;

final class AdministratorLibraryFineController extends Controller
{
    public function __construct(
        private readonly LibraryFineService $fineService,
        private readonly LibraryClearanceHoldService $clearanceHoldService,
    ) {}

    public function pay(Request $request, LibraryFine $fine): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->fineService->recordPayment(
                fine: $fine,
                amount: (float) $validated['amount'],
                actor: $actor,
                reference: $validated['payment_reference'] ?? null,
                notes: $validated['notes'] ?? null,
            );
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        if ($updated->user instanceof User) {
            $this->clearanceHoldService->autoReleaseIfSettled($updated->user, $actor);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'fine' => [
                    'id' => $updated->id,
                    'amount' => (float) $updated->amount,
                    'amount_paid' => (float) $updated->amount_paid,
                    'balance' => $updated->balance(),
                    'status' => $updated->status,
                    'payment_reference' => $updated->payment_reference,
                ],
                'message' => 'Fine payment recorded.',
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Fine payment recorded.']);
    }

    public function waive(Request $request, LibraryFine $fine): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', BorrowRecord::class);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        try {
            $updated = $this->fineService->waiveFine($fine, $actor, (string) $validated['reason']);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        if ($updated->user instanceof User) {
            $this->clearanceHoldService->autoReleaseIfSettled($updated->user, $actor);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'fine' => [
                    'id' => $updated->id,
                    'status' => $updated->status,
                    'balance' => 0.0,
                ],
                'message' => 'Fine waived.',
            ]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => 'Fine waived.']);
    }
}
