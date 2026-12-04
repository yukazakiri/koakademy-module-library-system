<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\LibrarySystem\Enums\HoldStatus;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookHold;
use Modules\LibrarySystem\Services\HoldReservationService;
use RuntimeException;

final class LibraryHoldController extends Controller
{
    public function __construct(
        private readonly HoldReservationService $holds,
    ) {}

    public function store(Request $request, Book $book): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $hold = $this->holds->placeHold($user, $book, $validated['notes'] ?? null);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = $hold->resolvedStatus() === HoldStatus::Ready
            ? sprintf(
                'Copy reserved for pickup! Collect at the circulation desk by %s.',
                $hold->expires_at?->toFormattedDateString() ?? 'the pickup deadline',
            )
            : sprintf('You have been added to the waitlist at position #%d.', $hold->queue_position);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => $message,
                'hold' => [
                    'id' => $hold->id,
                    'status' => $hold->resolvedStatus()->value,
                    'queue_position' => $hold->queue_position,
                    'expires_at' => format_timestamp($hold->expires_at),
                    'accession_number' => $hold->bookCopy?->accession_number,
                ],
            ], 201);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }

    public function destroy(Request $request, BookHold $hold): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless((int) $hold->user_id === (int) $user->id, 403, 'You can only cancel your own holds.');

        try {
            $this->holds->cancelHold($hold, $user, 'Cancelled by patron.');
        } catch (RuntimeException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('flash', ['type' => 'error', 'message' => $exception->getMessage()]);
        }

        $message = 'Your hold has been cancelled.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message]);
        }

        return back()->with('flash', ['type' => 'success', 'message' => $message]);
    }
}
