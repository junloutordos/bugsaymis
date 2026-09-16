<?php

use App\Http\Controllers\AMS\ActivityController;
use App\Http\Controllers\AMS\ActivityFileController;
use App\Http\Controllers\AMS\ActivityMonitorController;
use App\Http\Controllers\AMS\ActivityReportController;
use App\Http\Controllers\AMS\CertificateController;
use App\Http\Controllers\AMS\EvaluationController;
use App\Http\Controllers\AMS\MyActivityController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AMS — Activity Management System
|--------------------------------------------------------------------------
|
| Manage/create routes require activities.manage; index/show are also
| reachable by activities.view_all and activities.monitor (read-only —
| ownership-based authorizeEdit()/authorizeManage() in the controller still
| block mutation actions for non-owners).
|
*/

Route::middleware(['web', 'auth', 'verified', 'permission:activities.manage|activities.view_all|activities.monitor|activities.evaluation_committee'])
    ->prefix('ams/activities')
    ->name('ams.activities.')
    ->group(function () {

        Route::get('/',             [ActivityController::class, 'index'])->name('index');
        Route::get('/create',       [ActivityController::class, 'create'])->name('create');
        Route::post('/',            [ActivityController::class, 'store'])->name('store');
        Route::get('/{activity}/edit', [ActivityController::class, 'edit'])->name('edit');
        Route::post('/{activity}',  [ActivityController::class, 'update'])->name('update');
        Route::delete('/{activity}',[ActivityController::class, 'destroy'])->name('destroy');

        // ── Lifecycle (postponed → move; not pursued → cancel) ──────────────────
        Route::post('/{activity}/move',   [ActivityController::class, 'move'])->name('move');
        Route::post('/{activity}/cancel', [ActivityController::class, 'cancel'])->name('cancel');

        // ── Co-Proponents ─────────────────────────────────────────────────────
        Route::post('/{activity}/co-proponents',
            [ActivityController::class, 'addCoProponent'])->name('co-proponents.add');
        Route::delete('/{activity}/co-proponents/{coProponent}',
            [ActivityController::class, 'removeCoProponent'])->name('co-proponents.remove');

        // ── Participants ──────────────────────────────────────────────────────
        Route::post('/{activity}/participants',
            [ActivityController::class, 'addParticipants'])->name('participants.add');
        Route::delete('/{activity}/participants/{participant}',
            [ActivityController::class, 'removeParticipant'])->name('participants.remove');
        Route::post('/{activity}/participants/{participant}/save-attendance',
            [ActivityController::class, 'saveEmployeeAttendance'])->name('participants.save-attendance');
        Route::post('/{activity}/participants/{participant}/save-student-attendance',
            [ActivityController::class, 'saveStudentAttendance'])->name('participants.save-student-attendance');

        // ── Student Attendance (section roster) ───────────────────────────────
        Route::get('/{activity}/participants/{participant}/students',
            [ActivityController::class, 'sectionStudents'])->name('participants.students');
        Route::post('/{activity}/participants/{participant}/save-section-attendance',
            [ActivityController::class, 'saveSectionAttendance'])->name('participants.save-section-attendance');

        // ── Evaluation links ──────────────────────────────────────────────────
        Route::post('/{activity}/participants/send-evaluation-links',
            [ActivityController::class, 'sendEvaluationLinks'])->name('participants.send-evaluation-links');

        // ── Evaluation period ────────────────────────────────────────────────
        Route::post('/{activity}/evaluation-period/toggle',
            [ActivityController::class, 'toggleEvaluationPeriod'])->name('evaluation-period.toggle');

        // ── Comprehensive report ─────────────────────────────────────────────
        Route::get('/{activity}/report',       [ActivityReportController::class, 'show'])->name('report');
        Route::get('/{activity}/report/print', [ActivityReportController::class, 'print'])->name('report.print');

        // ── Certificates ─────────────────────────────────────────────────────
        Route::post('/{activity}/certificates/generate',
            [CertificateController::class, 'generate'])->name('certificates.generate');
        Route::get('/{activity}/participants/{participant}/certificate',
            [CertificateController::class, 'downloadParticipant'])->name('certificates.download.participant');
        Route::get('/{activity}/students/{attendance}/certificate',
            [CertificateController::class, 'downloadStudent'])->name('certificates.download.student');

        // ── Attachment proxy (private S3, or legacy disk('public') redirect) ────
        Route::get('/{activity}/file/{field}', [ActivityFileController::class, 'show'])
            ->name('file')
            ->where('field', '[a-z_]+');

        // ── Evaluation Excel export (evaluation committee/owner/co-proponent) ──
        Route::get('/{activity}/evaluations/export',
            [ActivityController::class, 'exportEvaluations'])->name('evaluations.export');

        // ── Show (registered last so /{activity} never shadows specific routes)
        Route::get('/{activity}',   [ActivityController::class, 'show'])->name('show');

    });

// ── Monitoring dashboard (evaluation committee/management/administrator) ──────
Route::middleware(['web', 'auth', 'verified', 'permission:activities.monitor|activities.evaluation_committee'])
    ->prefix('ams/monitor')
    ->name('ams.monitor.')
    ->group(function () {
        Route::get('/', [ActivityMonitorController::class, 'index'])->name('index');
        Route::get('/export', [ActivityMonitorController::class, 'export'])->name('export');
    });

// ── My Activities (authenticated, any user) ───────────────────────────────────
Route::middleware(['web', 'auth', 'verified'])
    ->prefix('ams/my-activities')
    ->name('ams.my-activities.')
    ->group(function () {
        Route::get('/',                        [MyActivityController::class, 'index'])->name('index');
        Route::get('/{activity}/certificate',  [MyActivityController::class, 'downloadCertificate'])->name('certificate');
        Route::get('/{activity}',              [MyActivityController::class, 'show'])->name('show');
    });

// ── Public certificate verification (no auth) ─────────────────────────────────
Route::middleware(['web'])
    ->prefix('ams/verify')
    ->name('ams.certificates.')
    ->group(function () {
        Route::get('/{activity}/{hash}', [CertificateController::class, 'verify'])->name('verify');
    });

// ── Public evaluation form (no auth) ──────────────────────────────────────────
Route::middleware(['web'])
    ->prefix('ams/activities')
    ->name('ams.activities.')
    ->group(function () {
        Route::get('/{activity}/evaluate/{hash}',  [EvaluationController::class, 'show'])->name('evaluate.show');
        Route::post('/{activity}/evaluate/{hash}', [EvaluationController::class, 'store'])->name('evaluate.store');

        // ── Walk-in (QR, no pre-registered participant) ─────────────────────
        Route::get('/{activity}/evaluate-walkin/{qrToken}',  [EvaluationController::class, 'showWalkin'])->name('evaluate.walkin.show');
        Route::post('/{activity}/evaluate-walkin/{qrToken}', [EvaluationController::class, 'storeWalkin'])->name('evaluate.walkin.store');
    });
