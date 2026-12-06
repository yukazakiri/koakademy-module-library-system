<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\LibrarySystem\Http\Controllers\Api\CopyleaksWebhookController;
use Modules\LibrarySystem\Http\Controllers\Api\LibraryApiController;
use Modules\LibrarySystem\Http\Middleware\EnsureLibraryModuleEnabled;

Route::middleware([EnsureLibraryModuleEnabled::class])
    ->prefix('v1/library')
    ->name('v1.library.')
    ->group(function (): void {
        Route::get('/catalog', [LibraryApiController::class, 'catalog'])
            ->middleware('throttle:120,1')
            ->name('catalog');
        Route::get('/books/{book}', [LibraryApiController::class, 'showBook'])
            ->middleware('throttle:120,1')
            ->name('books.show');
        Route::get('/research', [LibraryApiController::class, 'research'])
            ->middleware('throttle:120,1')
            ->name('research.index');
        Route::get('/reading-lists', [LibraryApiController::class, 'readingLists'])
            ->middleware('throttle:120,1')
            ->name('reading-lists.index');

        Route::post('/webhooks/copyleaks/{status}/{scanId}', CopyleaksWebhookController::class)
            ->whereIn('status', ['completed', 'error'])
            ->middleware('throttle:60,1')
            ->name('webhooks.copyleaks');

        Route::middleware(['auth:sanctum'])->group(function (): void {
            Route::get('/me', [LibraryApiController::class, 'me'])
                ->name('me');
            Route::post('/books/{book}/holds', [LibraryApiController::class, 'placeHold'])
                ->middleware('throttle:30,1')
                ->name('books.holds.store');
            Route::delete('/holds/{hold}', [LibraryApiController::class, 'cancelHold'])
                ->middleware('throttle:30,1')
                ->name('holds.destroy');
            Route::post('/loans/{borrowRecord}/renew', [LibraryApiController::class, 'renewLoan'])
                ->middleware('throttle:30,1')
                ->name('loans.renew');
            Route::get('/books/{book}/notes', [LibraryApiController::class, 'notes'])
                ->name('books.notes.index');
            Route::post('/books/{book}/notes', [LibraryApiController::class, 'storeNote'])
                ->middleware('throttle:60,1')
                ->name('books.notes.store');
            Route::delete('/books/{book}/notes/{note}', [LibraryApiController::class, 'destroyNote'])
                ->middleware('throttle:60,1')
                ->name('books.notes.destroy');
        });
    });
