<?php

use App\Http\Controllers\Meetings\MeetingAudioController;
use App\Http\Controllers\Meetings\MeetingChunkController;
use App\Http\Controllers\Meetings\MeetingController;
use App\Http\Controllers\Meetings\MeetingExportController;
use App\Http\Controllers\Meetings\MeetingMinutesController;
use App\Http\Controllers\Meetings\MeetingQuotaController;
use App\Http\Controllers\Meetings\MeetingUploadController;
use App\Http\Controllers\Meetings\MeetingUsageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Meeting Recorder & Minutes
|--------------------------------------------------------------------------
| Literal segments are declared BEFORE the {meeting} wildcard. Authorization is
| MeetingPolicy (organizer / participants / Administrator), not permission strings.
*/

Route::middleware(['auth'])->prefix('meetings')->name('meetings.')->group(function () {
    Route::get('/', [MeetingController::class, 'index'])->name('index');
    Route::get('/active', [MeetingController::class, 'active'])->name('active');
    Route::get('/participants/search', [MeetingController::class, 'searchParticipants'])->name('participants.search');
    Route::post('/', [MeetingController::class, 'store'])->name('store');
    Route::get('/usage', [MeetingUsageController::class, 'index'])->middleware('permission:meetings.usage.view|meetings.settings.manage')->name('usage');
    Route::patch('/settings', [MeetingUsageController::class, 'update'])->middleware('permission:meetings.settings.manage')->name('settings.update');
    Route::get('/quota', [MeetingQuotaController::class, 'show'])->name('quota');
    Route::post('/uploads', [MeetingUploadController::class, 'store'])->name('uploads.store');

    Route::prefix('{meeting}')->whereNumber('meeting')->group(function () {
        Route::get('/', [MeetingController::class, 'show'])->name('show');
        Route::post('/chunks', [MeetingChunkController::class, 'store'])->middleware('throttle:20,1,meeting-chunks')->name('chunks.store');
        Route::post('/upload-parts', [MeetingUploadController::class, 'storePart'])->middleware('throttle:40,1,meeting-upload-parts')->name('upload-parts.store');
        Route::post('/finish', [MeetingChunkController::class, 'finish'])->name('finish');
        Route::post('/heartbeat', [MeetingChunkController::class, 'heartbeat'])->middleware('throttle:10,1,meeting-heartbeat')->name('heartbeat');
        Route::get('/audio', [MeetingAudioController::class, 'show'])->name('audio');
        Route::get('/export/pdf', [MeetingExportController::class, 'pdf'])->name('export.pdf');
        Route::get('/export/docx', [MeetingExportController::class, 'docx'])->name('export.docx');
        Route::post('/archive', [MeetingController::class, 'archive'])->name('archive');
        Route::post('/restore', [MeetingController::class, 'restore'])->name('restore');
        Route::post('/transcribe', [MeetingController::class, 'transcribe'])->name('transcribe');
        Route::post('/retry', [MeetingController::class, 'retry'])->name('retry');
        Route::patch('/speakers', [MeetingController::class, 'updateSpeaker'])->name('speakers.update');
        Route::patch('/minutes', [MeetingMinutesController::class, 'update'])->name('minutes.update');
        Route::post('/minutes/regenerate', [MeetingMinutesController::class, 'regenerate'])->name('minutes.regenerate');
        Route::post('/minutes/items/{index}/regenerate', [MeetingMinutesController::class, 'regenerateItem'])->whereNumber('index')->name('minutes.items.regenerate');
        Route::post('/minutes/approve', [MeetingMinutesController::class, 'approve'])->name('minutes.approve');
        Route::post('/minutes/revise', [MeetingMinutesController::class, 'revise'])->name('minutes.revise');
        Route::patch('/action-items/{item}/done', [MeetingMinutesController::class, 'toggleActionItem'])->whereNumber('item')->name('action-items.toggle');
    });
});
