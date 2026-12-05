<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\LibrarySystem\Http\Controllers\AdministratorDigitalEditionController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryAuthorController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryBookController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryBookCopyController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryBorrowRecordController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryCatalogToolsController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryCategoryController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryCirculationController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryCirculationPolicyController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryFineController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryHoldController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryReadingListController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryResearchIntegrityController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryResearchPaperController;
use Modules\LibrarySystem\Http\Controllers\AdministratorLibraryTrashController;
use Modules\LibrarySystem\Http\Controllers\DigitalLibraryController;
use Modules\LibrarySystem\Http\Controllers\DigitalLibraryStateController;
use Modules\LibrarySystem\Http\Controllers\LibraryHoldController;
use Modules\LibrarySystem\Http\Controllers\LibraryReadingListController;
use Modules\LibrarySystem\Http\Controllers\LibraryResearchRepositoryController;
use Modules\LibrarySystem\Http\Controllers\PatronMyLibraryController;
use Modules\LibrarySystem\Http\Middleware\EnsureLibraryModuleEnabled;

Route::middleware([EnsureLibraryModuleEnabled::class])
    ->name('library.')
    ->prefix('library')
    ->group(function (): void {
        Route::get('/', [DigitalLibraryController::class, 'index'])->name('index');
        Route::get('/books/{book}', [DigitalLibraryController::class, 'show'])->name('books.show');
        Route::get('/books/{book}/read', [DigitalLibraryController::class, 'read'])->name('books.read');
        Route::get('/books/{book}/content', [DigitalLibraryController::class, 'content'])
            ->middleware('throttle:120,1')
            ->name('books.content');

        Route::get('/research', [LibraryResearchRepositoryController::class, 'index'])
            ->name('research.index');
        Route::get('/research/{researchPaper}', [LibraryResearchRepositoryController::class, 'show'])
            ->whereNumber('researchPaper')
            ->name('research.show');
        Route::get('/research/{researchPaper}/document', [LibraryResearchRepositoryController::class, 'document'])
            ->whereNumber('researchPaper')
            ->middleware('throttle:60,1')
            ->name('research.document');

        Route::get('/reading-lists', [LibraryReadingListController::class, 'index'])
            ->name('reading-lists.index');
    });

Route::middleware(['auth', EnsureLibraryModuleEnabled::class])
    ->name('library.')
    ->prefix('library')
    ->group(function (): void {
        Route::get('/books/{book}/download', [DigitalLibraryController::class, 'download'])
            ->middleware('throttle:30,1')
            ->name('books.download');
        Route::get('/books/{book}/authenticate', [DigitalLibraryController::class, 'authenticate'])
            ->name('books.authenticate');

        Route::post('/books/{book}/favorite', [DigitalLibraryStateController::class, 'favorite'])
            ->name('books.favorite');
        Route::delete('/books/{book}/favorite', [DigitalLibraryStateController::class, 'unfavorite'])
            ->name('books.unfavorite');
        Route::put('/books/{book}/progress', [DigitalLibraryStateController::class, 'progress'])
            ->middleware('throttle:120,1')
            ->name('books.progress');
        Route::post('/books/{book}/bookmarks', [DigitalLibraryStateController::class, 'bookmark'])
            ->middleware('throttle:60,1')
            ->name('books.bookmarks.store');
        Route::delete('/books/{book}/bookmarks/{bookmark}', [DigitalLibraryStateController::class, 'removeBookmark'])
            ->middleware('throttle:60,1')
            ->name('books.bookmarks.destroy');
        Route::post('/books/{book}/notes', [DigitalLibraryStateController::class, 'storeNote'])
            ->middleware('throttle:60,1')
            ->name('books.notes.store');
        Route::put('/books/{book}/notes/{note}', [DigitalLibraryStateController::class, 'updateNote'])
            ->middleware('throttle:60,1')
            ->name('books.notes.update');
        Route::delete('/books/{book}/notes/{note}', [DigitalLibraryStateController::class, 'removeNote'])
            ->middleware('throttle:60,1')
            ->name('books.notes.destroy');

        Route::get('/my-library', [PatronMyLibraryController::class, 'index'])
            ->name('my-library.index');
        Route::post('/my-library/loans/{borrowRecord}/renew', [PatronMyLibraryController::class, 'renew'])
            ->middleware('throttle:30,1')
            ->name('my-library.loans.renew');

        Route::get('/research/submit', [LibraryResearchRepositoryController::class, 'createSubmission'])
            ->name('research.submit.create');
        Route::post('/research/submit', [LibraryResearchRepositoryController::class, 'storeSubmission'])
            ->middleware('throttle:20,1')
            ->name('research.submit.store');

        Route::post('/books/{book}/holds', [LibraryHoldController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('books.holds.store');
        Route::delete('/holds/{hold}', [LibraryHoldController::class, 'destroy'])
            ->middleware('throttle:30,1')
            ->name('holds.destroy');
    });

Route::middleware(['auth', 'administrators.only'])
    ->prefix('administrators')
    ->name('administrators.')
    ->group(function (): void {
        Route::get('/library', [AdministratorLibraryController::class, 'index'])->name('library.index');

        Route::get('/library/books', [AdministratorLibraryBookController::class, 'index'])->name('library.books.index');
        Route::get('/library/books/field-values', [AdministratorLibraryBookController::class, 'fieldValues'])
            ->name('library.books.field-values');
        Route::get('/library/books/lookup-isbn', [AdministratorLibraryCatalogToolsController::class, 'lookupIsbn'])
            ->middleware('throttle:30,1')
            ->name('library.books.lookup-isbn');
        Route::post('/library/books/inspect-pdf', [AdministratorLibraryBookController::class, 'inspectPdf'])
            ->middleware('throttle:30,1')
            ->name('library.books.inspect-pdf');
        Route::get('/library/books/create', [AdministratorLibraryBookController::class, 'create'])->name('library.books.create');
        Route::post('/library/books', [AdministratorLibraryBookController::class, 'store'])->name('library.books.store');
        Route::delete('/library/books/bulk', [AdministratorLibraryBookController::class, 'bulkDestroy'])
            ->name('library.books.bulk-destroy');
        Route::delete('/library/books/bulk/force', [AdministratorLibraryBookController::class, 'bulkForceDestroy'])
            ->name('library.books.bulk-force-destroy');
        Route::get('/library/books/{book}/edit', [AdministratorLibraryBookController::class, 'edit'])->name('library.books.edit');
        Route::put('/library/books/{book}', [AdministratorLibraryBookController::class, 'update'])->name('library.books.update');
        Route::delete('/library/books/{book}', [AdministratorLibraryBookController::class, 'destroy'])->name('library.books.destroy');
        Route::post('/library/books/{book}/digital-edition', [AdministratorDigitalEditionController::class, 'store'])
            ->name('library.books.digital-edition.store');
        Route::put('/library/books/{book}/digital-edition', [AdministratorDigitalEditionController::class, 'update'])
            ->name('library.books.digital-edition.update');
        Route::delete('/library/books/{book}/digital-edition', [AdministratorDigitalEditionController::class, 'destroy'])
            ->name('library.books.digital-edition.destroy');
        Route::get('/library/books/{book}/copies', [AdministratorLibraryBookCopyController::class, 'index'])
            ->name('library.books.copies.index');
        Route::post('/library/books/{book}/copies', [AdministratorLibraryBookCopyController::class, 'store'])
            ->name('library.books.copies.store');
        Route::post('/library/books/{book}/copies/generate', [AdministratorLibraryBookCopyController::class, 'generate'])
            ->name('library.books.copies.generate');
        Route::put('/library/books/{book}/copies/{copy}', [AdministratorLibraryBookCopyController::class, 'update'])
            ->name('library.books.copies.update');
        Route::delete('/library/books/{book}/copies/{copy}', [AdministratorLibraryBookCopyController::class, 'destroy'])
            ->name('library.books.copies.destroy');

        Route::get('/library/authors', [AdministratorLibraryAuthorController::class, 'index'])->name('library.authors.index');
        Route::get('/library/authors/create', [AdministratorLibraryAuthorController::class, 'create'])->name('library.authors.create');
        Route::post('/library/authors', [AdministratorLibraryAuthorController::class, 'store'])->name('library.authors.store');
        Route::get('/library/authors/{author}/edit', [AdministratorLibraryAuthorController::class, 'edit'])->name('library.authors.edit');
        Route::put('/library/authors/{author}', [AdministratorLibraryAuthorController::class, 'update'])->name('library.authors.update');
        Route::delete('/library/authors/{author}', [AdministratorLibraryAuthorController::class, 'destroy'])->name('library.authors.destroy');

        Route::get('/library/categories', [AdministratorLibraryCategoryController::class, 'index'])->name('library.categories.index');
        Route::get('/library/categories/create', [AdministratorLibraryCategoryController::class, 'create'])->name('library.categories.create');
        Route::post('/library/categories', [AdministratorLibraryCategoryController::class, 'store'])->name('library.categories.store');
        Route::get('/library/categories/{category}/edit', [AdministratorLibraryCategoryController::class, 'edit'])->name('library.categories.edit');
        Route::put('/library/categories/{category}', [AdministratorLibraryCategoryController::class, 'update'])->name('library.categories.update');
        Route::delete('/library/categories/{category}', [AdministratorLibraryCategoryController::class, 'destroy'])->name('library.categories.destroy');

        Route::get('/library/circulation', [AdministratorLibraryCirculationController::class, 'index'])->name('library.circulation.index');
        Route::get('/library/circulation/lookup-patron', [AdministratorLibraryCirculationController::class, 'lookupPatron'])->name('library.circulation.lookup-patron');
        Route::get('/library/circulation/lookup-item', [AdministratorLibraryCirculationController::class, 'lookupItem'])->name('library.circulation.lookup-item');
        Route::post('/library/circulation/checkout', [AdministratorLibraryCirculationController::class, 'checkout'])->name('library.circulation.checkout');
        Route::post('/library/circulation/patrons/{patron}/place-hold', [AdministratorLibraryCirculationController::class, 'placeHold'])->name('library.circulation.patrons.place-hold');
        Route::post('/library/circulation/patrons/{patron}/release-holds', [AdministratorLibraryCirculationController::class, 'releaseHolds'])->name('library.circulation.patrons.release-holds');

        Route::get('/library/borrow-records', [AdministratorLibraryBorrowRecordController::class, 'index'])->name('library.borrow-records.index');
        Route::get('/library/borrow-records/search-users', [AdministratorLibraryBorrowRecordController::class, 'searchUsers'])->name('library.borrow-records.search-users');
        Route::get('/library/borrow-records/search-books', [AdministratorLibraryBorrowRecordController::class, 'searchBooks'])->name('library.borrow-records.search-books');
        Route::get('/library/borrow-records/create', [AdministratorLibraryBorrowRecordController::class, 'create'])->name('library.borrow-records.create');
        Route::post('/library/borrow-records', [AdministratorLibraryBorrowRecordController::class, 'store'])->name('library.borrow-records.store');
        Route::post('/library/borrow-records/{borrowRecord}/checkin', [AdministratorLibraryCirculationController::class, 'checkin'])->name('library.borrow-records.checkin');
        Route::post('/library/borrow-records/{borrowRecord}/renew', [AdministratorLibraryCirculationController::class, 'renew'])->name('library.borrow-records.renew');
        Route::post('/library/borrow-records/{borrowRecord}/mark-lost', [AdministratorLibraryCirculationController::class, 'markLost'])->name('library.borrow-records.mark-lost');
        Route::get('/library/borrow-records/{borrowRecord}/edit', [AdministratorLibraryBorrowRecordController::class, 'edit'])->name('library.borrow-records.edit');
        Route::put('/library/borrow-records/{borrowRecord}', [AdministratorLibraryBorrowRecordController::class, 'update'])->name('library.borrow-records.update');
        Route::delete('/library/borrow-records/{borrowRecord}', [AdministratorLibraryBorrowRecordController::class, 'destroy'])->name('library.borrow-records.destroy');

        Route::get('/library/holds', [AdministratorLibraryHoldController::class, 'index'])->name('library.holds.index');
        Route::post('/library/holds/expire-overdue', [AdministratorLibraryHoldController::class, 'expireOverdue'])->name('library.holds.expire-overdue');
        Route::post('/library/holds/{hold}/fulfill', [AdministratorLibraryHoldController::class, 'fulfill'])->name('library.holds.fulfill');
        Route::post('/library/holds/{hold}/cancel', [AdministratorLibraryHoldController::class, 'cancel'])->name('library.holds.cancel');

        Route::get('/library/policies', [AdministratorLibraryCirculationPolicyController::class, 'index'])->name('library.policies.index');
        Route::post('/library/policies', [AdministratorLibraryCirculationPolicyController::class, 'store'])->name('library.policies.store');
        Route::put('/library/policies/{policy}', [AdministratorLibraryCirculationPolicyController::class, 'update'])->name('library.policies.update');
        Route::delete('/library/policies/{policy}', [AdministratorLibraryCirculationPolicyController::class, 'destroy'])->name('library.policies.destroy');

        Route::get('/library/tools', [AdministratorLibraryCatalogToolsController::class, 'index'])->name('library.tools.index');
        Route::get('/library/tools/export-csv', [AdministratorLibraryCatalogToolsController::class, 'exportCsv'])->name('library.tools.export-csv');
        Route::get('/library/tools/export-marc21', [AdministratorLibraryCatalogToolsController::class, 'exportMarc21'])->name('library.tools.export-marc21');
        Route::post('/library/tools/import-csv', [AdministratorLibraryCatalogToolsController::class, 'importCsv'])->name('library.tools.import-csv');
        Route::get('/library/tools/labels', [AdministratorLibraryCatalogToolsController::class, 'labels'])->name('library.tools.labels');
        Route::post('/library/tools/stocktaking/start', [AdministratorLibraryCatalogToolsController::class, 'startStocktaking'])->name('library.tools.stocktaking.start');
        Route::post('/library/tools/stocktaking/{session}/scan', [AdministratorLibraryCatalogToolsController::class, 'scanStocktaking'])->name('library.tools.stocktaking.scan');
        Route::post('/library/tools/stocktaking/{session}/complete', [AdministratorLibraryCatalogToolsController::class, 'completeStocktaking'])->name('library.tools.stocktaking.complete');

        Route::get('/library/reading-lists', [AdministratorLibraryReadingListController::class, 'index'])->name('library.reading-lists.index');
        Route::post('/library/reading-lists', [AdministratorLibraryReadingListController::class, 'store'])->name('library.reading-lists.store');
        Route::put('/library/reading-lists/{readingList}', [AdministratorLibraryReadingListController::class, 'update'])->name('library.reading-lists.update');
        Route::delete('/library/reading-lists/{readingList}', [AdministratorLibraryReadingListController::class, 'destroy'])->name('library.reading-lists.destroy');
        Route::post('/library/reading-lists/{readingList}/items', [AdministratorLibraryReadingListController::class, 'storeItem'])->name('library.reading-lists.items.store');
        Route::delete('/library/reading-lists/{readingList}/items/{item}', [AdministratorLibraryReadingListController::class, 'destroyItem'])->name('library.reading-lists.items.destroy');

        Route::get('/library/trash', [AdministratorLibraryTrashController::class, 'index'])->name('library.trash.index');
        Route::post('/library/trash/{type}/{id}/restore', [AdministratorLibraryTrashController::class, 'restore'])->whereNumber('id')->name('library.trash.restore');
        Route::delete('/library/trash/{type}/{id}/force', [AdministratorLibraryTrashController::class, 'forceDestroy'])->whereNumber('id')->name('library.trash.force-destroy');

        Route::post('/library/fines/{fine}/pay', [AdministratorLibraryFineController::class, 'pay'])->name('library.fines.pay');
        Route::post('/library/fines/{fine}/waive', [AdministratorLibraryFineController::class, 'waive'])->name('library.fines.waive');

        Route::get('/library/research-papers', [AdministratorLibraryResearchPaperController::class, 'index'])->name('library.research-papers.index');
        Route::get('/library/research-papers/search-students', [AdministratorLibraryResearchPaperController::class, 'searchStudents'])->name('library.research-papers.search-students');
        Route::get('/library/research-papers/create', [AdministratorLibraryResearchPaperController::class, 'create'])->name('library.research-papers.create');
        Route::post('/library/research-papers', [AdministratorLibraryResearchPaperController::class, 'store'])->name('library.research-papers.store');
        Route::get('/library/research-papers/{researchPaper}/document', [AdministratorLibraryResearchPaperController::class, 'document'])->name('library.research-papers.document');
        Route::get('/library/research-papers/{researchPaper}/integrity-report', [AdministratorLibraryResearchIntegrityController::class, 'show'])->name('library.research-papers.integrity-report');
        Route::post('/library/research-papers/{researchPaper}/integrity-scan', [AdministratorLibraryResearchIntegrityController::class, 'scan'])
            ->middleware('throttle:20,1')
            ->name('library.research-papers.integrity-scan');
        Route::post('/library/research-papers/{researchPaper}/review', [AdministratorLibraryResearchPaperController::class, 'review'])->name('library.research-papers.review');
        Route::get('/library/research-papers/{researchPaper}/edit', [AdministratorLibraryResearchPaperController::class, 'edit'])->name('library.research-papers.edit');
        Route::put('/library/research-papers/{researchPaper}', [AdministratorLibraryResearchPaperController::class, 'update'])->name('library.research-papers.update');
        Route::delete('/library/research-papers/{researchPaper}', [AdministratorLibraryResearchPaperController::class, 'destroy'])->name('library.research-papers.destroy');
    });
