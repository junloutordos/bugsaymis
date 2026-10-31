<?php

use App\Http\Controllers\SubmissionRating\SubmissionRatingController;
use Illuminate\Support\Facades\Route;

// SWR-2026-0009 — Submission Rating Report. Identity checks (unit head / ACIDAA / CID Chief) live in
// SubmissionRatingReportService; the route permissions are the self-service baseline.
Route::middleware(['web', 'auth', 'pshs.email'])->prefix('submission-rating')->group(function () {
    Route::middleware('permission:submission-rating.view')->group(function () {
        Route::get('/', [SubmissionRatingController::class, 'index'])->name('submission-rating.index');
        Route::get('/entries/{entry}/document', [SubmissionRatingController::class, 'document'])->name('submission-rating.document');
        Route::get('/reports/{report}/pdf', [SubmissionRatingController::class, 'pdf'])->name('submission-rating.pdf');
        Route::get('/bundle', [SubmissionRatingController::class, 'bundle'])->name('submission-rating.bundle');
    });

    Route::middleware('permission:submission-rating.submit')->group(function () {
        Route::post('/entries', [SubmissionRatingController::class, 'store'])->name('submission-rating.entries.store');
        Route::put('/entries/{entry}/rate', [SubmissionRatingController::class, 'rate'])->name('submission-rating.entries.rate');
        Route::put('/entries/{entry}/tags', [SubmissionRatingController::class, 'tags'])->name('submission-rating.entries.tags');
        Route::delete('/entries/{entry}', [SubmissionRatingController::class, 'destroy'])->name('submission-rating.entries.destroy');
        Route::post('/submit', [SubmissionRatingController::class, 'submit'])->name('submission-rating.submit');
    });

    Route::middleware('permission:submission-rating.admin')->group(function () {
        Route::get('/document-types', [SubmissionRatingController::class, 'types'])->name('submission-rating.types');
        Route::post('/document-types', [SubmissionRatingController::class, 'storeType'])->name('submission-rating.types.store');
        Route::put('/document-types/{type}', [SubmissionRatingController::class, 'updateType'])->name('submission-rating.types.update');
    });
});
