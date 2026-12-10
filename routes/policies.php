<?php

use App\Http\Controllers\Policy\PolicyAdminController;
use App\Http\Controllers\Policy\PolicyPageController;
use App\Http\Controllers\Policy\PolicyReviewController;
use Illuminate\Support\Facades\Route;

// Privacy Notice, Terms of Use and optional consents. See config/policies.php.

Route::get('/terms', [PolicyPageController::class, 'terms'])->name('policies.terms');

$personal = function () {
    Route::get('/review', [PolicyReviewController::class, 'show'])->name('review');
    Route::post('/review', [PolicyReviewController::class, 'accept'])->middleware('throttle:20,1')->name('accept');
    Route::post('/review/later', [PolicyReviewController::class, 'later'])->name('later');
    Route::get('/choices', [PolicyReviewController::class, 'choices'])->name('choices');
    Route::post('/choices', [PolicyReviewController::class, 'saveChoices'])->middleware('throttle:20,1')->name('choices.save');
};

Route::middleware('auth')->prefix('policies')->name('policies.')->group($personal);
Route::middleware(['student.portal', 'student.audit'])->prefix('student-portal/policies')->name('student-portal.policies.')->group($personal);

Route::middleware(['auth', 'permission:policies.manage'])->prefix('admin/policies')->name('admin.policies.')->group(function () {
    Route::get('/', [PolicyAdminController::class, 'index'])->name('index');
    Route::get('/agreement', [PolicyAdminController::class, 'compliance'])->name('compliance');
    Route::get('/agreement/export', [PolicyAdminController::class, 'export'])->name('export');
    Route::post('/preview', [PolicyAdminController::class, 'preview'])->name('preview');
    Route::get('/{document}', [PolicyAdminController::class, 'edit'])->name('edit');
    Route::put('/{document}', [PolicyAdminController::class, 'update'])->name('update');
    Route::post('/{document}/publish', [PolicyAdminController::class, 'publish'])->name('publish');
    Route::post('/{document}/required-date', [PolicyAdminController::class, 'reschedule'])->name('reschedule');
    Route::post('/{document}/withdraw', [PolicyAdminController::class, 'withdraw'])->name('withdraw');
});
