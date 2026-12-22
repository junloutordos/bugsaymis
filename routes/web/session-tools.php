<?php

use App\Http\Controllers\PDSController;
use App\Http\Controllers\PDSTrainingController;
use Illuminate\Support\Facades\Route;

// ── In-page guide for signed-out pages (kiosks, student portal, public forms) ──
// Only articles flagged `public` in resources/help are served here.
Route::get('/help/public/{slug}', [\App\Http\Controllers\HelpPanelController::class, 'showPublic'])
    ->where('slug', '[a-z0-9-]+')->middleware('throttle:60,1')->name('help.public');
Route::post('/help/feedback', [\App\Http\Controllers\HelpPanelController::class, 'feedback'])
    ->middleware('throttle:10,1')->name('help.feedback');

// ── Web Push subscriptions ────────────────────────────────────────────────────
Route::get('/api/push-subscriptions/vapid-public-key', [\App\Http\Controllers\PushSubscriptionController::class, 'vapidPublicKey'])->name('push.vapid-key');
Route::middleware(['auth'])->group(function () {
    Route::post('/api/push-subscriptions',   [\App\Http\Controllers\PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/api/push-subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
});

// ── View as another user (Administrator, audited) ─────────────────────────────
Route::middleware(['auth'])->prefix('impersonate')->name('impersonate.')->group(function () {
    // Deliberately NOT permission-gated: the impersonated user must always be able to leave.
    Route::post('/leave', [\App\Http\Controllers\Admin\ImpersonationController::class, 'leave'])->name('leave');

    // Dev-only (config impersonation.allow_real_commit; 404 otherwise). Used while viewing as someone, so — like
    // leave — not permission-gated: the controller checks the session is a live "view as" and the admin's standing.
    Route::post('/commit-mode', [\App\Http\Controllers\Admin\ImpersonationController::class, 'commitMode'])->name('commit-mode');
    Route::post('/dev-reset-pin', [\App\Http\Controllers\Admin\ImpersonationController::class, 'devResetPin'])->name('dev-reset-pin');

    Route::middleware('permission:impersonation.start')->group(function () {
        Route::post('/start', [\App\Http\Controllers\Admin\ImpersonationController::class, 'start'])
            ->middleware(['throttle:10,1', 'mfa.fresh'])->name('start');
        Route::post('/student/start', [\App\Http\Controllers\Admin\ImpersonationController::class, 'startStudent'])
            ->middleware(['throttle:10,1', 'mfa.fresh'])->name('student.start');
        Route::get('/', [\App\Http\Controllers\Admin\ImpersonationController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\Admin\ImpersonationController::class, 'export'])->name('export');
        Route::get('/sessions/{session}', [\App\Http\Controllers\Admin\ImpersonationController::class, 'show'])->name('sessions.show')->whereNumber('session');
        Route::get('/candidates', [\App\Http\Controllers\Admin\ImpersonationController::class, 'candidates'])->name('candidates');
        Route::get('/role-preview/{role}', [\App\Http\Controllers\Admin\ImpersonationController::class, 'rolePreview'])->name('role-preview');
    });
});

// ── Dyna assistant (in-app panel and page) ───────────────────────────────────
Route::middleware(['auth', 'dyna.access'])->prefix('dyna')->name('dyna.web.')->group(function () {
    $c = \App\Http\Controllers\DynaWebController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::post('/chat', [$c, 'chat'])->middleware('throttle:30,1')->name('chat');
    Route::post('/chat/stream', [$c, 'stream'])->middleware('throttle:30,1')->name('stream');
    Route::get('/briefing', [$c, 'briefing'])->name('briefing');
    Route::post('/briefing/seen', [$c, 'briefingSeen'])->name('briefing.seen');
    Route::patch('/preferences', [$c, 'preferences'])->name('preferences');
    Route::get('/conversations', [$c, 'conversations'])->name('conversations');
    Route::get('/conversations/{conversation}', [$c, 'show'])->name('conversations.show')->whereNumber('conversation');
    Route::patch('/conversations/{conversation}', [$c, 'rename'])->name('conversations.rename')->whereNumber('conversation');
    Route::delete('/conversations/{conversation}', [$c, 'destroy'])->name('conversations.destroy')->whereNumber('conversation');
    Route::post('/messages/{message}/feedback', [$c, 'feedback'])->name('feedback')->whereNumber('message');
    Route::post('/voice/token', [\App\Http\Controllers\DynaVoiceController::class, 'token'])->middleware('throttle:20,1')->name('voice.token');
    Route::post('/actions/{id}/confirm', [\App\Http\Controllers\DynaActionController::class, 'confirm'])->middleware('throttle:30,1')->name('actions.confirm')->whereUuid('id');
    Route::post('/actions/{id}/cancel', [\App\Http\Controllers\DynaActionController::class, 'cancel'])->name('actions.cancel')->whereUuid('id');
});

// ── Dyna access management (Administrator only) ──────────────────────────────
Route::middleware(['auth', 'role:Administrator'])->prefix('dyna-access')->name('dyna-access.')->group(function () {
    $c = \App\Http\Controllers\Admin\DynaAccessController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::post('/users/bulk', [$c, 'bulkAccess'])->name('access.bulk');
    Route::post('/users/{user}/access', [$c, 'setAccess'])->name('access.set')->whereNumber('user');
    Route::patch('/users/{user}/settings', [$c, 'updateSettings'])->name('settings.update')->whereNumber('user');
    Route::patch('/settings', [$c, 'updateGlobal'])->name('global.update');
    Route::post('/roles/{role}', [$c, 'toggleRole'])->name('roles.toggle')->whereNumber('role');
});

// ── In-app notifications ──────────────────────────────────────────────────────
Route::middleware(['auth'])->prefix('api/notifications')->group(function () {
    Route::get('/',           [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/read-all',  [\App\Http\Controllers\NotificationController::class, 'markAllRead'])->name('notifications.read-all');
});

// Storage proxy — serves private S3 files through the app (auth required)
Route::middleware(['auth'])->get('/media/{path}', [\App\Http\Controllers\StorageProxyController::class, 'serve'])
    ->where('path', '.+')
    ->name('storage.proxy');

Route::middleware(['auth'])->group(function () {
    // Redirect user to their PDS (create or edit)
    Route::get('/my-pds', [PDSController::class, 'myPds'])->name('pds.my');

    // Create PDS
    Route::get('/pds/create', [PDSController::class, 'create'])->name('pds.create');
    Route::post('/pds', [PDSController::class, 'store'])->name('pds.store');

    // Edit PDS (view/update own PDS)
    Route::get('/pds/{pds}/edit', [PDSController::class, 'edit'])->name('pds.edit');
    Route::put('/pds/{pds}', [PDSController::class, 'update'])->name('pds.update');

    // HR/Admin: list all employee PDS statuses
    Route::get('/pds', [PDSController::class, 'index'])->middleware('permission:pds.view_all')->name('pds.index');

    // Optional: show full PDS (for admin or owner)
    Route::get('/pds/{pds}', [PDSController::class, 'show'])->name('pds.show');

    Route::get('/pds/{pds}/export', [PDSController::class, 'exportPDS'])
    ->name('pds.export');

    // Printable HTML version (for browser print)
    Route::get('/pds/{pds}/print', [PDSController::class, 'printPDS'])
        ->name('pds.print');

    // Save overlay coordinates for PDF stamping/overlay alignment
    Route::post('/pds/overlay/save', [PDSController::class, 'saveOverlayCoordinates'])
        ->name('pds.overlay.save');
    
    Route::post('/pds/{pds}/sign', [PDSController::class, 'sign'])->middleware('throttle:10,1')->name('pds.sign');

    Route::get('/pds/{pds}/print-html', [PDSController::class, 'printHtml'])
        ->name('pds.print.html');

    Route::get('/pds/{pds}/export-pdf', [PDSController::class, 'exportPDSPdf'])
     ->name('pds.export.pdf');

    Route::get('/pds/{pds}/wes/pdf', [PDSController::class, 'exportWesPdf'])
        ->name('pds.wes.pdf');

    Route::post('/pds/{pds}/passport-photo', [PDSController::class, 'updatePassportPhoto'])->name('pds.passport-photo');

    Route::post(
        '/pds/{pds}/trainings/upload-csv',
        [PDSTrainingController::class, 'uploadCsv']
    )->name('pds.trainings.upload-csv');

    Route::get('/pds/trainings/template', [PDSTrainingController::class, 'downloadTemplate'])
        ->name('pds.trainings.download-template');


});
