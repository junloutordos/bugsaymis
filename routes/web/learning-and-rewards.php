<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Recruitment — Public Job Portal (no auth required)
|--------------------------------------------------------------------------
*/
Route::prefix('jobs')->name('recruitment.public.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Recruitment\PublicVacancyController::class, 'index'])
        ->name('vacancies.index');
    Route::get('/track', [\App\Http\Controllers\Recruitment\PublicVacancyController::class, 'trackForm'])
        ->name('track');
    Route::post('/track', [\App\Http\Controllers\Recruitment\PublicVacancyController::class, 'track'])
        ->middleware('throttle:20,1,job-track')
        ->name('track.submit');
    Route::get('/{vacancy}', [\App\Http\Controllers\Recruitment\PublicVacancyController::class, 'show'])
        ->name('vacancies.show');
    Route::post('/{vacancy}/apply', [\App\Http\Controllers\Recruitment\PublicVacancyController::class, 'apply'])
        ->middleware('throttle:20,60,job-apply')
        ->name('vacancies.apply');
});
/*
|--------------------------------------------------------------------------
| Salary Grade Module
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'permission:recruitment.view'])->group(function () {
    Route::get('/salary-grades', [\App\Http\Controllers\SalaryGradeController::class, 'index'])
        ->name('salary-grades.index');
    Route::put('/salary-grades/{salaryGrade}', [\App\Http\Controllers\SalaryGradeController::class, 'update'])
        ->name('salary-grades.update');
    Route::post('/salary-grades/tranche', [\App\Http\Controllers\SalaryGradeController::class, 'storeTranche'])
        ->name('salary-grades.tranche.store');
    Route::post('/salary-grades/tranche/activate', [\App\Http\Controllers\SalaryGradeController::class, 'setCurrentTranche'])
        ->name('salary-grades.tranche.activate');
});

/*
|--------------------------------------------------------------------------
| Learning & Development (L&D) Module
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('lnd')->name('lnd.')->group(function () {

    // ── Learning Programs ─────────────────────────────────────────────────────
    Route::get('/programs', [\App\Http\Controllers\LnD\LearningProgramController::class, 'index'])
        ->name('programs.index');
    Route::post('/programs', [\App\Http\Controllers\LnD\LearningProgramController::class, 'store'])
        ->name('programs.store');
    Route::get('/programs/{learningProgram}', [\App\Http\Controllers\LnD\LearningProgramController::class, 'show'])
        ->name('programs.show');
    Route::put('/programs/{learningProgram}', [\App\Http\Controllers\LnD\LearningProgramController::class, 'update'])
        ->name('programs.update');
    Route::delete('/programs/{learningProgram}', [\App\Http\Controllers\LnD\LearningProgramController::class, 'destroy'])
        ->name('programs.destroy');
    Route::patch('/programs/{learningProgram}/status', [\App\Http\Controllers\LnD\LearningProgramController::class, 'updateStatus'])
        ->name('programs.status');

    // ── Training Sessions ─────────────────────────────────────────────────────
    Route::get('/sessions', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'index'])
        ->name('sessions.index');
    Route::post('/sessions', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'store'])
        ->name('sessions.store');
    Route::get('/sessions/{trainingSession}', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'show'])
        ->name('sessions.show');
    Route::put('/sessions/{trainingSession}', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'update'])
        ->name('sessions.update');
    Route::delete('/sessions/{trainingSession}', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'destroy'])
        ->name('sessions.destroy');
    Route::post('/sessions/{trainingSession}/attendance', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'markAttendance'])
        ->name('sessions.attendance');
    Route::post('/sessions/{trainingSession}/complete', [\App\Http\Controllers\LnD\TrainingSessionController::class, 'complete'])
        ->name('sessions.complete');
    Route::get('/sessions/{trainingSession}/evaluation-summary', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'sessionSummary'])
        ->name('sessions.evaluation-summary');

    // ── Training Participants ─────────────────────────────────────────────────
    Route::post('/sessions/{trainingSession}/participants', [\App\Http\Controllers\LnD\TrainingParticipantController::class, 'store'])
        ->name('participants.store');
    Route::delete('/participants/{trainingParticipant}', [\App\Http\Controllers\LnD\TrainingParticipantController::class, 'destroy'])
        ->name('participants.destroy');
    Route::patch('/participants/{trainingParticipant}/nomination', [\App\Http\Controllers\LnD\TrainingParticipantController::class, 'approveNomination'])
        ->name('participants.nomination');
    Route::post('/participants/{trainingParticipant}/certificate', [\App\Http\Controllers\LnD\TrainingParticipantController::class, 'uploadCertificate'])
        ->name('participants.certificate');

    // ── Employee Self-Service ─────────────────────────────────────────────────
    Route::get('/my-trainings', [\App\Http\Controllers\LnD\TrainingParticipantController::class, 'myTrainings'])
        ->name('my-trainings');
    Route::get('/my-idp', [\App\Http\Controllers\LnD\IDPController::class, 'myIdp'])
        ->name('my-idp');
    Route::post('/my-tna', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'submitOwn'])
        ->name('my-tna.store');

    // ── Training Needs (TNA) ──────────────────────────────────────────────────
    Route::get('/tna', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'index'])
        ->name('tna.index');
    Route::post('/tna', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'store'])
        ->name('tna.store');
    Route::put('/tna/{trainingNeed}', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'update'])
        ->name('tna.update');
    Route::delete('/tna/{trainingNeed}', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'destroy'])
        ->name('tna.destroy');
    Route::patch('/tna/{trainingNeed}/approve', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'approve'])
        ->name('tna.approve');
    Route::get('/tna/consolidation', [\App\Http\Controllers\LnD\TrainingNeedsController::class, 'consolidation'])
        ->name('tna.consolidation');

    // ── Individual Development Plans (IDP) ────────────────────────────────────
    Route::get('/idp', [\App\Http\Controllers\LnD\IDPController::class, 'index'])
        ->name('idp.index');
    Route::post('/idp', [\App\Http\Controllers\LnD\IDPController::class, 'store'])
        ->name('idp.store');
    Route::get('/idp/{iDP}', [\App\Http\Controllers\LnD\IDPController::class, 'show'])
        ->name('idp.show');
    Route::put('/idp/{iDP}', [\App\Http\Controllers\LnD\IDPController::class, 'update'])
        ->name('idp.update');
    Route::delete('/idp/{iDP}', [\App\Http\Controllers\LnD\IDPController::class, 'destroy'])
        ->name('idp.destroy');
    Route::patch('/idp/{iDP}/submit', [\App\Http\Controllers\LnD\IDPController::class, 'submit'])
        ->name('idp.submit');
    Route::patch('/idp/{iDP}/approve', [\App\Http\Controllers\LnD\IDPController::class, 'approve'])
        ->name('idp.approve');
    Route::patch('/idp/{iDP}/status', [\App\Http\Controllers\LnD\IDPController::class, 'updateStatus'])
        ->name('idp.status');
    Route::get('/team-idp', [\App\Http\Controllers\LnD\IDPController::class, 'teamIdp'])
        ->name('team-idp');

    // ── Kirkpatrick Evaluations ───────────────────────────────────────────────
    Route::get('/participants/{trainingParticipant}/evaluation', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'show'])
        ->name('evaluations.show');
    Route::post('/participants/{trainingParticipant}/evaluation/reaction', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'storeReaction'])
        ->name('evaluations.reaction');
    Route::post('/participants/{trainingParticipant}/evaluation/learning', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'storeLearning'])
        ->name('evaluations.learning');
    Route::post('/participants/{trainingParticipant}/evaluation/behavior', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'storeBehavior'])
        ->name('evaluations.behavior');
    Route::post('/participants/{trainingParticipant}/evaluation/results', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'storeResults'])
        ->name('evaluations.results');
    Route::patch('/participants/{trainingParticipant}/evaluation/feedback', [\App\Http\Controllers\LnD\TrainingEvaluationController::class, 'updateFeedback'])
        ->name('evaluations.feedback');
});

/*
|--------------------------------------------------------------------------
| Rewards & Recognition Module (PRAISE)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('rewards')->name('rewards.')->group(function () {

    // ── Dashboard ─────────────────────────────────────────────────────────────
    Route::get('/dashboard', [\App\Http\Controllers\Rewards\RecognitionReportController::class, 'dashboard'])
        ->name('dashboard');

    // ── Reports ───────────────────────────────────────────────────────────────
    Route::get('/reports', [\App\Http\Controllers\Rewards\RecognitionReportController::class, 'report'])
        ->name('reports');
    Route::get('/reports/annual', [\App\Http\Controllers\Rewards\RecognitionReportController::class, 'annual'])
        ->name('reports.annual');

    // ── Reward Types ──────────────────────────────────────────────────────────
    Route::get('/types', [\App\Http\Controllers\Rewards\PraiseAwardTypeController::class, 'index'])
        ->name('types.index');
    Route::post('/types', [\App\Http\Controllers\Rewards\PraiseAwardTypeController::class, 'store'])
        ->name('types.store');
    Route::patch('/types/{praiseAwardType}', [\App\Http\Controllers\Rewards\PraiseAwardTypeController::class, 'update'])
        ->name('types.update');
    Route::delete('/types/{praiseAwardType}', [\App\Http\Controllers\Rewards\PraiseAwardTypeController::class, 'destroy'])
        ->name('types.destroy');

    // ── Nominations ───────────────────────────────────────────────────────────
    Route::get('/nominations', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'index'])
        ->name('nominations.index');
    Route::get('/nominations/create', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'create'])
        ->name('nominations.create');
    Route::post('/nominations', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'store'])
        ->name('nominations.store');
    Route::get('/nominations/{praiseNomination}', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'show'])
        ->name('nominations.show');
    Route::get('/nominations/{praiseNomination}/pdf', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'downloadPdf'])
        ->name('nominations.pdf');
    Route::post('/nominations/{praiseNomination}/screen', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'screen'])
        ->name('nominations.screen');
    Route::delete('/nominations/{praiseNomination}', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'destroy'])
        ->name('nominations.destroy');

    // ── My Recognitions ───────────────────────────────────────────────────────
    Route::get('/my-recognitions', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'myNominations'])
        ->name('my-recognitions');

    // ── Evaluation Panel ──────────────────────────────────────────────────────
    Route::get('/evaluations', [\App\Http\Controllers\Rewards\PraiseEvaluationController::class, 'panel'])
        ->name('evaluations.panel');
    Route::post('/nominations/{praiseNomination}/evaluations', [\App\Http\Controllers\Rewards\PraiseEvaluationController::class, 'store'])
        ->name('evaluations.store');

    // ── Survey Rosters (Phase 3) ──────────────────────────────────────────────
    Route::get('/nominations/{praiseNomination}/surveys', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'index'])
        ->name('surveys.index');
    Route::post('/nominations/{praiseNomination}/surveys/{criterion}/respondents', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'storeRespondent'])
        ->name('surveys.respondents.store');
    Route::delete('/survey-rosters/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'destroyRespondent'])
        ->name('survey-rosters.destroy');

    // ── My Surveys (staff respondents) ────────────────────────────────────────
    Route::get('/my-surveys', [\App\Http\Controllers\Rewards\MySurveysController::class, 'index'])->name('my-surveys.index');
    Route::get('/my-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\MySurveysController::class, 'show'])->name('my-surveys.show');
    Route::post('/my-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\MySurveysController::class, 'submit'])->name('my-surveys.submit');

    // ── Approvals ─────────────────────────────────────────────────────────────
    Route::get('/approvals', [\App\Http\Controllers\Rewards\PraiseApprovalController::class, 'index'])
        ->name('approvals.index');
    Route::post('/nominations/{praiseNomination}/approve', [\App\Http\Controllers\Rewards\PraiseApprovalController::class, 'decide'])
        ->name('approvals.decide');

    // ── Awards (recording actual incentives) ──────────────────────────────────
    Route::get('/awards', [\App\Http\Controllers\Rewards\RewardController::class, 'index'])
        ->name('awards.index');
    Route::post('/nominations/{praiseNomination}/award', [\App\Http\Controllers\Rewards\RewardController::class, 'store'])
        ->name('awards.store');
    Route::patch('/awards/{reward}', [\App\Http\Controllers\Rewards\RewardController::class, 'update'])
        ->name('awards.update');

    // ── System-Level Forwards (Phase 4) ───────────────────────────────────────
    Route::get('/system-forwards', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'index'])
        ->name('system-forwards.index');
    Route::post('/nominations/{praiseNomination}/system-forward', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'store'])
        ->name('system-forwards.store');
    Route::post('/system-forwards/{praiseSystemForward}/decide', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'decide'])
        ->name('system-forwards.decide');

    // ── Appeals (Phase 4) ─────────────────────────────────────────────────────
    Route::get('/appeals', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'index'])
        ->name('appeals.index');
    Route::post('/nominations/{praiseNomination}/appeals', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'store'])
        ->name('appeals.store');
    Route::post('/appeals/{praiseAppeal}/decide', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'decide'])
        ->name('appeals.decide');

    // ── PRAISE Committee membership ───────────────────────────────────────────
    Route::get('/committee', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'index'])
        ->name('committee.index');
    Route::post('/committee', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'store'])
        ->name('committee.store');
    Route::patch('/committee/{praiseCommitteeMember}', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'update'])
        ->name('committee.update');
    Route::delete('/committee/{praiseCommitteeMember}', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'destroy'])
        ->name('committee.destroy');

    // ── Gantimpala Agad Award (PRAISE Form 4 — instant/spot recognition) ──────
    Route::prefix('gantimpala')->name('gantimpala.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'index'])
            ->name('index');
        Route::get('/create', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'create'])
            ->name('create');
        Route::post('/', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'store'])
            ->name('store');
        Route::get('/{gantimpalaNomination}', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'show'])
            ->name('show');
        Route::post('/{gantimpalaNomination}/under-review', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'markUnderReview'])
            ->name('under-review');
        Route::post('/{gantimpalaNomination}/endorse', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'endorse'])
            ->name('endorse');
        Route::post('/{gantimpalaNomination}/decide', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'decide'])
            ->name('decide');
        Route::post('/{gantimpalaNomination}/archive', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'archive'])
            ->name('archive');
        Route::get('/{gantimpalaNomination}/pdf', [\App\Http\Controllers\Rewards\GantimpalaNominationController::class, 'downloadPdf'])
            ->name('pdf');
    });
});

// ── Public Gantimpala Agad Kiosk (no auth — external party nominations) ───────
Route::prefix('kiosk/gantimpala-agad')->name('kiosk.gantimpala.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Public\GantimpalaKioskController::class, 'index'])
        ->middleware('throttle:30,1')
        ->name('index');
    Route::get('/employees/search', [\App\Http\Controllers\Public\GantimpalaKioskController::class, 'searchEmployees'])
        ->middleware('throttle:30,1')
        ->name('employees.search');
    Route::post('/', [\App\Http\Controllers\Public\GantimpalaKioskController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('store');
});
