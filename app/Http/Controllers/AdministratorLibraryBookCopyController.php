<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\LibrarySystem\Enums\CopyCondition;
use Modules\LibrarySystem\Enums\CopyStatus;
use Modules\LibrarySystem\Enums\MaterialType;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BookCopy;

final class AdministratorLibraryBookCopyController extends Controller
{
    public function index(Book $book): JsonResponse
    {
        Gate::authorize('view', $book);

        $copies = $book->copies()
            ->with(['activeBorrowRecord.user:id,name,email'])
            ->orderBy('accession_number')
            ->get()
            ->map(fn (BookCopy $copy): array => $this->serializeCopy($copy))
            ->values();

        return response()->json(['copies' => $copies]);
    }

    public function store(Request $request, Book $book): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $book);

        $validated = $request->validate([
            'accession_number' => ['required', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('library_book_copies', 'barcode')],
            'call_number' => ['nullable', 'string', 'max:255'],
            'shelf_location' => ['nullable', 'string', 'max:255'],
            'material_type' => ['nullable', Rule::enum(MaterialType::class)],
            'status' => ['nullable', Rule::enum(CopyStatus::class)],
            'condition' => ['nullable', Rule::enum(CopyCondition::class)],
            'acquisition_source' => ['nullable', 'string', 'max:255'],
            'acquisition_date' => ['nullable', 'date'],
            'replacement_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $copy = DB::transaction(function () use ($book, $validated): BookCopy {
            $copy = $book->copies()->create([
                'accession_number' => mb_trim((string) $validated['accession_number']),
                'barcode' => isset($validated['barcode']) && mb_trim((string) $validated['barcode']) !== ''
                    ? mb_trim((string) $validated['barcode'])
                    : null,
                'call_number' => $validated['call_number'] ?? $book->call_number,
                'shelf_location' => $validated['shelf_location'] ?? $book->location,
                'material_type' => $validated['material_type'] ?? $book->resolvedMaterialType()->value,
                'status' => $validated['status'] ?? CopyStatus::Available->value,
                'condition' => $validated['condition'] ?? CopyCondition::Good->value,
                'acquisition_source' => $validated['acquisition_source'] ?? null,
                'acquisition_date' => $validated['acquisition_date'] ?? null,
                'replacement_cost' => $validated['replacement_cost'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $book->syncInventoryCountsFromCopies();

            return $copy;
        });

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['copy' => $this->serializeCopy($copy)], 201);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => "Copy {$copy->accession_number} added.",
        ]);
    }

    public function generate(Request $request, Book $book): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $book);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'prefix' => ['nullable', 'string', 'max:40'],
            'shelf_location' => ['nullable', 'string', 'max:255'],
            'material_type' => ['nullable', Rule::enum(MaterialType::class)],
            'condition' => ['nullable', Rule::enum(CopyCondition::class)],
            'replacement_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $prefix = mb_trim((string) ($validated['prefix'] ?? ''));
        if ($prefix === '') {
            $prefix = sprintf('ACC-%d', $book->id);
        }

        $created = DB::transaction(function () use ($book, $validated, $prefix): array {
            $existingCount = $book->copies()->withTrashed()->count();
            $rows = [];

            for ($i = 1; $i <= (int) $validated['quantity']; $i++) {
                $seq = $existingCount + $i;
                $accession = sprintf('%s-%03d', $prefix, $seq);
                $barcode = sprintf('LIB-%d-%04d', $book->id, $seq);

                while (BookCopy::withTrashed()->where('barcode', $barcode)->exists()) {
                    $seq++;
                    $accession = sprintf('%s-%03d', $prefix, $seq);
                    $barcode = sprintf('LIB-%d-%04d', $book->id, $seq);
                }

                $rows[] = $book->copies()->create([
                    'accession_number' => $accession,
                    'barcode' => $barcode,
                    'call_number' => $book->call_number,
                    'shelf_location' => $validated['shelf_location'] ?? $book->location,
                    'material_type' => $validated['material_type'] ?? $book->resolvedMaterialType()->value,
                    'status' => CopyStatus::Available->value,
                    'condition' => $validated['condition'] ?? CopyCondition::Good->value,
                    'replacement_cost' => $validated['replacement_cost'] ?? null,
                ]);
            }

            $book->syncInventoryCountsFromCopies();

            return $rows;
        });

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'copies' => array_map(fn (BookCopy $copy): array => $this->serializeCopy($copy), $created),
            ], 201);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => count($created).' physical copy record(s) generated.',
        ]);
    }

    public function update(Request $request, Book $book, BookCopy $copy): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $book);
        abort_unless((int) $copy->book_id === (int) $book->id, 404);

        $validated = $request->validate([
            'accession_number' => ['required', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('library_book_copies', 'barcode')->ignore($copy->id)],
            'call_number' => ['nullable', 'string', 'max:255'],
            'shelf_location' => ['nullable', 'string', 'max:255'],
            'material_type' => ['nullable', Rule::enum(MaterialType::class)],
            'status' => ['required', Rule::enum(CopyStatus::class)],
            'condition' => ['required', Rule::enum(CopyCondition::class)],
            'acquisition_source' => ['nullable', 'string', 'max:255'],
            'acquisition_date' => ['nullable', 'date'],
            'replacement_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($book, $copy, $validated): void {
            $copy->update([
                'accession_number' => mb_trim((string) $validated['accession_number']),
                'barcode' => isset($validated['barcode']) && mb_trim((string) $validated['barcode']) !== ''
                    ? mb_trim((string) $validated['barcode'])
                    : null,
                'call_number' => $validated['call_number'] ?? null,
                'shelf_location' => $validated['shelf_location'] ?? null,
                'material_type' => $validated['material_type'] ?? $copy->resolvedMaterialType()->value,
                'status' => $validated['status'],
                'condition' => $validated['condition'],
                'acquisition_source' => $validated['acquisition_source'] ?? null,
                'acquisition_date' => $validated['acquisition_date'] ?? null,
                'replacement_cost' => $validated['replacement_cost'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $book->syncInventoryCountsFromCopies();
        });

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['copy' => $this->serializeCopy($copy->fresh())]);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => "Copy {$copy->accession_number} updated.",
        ]);
    }

    public function destroy(Request $request, Book $book, BookCopy $copy): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $book);
        abort_unless((int) $copy->book_id === (int) $book->id, 404);

        if ($copy->resolvedStatus() === CopyStatus::Borrowed) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => 'Cannot remove a copy that is currently borrowed.'], 422);
            }

            return back()->with('flash', [
                'type' => 'error',
                'message' => 'Cannot remove a copy that is currently borrowed.',
            ]);
        }

        DB::transaction(function () use ($book, $copy): void {
            $copy->delete();
            $book->syncInventoryCountsFromCopies();
        });

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(status: 204);
        }

        return back()->with('flash', [
            'type' => 'success',
            'message' => 'Physical copy removed.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCopy(BookCopy $copy): array
    {
        $activeLoan = $copy->relationLoaded('activeBorrowRecord') ? $copy->activeBorrowRecord : null;

        return [
            'id' => $copy->id,
            'book_id' => $copy->book_id,
            'accession_number' => $copy->accession_number,
            'barcode' => $copy->barcode,
            'call_number' => $copy->call_number,
            'shelf_location' => $copy->shelf_location,
            'material_type' => $copy->resolvedMaterialType()->value,
            'material_type_label' => $copy->resolvedMaterialType()->label(),
            'status' => $copy->resolvedStatus()->value,
            'status_label' => $copy->resolvedStatus()->label(),
            'condition' => $copy->resolvedCondition()->value,
            'condition_label' => $copy->resolvedCondition()->label(),
            'acquisition_source' => $copy->acquisition_source,
            'acquisition_date' => $copy->acquisition_date?->toDateString(),
            'replacement_cost' => $copy->replacement_cost,
            'notes' => $copy->notes,
            'active_borrow' => $activeLoan ? [
                'id' => $activeLoan->id,
                'borrower_name' => $activeLoan->user?->name,
                'due_date' => format_timestamp($activeLoan->due_date),
                'is_overdue' => $activeLoan->isOverdue(),
            ] : null,
        ];
    }
}
