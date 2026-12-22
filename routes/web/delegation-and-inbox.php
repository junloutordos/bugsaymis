<?php

use App\Http\Controllers\ITJobRequestController;
use App\Http\Controllers\ApprovalInboxController;
use App\Http\Controllers\VehicleRequestController;
use App\Http\Controllers\WorkRequestController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ActivityController;

    // ── Lost & Found (GSU custody) ────────────────────────────────────────────
    // Any authenticated employee can view the board and file reports; custody
    // actions (receive/store/match/release/dispose) require lostfound.manage.
    Route::prefix('lost-found')->name('lost-found.')->group(function () {
        Route::get('/',                    [\App\Http\Controllers\LostFoundController::class, 'index'])->name('index');
        Route::post('/',                   [\App\Http\Controllers\LostFoundController::class, 'store'])->name('store');
        Route::post('/{item}/close',       [\App\Http\Controllers\LostFoundController::class, 'close'])->name('close')->whereNumber('item');
        Route::get('/photo/{item}',        [\App\Http\Controllers\LostFoundController::class, 'photo'])->name('photo')->whereNumber('item');

        Route::middleware('permission:lostfound.manage')->group(function () {
            Route::post('/walk-in',          [\App\Http\Controllers\LostFoundController::class, 'walkIn'])->name('walk-in');
            Route::post('/{item}/receive',   [\App\Http\Controllers\LostFoundController::class, 'receive'])->name('receive')->whereNumber('item');
            Route::post('/{item}/store-at',  [\App\Http\Controllers\LostFoundController::class, 'storeAt'])->name('store-at')->whereNumber('item');
            Route::post('/{item}/match',     [\App\Http\Controllers\LostFoundController::class, 'match'])->name('match')->whereNumber('item');
            Route::post('/{item}/release',   [\App\Http\Controllers\LostFoundController::class, 'release'])->name('release')->whereNumber('item');
            Route::post('/{item}/dispose',   [\App\Http\Controllers\LostFoundController::class, 'dispose'])->name('dispose')->whereNumber('item');
        });
    });

    // ── Help Documentation ────────────────────────────────────────────────────
    Route::get('/docs', [\App\Http\Controllers\HelpCenterController::class, 'index'])->name('docs.index');
    Route::get('/docs/search', [\App\Http\Controllers\HelpCenterController::class, 'search'])->name('docs.search');
    Route::get('/docs/{slug}', [\App\Http\Controllers\HelpCenterController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')->name('docs.show');
    // In-page "i" guide panel (JSON)
    Route::get('/docs/{slug}/panel', [\App\Http\Controllers\HelpPanelController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')->name('docs.panel');

    // ── Notices (Announcements + Emergency Alerts, unified read-tracking) ─────
    Route::get('/notices/pending', [\App\Http\Controllers\NoticeController::class, 'pending'])->name('notices.pending');
    Route::post('/notices/{type}/{id}/acknowledge', [\App\Http\Controllers\NoticeController::class, 'acknowledge'])
        ->whereIn('type', ['announcement', 'emergency-alert', 'app-version'])
        ->whereNumber('id')
        ->name('notices.acknowledge');

    // ── SOS Emergency Button ───────────────────────────────────────────────────
    // Any authenticated user can trigger — no permission gate on that action,
    // by design (a real emergency must never be blocked by policy). Command
    // Center and settings are gated separately.
    Route::prefix('sos')->name('sos.')->group(function () {
        Route::post('/trigger', [\App\Http\Controllers\Sos\SosAlertController::class, 'trigger'])->name('trigger');

        // Open to any authenticated employee (no permission gate) — mirrors
        // the emergency-alerts Echo channel's own authorization policy, since
        // this feeds the site-wide emergency border every employee needs to see.
        Route::get('/emergency-status', [\App\Http\Controllers\Sos\EmergencyAlertController::class, 'status'])->name('emergency-status');

        Route::get('/{alert}/mine', [\App\Http\Controllers\Sos\SosSelfServiceController::class, 'status'])
            ->name('mine.status')->whereNumber('alert')->middleware('throttle:30,1,sos-status');
        Route::post('/{alert}/mine/end', [\App\Http\Controllers\Sos\SosSelfServiceController::class, 'end'])
            ->name('mine.end')->whereNumber('alert')->middleware('throttle:10,1,sos-end');

        Route::middleware('permission:sos.respond')->group(function () {
            Route::get('/', [\App\Http\Controllers\Sos\SosAlertController::class, 'index'])->name('index');
            Route::get('/active-status', [\App\Http\Controllers\Sos\SosAlertController::class, 'activeStatus'])->name('active-status');
            Route::get('/history', [\App\Http\Controllers\Sos\SosAlertController::class, 'history'])->name('history');
            Route::get('/stats', [\App\Http\Controllers\Sos\SosAlertController::class, 'stats'])->name('stats');
            Route::get('/{alert}', [\App\Http\Controllers\Sos\SosAlertController::class, 'show'])->name('show')->whereNumber('alert');
            Route::post('/{alert}/claim', [\App\Http\Controllers\Sos\SosAlertController::class, 'claim'])->name('claim')->whereNumber('alert');
            Route::post('/{alert}/unclaim', [\App\Http\Controllers\Sos\SosAlertController::class, 'unclaim'])->name('unclaim')->whereNumber('alert');
            Route::post('/{alert}/acknowledge', [\App\Http\Controllers\Sos\SosAlertController::class, 'acknowledge'])->name('acknowledge')->whereNumber('alert');
            Route::post('/{alert}/verify', [\App\Http\Controllers\Sos\SosAlertController::class, 'verify'])->name('verify')->whereNumber('alert');
            Route::post('/{alert}/false-alarm', [\App\Http\Controllers\Sos\SosAlertController::class, 'falseAlarm'])->name('false-alarm')->whereNumber('alert');
            Route::post('/{alert}/resolve', [\App\Http\Controllers\Sos\SosAlertController::class, 'resolve'])->name('resolve')->whereNumber('alert');

            Route::get('/broadcast/history', [\App\Http\Controllers\Sos\EmergencyAlertController::class, 'index'])->name('broadcast.index');
            Route::post('/broadcast', [\App\Http\Controllers\Sos\EmergencyAlertController::class, 'store'])->name('broadcast.store');
            Route::post('/{alert}/broadcast', [\App\Http\Controllers\Sos\EmergencyAlertController::class, 'storeFromSos'])->name('broadcast.from-sos')->whereNumber('alert');
            Route::post('/broadcast/{emergencyAlert}/resolve', [\App\Http\Controllers\Sos\EmergencyAlertController::class, 'resolve'])->name('broadcast.resolve')->whereNumber('emergencyAlert');
        });

        Route::middleware('permission:sos.manage')->prefix('settings')->name('settings.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Sos\SosSettingsController::class, 'index'])->name('index');
            Route::post('/tiers', [\App\Http\Controllers\Sos\SosSettingsController::class, 'storeTier'])->name('tiers.store');
            Route::put('/tiers/{tier}', [\App\Http\Controllers\Sos\SosSettingsController::class, 'updateTier'])->name('tiers.update')->whereNumber('tier');
            Route::delete('/tiers/{tier}', [\App\Http\Controllers\Sos\SosSettingsController::class, 'destroyTier'])->name('tiers.destroy')->whereNumber('tier');
            Route::post('/external-contacts', [\App\Http\Controllers\Sos\SosSettingsController::class, 'storeExternalContact'])->name('external-contacts.store');
            Route::put('/external-contacts/{contact}', [\App\Http\Controllers\Sos\SosSettingsController::class, 'updateExternalContact'])->name('external-contacts.update')->whereNumber('contact');
            Route::delete('/external-contacts/{contact}', [\App\Http\Controllers\Sos\SosSettingsController::class, 'destroyExternalContact'])->name('external-contacts.destroy')->whereNumber('contact');
            Route::post('/responders/{user}/mobile', [\App\Http\Controllers\Sos\SosSettingsController::class, 'updateResponderMobile'])->name('responders.mobile')->whereNumber('user');
        });
    });

    // ── Issuances ─────────────────────────────────────────────────────────────
    // No group-level permission gate: any tagged recipient must be able to
    // reach these routes, and every method below already enforces its own
    // correct admin-or-recipient check (see IssuanceController).
    Route::prefix('issuances')->name('issuances.')->group(function () {
        Route::get('/',                       [\App\Http\Controllers\IssuanceController::class, 'index'])->name('index');
        Route::get('/create',                 [\App\Http\Controllers\IssuanceController::class, 'create'])->name('create')->middleware('permission:issuances.manage');
        Route::post('/',                      [\App\Http\Controllers\IssuanceController::class, 'store'])->name('store')->middleware('permission:issuances.manage');
        Route::get('/{issuance}/supplements/create', [\App\Http\Controllers\IssuanceController::class, 'createSupplement'])->name('supplements.create')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/supplements', [\App\Http\Controllers\IssuanceController::class, 'storeSupplement'])->name('supplements.store')->middleware('permission:issuances.manage');

        // Settings (manage only) — must be defined before /{issuance} to avoid route clash
        Route::middleware('permission:issuances.manage')->group(function () {
            Route::get('/settings',              [\App\Http\Controllers\IssuanceSettingsController::class, 'index'])->name('settings.index');
            Route::post('/settings/types',       [\App\Http\Controllers\IssuanceSettingsController::class, 'storeType'])->name('settings.types.store');
            Route::put('/settings/types/{code}', [\App\Http\Controllers\IssuanceSettingsController::class, 'updateType'])->name('settings.types.update');
            Route::delete('/settings/types/{code}', [\App\Http\Controllers\IssuanceSettingsController::class, 'destroyType'])->name('settings.types.destroy');
            Route::put('/settings/series',       [\App\Http\Controllers\IssuanceSettingsController::class, 'upsertSeries'])->name('settings.series.upsert');
        });

        Route::get('/{issuance}',             [\App\Http\Controllers\IssuanceController::class, 'show'])->name('show');
        Route::post('/{issuance}/release',    [\App\Http\Controllers\IssuanceController::class, 'release'])->name('release')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/approve',    [\App\Http\Controllers\IssuanceController::class, 'approve'])->name('approve')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/return',     [\App\Http\Controllers\IssuanceController::class, 'returnToCommittee'])->name('return')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/archive',    [\App\Http\Controllers\IssuanceController::class, 'archive'])->name('archive')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/unarchive',  [\App\Http\Controllers\IssuanceController::class, 'unarchive'])->name('unarchive')->middleware('permission:issuances.manage');
        Route::delete('/{issuance}',          [\App\Http\Controllers\IssuanceController::class, 'destroy'])->name('destroy')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/acknowledge',[\App\Http\Controllers\IssuanceController::class, 'acknowledge'])->name('acknowledge');
        Route::get('/{issuance}/pdf',         [\App\Http\Controllers\IssuanceController::class, 'downloadPdf'])->name('pdf');
        Route::get('/{issuance}/scan',        [\App\Http\Controllers\IssuanceController::class, 'viewScan'])->name('scan');
        Route::post('/{issuance}/recipients/{recipient}/resend', [\App\Http\Controllers\IssuanceController::class, 'resendRecipientEmail'])
            ->name('recipients.resend')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/recipients/resend-bulk', [\App\Http\Controllers\IssuanceController::class, 'resendBulkEmails'])
            ->name('recipients.resendBulk')->middleware('permission:issuances.manage');
        Route::post('/{issuance}/recipients', [\App\Http\Controllers\IssuanceController::class, 'addRecipients'])
            ->name('recipients.add')->middleware('permission:issuances.manage');
    });

    // ── Knowledge Management — OED Issuances ─────────────────────────────────
    Route::prefix('knowledge-management')->name('km.')->middleware('permission:km.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\KnowledgeManagementController::class, 'index'])->name('index');

        Route::middleware('permission:km.manage')->group(function () {
            Route::get('/create',                           [\App\Http\Controllers\KnowledgeManagementController::class, 'create'])->name('create');
            Route::post('/',                                [\App\Http\Controllers\KnowledgeManagementController::class, 'store'])->name('store');
            Route::get('/{oedIssuance}/edit',               [\App\Http\Controllers\KnowledgeManagementController::class, 'edit'])->name('edit');
            Route::put('/{oedIssuance}',                    [\App\Http\Controllers\KnowledgeManagementController::class, 'update'])->name('update');
            Route::delete('/{oedIssuance}',                 [\App\Http\Controllers\KnowledgeManagementController::class, 'destroy'])->name('destroy');
            Route::post('/categories',                      [\App\Http\Controllers\KnowledgeManagementController::class, 'storeCategory'])->name('categories.store');
            Route::put('/categories/{code}',                [\App\Http\Controllers\KnowledgeManagementController::class, 'updateCategory'])->name('categories.update');
        });

        Route::get('/{oedIssuance}',              [\App\Http\Controllers\KnowledgeManagementController::class, 'show'])->name('show');
        Route::post('/{oedIssuance}/acknowledge', [\App\Http\Controllers\KnowledgeManagementController::class, 'acknowledge'])->name('acknowledge');
        Route::get('/{oedIssuance}/file',         [\App\Http\Controllers\KnowledgeManagementController::class, 'viewFile'])->name('file');
        Route::get('/{oedIssuance}/download',     [\App\Http\Controllers\KnowledgeManagementController::class, 'download'])->name('download');
    });

    // ── Travel ───────────────────────────────────────────────────────────────
    Route::prefix('travel')->name('travel.')->middleware('permission:travel.view')->group(function () {
        Route::get('/dashboard', [\App\Http\Controllers\TravelController::class, 'dashboard'])->name('dashboard');
        Route::get('/', [\App\Http\Controllers\TravelController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\TravelController::class, 'store'])->name('store')->middleware('permission:travel.create');
        Route::get('/{travel}', [\App\Http\Controllers\TravelController::class, 'show'])->name('show');
        Route::put('/{travel}', [\App\Http\Controllers\TravelController::class, 'update'])->name('update');
        Route::post('/{travel}/submit', [\App\Http\Controllers\TravelController::class, 'submit'])->name('submit');
        Route::post('/{travel}/division-approve', [\App\Http\Controllers\TravelController::class, 'divisionApprove'])->name('division-approve')->middleware('permission:travel.approve.division');
        Route::post('/{travel}/fad-review', [\App\Http\Controllers\TravelController::class, 'fadReview'])->name('fad-review')->middleware('permission:travel.review.fad');
        Route::post('/{travel}/ocd-approve', [\App\Http\Controllers\TravelController::class, 'ocdApprove'])->name('ocd-approve')->middleware('permission:travel.approve.ocd');
        Route::post('/{travel}/return', [\App\Http\Controllers\TravelController::class, 'returnForRevision'])->name('return');
        Route::post('/{travel}/complete', [\App\Http\Controllers\TravelController::class, 'complete'])->name('complete')->middleware('permission:travel.review.fad|travel.finance');
        Route::post('/{travel}/liquidate', [\App\Http\Controllers\TravelController::class, 'liquidate'])->name('liquidate')->middleware('permission:travel.finance');
        Route::post('/{travel}/itinerary', [\App\Http\Controllers\TravelController::class, 'saveItinerary'])->name('itinerary.save');
        Route::post('/{travel}/links', [\App\Http\Controllers\TravelController::class, 'saveLinks'])->name('links.save');
        Route::post('/{travel}/flight-authority', [\App\Http\Controllers\TravelController::class, 'saveFlightAuthority'])->name('flight-authority.save');
        Route::post('/{travel}/flight-authority/approve', [\App\Http\Controllers\TravelController::class, 'approveFlightAuthority'])->name('flight-authority.approve')->middleware('permission:travel.review.fad');
        Route::post('/{travel}/attachments', [\App\Http\Controllers\TravelController::class, 'uploadAttachment'])->name('attachments.store');
        Route::get('/{travel}/attachments/{attachment}', [\App\Http\Controllers\TravelController::class, 'downloadAttachment'])->name('attachments.download');
        Route::delete('/{travel}/attachments/{attachment}', [\App\Http\Controllers\TravelController::class, 'deleteAttachment'])->name('attachments.destroy');
        Route::get('/{travel}/iot/print', [\App\Http\Controllers\TravelController::class, 'printIot'])->name('iot.print');
    });


    // ── Data Privacy Policy ───────────────────────────────────────────────────
    Route::get('/privacy', [\App\Http\Controllers\Policy\PolicyPageController::class, 'privacy'])->name('privacy.index');

    // ── Unified Approvals Inbox ───────────────────────────────────────────────
    Route::get('/inbox', [ApprovalInboxController::class, 'index'])->name('approvals.inbox');

    // ── Delegation of Authority (Special Order backed) ────────────────────────
    Route::get('/delegation/requests/{delegationRequest}/so', [\App\Http\Controllers\Delegation\SpecialOrderFileController::class, 'show'])->whereNumber('delegationRequest')->name('delegation.so.file');
    Route::get('/delegation/so/issuances', [\App\Http\Controllers\Delegation\SpecialOrderFileController::class, 'issuances'])->name('delegation.so.issuances');
    Route::prefix('delegation')->name('delegation.')->group(function () {
        $c = \App\Http\Controllers\Delegation\DelegationRequestController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('/employees', [$c, 'employees'])->name('employees');
        Route::post('/requests', [$c, 'store'])->name('requests.store');
        Route::get('/requests/{delegationRequest}', [$c, 'show'])->whereNumber('delegationRequest')->name('requests.show');
        Route::get('/requests/{delegationRequest}/export/{format}', [$c, 'export'])->whereNumber('delegationRequest')->name('requests.export');
        Route::post('/requests/{delegationRequest}/respond', [$c, 'respond'])->whereNumber('delegationRequest')->name('requests.respond');
        Route::post('/requests/{delegationRequest}/cancel', [$c, 'cancel'])->whereNumber('delegationRequest')->name('requests.cancel');
        Route::middleware('mfa.fresh')->group(function () use ($c) {
            Route::post('/requests/{delegationRequest}/approve', [$c, 'approve'])->whereNumber('delegationRequest')->name('requests.approve');
            Route::post('/requests/{delegationRequest}/return', [$c, 'returnForRevision'])->whereNumber('delegationRequest')->name('requests.return');
            Route::post('/requests/{delegationRequest}/reject', [$c, 'reject'])->whereNumber('delegationRequest')->name('requests.reject');
            Route::post('/requests/{delegationRequest}/revoke', [$c, 'revoke'])->whereNumber('delegationRequest')->name('requests.revoke');
        });
    });
    Route::get('/inbox/print', [ApprovalInboxController::class, 'print'])->name('approvals.print');
    Route::post('/inbox/reminder/seen', [ApprovalInboxController::class, 'reminderSeen'])->name('approvals.reminder.seen');
    Route::post('/inbox/bulk-approve', [ApprovalInboxController::class, 'bulkApprove'])->name('approvals.bulk-approve');
    Route::post('/inbox/{type}/{id}/approve', [ApprovalInboxController::class, 'approve'])->name('approvals.approve');
    Route::post('/inbox/{type}/{id}/decline', [ApprovalInboxController::class, 'decline'])->name('approvals.decline');
    Route::get('/inbox/class-record-approvals/{approval}/detail', [ApprovalInboxController::class, 'classRecordDetail'])->name('approvals.class-record-detail');
    Route::get('/inbox/wat-reviews/{review}/detail', [ApprovalInboxController::class, 'watDetail'])->name('approvals.wat-detail');
    Route::post('/inbox/wat-reviews/bulk-approve', [ApprovalInboxController::class, 'watBulkApprove'])->name('approvals.wat-bulk-approve');

    // Schedule (Human Resource)
    Route::get('/schedules', [\App\Http\Controllers\HumanResource\ScheduleController::class, 'index'])
        ->name('schedules.index');
    Route::post('/schedules', [\App\Http\Controllers\HumanResource\ScheduleController::class, 'store'])
        ->name('schedules.store');
    Route::put('/schedules/{id}', [\App\Http\Controllers\HumanResource\ScheduleController::class, 'update'])
        ->name('schedules.update');
    Route::delete('/schedules/{id}', [\App\Http\Controllers\HumanResource\ScheduleController::class, 'destroy'])
        ->name('schedules.destroy');
    
    // Date Parameters (Human Resource)
    Route::get('/hr/date-parameters', [\App\Http\Controllers\HumanResource\DateParametersController::class, 'index'])
        ->middleware('permission:hr.schedule.manage')
        ->name('hr.date-parameters.index');
    Route::post('/hr/date-parameters', [\App\Http\Controllers\HumanResource\DateParametersController::class, 'store'])
        ->middleware('permission:hr.schedule.manage')
        ->name('hr.date-parameters.store');
    Route::put('/hr/date-parameters/{id}', [\App\Http\Controllers\HumanResource\DateParametersController::class, 'update'])
        ->middleware('permission:hr.schedule.manage')
        ->name('hr.date-parameters.update');
    Route::delete('/hr/date-parameters/{id}', [\App\Http\Controllers\HumanResource\DateParametersController::class, 'destroy'])
        ->middleware('permission:hr.schedule.manage')
        ->name('hr.date-parameters.destroy');

    // Gate Pass Returns (HR): unreturned slips, reminders, DTR print releases
    Route::middleware('permission:hr.gatepass.returns.manage')->prefix('hr/gatepass/returns')->name('gatepass.returns.')->group(function () {
        $c = \App\Http\Controllers\HR\GatePassReturnController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::put('/settings', [$c, 'settings'])->name('settings');
        Route::post('/remind', [$c, 'remind'])->name('remind');
        Route::post('/release', [$c, 'release'])->name('release');
        Route::get('/export/{format}', [$c, 'export'])->whereIn('format', ['xlsx', 'pdf'])->name('export');
        Route::post('/{id}/resolve', [$c, 'resolve'])->whereNumber('id')->name('resolve');
        Route::delete('/{id}/resolve', [$c, 'unresolve'])->whereNumber('id')->name('unresolve');
    });

    // Gate Pass (Human Resource)
    Route::get('/hr/gatepass', [\App\Http\Controllers\HumanResource\GatePassController::class, 'index'])
        ->name('gatepass.index');
    Route::post('/hr/gatepass', [\App\Http\Controllers\HumanResource\GatePassController::class, 'store'])
        ->name('gatepass.store');
    // Division chief approve/decline via signed links (email)
    Route::get('/hr/gatepass/{id}/approve/{chief}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('gatepass.approve')
        ->middleware(['signed']);

    Route::get('/hr/gatepass/{id}/decline/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'showDeclineForm'])
        ->name('gatepass.decline')
        ->middleware(['signed']);

    Route::post('/hr/gatepass/{id}/decline/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'submitDecline'])
        ->name('gatepass.decline.submit')
        ->middleware(['signed']);

    // OCD signed routes for gatepass (Office of the Campus Director)
    // GET only shows the gate pass; the POST (same signed URL) is what approves.
    Route::get('/hr/gatepass/{id}/ocd/approve/{ocd}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('gatepass.ocd.approve')
        ->middleware(['signed']);

    Route::post('/hr/gatepass/{id}/ocd/approve/{ocd}', [\App\Http\Controllers\EmailApprovalLinkController::class, 'open'])
        ->name('gatepass.ocd.approve.submit')
        ->middleware(['signed']);

    Route::get('/hr/gatepass/{id}/ocd/decline/{ocd}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'showOcdDeclineForm'])
        ->name('gatepass.ocd.decline')
        ->middleware(['signed']);

    Route::post('/hr/gatepass/{id}/ocd/decline/{ocd}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'submitOcdDecline'])
        ->name('gatepass.ocd.decline.submit')
        ->middleware(['signed']);
    Route::get('/hr/gatepass/{id}/print', [\App\Http\Controllers\HumanResource\GatePassController::class, 'printView'])
        ->name('gatepass.print')
        ->middleware('auth');
    Route::get('/hr/gatepass/{id}/pdf', [\App\Http\Controllers\HumanResource\GatePassController::class, 'pdf'])
        ->name('gatepass.pdf')
        ->middleware('auth');
    Route::put('/hr/gatepass/{id}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'update'])
        ->name('gatepass.update');
    Route::delete('/hr/gatepass/{id}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'destroy'])
        ->name('gatepass.destroy');

    // Cancellation — owner requests, Division Chief decides (Administrator/HR
    // holding hr.gatepass.cancel.force bypass approval entirely).
    Route::post('/hr/gatepass/{id}/cancel/request', [\App\Http\Controllers\HumanResource\GatePassController::class, 'requestCancellation'])
        ->name('gatepass.cancel.request')
        ->middleware('permission:hr.gatepass.view');
    Route::post('/hr/gatepass/{id}/cancel/withdraw', [\App\Http\Controllers\HumanResource\GatePassController::class, 'withdrawCancellation'])
        ->name('gatepass.cancel.withdraw')
        ->middleware('permission:hr.gatepass.view');
    Route::post('/hr/gatepass/{id}/cancel/decide', [\App\Http\Controllers\HumanResource\GatePassController::class, 'decideCancellationInApp'])
        ->name('gatepass.cancel.decide')
        ->middleware('permission:hr.gatepass.approve');

    // Division Chief cancellation decision via signed email link
    Route::get('/hr/gatepass/{id}/cancel/approve/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'approveCancellationByDivisionChief'])
        ->name('gatepass.cancel.approve')
        ->middleware(['signed']);
    Route::post('/hr/gatepass/{id}/cancel/approve/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'submitCancellationApproval'])
        ->name('gatepass.cancel.approve.submit')
        ->middleware(['signed']);
    Route::get('/hr/gatepass/{id}/cancel/decline/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'showCancellationDeclineForm'])
        ->name('gatepass.cancel.decline')
        ->middleware(['signed']);
    Route::post('/hr/gatepass/{id}/cancel/decline/{chief}', [\App\Http\Controllers\HumanResource\GatePassController::class, 'submitCancellationDecline'])
        ->name('gatepass.cancel.decline.submit')
        ->middleware(['signed']);


    /*
    |--------------------------------------------------------------------------
    | Job Requests
    |--------------------------------------------------------------------------
    */
    Route::post('/csm', [\App\Http\Controllers\CsmResponseController::class, 'store'])->name('csm.store');

    // ── CSM Feedback Center (admin/MIS/Evaluation Committee) ──────────────────
    Route::get('/csm/dashboard', [\App\Http\Controllers\CSMFeedbackController::class, 'dashboard'])
        ->middleware('permission:csm.view')
        ->name('csm.dashboard');
    Route::get('/csm/offices', [\App\Http\Controllers\CSMFeedbackController::class, 'offices'])
        ->middleware('permission:csm.view')
        ->name('csm.offices.index');
    Route::get('/csm/list',      [\App\Http\Controllers\CSMFeedbackController::class, 'index'])
        ->middleware('permission:csm.view')
        ->name('csm.list');
    Route::get('/csm/list/{csmResponse}', [\App\Http\Controllers\CSMFeedbackController::class, 'show'])
        ->middleware('permission:csm.view')
        ->name('csm.show');
    Route::delete('/csm/list/{csmResponse}', [\App\Http\Controllers\CSMFeedbackController::class, 'destroy'])
        ->middleware('permission:csm.view')
        ->name('csm.destroy');
    Route::get('/csm/export',    [\App\Http\Controllers\CSMFeedbackController::class, 'export'])
        ->middleware('permission:csm.view')
        ->name('csm.export');
    Route::get('/mis/dashboard', [\App\Http\Controllers\MISDashboardController::class, 'index'])
        ->middleware('permission:it.requests.manage')
        ->name('mis.dashboard');
    Route::get('/job-requests/check-pending-itjr', [ITJobRequestController::class, 'checkPendingActedByMis'])->name('jobrequests.check-pending');
    Route::get('/job-requests/export-pdf', [ITJobRequestController::class, 'exportPdf'])->name('jobrequests.export-pdf');
    Route::get('/job-requests/queue', [ITJobRequestController::class, 'queue'])->name('jobrequests.queue');
    Route::put('/job-requests/{jobRequest}/priority', [ITJobRequestController::class, 'updatePriority'])->name('jobrequests.update-priority');
    Route::get('/job-requests', [ITJobRequestController::class, 'index'])->name('jobrequests.index');
    Route::get('/job-requests/create', [ITJobRequestController::class, 'create'])->name('jobrequests.create');
    Route::post('/job-requests', [ITJobRequestController::class, 'store'])->name('jobrequests.store');
    Route::delete('/job-requests/{jobRequest}', [ITJobRequestController::class, 'destroy'])
        ->middleware('permission:it.requests.manage')
        ->name('jobrequests.destroy');
    Route::get('/job-requests/{jobRequest}/print', [ITJobRequestController::class, 'printForm'])->name('jobrequests.print');
    Route::patch('/app-versions/{appVersion}', [\App\Http\Controllers\AppVersionController::class, 'update'])->name('app-versions.update');
    Route::get('/changelog', [\App\Http\Controllers\ChangelogController::class, 'index'])->name('changelog.index');
    Route::get('/changelog/print', [\App\Http\Controllers\ChangelogController::class, 'print'])->name('changelog.print');
    Route::post('/it-job-requests/{jobRequest}/confirm',[ITJobRequestController::class, 'confirmCompletion'])->name('jobrequests.confirm');
    Route::post('/it-job-requests/{jobRequest}/sign-completion', [ITJobRequestController::class, 'signCompletion'])->name('jobrequests.sign-completion');

    Route::get('/itjr/{jobRequest}/division-chief/{action}',[ITJobRequestController::class, 'approveByDivisionChief'])->name('itjr.dc.action');
    

    // Division Chief In-App Approval Dashboards
    Route::get('/vehicle-requests/dc-approval',   [\App\Http\Controllers\VehicleRequestController::class,  'divisionChiefApproval'])->name('vehicle-requests.dc-approval')->middleware('permission:vehicles.dc-approve');
    Route::get('/facility-requests/dc-approval',  [\App\Http\Controllers\FacilityRequestController::class, 'divisionChiefApproval'])->name('facility-requests.dc-approval')->middleware('permission:facilities.dc-approve');
    Route::get('/service-requests/dc-approval',   [\App\Http\Controllers\ServiceRequestController::class,  'divisionChiefApproval'])->name('service-requests.dc-approval')->middleware('permission:facilities.dc-approve');

    // FAD In-App Approval Dashboards
    Route::get('/facility-requests/fad-approval',                          [\App\Http\Controllers\FacilityRequestController::class, 'fadApproval'])->name('facility-requests.fad-approval')->middleware('permission:facilities.fad-approve');
    Route::post('/facility-requests/{facilityRequest}/fad-action',         [\App\Http\Controllers\FacilityRequestController::class, 'fadAction'])->name('facility-requests.fad-action')->middleware('permission:facilities.fad-approve');
    Route::post('/work-requests/{workRequest}/fad-action',                 [\App\Http\Controllers\WorkRequestController::class,     'fadAction'])->name('work-requests.fad-action')->middleware('permission:facilities.fad-approve');
    Route::get('/service-requests/fad-approval',                           [\App\Http\Controllers\ServiceRequestController::class,  'fadApproval'])->name('service-requests.fad-approval')->middleware('permission:facilities.fad-approve');
    Route::post('/service-requests/{serviceRequest}/fad-action',           [\App\Http\Controllers\ServiceRequestController::class,  'fadAction'])->name('service-requests.fad-action')->middleware('permission:facilities.fad-approve');

    // Vehicle FAD Approval Dashboard
    Route::get('/vehicle-requests/fad-approval', [VehicleRequestController::class, 'fadApproval'])->name('vehicle-requests.fad-approval');
    Route::post('/vehicle-requests/{vehicleRequest}/fad-action', [VehicleRequestController::class, 'fadApproveInApp'])->name('vehicle-requests.fad-action');

    // OCD Approval Dashboards
    Route::get('/vehicle-requests/ocd-approval', [VehicleRequestController::class, 'ocdApproval'])->middleware('role:OCD|Administrator')
        ->name('vehicle-requests.ocd-approval');
    Route::post('/vehicle-requests/{vehicleRequest}/ocd-action', [VehicleRequestController::class, 'approveByOCDInApp'])->middleware('role:OCD|Administrator')
        ->name('vehicle-requests.ocd-action');
    Route::get('/facility-requests/ocd-approval', [\App\Http\Controllers\FacilityRequestController::class, 'ocdApproval'])->middleware('role:Administrator')
        ->name('facility-requests.ocd-approval');
    Route::post('/facility-requests/{facilityRequest}/ocd-action', [\App\Http\Controllers\FacilityRequestController::class, 'ocdAction'])->middleware('role:Administrator')
        ->name('facility-requests.ocd-action');
    Route::get('/hr/gatepass/ocd-approval', [\App\Http\Controllers\HumanResource\GatePassController::class, 'ocdApproval'])->name('gatepass.ocd-approval');
    Route::post('/hr/gatepass/{id}/ocd-action', [\App\Http\Controllers\HumanResource\GatePassController::class, 'approveByOCDInApp'])->name('gatepass.ocd-action');
    Route::post('/hr/gatepass/{id}/unit-head', [\App\Http\Controllers\HumanResource\GatePassController::class, 'decideAsUnitHead'])->name('gatepass.unit-head.decide');

    // Vehicle Requests
    Route::get('/vehicle-requests', [VehicleRequestController::class, 'index'])->name('vehicle-requests.index');
    Route::post('/vehicle-requests', [VehicleRequestController::class, 'store'])->name('vehicle-requests.store');
    Route::post('/vehicle-requests/{vehicleRequest}/approve', [\App\Http\Controllers\VehicleRequestController::class, 'approveInApp'])->name('vehicle-requests.approve.inapp')->middleware('permission:vehicles.dc-approve');
    Route::post('/vehicle-requests/{vehicleRequest}/decline', [\App\Http\Controllers\VehicleRequestController::class, 'declineInApp'])->name('vehicle-requests.decline.inapp')->middleware('permission:vehicles.dc-approve');
    Route::post('/vehicle-requests/{vehicleRequest}/cancel', [\App\Http\Controllers\VehicleRequestController::class, 'cancel'])->name('vehicle-requests.cancel');
    Route::post('/vehicle-requests/{vehicleRequest}/sign-completion', [\App\Http\Controllers\VehicleRequestController::class, 'signCompletion'])->name('vehicle-requests.sign-completion');
    Route::post('/facility-requests/{facilityRequest}/sign-completion', [\App\Http\Controllers\FacilityRequestController::class, 'signCompletion'])->name('facility-requests.sign-completion');
    // Vehicle bookings API for calendar
    Route::get('/vehicle-bookings', [\App\Http\Controllers\VehicleRequestController::class, 'bookings'])->name('vehicle-requests.bookings');
    // Facility bookings API for calendar
    Route::get('/facility-bookings', [\App\Http\Controllers\FacilityRequestController::class, 'bookings'])->name('facility-requests.bookings');
    // Facility requests for a specific date (used by dashboard date modal)
    Route::get('/facility-requests/by-date', [\App\Http\Controllers\FacilityRequestController::class, 'byDate'])->name('facility-requests.byDate');
    // Activity Planner
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::post('/activities', [ActivityController::class, 'store'])->name('activities.store');
    Route::put('/activities/{activity}', [ActivityController::class, 'update'])->name('activities.update');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->name('activities.destroy');
    // Facility Requests
    Route::get('/facility-requests', [\App\Http\Controllers\FacilityRequestController::class, 'index'])->name('facility-requests.index');
    Route::post('/facility-requests', [\App\Http\Controllers\FacilityRequestController::class, 'store'])->name('facility-requests.store');
    Route::post('/facility-requests/{facilityRequest}/approve', [\App\Http\Controllers\FacilityRequestController::class, 'approveInApp'])->name('facility-requests.approve.inapp')->middleware('permission:facilities.dc-approve');
    Route::post('/facility-requests/{facilityRequest}/decline', [\App\Http\Controllers\FacilityRequestController::class, 'declineInApp'])->name('facility-requests.decline.inapp')->middleware('permission:facilities.dc-approve');
    Route::post('/facility-requests/{facilityRequest}/cancel', [\App\Http\Controllers\FacilityRequestController::class, 'cancel'])->name('facility-requests.cancel');
    // Work Requests (General Services)
    Route::get('/work-requests', [WorkRequestController::class, 'index'])->name('work-requests.index')->middleware('permission:facilities.view');
    Route::post('/work-requests', [WorkRequestController::class, 'store'])->name('work-requests.store')->middleware('permission:facilities.create');
    Route::put('/work-requests/{workRequest}', [WorkRequestController::class, 'update'])->name('work-requests.update')->middleware('permission:facilities.manage');
    Route::delete('/work-requests/{workRequest}', [WorkRequestController::class, 'destroy'])->name('work-requests.destroy')->middleware('permission:facilities.manage');

    // Completion endpoint — GSU Head / Admin (facilities.manage)
    Route::post('/work-requests/{workRequest}/complete', [WorkRequestController::class, 'complete'])
        ->name('work-requests.complete')
        ->middleware('permission:facilities.manage');
    // Interim progress update — GSU Head / Admin can post updates to the
    // requestor without marking the work request completed.
    Route::post('/work-requests/{workRequest}/update-note', [WorkRequestController::class, 'updateNote'])
        ->name('work-requests.update-note')
        ->middleware('permission:facilities.manage');
    Route::post('/work-requests/{workRequest}/pre-repair-inspection', [\App\Http\Controllers\WorkRequestPreRepairInspectionController::class, 'save'])
        ->name('work-requests.pre-repair-inspection.save')
        ->middleware('permission:facilities.view');
    Route::post('/work-requests/{workRequest}/pre-repair-inspection/submit', [\App\Http\Controllers\WorkRequestPreRepairInspectionController::class, 'submit'])
        ->name('work-requests.pre-repair-inspection.submit')
        ->middleware('permission:facilities.view');
    Route::post('/work-requests/{workRequest}/pre-repair-inspection/note', [\App\Http\Controllers\WorkRequestPreRepairInspectionController::class, 'note'])
        ->name('work-requests.pre-repair-inspection.note')
        ->middleware('permission:facilities.manage');
    Route::post('/work-requests/{workRequest}/pre-repair-inspection/return', [\App\Http\Controllers\WorkRequestPreRepairInspectionController::class, 'returnForRevision'])
        ->name('work-requests.pre-repair-inspection.return')
        ->middleware('permission:facilities.manage');
    Route::get('/work-requests/{workRequest}/pre-repair-inspection/print', [\App\Http\Controllers\WorkRequestPreRepairInspectionController::class, 'print'])
        ->name('work-requests.pre-repair-inspection.print')
        ->middleware('permission:facilities.view');

    // Print view for a single work request (printable slip)

    // Guidance — Dashboard & analytics
    Route::get('/guidance/dashboard', [\App\Http\Controllers\GuidanceConsultationController::class, 'dashboard'])->name('guidance.dashboard')->middleware('permission:guidance.view');

    // Guidance — Transaction report (date-range)
    Route::get('/guidance/reports', [\App\Http\Controllers\GuidanceConsultationController::class, 'transactionReport'])->name('guidance.reports')->middleware('permission:guidance.view');

    // Guidance — Consultations list (Guidance / Administrator only)
    Route::get('/guidance/consultations', [\App\Http\Controllers\GuidanceConsultationController::class, 'index'])->name('guidance.consultations.index')->middleware('permission:guidance.view');
    // Guidance — Referral page for Faculty / Staff
    Route::get('/guidance/refer', [\App\Http\Controllers\GuidanceConsultationController::class, 'referPage'])->name('guidance.refer')->middleware('permission:guidance.refer');
    Route::get('/guidance/students/search', [\App\Http\Controllers\GuidanceConsultationController::class, 'searchStudents'])->name('guidance.students.search')->middleware('permission:guidance.refer');
    Route::post('/guidance/referrals', [\App\Http\Controllers\GuidanceConsultationController::class, 'storeReferral'])->name('guidance.referrals.store')->middleware('permission:guidance.refer');
    Route::get('/guidance/my-referrals', [\App\Http\Controllers\GuidanceConsultationController::class, 'myReferrals'])->name('guidance.my-referrals')->middleware('permission:guidance.refer');
    Route::post('/guidance/consultations/{consultation}/receive', [\App\Http\Controllers\GuidanceConsultationController::class, 'acknowledgeReceipt'])->name('guidance.consultations.receive')->middleware('permission:guidance.manage');
    Route::post('/guidance/consultations/{consultation}/assign', [\App\Http\Controllers\GuidanceConsultationController::class, 'assign'])->name('guidance.consultations.assign')->middleware('permission:guidance.manage');
    Route::get('/guidance/consultations/{consultation}/admission-slip', [\App\Http\Controllers\GuidanceConsultationController::class, 'admissionSlip'])->name('guidance.consultations.admission-slip')->middleware('permission:guidance.manage');
    // Save intervention details (Guidance personnel only)
    Route::get('/guidance/consultations/{consultation}/intervention', [\App\Http\Controllers\GuidanceConsultationController::class, 'getIntervention'])->name('guidance.consultations.intervention.get')->middleware('permission:guidance.manage');
    Route::post('/guidance/consultations/{consultation}/intervention', [\App\Http\Controllers\GuidanceConsultationController::class, 'intervention'])->name('guidance.consultations.intervention')->middleware('permission:guidance.manage');

    // Guidance — Session Reports
    Route::get('/guidance/session-reports', [\App\Http\Controllers\GuidanceSessionReportController::class, 'index'])->name('guidance.session-reports.index')->middleware('permission:guidance.manage');
    Route::post('/guidance/session-reports', [\App\Http\Controllers\GuidanceSessionReportController::class, 'store'])->name('guidance.session-reports.store')->middleware('permission:guidance.manage');
    Route::put('/guidance/session-reports/{sessionReport}', [\App\Http\Controllers\GuidanceSessionReportController::class, 'update'])->name('guidance.session-reports.update')->middleware('permission:guidance.manage');
    Route::get('/guidance/session-reports/{sessionReport}/print', [\App\Http\Controllers\GuidanceSessionReportController::class, 'print'])->name('guidance.session-reports.print')->middleware('permission:guidance.manage');
