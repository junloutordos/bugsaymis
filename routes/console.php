<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
*/
//Schedule::command('db:backup')->everyMinute();
// Holiday break: work reminders and digests wait until it ends. Emergency, security and data jobs are never skipped.
$onHolidayBreak = fn () => app(\App\Services\HolidayBreak::class)->active();
Schedule::command('mfa:cutover')->everyFiveMinutes()->withoutOverlapping(); // signs out old Dyna tokens once two-step sign-in becomes required
Schedule::command('approvals:email-pending')->everyFiveMinutes()->withoutOverlapping(10)->skip($onHolidayBreak); // one email per new item to each approver
Schedule::command('digests:dispatch')->everyFifteenMinutes()->withoutOverlapping(10)->skip($onHolidayBreak); // Atlas Digests: creates each due edition once, queues one email per person
Schedule::command('rc:survey-reminders')->dailyAt('09:00')->withoutOverlapping()->skip($onHolidayBreak); // Request Center: one reminder to rate a released request
Schedule::command('delegation:expire')->dailyAt('00:10')->withoutOverlapping(); // Delegation of Authority: end approved delegations whose Special Order period is over
Schedule::command('atlas:usage-rollup')->hourlyAt(5)->withoutOverlapping(); // WatchTower: roll buffered per-user/module usage into atlas_usage_hourly
Schedule::command('atlas:presence-snapshot')->everyFiveMinutes()->withoutOverlapping(); // WatchTower: keep Live Access hourly peaks (empty while collection is off)
Schedule::call(fn () => app(\App\Services\Atlas\AtlasWatchTowerInfraService::class)->warmSummary())->name('watchtower-warm-infra')->everyTwoMinutes()->withoutOverlapping(); // WatchTower: keep the overview figures warm so the page never pays for five AWS calls
Schedule::command('atlas:cost-sync')->dailyAt('03:30')->withoutOverlapping(); // WatchTower: copy AWS Cost Explorer daily cost by service (needs ce:GetCostAndUsage on the task role)
// DB backups (06:00, 08:00, 12:00, 17:00 PHT) are NOT scheduled here: a mysqldump launched from PHP fails silently
// in prod, so cron runs scripts/db-backup-dump.sh directly (/etc/cron.d/db-backup, see Dockerfile).

// ── HR: auto-generate DTR records for yesterday at 12:05 AM ──────────────
Schedule::command('hr:dtr:daily')->dailyAt('00:05')->withoutOverlapping();
Schedule::command('study-leave:sync')->dailyAt('00:02')->withoutOverlapping(); // Full-time study leave starts/ends on its dates (Faculty Loading + hazard exclusions)
Schedule::command('leave:scan-punch-conflicts')->dailyAt('06:20')->withoutOverlapping(); // approved leave days with DTR punches → HR review list + notices
// ── HR: lock unsubmitted DTR periods past their lock date, then remind/escalate ──
Schedule::command('dtr:submissions:auto-lock')->dailyAt('06:55')->withoutOverlapping()->skip(fn () => app(\App\Services\HolidayBreak::class)->pausesDtrLock());
Schedule::command('gatepass:return-reminders')->dailyAt('07:15')->withoutOverlapping()->skip($onHolidayBreak); // unreturned gate passes; both switches are off until HR turns them on
Schedule::command('dtr:submission-reminders')->dailyAt('07:05')->withoutOverlapping()->skip($onHolidayBreak);

// ── Payroll: accrue monthly leave credits on the 1st of each month ───────
Schedule::command('payroll:accrue-leave')->monthlyOn(1, '00:10')->withoutOverlapping();

// ── Disk space check (errors are watched by errors:alert; prod logs go to CloudWatch) ─────────────────────
Schedule::command('log:health')->dailyAt('06:00');
// New or repeated server errors and failed jobs, emailed to MIS (off until switched on in System Settings).
Schedule::command('errors:alert')->everyTenMinutes()->withoutOverlapping();
Schedule::command('teacher-eval:send-reminders')->dailyAt('06:30')->withoutOverlapping()->skip($onHolidayBreak); // in-app reminders; CID board shows the last run
Schedule::command('class-records:send-approval-reminders')->dailyAt('06:45')->withoutOverlapping()->skip($onHolidayBreak); // class record approvals; Monitor shows the last run
Schedule::command('class-records:send-character-rating-reminders')->dailyAt('06:50')->withoutOverlapping()->skip($onHolidayBreak); // CIM 4.6 character rating nudges

// ── Residence Hall: 8:00 AM clinic referral notice to the Clinic Nurse (+ next-day reminder, day-3 escalation to the Dormitory Manager) ──
Schedule::command('rh:send-clinic-referral-notices')->dailyAt('08:00')->withoutOverlapping();

// ── Residence Hall: 8:00 AM notice to the SSD Chief about last night's Headcount, Study Time and Lights Off (SWR-2026-0016) ──
Schedule::command('rh:send-nightly-summary')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('rh:send-housekeeping-reminder')->weekdays()->dailyAt('08:00')->withoutOverlapping(); // SWR-2026-0057: halls with no Good Housekeeping Checklist yet

// ── Weekly Assessment Tracker review reminders (bell + email): coordinators (Thursday 5PM review deadline), ACIDAA (Friday 12NN),
//    teachers with requested revisions, ACIDAA/CID Chief waiting signatures. Weekdays 07:00, plus last calls
//    Thursday 16:00 (coordinators) and Friday 11:00 (ACIDAA) — one hour before each deadline. ─────────────────────────────────────────────────────────
Schedule::command('wat:send-review-reminders')->weekdays()->at('07:00')->withoutOverlapping()->skip($onHolidayBreak);
Schedule::command('wat:send-review-reminders')->thursdays()->at('16:00')->withoutOverlapping()->skip($onHolidayBreak);
Schedule::command('wat:send-review-reminders')->fridays()->at('11:00')->withoutOverlapping()->skip($onHolidayBreak);

// ── Backup recency check: was a backup uploaded to Drive in the last 25h? ─
Schedule::command('backup:verify')->dailyAt('06:30')->withoutOverlapping();

// ── PDS: notify employees whose PDS is overdue for its annual update ─────
Schedule::command('pds:notify-annual-update')->dailyAt('07:00')->withoutOverlapping();

// ── Research Advisory: submission requirement reminders + overdue notices ─
// ── Homeroom Advisory: 5 PM reminder to subject teachers with unlogged class attendance (+ escalation to advisers/coordinators)
Schedule::command('homeroom:send-attendance-reminders')->weekdays()->at('17:00')->withoutOverlapping()->skip($onHolidayBreak);

Schedule::command('research:send-requirement-reminders')->dailyAt('07:30')->withoutOverlapping()->skip($onHolidayBreak);

// ── Computer Laboratories: reconcile priority reservations with any class
//    schedule changes made through bulk imports/restores that bypass model events.
Schedule::command('computer-labs:sync')->everyThirtyMinutes()->withoutOverlapping();

// ── Module Monitor: warm the shared system-wide metrics snapshot (audit_logs / notifications scans took
//    26–43 s per module on a cold cache in production; the snapshot lives 15 min, so refresh every 10) ──
Schedule::command('atlas:modules:warm-metrics')->everyTenMinutes()->withoutOverlapping(15);

// ── Atlas Sentinel: expire manual "Fix Now" requests stuck 'delivered' with
//    no result reported (device went offline/crashed mid-flight) ─────────
Schedule::command('atlas-sentinel:expire-stale-remediations')->everyFifteenMinutes()->withoutOverlapping();

// ── Atlas Sentinel: release auto-contained devices whose incident timed out
//    without IT confirmation — bounds the damage of a false-positive
//    containment without needing anyone to act ───────────────────────────
Schedule::command('atlas-sentinel:auto-release-containments')->everyFiveMinutes()->withoutOverlapping();

// ── Class Record: auto-create today's ILA date for every class record whose
//    subject has a scheduled ILP period today ────────────────────────────
Schedule::command('class-record:generate-ila-dates')->dailyAt('05:30')->withoutOverlapping();

// ── Committees: notify admins of committees below max_members capacity ───
Schedule::command('committees:vacancy-alerts')->dailyAt('07:45')->withoutOverlapping();

// ── Committees: notify assignees/board managers of overdue recurring task accomplishments ───
Schedule::command('committees:cadence-reminders')->dailyAt('08:00')->withoutOverlapping()->skip($onHolidayBreak);

// ── IPCR V2: progress-report reminders to employees/supervisors, escalation to the Division Chief ───
Schedule::command('ipcr-v2:progress-reminders')->weekdays()->dailyAt('08:15')->withoutOverlapping()->skip($onHolidayBreak);

// ── Committees: remind members of meetings starting within the reminder window ───
Schedule::command('committees:meeting-reminders')->hourly()->withoutOverlapping();

// ── Committees: end seats past their term/season end and sync the members' IPCR items ──
Schedule::command('committees:expire-seats')->dailyAt('01:30')->withoutOverlapping();

// Atlas Sentinel stale-device bell notifications removed 2026-07-17 (offline /
// not-reporting devices were spamming IT staff). The command still exists for
// manual runs: php artisan atlas-sentinel:notify-stale-devices

// ── Atlas Sentinel: time out unclaimed/overlong remote-help requests and
//    force-finalize sessions a dark agent never acked (must run often so an
//    abandoned request rotates its one-time password promptly) ─────────────
Schedule::command('atlas-sentinel:expire-remote-help')->everyMinute()->withoutOverlapping();

// ── SOS: advance alerts past their current tier's timeout ──────────────────
Schedule::command('sos:process-escalations')->everyMinute()->withoutOverlapping();

// NOTE: no pulse:trim schedule — the command does not exist. Pulse trims old
// entries itself from the pulse:work daemon (per pulse.storage.trim.keep).

// ── Meetings: close abandoned recordings (tab closed / crash) so their audio still gets processed ──
Schedule::command('meetings:close-stale')->everyFiveMinutes()->withoutOverlapping();

// ── Meetings: delete audio past its retention date (transcripts + minutes are kept) ──
Schedule::command('meetings:sync-vocabulary')->weeklyOn(0, '03:00')->when(fn () => config('meetings.vocabulary_enabled'))->withoutOverlapping();
Schedule::command('meetings:purge-audio')->dailyAt('02:00')->withoutOverlapping();

// Class Admission Slip nudges to AtlasGo students (school days only — the service also checks the calendar).
Schedule::command('admission-slips:notify-students')->weekdays()->dailyAt('16:30')->withoutOverlapping();
Schedule::command('admission-slips:notify-students --morning')->weekdays()->dailyAt('07:30')->withoutOverlapping();
Schedule::command('homeroom:notify-advisers-whereabouts')->weekdays()->dailyAt('16:45')->withoutOverlapping();

// Calendar of Activities: date-change requests unanswered after 3 working days go to the Planning Office
Schedule::command('calendar:escalate-change-requests')->dailyAt('08:00')->withoutOverlapping();

Schedule::command('error-reports:prune-occurrences')->dailyAt('03:30')->withoutOverlapping();

// Failed jobs older than 30 days are noise: keep the table small so the health checks and Pulse stay meaningful.
Schedule::command('queue:prune-failed --hours=720')->weeklyOn(0, '03:45')->withoutOverlapping();

// My Calendar — deliver due event reminders (in-app / push / email).
Schedule::command('calendar:send-reminders')->everyMinute()->withoutOverlapping();
Schedule::command('calendar:google-sync')->everyFifteenMinutes()->withoutOverlapping();
