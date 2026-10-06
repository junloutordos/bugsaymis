# Teacher Evaluation Follow-up (Steps 4–6) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After a teacher's evaluation is released, carry it through the post-evaluation conference, a three-sign-off improvement plan, progress monitoring with in-app reminders, and filing under R-13-CID-206 with a copy to HR.

**Architecture:** Extends the Plan A module (`App\Models\TeacherEvaluation`, `App\Services\TeacherEvaluation`). Five new additive tables. Releasing a result idempotently creates one conference row and one plan row per teacher per period. Services own the state machines and authorization; controllers stay thin; Inertia + Vue pages extend the existing CID / My Evaluations / Unit Results pages.

**Tech Stack:** Laravel 12 / PHP 8.4, Vue 3 `<script setup>` + Inertia 2, Tailwind 3, mPDF 8, AWS S3 (private), Laravel scheduler, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-10-06-teacher-evaluation-followup-design.md` (builds on Plan A, built and merged to local `main`: `docs/superpowers/plans/2026-10-06-student-teacher-evaluation.md`).

## Global Constraints

- Branch `devoct2026`; stage files **by path** (never `git add -A` / `.`); check `git status --short` before each commit (shared checkout; another session may switch branches — verify `git branch --show-current`).
- Migrations additive only, name format `YYYY_MM_DD_HHMMSS_description.php`, always a `down()`, guarded with `Schema::hasTable` so they are resumable.
- Controllers return `Inertia::render(...)` or JSON; never Blade pages. PDFs via mPDF with `'tempDir' => sys_get_temp_dir()`; PDFs are plain print layouts (no purple/indigo).
- Files only via `Storage::disk('s3')` (private). Uploads are **base64 data-URI JSON**, never `multipart/form-data` (Cloudflare WAF).
- Plain JS in Vue (no TypeScript). Philippine locale for dates/numbers. Local pagination 15/page. Indigo-dominant UI; no gradient text / glass.
- Do not use `Auth::user()->role_id`; use `hasAnyRole()` / `hasPermission()`. Soft state is a status column, never `SoftDeletes`.
- Use `Carbon::parse()` for date-cast attributes (never `new DateTime()`).
- Conference **notes are confidential**: visible only to that teacher, that teacher's AUH, and `cid.teacher-eval.manage`; never in the HR packet; every view is audit-logged.
- One conference and one plan per teacher per period (unique `(period_id, teacher_id)`).
- Plan sign-off order is fixed: teacher agrees → AUH confirms → CID Chief approves. Chief approval is enforced **in the service** (`CID Chief` role or Administrator), not only by route middleware. If the teacher heads their own unit (`auh_id` is NULL) the CID Chief acts as AUH; a CID Chief's own plan needs an Administrator to approve.
- Reminders are **in-app only** (no email), idempotent per row via `last_reminded_on`, and each nightly run writes a `teacher_eval_reminder_runs` row. Emails are reserved for: conference scheduled, plan approved, filing → HR.
- Prod never auto-seeds: new permissions are added to `TeacherEvaluationPermissionSeeder` and run once via ECS exec after deploy.
- Dev `.env` sends REAL mail: tests use `Mail::fake()`; manual runs use the log mailer.
- Test command (private scratch DB if `bugsaymis_test` is contended — poll `SHOW PROCESSLIST`, never drop it; each run spends ~60 s in `migrate:fresh`):
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test <path-or---filter>"`
- `students` is MyISAM (survives test rollbacks): never hardcode student ids in tests — use the existing fixture helpers.

## Review Focus

1. **Notes leaking:** conference `notes` must not appear for another teacher, another unit's AUH, HR, or in the filing packet/view — pinned in Tasks 2, 5 and 7.
2. **Out-of-order or wrong-role plan transitions** (teacher confirming, AUH approving, chief authoring, approving twice, returning from the wrong stage) and the AUH-is-teacher / Chief-is-teacher cases — Task 3.
3. **Reminder idempotency and silence:** running the command twice in a day sends once; done/dropped actions, completed plans and cancelled/held conferences never remind; a stale or missing heartbeat is visible — Task 4.
4. **Filing with incomplete teachers, re-filing, a missing/zero HR recipient list, and a bad scan upload** (wrong mime, oversize, not base64) — Task 5.
5. **A teacher with no released result, or an inactive teacher/AUH account,** must not break the board, release hook or reminders (no null dereference) — Tasks 2, 4 and 6.
6. **Re-release of a result** must not duplicate or reset an existing conference/plan — Task 2.

## File Structure

| Path | Responsibility |
|---|---|
| `database/migrations/2026_10_06_120000_create_teacher_evaluation_followup_tables.php` | 5 new tables |
| `app/Models/TeacherEvaluation/{Conference,ImprovementPlan,PlanAction,Filing,ReminderRun}.php` | Models |
| `app/Services/TeacherEvaluation/FollowUpService.php` | Row creation on release, AUH/Chief role helpers, recipient lookups |
| `app/Services/TeacherEvaluation/ConferenceService.php` | Schedule / record / cancel / acknowledge, notes visibility |
| `app/Services/TeacherEvaluation/PlanService.php` | Plan actions, state machine, progress updates, suggested focus |
| `app/Services/TeacherEvaluation/PlanForbiddenException.php` | 403-mapped `DomainException` |
| `app/Services/TeacherEvaluation/ReminderService.php`, `app/Console/Commands/TeacherEvalSendReminders.php` | Nightly in-app reminders + heartbeat |
| `app/Services/TeacherEvaluation/FilingService.php` | Checklist, file/re-file, scan upload, HR notice |
| `app/Mail/TeacherEvaluation{ConferenceScheduled,PlanApproved,FilingHr}Mail.php`, `resources/views/emails/teacher_evaluation_{conference,plan_approved,filing}.blade.php` | Emails |
| `app/Http/Controllers/CID/TeacherEvaluationFollowUpController.php` (+ `MyTeacherEvaluationController`, `UnitTeacherEvaluationController` edits) | Endpoints |
| `resources/js/Pages/CID/TeacherEvaluation/Partials/{FollowUpTab,FilingTab}.vue`, edits to `Show.vue`, `MyEvaluation.vue`, `UnitResults.vue` | UI |
| `resources/views/teacher-evaluation/pdf/filing_{cover,teacher}.blade.php` | Filing packet pages |
| `tests/Feature/TeacherEvaluation/*FollowUp*Test.php` etc. | Tests |

---

### Task 1: Schema, models, permissions, fixture helper

**Files:**
- Create: `database/migrations/2026_10_06_120000_create_teacher_evaluation_followup_tables.php`
- Create: `app/Models/TeacherEvaluation/{Conference,ImprovementPlan,PlanAction,Filing,ReminderRun}.php`
- Modify: `database/seeders/TeacherEvaluationPermissionSeeder.php`, `tests/Support/CreatesTeacherEvaluationFixtures.php`
- Test: `tests/Feature/TeacherEvaluation/FollowUpSchemaTest.php`

**Interfaces:**
- Produces: models above (relations: `Conference::{period,teacher,auh}`, `ImprovementPlan::{period,teacher,auh,actions}`, `PlanAction::plan`, `Filing::{period,filer}`); permissions `cid.teacher-eval.plan` (Administrator, AUH) and `cid.teacher-eval.view-filing` (Administrator, HR, CID Chief, CID Secretary); fixture helper `userWithRole(string $role, array $permissions = [], array $attrs = []): User`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/TeacherEvaluation/FollowUpSchemaTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\Role;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use Database\Seeders\TeacherEvaluationPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpSchemaTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    public function test_followup_tables_exist_with_the_expected_columns(): void
    {
        $expect = [
            'teacher_eval_conferences' => ['period_id', 'teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by', 'notes', 'teacher_ack_at', 'teacher_comment', 'last_reminded_on'],
            'teacher_eval_improvement_plans' => ['period_id', 'teacher_id', 'auh_id', 'status', 'return_note', 'teacher_agreed_at', 'auh_confirmed_at', 'auh_confirmed_by', 'chief_approved_at', 'chief_approved_by', 'completed_at', 'last_reminded_on'],
            'teacher_eval_plan_actions' => ['plan_id', 'section_id', 'focus', 'action', 'timeline', 'due_date', 'status', 'progress_note', 'completed_at', 'updated_by', 'last_reminded_on'],
            'teacher_eval_filings' => ['period_id', 'file_code', 'filed_at', 'filed_by', 'incomplete_count', 'version', 'packet_s3_key', 'scan_s3_key', 'hr_notified_at', 'hr_recipient_count'],
            'teacher_eval_reminder_runs' => ['ran_at', 'sent_count'],
        ];
        foreach ($expect as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "$table missing");
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "$table.$column missing");
            }
        }
    }

    public function test_one_conference_and_one_plan_per_teacher_per_period(): void
    {
        $period = $this->period();
        $teacher = $this->teacher();
        Conference::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'to_schedule']);
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $this->expectException(QueryException::class);
        Conference::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'to_schedule']);
    }

    public function test_plan_uniqueness_is_enforced_too(): void
    {
        $period = $this->period();
        $teacher = $this->teacher();
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $this->expectException(QueryException::class);
        ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);
    }

    public function test_seeder_grants_plan_to_auh_and_view_filing_to_hr_only(): void
    {
        foreach (['Administrator', 'AUH', 'HR', 'CID Chief', 'Faculty'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }

        $this->seed(TeacherEvaluationPermissionSeeder::class);
        $perms = fn (string $role) => Role::where('name', $role)->first()->permissions()->pluck('name')->all();

        $this->assertContains('cid.teacher-eval.plan', $perms('AUH'));
        $this->assertContains('cid.teacher-eval.view-unit', $perms('AUH'));
        $this->assertContains('cid.teacher-eval.view-filing', $perms('HR'));
        $this->assertContains('cid.teacher-eval.view-filing', $perms('CID Chief'));
        $this->assertNotContains('cid.teacher-eval.plan', $perms('Faculty'));
        $this->assertNotContains('cid.teacher-eval.view-filing', $perms('Faculty'));
        $this->assertNotContains('cid.teacher-eval.plan', $perms('HR'));
    }

    public function test_user_with_role_helper_grants_the_role_and_permissions(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        $this->assertTrue($chief->hasAnyRole(['CID Chief']));
        $this->assertTrue($chief->hasPermission('cid.teacher-eval.manage'));
        $this->assertSame('active', $chief->status);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run the test command with `tests/Feature/TeacherEvaluation/FollowUpSchemaTest.php`. Expected: FAIL (model/table missing, `userWithRole` undefined).

- [ ] **Step 3: Migration**

`database/migrations/2026_10_06_120000_create_teacher_evaluation_followup_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_eval_conferences')) {
            Schema::create('teacher_eval_conferences', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('auh_id')->nullable();
                $t->enum('status', ['to_schedule', 'scheduled', 'held', 'cancelled'])->default('to_schedule');
                $t->timestamp('scheduled_at')->nullable();
                $t->string('venue', 160)->nullable();
                $t->timestamp('held_at')->nullable();
                $t->unsignedBigInteger('conducted_by')->nullable();
                $t->text('notes')->nullable();
                $t->timestamp('teacher_ack_at')->nullable();
                $t->text('teacher_comment')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id'], 'tec_period_teacher_uq');
                $t->index('status', 'tec_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_improvement_plans')) {
            Schema::create('teacher_eval_improvement_plans', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('auh_id')->nullable();
                $t->enum('status', ['draft', 'awaiting_teacher', 'awaiting_auh', 'awaiting_chief', 'approved', 'completed'])->default('draft');
                $t->text('return_note')->nullable();
                $t->timestamp('teacher_agreed_at')->nullable();
                $t->timestamp('auh_confirmed_at')->nullable();
                $t->unsignedBigInteger('auh_confirmed_by')->nullable();
                $t->timestamp('chief_approved_at')->nullable();
                $t->unsignedBigInteger('chief_approved_by')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id'], 'tep_period_teacher_uq');
                $t->index('status', 'tep_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_plan_actions')) {
            Schema::create('teacher_eval_plan_actions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('plan_id')->constrained('teacher_eval_improvement_plans')->cascadeOnDelete();
                $t->unsignedBigInteger('section_id')->nullable();
                $t->string('focus', 200);
                $t->text('action');
                $t->string('timeline', 160)->nullable();
                $t->date('due_date')->nullable();
                $t->enum('status', ['pending', 'in_progress', 'done', 'dropped'])->default('pending');
                $t->text('progress_note')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->date('last_reminded_on')->nullable();
                $t->timestamps();
                $t->index(['plan_id', 'status'], 'tepa_plan_status_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_filings')) {
            Schema::create('teacher_eval_filings', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->unique()->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->string('file_code', 40)->default('R-13-CID-206');
                $t->timestamp('filed_at');
                $t->unsignedBigInteger('filed_by');
                $t->unsignedInteger('incomplete_count')->default(0);
                $t->unsignedSmallInteger('version')->default(1);
                $t->string('packet_s3_key', 255)->nullable();
                $t->string('scan_s3_key', 255)->nullable();
                $t->timestamp('hr_notified_at')->nullable();
                $t->unsignedInteger('hr_recipient_count')->default(0);
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('teacher_eval_reminder_runs')) {
            Schema::create('teacher_eval_reminder_runs', function (Blueprint $t) {
                $t->id();
                $t->timestamp('ran_at');
                $t->unsignedInteger('sent_count')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['reminder_runs', 'filings', 'plan_actions', 'improvement_plans', 'conferences'] as $name) {
            Schema::dropIfExists("teacher_eval_{$name}");
        }
    }
};
```

- [ ] **Step 4: Models**

`app/Models/TeacherEvaluation/Conference.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Conference extends Model
{
    protected $table = 'teacher_eval_conferences';
    protected $fillable = [
        'period_id', 'teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by',
        'notes', 'teacher_ack_at', 'teacher_comment', 'last_reminded_on',
    ];
    protected $casts = [
        'scheduled_at' => 'datetime', 'held_at' => 'datetime', 'teacher_ack_at' => 'datetime', 'last_reminded_on' => 'date',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function auh(): BelongsTo { return $this->belongsTo(User::class, 'auh_id'); }
}
```

`ImprovementPlan.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImprovementPlan extends Model
{
    protected $table = 'teacher_eval_improvement_plans';
    protected $fillable = [
        'period_id', 'teacher_id', 'auh_id', 'status', 'return_note', 'teacher_agreed_at', 'auh_confirmed_at',
        'auh_confirmed_by', 'chief_approved_at', 'chief_approved_by', 'completed_at', 'last_reminded_on',
    ];
    protected $casts = [
        'teacher_agreed_at' => 'datetime', 'auh_confirmed_at' => 'datetime', 'chief_approved_at' => 'datetime',
        'completed_at' => 'datetime', 'last_reminded_on' => 'date',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function auh(): BelongsTo { return $this->belongsTo(User::class, 'auh_id'); }
    public function actions(): HasMany { return $this->hasMany(PlanAction::class, 'plan_id')->orderBy('due_date')->orderBy('id'); }
}
```

`PlanAction.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanAction extends Model
{
    protected $table = 'teacher_eval_plan_actions';
    protected $fillable = [
        'plan_id', 'section_id', 'focus', 'action', 'timeline', 'due_date', 'status', 'progress_note',
        'completed_at', 'updated_by', 'last_reminded_on',
    ];
    protected $casts = ['due_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'last_reminded_on' => 'date'];

    public function plan(): BelongsTo { return $this->belongsTo(ImprovementPlan::class, 'plan_id'); }
}
```

`Filing.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Filing extends Model
{
    protected $table = 'teacher_eval_filings';
    protected $fillable = [
        'period_id', 'file_code', 'filed_at', 'filed_by', 'incomplete_count', 'version',
        'packet_s3_key', 'scan_s3_key', 'hr_notified_at', 'hr_recipient_count',
    ];
    protected $casts = ['filed_at' => 'datetime', 'hr_notified_at' => 'datetime'];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function filer(): BelongsTo { return $this->belongsTo(User::class, 'filed_by'); }
}
```

`ReminderRun.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class ReminderRun extends Model
{
    protected $table = 'teacher_eval_reminder_runs';
    public $timestamps = false;
    protected $fillable = ['ran_at', 'sent_count'];
    protected $casts = ['ran_at' => 'datetime'];
}
```

- [ ] **Step 5: Seeder and fixture helper**

In `database/seeders/TeacherEvaluationPermissionSeeder.php` add two entries to `PERMISSIONS` and two grant lines in `run()`:

```php
        'cid.teacher-eval.plan' => 'Author and confirm improvement plans for teachers in own academic unit (AUH)',
        'cid.teacher-eval.view-filing' => 'View filed teacher evaluation packets (HR)',
```

```php
        $this->grant(['Administrator', 'AUH'], ['cid.teacher-eval.plan']);
        $this->grant(['Administrator', 'HR', 'CID Chief', 'CID Secretary'], ['cid.teacher-eval.view-filing']);
```

Append to `tests/Support/CreatesTeacherEvaluationFixtures.php` (add imports `App\Models\Permission`, `App\Models\Role`):

```php
    /** An active employee holding a role (created if missing) that carries the given permissions. */
    protected function userWithRole(string $role, array $permissions = [], array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['status' => 'active', 'account_type' => 'employee'], $attrs));
        $roleModel = Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $name) {
            $roleModel->permissions()->syncWithoutDetaching([
                Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $name])->id,
            ]);
        }
        $user->roles()->attach($roleModel);

        return $user;
    }
```

- [ ] **Step 6: Run migrations in dev, then the tests**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_10_06_120000_create_teacher_evaluation_followup_tables.php"`, then the test command on `tests/Feature/TeacherEvaluation/FollowUpSchemaTest.php`. Expected: PASS (5 tests). Also run the dev seeder: `php artisan db:seed --class="Database\\Seeders\\TeacherEvaluationPermissionSeeder"`.

- [ ] **Step 7: Commit**

```bash
git status --short
git add database/migrations/2026_10_06_120000_create_teacher_evaluation_followup_tables.php app/Models/TeacherEvaluation \
  database/seeders/TeacherEvaluationPermissionSeeder.php tests/Support/CreatesTeacherEvaluationFixtures.php \
  tests/Feature/TeacherEvaluation/FollowUpSchemaTest.php
git commit -m "feat(teacher-eval): follow-up schema, models and permissions

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 2: Follow-up rows on release, conference service, notes visibility

**Files:**
- Create: `app/Services/TeacherEvaluation/FollowUpService.php`, `app/Services/TeacherEvaluation/ConferenceService.php`
- Create: `app/Services/TeacherEvaluation/PlanForbiddenException.php`
- Create: `app/Mail/TeacherEvaluationConferenceScheduledMail.php`, `resources/views/emails/teacher_evaluation_conference.blade.php`
- Modify: `app/Services/TeacherEvaluation/ReleaseService.php`, `tests/Support/CreatesTeacherEvaluationFixtures.php`
- Test: `tests/Feature/TeacherEvaluation/ConferenceTest.php`

**Interfaces:**
- Consumes: `UnitResolver::unitFor(User): ?AcademicUnit`, `NotificationService::notifyUser(User,string,string,string,string,?string)`, `AuditLogger::log`, models (Task 1)
- Produces:
  - `FollowUpService::ensureRows(Period $period, int $teacherId): void` (idempotent; `auh_id` = the unit head, or NULL when the teacher heads their own unit or has no unit)
  - `FollowUpService::actsAsAuh(User $user, ?int $auhId): bool`, `::isChief(User): bool`, `::chiefs(): Collection<User>`, `::auhRecipients(?int $auhId): Collection<User>`, `::hrRecipients(): Collection<User>`
  - `ConferenceService::schedule(Conference $c, User $by, string $at, ?string $venue): Conference`, `::record(Conference $c, User $by, ?string $notes, ?string $heldAt = null): Conference`, `::cancel(Conference $c): Conference`, `::acknowledge(Conference $c, User $teacher, ?string $comment): Conference`, `::canViewNotes(Conference $c, User $user): bool`, `::notesFor(Conference $c, User $user): ?string` (audit-logs an allowed view)
  - `PlanForbiddenException extends \DomainException` (controllers map it to 403)
  - Fixture helper `releasedTeachers(array $names, int $respondents = 3): array{0: Period, 1: User[], 2: User}` → finalized period, teachers (all in one unit) whose results are released with rows created, and their AUH.

- [ ] **Step 1: Add the fixture helper and write the failing tests**

Append to `tests/Support/CreatesTeacherEvaluationFixtures.php` (add imports `App\Models\FacultyLoading\AcademicUnit`, `App\Models\TeacherEvaluation\Result`, `App\Services\TeacherEvaluation\FollowUpService`):

```php
    /** @return array{0: Period, 1: User[], 2: User} */
    protected function releasedTeachers(array $names, int $respondents = 3): array
    {
        $teachers = [];
        $studentSets = [];
        foreach ($names as $name) {
            [$teacher, $ids] = $this->classFor($name, 'Subject '.uniqid(), $respondents);
            $teachers[] = $teacher;
            $studentSets[] = $ids;
        }
        $period = $this->openedPeriod();
        foreach ($studentSets as $ids) {
            $this->respondAll($ids, 4);
        }
        $this->finalizePeriod($period);

        $auh = $this->userWithRole('AUH', ['cid.teacher-eval.plan', 'cid.teacher-eval.view-unit'], ['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'FU'.uniqid(), 'name' => 'Follow-up Test Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        DB::table('users')->whereIn('id', collect($teachers)->pluck('id')->all())->update(['academic_unit_id' => $unit->id]);

        Result::query()->update(['released_at' => now(), 'release_version' => 1]);
        foreach ($teachers as $teacher) {
            app(FollowUpService::class)->ensureRows($period, $teacher->id);
        }

        return [$period, $teachers, $auh];
    }
```

`tests/Feature/TeacherEvaluation/ConferenceTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationConferenceScheduledMail;
use App\Models\AuditLog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ConferenceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    public function test_release_creates_one_conference_and_plan_per_teacher_and_re_release_keeps_them(): void
    {
        Bus::fake();
        [$teacher, $ids] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 3);
        $period = $this->openedPeriod();
        $this->respondAll($ids, 4);
        $this->finalizePeriod($period);
        $svc = app(ReleaseService::class);

        $svc->release($period, Result::pluck('id')->all(), $this->employee());
        $this->assertSame(1, Conference::count());
        $this->assertSame(1, ImprovementPlan::count());
        $this->assertSame('to_schedule', Conference::first()->status);

        Conference::first()->update(['status' => 'scheduled', 'venue' => 'CID Office']);
        $svc->release($period, Result::pluck('id')->all(), $this->employee());

        $this->assertSame(1, Conference::count());
        $this->assertSame('scheduled', Conference::first()->status);
        $this->assertSame('CID Office', Conference::first()->venue);
    }

    public function test_rows_resolve_the_unit_head_as_auh_or_null_when_the_teacher_heads_the_unit(): void
    {
        [$period, $teachers, $auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $this->assertSame($auh->id, (int) Conference::first()->auh_id);

        [$head] = $this->classFor('Unit Head Teacher', 'Subject X', 2);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'SELF', 'name' => 'Self Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $head->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $head->id)->update(['academic_unit_id' => $unit->id]);

        app(FollowUpService::class)->ensureRows($period, $head->id);

        $this->assertNull(Conference::where('teacher_id', $head->id)->first()->auh_id);
    }

    public function test_ensure_rows_ignores_a_missing_teacher(): void
    {
        $period = $this->period();

        app(FollowUpService::class)->ensureRows($period, 987654321);

        $this->assertSame(0, Conference::count());
    }

    public function test_schedule_notifies_teacher_and_auh_in_app_and_by_email(): void
    {
        Mail::fake();
        [$period, [$teacher], $auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();

        app(ConferenceService::class)->schedule($conference, $this->employee(), '2026-10-20 09:00', 'CID Office');

        $conference->refresh();
        $this->assertSame('scheduled', $conference->status);
        $this->assertSame('2026-10-20 09:00', $conference->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame(1, $teacher->notifications()->count());
        $this->assertSame(1, $auh->notifications()->count());
        Mail::assertSent(TeacherEvaluationConferenceScheduledMail::class, 2);
        Mail::assertSent(TeacherEvaluationConferenceScheduledMail::class, fn ($m) => $m->hasTo($teacher->email));
    }

    public function test_schedule_notifies_the_chiefs_when_there_is_no_auh(): void
    {
        Mail::fake();
        [$period, [$teacher]] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $conference = Conference::first();
        $conference->update(['auh_id' => null]);

        app(ConferenceService::class)->schedule($conference, $chief, '2026-10-20 09:00', null);

        $this->assertSame(1, $chief->notifications()->count());
        $this->assertSame(1, $teacher->notifications()->count());
    }

    public function test_record_requires_a_scheduled_conference_and_stores_trimmed_notes(): void
    {
        $svc = app(ConferenceService::class);
        [$period] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        try {
            $svc->record($conference, $chief, 'Too early');
            $this->fail('record() before scheduling should throw');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Schedule', $e->getMessage());
        }

        Mail::fake();
        $svc->schedule($conference, $chief, '2026-10-20 09:00', 'CID Office');
        $svc->record($conference->fresh(), $chief, "  Discussed pacing.  \n", '2026-10-20 10:15');

        $conference->refresh();
        $this->assertSame('held', $conference->status);
        $this->assertSame('Discussed pacing.', $conference->notes);
        $this->assertSame($chief->id, (int) $conference->conducted_by);
        $this->assertSame('2026-10-20 10:15', $conference->held_at->format('Y-m-d H:i'));
    }

    public function test_acknowledge_is_only_for_the_teacher_after_the_conference_was_held(): void
    {
        Mail::fake();
        $svc = app(ConferenceService::class);
        [$period, [$teacher, $other]] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $conference = Conference::where('teacher_id', $teacher->id)->first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        try {
            $svc->acknowledge($conference, $teacher, 'ok');
            $this->fail('cannot acknowledge before the conference is held');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not been held', $e->getMessage());
        }

        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->record($conference->fresh(), $chief, 'Notes');

        try {
            $svc->acknowledge($conference->fresh(), $other, 'not mine');
            $this->fail('another teacher cannot acknowledge');
        } catch (PlanForbiddenException) {
            $this->assertNull($conference->fresh()->teacher_ack_at);
        }

        $svc->acknowledge($conference->fresh(), $teacher, '  Thank you  ');
        $this->assertNotNull($conference->fresh()->teacher_ack_at);
        $this->assertSame('Thank you', $conference->fresh()->teacher_comment);
    }

    public function test_cancel_and_reschedule_rules(): void
    {
        Mail::fake();
        $svc = app(ConferenceService::class);
        [$period] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $conference = Conference::first();
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);

        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->cancel($conference->fresh());
        $this->assertSame('cancelled', $conference->fresh()->status);
        $this->assertNull($conference->fresh()->scheduled_at);

        $svc->schedule($conference->fresh(), $chief, '2026-10-22 09:00', 'Library'); // cancelled can be rescheduled
        $svc->record($conference->fresh(), $chief, 'Notes');

        $this->expectException(\DomainException::class);
        $svc->schedule($conference->fresh(), $chief, '2026-10-30 09:00', null); // held cannot
    }

    public function test_notes_are_visible_only_to_the_teacher_their_auh_and_the_cid(): void
    {
        Mail::fake();
        [$period, [$teacher, $otherTeacher], $auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $svc = app(ConferenceService::class);
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan']);
        $hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $conference = Conference::where('teacher_id', $teacher->id)->first();
        $svc->schedule($conference, $chief, '2026-10-20 09:00', null);
        $svc->record($conference->fresh(), $chief, 'Confidential discussion');
        $conference = $conference->fresh();

        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $teacher));
        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $auh));
        $this->assertSame('Confidential discussion', $svc->notesFor($conference, $chief));
        $this->assertNull($svc->notesFor($conference, $otherTeacher));
        $this->assertNull($svc->notesFor($conference, $otherAuh));
        $this->assertNull($svc->notesFor($conference, $hr));
        $this->assertFalse($svc->canViewNotes($conference, $hr));
        $this->assertSame(3, AuditLog::where('action', 'teacher_eval.conference.notes_view')->count()); // only allowed views are logged
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run the test command on `tests/Feature/TeacherEvaluation/ConferenceTest.php`. Expected: FAIL (classes not found).

- [ ] **Step 3: FollowUpService and the exception**

`app/Services/TeacherEvaluation/PlanForbiddenException.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

/** A role/ownership failure (HTTP 403), as opposed to a wrong-stage failure (HTTP 422). */
class PlanForbiddenException extends \DomainException
{
}
```

`app/Services/TeacherEvaluation/FollowUpService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Support\Collection;

class FollowUpService
{
    public function __construct(private UnitResolver $units) {}

    /** Idempotent: one conference and one plan per teacher per period; an existing row is never reset. */
    public function ensureRows(Period $period, int $teacherId): void
    {
        $teacher = User::find($teacherId);
        if (! $teacher) {
            return;
        }

        $headId = $this->units->unitFor($teacher)?->head_user_id;
        // NULL means the CID Chief acts as AUH (the teacher heads their own unit, or has no unit).
        $auhId = ($headId && (int) $headId !== $teacherId) ? (int) $headId : null;
        $keys = ['period_id' => $period->id, 'teacher_id' => $teacherId];

        Conference::firstOrCreate($keys, ['auh_id' => $auhId, 'status' => 'to_schedule']);
        ImprovementPlan::firstOrCreate($keys, ['auh_id' => $auhId, 'status' => 'draft']);
    }

    /** The named AUH, or — when there is none — any CID Chief. */
    public function actsAsAuh(User $user, ?int $auhId): bool
    {
        return $auhId !== null ? (int) $auhId === (int) $user->id : $user->hasAnyRole(['CID Chief']);
    }

    public function isChief(User $user): bool
    {
        return $user->hasAnyRole(['CID Chief', 'Administrator']);
    }

    /** @return Collection<int, User> */
    public function chiefs(): Collection
    {
        return $this->activeWithRole('CID Chief');
    }

    /** @return Collection<int, User> who must hear about anything addressed to the AUH */
    public function auhRecipients(?int $auhId): Collection
    {
        return $auhId ? User::where('id', $auhId)->where('status', 'active')->get() : $this->chiefs();
    }

    /** @return Collection<int, User> */
    public function hrRecipients(): Collection
    {
        return $this->activeWithRole('HR');
    }

    private function activeWithRole(string $role): Collection
    {
        return User::whereHas('roles', fn ($q) => $q->where('name', $role))->where('status', 'active')->get();
    }
}
```

- [ ] **Step 4: ConferenceService, mail and email view**

`app/Services/TeacherEvaluation/ConferenceService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationConferenceScheduledMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class ConferenceService
{
    public function __construct(private FollowUpService $followUp) {}

    public function schedule(Conference $c, User $by, string $at, ?string $venue): Conference
    {
        if (! in_array($c->status, ['to_schedule', 'scheduled', 'cancelled'], true)) {
            throw new \DomainException('A conference that was held cannot be rescheduled.');
        }
        $c->update([
            'status' => 'scheduled',
            'scheduled_at' => Carbon::parse($at),
            'venue' => $venue !== null && trim($venue) !== '' ? mb_substr(trim($venue), 0, 160) : null,
        ]);
        $this->announce($c->fresh());

        return $c->fresh();
    }

    public function record(Conference $c, User $by, ?string $notes, ?string $heldAt = null): Conference
    {
        if ($c->status !== 'scheduled') {
            throw new \DomainException('Schedule the conference before recording it.');
        }
        $c->update([
            'status' => 'held',
            'held_at' => $heldAt ? Carbon::parse($heldAt) : now(),
            'conducted_by' => $by->id,
            'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ]);

        return $c->fresh();
    }

    public function cancel(Conference $c): Conference
    {
        if (! in_array($c->status, ['to_schedule', 'scheduled'], true)) {
            throw new \DomainException('Only a conference that has not been held can be cancelled.');
        }
        $c->update(['status' => 'cancelled', 'scheduled_at' => null]);

        return $c->fresh();
    }

    public function acknowledge(Conference $c, User $teacher, ?string $comment): Conference
    {
        if ((int) $c->teacher_id !== (int) $teacher->id) {
            throw new PlanForbiddenException('This is not your conference.');
        }
        if ($c->status !== 'held') {
            throw new \DomainException('The conference has not been held yet.');
        }
        $comment = $comment !== null ? trim($comment) : '';
        $c->update(['teacher_ack_at' => now(), 'teacher_comment' => $comment === '' ? null : mb_substr($comment, 0, 2000)]);

        return $c->fresh();
    }

    /** Notes are confidential: the involved teacher, that teacher's AUH, and the CID only. */
    public function canViewNotes(Conference $c, User $user): bool
    {
        return (int) $c->teacher_id === (int) $user->id
            || $user->hasPermission('cid.teacher-eval.manage')
            || $this->followUp->actsAsAuh($user, $c->auh_id ? (int) $c->auh_id : null);
    }

    public function notesFor(Conference $c, User $user): ?string
    {
        if (! $this->canViewNotes($c, $user)) {
            return null;
        }
        AuditLogger::log([
            'action' => 'teacher_eval.conference.notes_view', 'auditable_type' => Conference::class, 'auditable_id' => $c->id,
        ]);

        return $c->notes;
    }

    private function announce(Conference $c): void
    {
        $c->loadMissing(['period', 'teacher']);
        $when = $c->scheduled_at->format('F j, Y g:i A');
        $targets = collect([[$c->teacher, "/my-evaluations/{$c->period_id}"]]);
        foreach ($this->followUp->auhRecipients($c->auh_id ? (int) $c->auh_id : null) as $auh) {
            $targets->push([$auh, $c->auh_id ? "/unit-evaluations/{$c->period_id}" : "/cid/teacher-evaluations/{$c->period_id}"]);
        }

        foreach ($targets as [$user, $path]) {
            NotificationService::notifyUser($user, 'Conference', $c->period->name, "Conference scheduled for {$when}", url($path), $c->venue);
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationConferenceScheduledMail($c, $user));
                } catch (\Throwable $e) {
                    logger()->error('Conference email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }
    }
}
```

`app/Mail/TeacherEvaluationConferenceScheduledMail.php`:

```php
<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Conference;
use App\Models\User;
use Illuminate\Mail\Mailable;

class TeacherEvaluationConferenceScheduledMail extends Mailable
{
    public function __construct(public Conference $conference, public User $recipient) {}

    public function build(): static
    {
        $this->conference->loadMissing(['period', 'teacher']);

        return $this
            ->subject("[CID] Evaluation conference scheduled — {$this->conference->period->name}")
            ->view('emails.teacher_evaluation_conference')
            ->with([
                'conference' => $this->conference,
                'recipient' => $this->recipient,
                'teacher' => $this->conference->teacher,
                'when' => $this->conference->scheduled_at->format('F j, Y g:i A'),
            ]);
    }
}
```

`resources/views/emails/teacher_evaluation_conference.blade.php`:

```blade
@extends('emails.layouts.base')

@section('header-title')Evaluation Conference@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">A post-evaluation conference has been scheduled for the student evaluation of teaching performance — <strong>{{ $conference->period->name }}</strong>.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Teacher</td><td class="val">{{ $teacher->name }}</td></tr>
    <tr><td class="lbl">When</td><td class="val">{{ $when }}</td></tr>
    @if($conference->venue)
    <tr><td class="lbl">Where</td><td class="val">{{ $conference->venue }}</td></tr>
    @endif
</table>

<div class="callout callout-blue">
    <div class="callout-title">What to expect</div>
    The CID Chief, the Academic Unit Head and the teacher discuss the student feedback, strengths and areas for growth.
    An improvement plan follows in Atlas.
</div>
@endsection
```

- [ ] **Step 5: Hook the release step**

In `app/Services/TeacherEvaluation/ReleaseService.php` change the constructor to `public function __construct(private ModerationService $moderation, private FollowUpService $followUp) {}` and, inside the existing loop that dispatches `SendTeacherEvaluationRelease` per teacher, call the hook first:

```php
        foreach (collect($released)->pluck('teacher_id')->unique() as $teacherId) {
            $this->followUp->ensureRows($period, (int) $teacherId);
            dispatch(new SendTeacherEvaluationRelease($period->id, (int) $teacherId));
        }
```

- [ ] **Step 6: Run tests**

Run the test command on `tests/Feature/TeacherEvaluation/ConferenceTest.php`, then on `tests/Feature/TeacherEvaluation/ReleaseTest.php` (the hook must not break Plan A's release tests). Expected: PASS (9 conference tests; 11 release tests).

- [ ] **Step 7: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/FollowUpService.php app/Services/TeacherEvaluation/ConferenceService.php \
  app/Services/TeacherEvaluation/PlanForbiddenException.php app/Services/TeacherEvaluation/ReleaseService.php \
  app/Mail/TeacherEvaluationConferenceScheduledMail.php resources/views/emails/teacher_evaluation_conference.blade.php \
  tests/Support/CreatesTeacherEvaluationFixtures.php tests/Feature/TeacherEvaluation/ConferenceTest.php
git commit -m "feat(teacher-eval): conference and plan rows on release, conference service, confidential notes

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 3: Improvement plan actions and the three-sign-off state machine

**Files:**
- Create: `app/Services/TeacherEvaluation/PlanService.php`, `app/Mail/TeacherEvaluationPlanApprovedMail.php`, `resources/views/emails/teacher_evaluation_plan_approved.blade.php`
- Test: `tests/Feature/TeacherEvaluation/PlanFlowTest.php`

**Interfaces:**
- Consumes: `FollowUpService` (Task 2), `ResultService::rollup`, `PlanForbiddenException`, `NotificationService::notifyUser`
- Produces (all throw `PlanForbiddenException` for a wrong role/owner and `\DomainException` for a wrong stage or bad input):
  - `PlanService::addAction(ImprovementPlan $plan, User $by, array $data): PlanAction` (`$data`: `focus`, `action`, optional `timeline`, `due_date`, `section_id`); `::updateAction(ImprovementPlan $plan, User $by, int $actionId, array $data): PlanAction`; `::removeAction(ImprovementPlan $plan, User $by, int $actionId): void` — draft plans, the plan's AUH only
  - `::send(plan, by)` (AUH: draft → awaiting_teacher, ≥1 action), `::agree(plan, by)` (teacher: awaiting_teacher → awaiting_auh), `::confirm(plan, by)` (AUH: awaiting_auh → awaiting_chief), `::approve(plan, by)` (CID Chief/Administrator: awaiting_chief → approved), `::returnToDraft(plan, by, string $note)` (the current waiting party: → draft, clears sign-offs), `::complete(plan, by)` (AUH or CID Chief: approved → completed once every action is done/dropped)
  - `::suggestedFocus(ImprovementPlan $plan): array` → up to 2 of `['section_id'=>int,'title'=>string,'mean'=>float]` (lowest first)

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/PlanFlowTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationPlanApprovedMail;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Section;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PlanFlowTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $teacher;
    private $other;
    private $auh;
    private $otherAuh;
    private $chief;
    private $admin;
    private ImprovementPlan $plan;
    private PlanService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        [$this->period, [$this->teacher, $this->other], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $this->admin = $this->userWithRole('Administrator');
        $this->plan = ImprovementPlan::where('teacher_id', $this->teacher->id)->first();
        $this->svc = app(PlanService::class);
    }

    private function action(): array
    {
        return ['focus' => 'Presentation of lessons', 'action' => 'Add icebreakers to Research 1', 'timeline' => '2 weeks', 'due_date' => '2026-11-15'];
    }

    private function forbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected PlanForbiddenException');
        } catch (PlanForbiddenException) {
            $this->addToAssertionCount(1);
        }
    }

    private function toStage(string $stage): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());
        foreach (['awaiting_teacher' => fn () => $this->svc->send($this->plan->fresh(), $this->auh),
                  'awaiting_auh' => fn () => $this->svc->agree($this->plan->fresh(), $this->teacher),
                  'awaiting_chief' => fn () => $this->svc->confirm($this->plan->fresh(), $this->auh),
                  'approved' => fn () => $this->svc->approve($this->plan->fresh(), $this->chief)] as $reached => $step) {
            if ($this->plan->fresh()->status === $stage) {
                break;
            }
            $step();
        }
    }

    public function test_happy_path_walks_the_three_sign_offs_and_notifies_the_right_people(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        $this->svc->send($this->plan->fresh(), $this->auh);
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);
        $this->assertSame(1, $this->teacher->notifications()->count());

        $this->svc->agree($this->plan->fresh(), $this->teacher);
        $this->assertSame('awaiting_auh', $this->plan->fresh()->status);
        $this->assertNotNull($this->plan->fresh()->teacher_agreed_at);
        $this->assertSame(1, $this->auh->notifications()->count());

        $this->svc->confirm($this->plan->fresh(), $this->auh);
        $this->assertSame('awaiting_chief', $this->plan->fresh()->status);
        $this->assertSame($this->auh->id, (int) $this->plan->fresh()->auh_confirmed_by);
        $this->assertSame(1, $this->chief->notifications()->count());

        $this->svc->approve($this->plan->fresh(), $this->chief);
        $plan = $this->plan->fresh();
        $this->assertSame('approved', $plan->status);
        $this->assertSame($this->chief->id, (int) $plan->chief_approved_by);
        $this->assertSame(2, $this->teacher->notifications()->count());
        $this->assertSame(2, $this->auh->notifications()->count());
        Mail::assertSent(TeacherEvaluationPlanApprovedMail::class, 2);
    }

    public function test_send_requires_at_least_one_action(): void
    {
        $this->expectException(\DomainException::class);
        $this->svc->send($this->plan, $this->auh);
    }

    public function test_each_transition_rejects_the_wrong_role(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        // draft: only the plan's AUH authors/sends
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->teacher));
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->otherAuh));
        $this->forbidden(fn () => $this->svc->send($this->plan, $this->chief));
        $this->forbidden(fn () => $this->svc->addAction($this->plan, $this->chief, $this->action()));
        $this->svc->send($this->plan->fresh(), $this->auh);

        // awaiting_teacher: only that teacher agrees
        $this->forbidden(fn () => $this->svc->agree($this->plan->fresh(), $this->auh));
        $this->forbidden(fn () => $this->svc->agree($this->plan->fresh(), $this->other));
        $this->svc->agree($this->plan->fresh(), $this->teacher);

        // awaiting_auh: only the AUH confirms
        $this->forbidden(fn () => $this->svc->confirm($this->plan->fresh(), $this->teacher));
        $this->forbidden(fn () => $this->svc->confirm($this->plan->fresh(), $this->otherAuh));
        $this->svc->confirm($this->plan->fresh(), $this->auh);

        // awaiting_chief: only a chief/administrator approves
        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->auh));
        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->teacher));
        $this->svc->approve($this->plan->fresh(), $this->chief);
        $this->assertSame('approved', $this->plan->fresh()->status);
    }

    public function test_out_of_order_transitions_are_rejected_and_nothing_is_approved_twice(): void
    {
        $this->svc->addAction($this->plan, $this->auh, $this->action());

        foreach ([
            fn () => $this->svc->agree($this->plan->fresh(), $this->teacher),   // still draft
            fn () => $this->svc->confirm($this->plan->fresh(), $this->auh),
            fn () => $this->svc->approve($this->plan->fresh(), $this->chief),
            fn () => $this->svc->complete($this->plan->fresh(), $this->auh),
        ] as $step) {
            try {
                $step();
                $this->fail('out-of-order step should throw');
            } catch (\DomainException $e) {
                $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
            }
        }

        $this->toStage('approved');
        $this->expectException(\DomainException::class);
        $this->svc->approve($this->plan->fresh(), $this->chief); // already approved
    }

    public function test_return_requires_a_note_clears_sign_offs_and_only_the_waiting_party_may_return(): void
    {
        $this->toStage('awaiting_chief');

        $this->forbidden(fn () => $this->svc->returnToDraft($this->plan->fresh(), $this->teacher, 'No'));
        try {
            $this->svc->returnToDraft($this->plan->fresh(), $this->chief, '   ');
            $this->fail('a note is required');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('note', $e->getMessage());
        }

        $this->svc->returnToDraft($this->plan->fresh(), $this->chief, 'Add measurable targets');

        $plan = $this->plan->fresh();
        $this->assertSame('draft', $plan->status);
        $this->assertSame('Add measurable targets', $plan->return_note);
        $this->assertNull($plan->teacher_agreed_at);
        $this->assertNull($plan->auh_confirmed_at);
        $this->assertSame(2, $this->auh->notifications()->count()); // 'teacher agreed' + 'returned to draft'
    }

    public function test_actions_are_editable_only_in_draft_and_by_the_auh(): void
    {
        $action = $this->svc->addAction($this->plan, $this->auh, $this->action());

        $this->svc->updateAction($this->plan, $this->auh, $action->id, ['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => '2026-12-01']);
        $this->assertSame('Mastery', $action->fresh()->focus);
        $this->forbidden(fn () => $this->svc->updateAction($this->plan, $this->teacher, $action->id, ['focus' => 'x', 'action' => 'y']));
        $this->forbidden(fn () => $this->svc->removeAction($this->plan, $this->otherAuh, $action->id));

        $this->toStage('awaiting_teacher');
        $this->expectException(\DomainException::class);
        $this->svc->updateAction($this->plan->fresh(), $this->auh, $action->id, ['focus' => 'Late', 'action' => 'edit']);
    }

    public function test_action_input_is_validated(): void
    {
        foreach ([['focus' => '', 'action' => 'x'], ['focus' => 'x', 'action' => '  '], ['focus' => 'x', 'action' => 'y', 'due_date' => 'not-a-date']] as $bad) {
            try {
                $this->svc->addAction($this->plan, $this->auh, $bad);
                $this->fail('bad action input should throw');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_when_the_teacher_heads_their_unit_the_chief_acts_as_auh_but_a_second_approver_is_needed(): void
    {
        $this->plan->update(['auh_id' => null]);

        $this->svc->addAction($this->plan, $this->chief, $this->action());
        $this->svc->send($this->plan->fresh(), $this->chief);
        $this->svc->agree($this->plan->fresh(), $this->teacher);
        $this->svc->confirm($this->plan->fresh(), $this->chief);

        $this->forbidden(fn () => $this->svc->approve($this->plan->fresh(), $this->chief)); // confirmed it herself
        $this->svc->approve($this->plan->fresh(), $this->admin);
        $this->assertSame('approved', $this->plan->fresh()->status);
    }

    public function test_a_chief_cannot_approve_their_own_plan_but_an_administrator_can(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->other->id)->first();
        $plan->update(['teacher_id' => $this->chief->id, 'status' => 'awaiting_chief']);

        $this->forbidden(fn () => $this->svc->approve($plan->fresh(), $this->chief));
        $this->svc->approve($plan->fresh(), $this->admin);

        $this->assertSame('approved', $plan->fresh()->status);
    }

    public function test_complete_needs_every_action_closed(): void
    {
        $this->toStage('approved');
        $action = $this->plan->actions()->first();

        try {
            $this->svc->complete($this->plan->fresh(), $this->auh);
            $this->fail('open actions block completion');
        } catch (\DomainException $e) {
            $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
        }

        $action->update(['status' => 'done']);
        $this->forbidden(fn () => $this->svc->complete($this->plan->fresh(), $this->teacher));
        $this->svc->complete($this->plan->fresh(), $this->auh);
        $this->assertSame('completed', $this->plan->fresh()->status);
        $this->assertNotNull($this->plan->fresh()->completed_at);
    }

    public function test_suggested_focus_is_the_two_lowest_scoring_sections(): void
    {
        [$teacher, $ids] = $this->classFor('Elena Cruz', 'Subject Y', 1);
        $period = $this->openedPeriod();
        $sections = Section::where('form_id', $this->form()->id)->orderBy('number')->with('items')->get();
        $answers = [];
        foreach ($sections as $s) {
            $score = match ($s->number) { 3 => 2, 5 => 3, default => 5 };
            foreach ($s->items as $item) {
                $answers[$item->id] = $score;
            }
        }
        app(StudentEvaluationService::class)->submit(Task::where('student_id', $ids[0])->firstOrFail(), $answers, null, null);
        $this->finalizePeriod($period);
        $plan = ImprovementPlan::create(['period_id' => $period->id, 'teacher_id' => $teacher->id, 'status' => 'draft']);

        $focus = $this->svc->suggestedFocus($plan);

        $this->assertCount(2, $focus);
        $this->assertSame('PRESENTATION OF LESSONS', $focus[0]['title']);
        $this->assertSame(2.0, $focus[0]['mean']);
        $this->assertSame('STUDENT INVOLVEMENT', $focus[1]['title']);
    }

    public function test_suggested_focus_is_empty_without_results(): void
    {
        $plan = ImprovementPlan::create(['period_id' => $this->period->id, 'teacher_id' => $this->chief->id, 'status' => 'draft']);

        $this->assertSame([], $this->svc->suggestedFocus($plan));
    }
}
```

Note: the suggested-focus test opens a second period after `setUp()` finalized the first; `openedPeriod()` only needs that no other period is open.

- [ ] **Step 2: Run to verify it fails** — test command on `tests/Feature/TeacherEvaluation/PlanFlowTest.php`. Expected: FAIL (`PlanService` missing).

- [ ] **Step 3: PlanService**

`app/Services/TeacherEvaluation/PlanService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationPlanApprovedMail;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Section;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class PlanService
{
    public function __construct(private FollowUpService $followUp, private ResultService $results) {}

    // ── Actions (draft only, the plan's AUH) ────────────────────────────────

    public function addAction(ImprovementPlan $plan, User $by, array $data): PlanAction
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);

        return $plan->actions()->create($this->clean($data));
    }

    public function updateAction(ImprovementPlan $plan, User $by, int $actionId, array $data): PlanAction
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        $action = $plan->actions()->findOrFail($actionId);
        $action->update($this->clean($data));

        return $action->fresh();
    }

    public function removeAction(ImprovementPlan $plan, User $by, int $actionId): void
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        $plan->actions()->findOrFail($actionId)->delete();
    }

    // ── Sign-off chain ──────────────────────────────────────────────────────

    public function send(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['draft']);
        if (! $plan->actions()->exists()) {
            throw new \DomainException('Add at least one action before sending the plan.');
        }
        $plan->update(['status' => 'awaiting_teacher', 'return_note' => null]);
        $this->tell([$plan->teacher], $plan, 'Improvement plan sent for your agreement', "/my-evaluations/{$plan->period_id}");

        return $plan->fresh();
    }

    public function agree(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertTeacher($plan, $by);
        $this->assertStatus($plan, ['awaiting_teacher']);
        $plan->update(['status' => 'awaiting_auh', 'teacher_agreed_at' => now()]);
        $this->tell($this->followUp->auhRecipients($this->auhId($plan)), $plan, 'The teacher agreed to the improvement plan', $this->auhUrl($plan));

        return $plan->fresh();
    }

    public function confirm(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertAuh($plan, $by);
        $this->assertStatus($plan, ['awaiting_auh']);
        $plan->update(['status' => 'awaiting_chief', 'auh_confirmed_at' => now(), 'auh_confirmed_by' => $by->id]);
        $this->tell($this->followUp->chiefs(), $plan, 'An improvement plan awaits your approval', "/cid/teacher-evaluations/{$plan->period_id}");

        return $plan->fresh();
    }

    public function approve(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        $this->assertChief($plan, $by);
        $this->assertStatus($plan, ['awaiting_chief']);
        $plan->update(['status' => 'approved', 'chief_approved_at' => now(), 'chief_approved_by' => $by->id]);

        $plan->loadMissing('teacher');
        $recipients = collect([$plan->teacher])->merge($this->followUp->auhRecipients($this->auhId($plan)))->unique('id');
        $this->tell($recipients, $plan, 'Improvement plan approved', "/my-evaluations/{$plan->period_id}");
        foreach ($recipients as $user) {
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationPlanApprovedMail($plan->fresh(), $user));
                } catch (\Throwable $e) {
                    logger()->error('Plan approved email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }

        return $plan->fresh();
    }

    public function returnToDraft(ImprovementPlan $plan, User $by, string $note): ImprovementPlan
    {
        $this->assertStatus($plan, ['awaiting_teacher', 'awaiting_auh', 'awaiting_chief']);
        match ($plan->status) {
            'awaiting_teacher' => $this->assertTeacher($plan, $by),
            'awaiting_auh' => $this->assertAuh($plan, $by),
            'awaiting_chief' => $this->assertChief($plan, $by),
        };
        $note = trim($note);
        if ($note === '') {
            throw new \DomainException('Write a note explaining what needs to change.');
        }

        $plan->update([
            'status' => 'draft', 'return_note' => mb_substr($note, 0, 2000),
            'teacher_agreed_at' => null, 'auh_confirmed_at' => null, 'auh_confirmed_by' => null,
            'chief_approved_at' => null, 'chief_approved_by' => null,
        ]);
        $plan->loadMissing('teacher');
        $this->tell($this->followUp->auhRecipients($this->auhId($plan)), $plan, 'An improvement plan was returned to draft', $this->auhUrl($plan));

        return $plan->fresh();
    }

    public function complete(ImprovementPlan $plan, User $by): ImprovementPlan
    {
        if (! $this->followUp->actsAsAuh($by, $this->auhId($plan)) && ! $this->followUp->isChief($by)) {
            throw new PlanForbiddenException('Only the Academic Unit Head or the CID Chief can complete a plan.');
        }
        $this->assertStatus($plan, ['approved']);
        if ($plan->actions()->whereIn('status', ['pending', 'in_progress'])->exists()) {
            throw new \DomainException('Every action must be done or dropped before the plan is completed.');
        }
        $plan->update(['status' => 'completed', 'completed_at' => now()]);

        return $plan->fresh();
    }

    // ── Suggestions ─────────────────────────────────────────────────────────

    /** @return array<int, array{section_id:int, title:string, mean:float}> the two lowest-rated sections */
    public function suggestedFocus(ImprovementPlan $plan): array
    {
        $means = $this->results->rollup(
            Result::where('period_id', $plan->period_id)->where('teacher_id', $plan->teacher_id)->get()
        )['sections'];
        $plan->loadMissing('period');
        $titles = Section::where('form_id', $plan->period->form_id)->pluck('title', 'id');

        return collect($means)->filter(fn ($m) => $m !== null)->sort()->take(2)
            ->map(fn ($m, $id) => ['section_id' => (int) $id, 'title' => (string) ($titles[$id] ?? ''), 'mean' => round((float) $m, 2)])
            ->values()->all();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function auhId(ImprovementPlan $plan): ?int
    {
        return $plan->auh_id ? (int) $plan->auh_id : null;
    }

    private function auhUrl(ImprovementPlan $plan): string
    {
        return $plan->auh_id ? "/unit-evaluations/{$plan->period_id}" : "/cid/teacher-evaluations/{$plan->period_id}";
    }

    private function assertAuh(ImprovementPlan $plan, User $by): void
    {
        if (! $this->followUp->actsAsAuh($by, $this->auhId($plan))) {
            throw new PlanForbiddenException("Only the teacher's Academic Unit Head can do this.");
        }
    }

    private function assertTeacher(ImprovementPlan $plan, User $by): void
    {
        if ((int) $plan->teacher_id !== (int) $by->id) {
            throw new PlanForbiddenException('Only the teacher can do this.');
        }
    }

    private function assertChief(ImprovementPlan $plan, User $by): void
    {
        if (! $this->followUp->isChief($by)) {
            throw new PlanForbiddenException('Only the CID Chief can do this.');
        }
        if ($by->hasAnyRole(['Administrator'])) {
            return;
        }
        if ((int) $plan->teacher_id === (int) $by->id) {
            throw new PlanForbiddenException('A plan you own must be approved by an Administrator.');
        }
        if ($plan->auh_id === null && (int) $plan->auh_confirmed_by === (int) $by->id && $plan->status === 'awaiting_chief') {
            throw new PlanForbiddenException('You confirmed this plan as Academic Unit Head; another approver is needed.');
        }
    }

    /** @param string[] $allowed */
    private function assertStatus(ImprovementPlan $plan, array $allowed): void
    {
        if (! in_array($plan->status, $allowed, true)) {
            throw new \DomainException('The plan is not at the right stage for this step.');
        }
    }

    private function clean(array $data): array
    {
        $focus = trim((string) ($data['focus'] ?? ''));
        $action = trim((string) ($data['action'] ?? ''));
        if ($focus === '' || $action === '') {
            throw new \DomainException('Each action needs a focus area and the action to take.');
        }
        $due = $data['due_date'] ?? null;
        if ($due !== null && $due !== '') {
            try {
                $due = Carbon::parse($due)->toDateString();
            } catch (\Throwable) {
                throw new \DomainException('The due date is not a valid date.');
            }
        } else {
            $due = null;
        }
        $timeline = isset($data['timeline']) ? trim((string) $data['timeline']) : '';

        return [
            'focus' => mb_substr($focus, 0, 200),
            'action' => mb_substr($action, 0, 2000),
            'timeline' => $timeline === '' ? null : mb_substr($timeline, 0, 160),
            'due_date' => $due,
            'section_id' => isset($data['section_id']) && $data['section_id'] !== '' ? (int) $data['section_id'] : null,
        ];
    }

    /** @param iterable<User> $users */
    private function tell(iterable $users, ImprovementPlan $plan, string $status, string $path): void
    {
        $plan->loadMissing(['period', 'teacher']);
        foreach ($users as $user) {
            NotificationService::notifyUser($user, 'Improvement Plan', $plan->teacher->name.' — '.$plan->period->name, $status, url($path));
        }
    }
}
```

`app/Mail/TeacherEvaluationPlanApprovedMail.php`:

```php
<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\User;
use Illuminate\Mail\Mailable;

class TeacherEvaluationPlanApprovedMail extends Mailable
{
    public function __construct(public ImprovementPlan $plan, public User $recipient) {}

    public function build(): static
    {
        $this->plan->loadMissing(['period', 'teacher', 'actions']);

        return $this
            ->subject("[CID] Improvement plan approved — {$this->plan->teacher->name}")
            ->view('emails.teacher_evaluation_plan_approved')
            ->with(['plan' => $this->plan, 'recipient' => $this->recipient]);
    }
}
```

`resources/views/emails/teacher_evaluation_plan_approved.blade.php`:

```blade
@extends('emails.layouts.base')

@section('header-title')Improvement Plan Approved@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $recipient->name }}</strong>,</p>
<p class="lead">The improvement plan for <strong>{{ $plan->teacher->name }}</strong> ({{ $plan->period->name }}) has been agreed by the teacher, confirmed by the Academic Unit Head and approved by the CID Chief. Progress will be monitored against the actions below.</p>

<table class="details" role="presentation">
    @foreach($plan->actions as $action)
    <tr>
        <td class="lbl">{{ $action->focus }}</td>
        <td class="val">{{ $action->action }}@if($action->due_date) <br><span style="color:#64748b;">Due {{ $action->due_date->format('F j, Y') }}</span>@endif</td>
    </tr>
    @endforeach
</table>
@endsection
```

- [ ] **Step 4: Run tests** — test command on `tests/Feature/TeacherEvaluation/PlanFlowTest.php`. Expected: PASS (11 tests). Run `tests/Feature/TeacherEvaluation/ConferenceTest.php` again to confirm nothing regressed.

- [ ] **Step 5: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/PlanService.php app/Mail/TeacherEvaluationPlanApprovedMail.php \
  resources/views/emails/teacher_evaluation_plan_approved.blade.php tests/Feature/TeacherEvaluation/PlanFlowTest.php
git commit -m "feat(teacher-eval): improvement plan actions and three-sign-off state machine

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 4: Progress updates, in-app reminders, heartbeat, scheduler

**Files:**
- Modify: `app/Services/TeacherEvaluation/PlanService.php` (add `updateProgress`), `routes/console.php`
- Create: `app/Services/TeacherEvaluation/ReminderService.php`, `app/Console/Commands/TeacherEvalSendReminders.php`
- Test: `tests/Feature/TeacherEvaluation/PlanProgressTest.php`, `tests/Feature/TeacherEvaluation/ReminderTest.php`

**Interfaces:**
- Consumes: `FollowUpService::{auhRecipients,chiefs}`, `NotificationService::notifyUser`, models (Task 1)
- Produces:
  - `PlanService::updateProgress(ImprovementPlan $plan, User $by, int $actionId, ?string $status, ?string $note): PlanAction` (approved plans only; the plan's teacher, the plan's AUH or a `manage` user; `done` stamps `completed_at`)
  - `ReminderService::run(?CarbonInterface $now = null): int` (notifications sent; writes one `ReminderRun`), `::lastRun(): ?ReminderRun`, `::isStale(?CarbonInterface $now = null): bool` (no run, or last run > 36 h ago)
  - Artisan command `teacher-eval:send-reminders`, scheduled daily at 06:30 without overlapping

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/PlanProgressTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PlanProgressTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private ImprovementPlan $plan;
    private PlanAction $action;
    private $teacher;
    private $other;
    private $auh;

    protected function setUp(): void
    {
        parent::setUp();
        [, [$this->teacher, $this->other], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->plan = ImprovementPlan::where('teacher_id', $this->teacher->id)->first();
        $this->plan->update(['status' => 'approved']);
        $this->action = $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => '2026-11-01']);
    }

    public function test_teacher_and_auh_can_record_progress_and_done_stamps_completion(): void
    {
        $svc = app(PlanService::class);

        $svc->updateProgress($this->plan, $this->teacher, $this->action->id, 'in_progress', '  Started reading  ');
        $this->assertSame('in_progress', $this->action->fresh()->status);
        $this->assertSame('Started reading', $this->action->fresh()->progress_note);
        $this->assertNull($this->action->fresh()->completed_at);

        $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'done', null);
        $this->assertSame('done', $this->action->fresh()->status);
        $this->assertNotNull($this->action->fresh()->completed_at);
        $this->assertSame('Started reading', $this->action->fresh()->progress_note); // untouched when null

        $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'in_progress', '');
        $this->assertNull($this->action->fresh()->completed_at);
        $this->assertNull($this->action->fresh()->progress_note); // blank clears
    }

    public function test_a_manage_user_may_update_but_another_teacher_may_not(): void
    {
        $svc = app(PlanService::class);
        $cid = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $svc->updateProgress($this->plan, $cid, $this->action->id, 'done', null);
        $this->assertSame('done', $this->action->fresh()->status);

        $this->expectException(PlanForbiddenException::class);
        $svc->updateProgress($this->plan, $this->other, $this->action->id, 'pending', null);
    }

    public function test_progress_needs_an_approved_plan_a_known_status_and_an_action_of_this_plan(): void
    {
        $svc = app(PlanService::class);

        try {
            $svc->updateProgress($this->plan, $this->auh, $this->action->id, 'bogus', null);
            $this->fail('unknown status');
        } catch (\DomainException $e) {
            $this->assertNotInstanceOf(PlanForbiddenException::class, $e);
        }

        $foreign = ImprovementPlan::where('teacher_id', $this->other->id)->first()->actions()->create(['focus' => 'x', 'action' => 'y']);
        try {
            $svc->updateProgress($this->plan, $this->auh, $foreign->id, 'done', null);
            $this->fail('action of another plan');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->plan->update(['status' => 'draft']);
        $this->expectException(\DomainException::class);
        $svc->updateProgress($this->plan->fresh(), $this->auh, $this->action->id, 'done', null);
    }
}
```

`tests/Feature/TeacherEvaluation/ReminderTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\ReminderRun;
use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $teacher;
    private $auh;
    private ImprovementPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        [, [$this->teacher], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon']);
        $this->plan = ImprovementPlan::first();
        $this->plan->update(['status' => 'approved']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function run_(string $now): int
    {
        return app(ReminderService::class)->run(Carbon::parse($now));
    }

    private function action(string $due, string $status = 'pending'): PlanAction
    {
        return $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers', 'due_date' => $due, 'status' => $status]);
    }

    private function notes($user): int
    {
        return $user->notifications()->count();
    }

    public function test_an_action_due_within_three_days_reminds_teacher_and_auh_once(): void
    {
        $this->action('2026-10-12');

        $this->assertSame(2, $this->run_('2026-10-10 06:30'));
        $this->assertSame(1, $this->notes($this->teacher));
        $this->assertSame(1, $this->notes($this->auh));

        $this->assertSame(0, $this->run_('2026-10-10 18:00')); // same day again
        $this->assertSame(0, $this->run_('2026-10-11 06:30')); // heads-up is only sent once
        $this->assertSame(1, $this->notes($this->teacher));
    }

    public function test_overdue_reminds_the_next_day_then_weekly(): void
    {
        $this->action('2026-10-05');

        $this->assertSame(2, $this->run_('2026-10-10 06:30'));
        $this->assertSame(0, $this->run_('2026-10-10 18:00'));
        $this->assertSame(0, $this->run_('2026-10-16 06:30')); // 6 days later
        $this->assertSame(2, $this->run_('2026-10-17 06:30')); // 7 days later
        $this->assertSame(2, $this->notes($this->teacher));
    }

    public function test_a_heads_up_on_the_due_day_is_followed_by_one_overdue_notice_the_next_day(): void
    {
        $this->action('2026-10-12');

        $this->assertSame(2, $this->run_('2026-10-12 06:30'));
        $this->assertSame(2, $this->run_('2026-10-13 06:30'));
        $this->assertSame(0, $this->run_('2026-10-14 06:30'));
    }

    public function test_done_dropped_far_future_and_unapproved_plans_never_remind(): void
    {
        $this->action('2026-10-11', 'done');
        $this->action('2026-10-11', 'dropped');
        $this->action('2026-10-30');
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));

        $this->action('2026-10-11');
        $this->plan->update(['status' => 'completed']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
        $this->plan->update(['status' => 'draft']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
    }

    public function test_a_scheduled_conference_reminds_the_day_before_only(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $conference = Conference::first();
        $conference->update(['status' => 'scheduled', 'scheduled_at' => '2026-10-11 09:00']);

        $this->assertSame(0, $this->run_('2026-10-09 06:30')); // two days out
        $this->assertSame(3, $this->run_('2026-10-10 06:30')); // teacher + AUH + chief
        $this->assertSame(0, $this->run_('2026-10-10 18:00'));
        $this->assertSame(1, $this->notes($chief));

        $conference->update(['status' => 'held', 'last_reminded_on' => null]);
        $this->assertSame(0, $this->run_('2026-10-10 06:30')); // held conferences never remind
        $conference->update(['status' => 'cancelled']);
        $this->assertSame(0, $this->run_('2026-10-10 06:30'));
    }

    public function test_a_stalled_plan_nudges_the_party_it_is_waiting_on_weekly(): void
    {
        $this->plan->update(['status' => 'awaiting_teacher']);
        DB::table('teacher_eval_improvement_plans')->where('id', $this->plan->id)->update(['updated_at' => '2026-10-01 08:00:00']);

        $this->assertSame(0, $this->run_('2026-10-07 06:30')); // 6 days: not stale yet
        $this->assertSame(1, $this->run_('2026-10-09 06:30')); // 8 days
        $this->assertSame(1, $this->notes($this->teacher));
        $this->assertSame(0, $this->run_('2026-10-09 18:00'));
        $this->assertSame(0, $this->run_('2026-10-15 06:30'));
        $this->assertSame(1, $this->run_('2026-10-16 06:30')); // a week later, and the nudge did not reset the staleness clock
        $this->assertSame(2, $this->notes($this->teacher));
    }

    public function test_stalled_stages_route_to_the_right_party(): void
    {
        $chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $stale = fn (string $status) => tap($this->plan)->update(['status' => $status]);
        $age = fn () => DB::table('teacher_eval_improvement_plans')->where('id', $this->plan->id)->update(['updated_at' => '2026-09-01 08:00:00', 'last_reminded_on' => null]); // reset in the DB: the model instance does not see the earlier run's stamp

        $stale('draft'); $age();
        $this->run_('2026-10-09 06:30');
        $this->assertSame(1, $this->notes($this->auh));

        $stale('awaiting_chief'); $age();
        $this->run_('2026-10-09 06:30');
        $this->assertSame(1, $this->notes($chief));
        $this->assertSame(0, $this->notes($this->teacher));
    }

    public function test_an_inactive_teacher_is_skipped_without_breaking_the_run(): void
    {
        DB::table('users')->where('id', $this->teacher->id)->update(['status' => 'inactive']);
        $this->action('2026-10-12');

        $this->assertSame(1, $this->run_('2026-10-10 06:30'));
        $this->assertSame(0, $this->notes($this->teacher));
        $this->assertSame(1, $this->notes($this->auh));
    }

    public function test_every_run_writes_a_heartbeat_and_stale_is_visible(): void
    {
        $svc = app(ReminderService::class);
        $this->assertNull($svc->lastRun());
        $this->assertTrue($svc->isStale(Carbon::parse('2026-10-10 06:30')));

        $this->run_('2026-10-10 06:30');
        $this->run_('2026-10-11 06:30');

        $this->assertSame(2, ReminderRun::count());
        $this->assertSame('2026-10-11 06:30', $svc->lastRun()->ran_at->format('Y-m-d H:i'));
        $this->assertFalse($svc->isStale(Carbon::parse('2026-10-12 06:00')));  // 23.5 h
        $this->assertTrue($svc->isStale(Carbon::parse('2026-10-12 19:00')));   // 36.5 h
    }

    public function test_the_command_is_registered_and_scheduled_daily(): void
    {
        $this->artisan('teacher-eval:send-reminders')->assertSuccessful();
        $this->assertSame(1, ReminderRun::count());

        Artisan::call('schedule:list');
        $this->assertStringContainsString('teacher-eval:send-reminders', Artisan::output());
    }
}
```

- [ ] **Step 2: Run to verify they fail** — test command on both files. Expected: FAIL (`updateProgress`, `ReminderService` missing).

- [ ] **Step 3: `updateProgress`**

Add to `PlanService`:

```php
    public function updateProgress(ImprovementPlan $plan, User $by, int $actionId, ?string $status, ?string $note): PlanAction
    {
        if ((int) $plan->teacher_id !== (int) $by->id
            && ! $this->followUp->actsAsAuh($by, $this->auhId($plan))
            && ! $by->hasPermission('cid.teacher-eval.manage')) {
            throw new PlanForbiddenException('You cannot update this plan.');
        }
        $this->assertStatus($plan, ['approved']);

        $action = $plan->actions()->findOrFail($actionId);
        $data = ['updated_by' => $by->id];
        if ($status !== null) {
            if (! in_array($status, ['pending', 'in_progress', 'done', 'dropped'], true)) {
                throw new \DomainException('Unknown action status.');
            }
            $data['status'] = $status;
            $data['completed_at'] = $status === 'done' ? now() : null;
        }
        if ($note !== null) {
            $note = trim($note);
            $data['progress_note'] = $note === '' ? null : mb_substr($note, 0, 1000);
        }
        $action->update($data);

        return $action->fresh();
    }
```

- [ ] **Step 4: ReminderService, command, schedule**

`app/Services/TeacherEvaluation/ReminderService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\PlanAction;
use App\Models\TeacherEvaluation\ReminderRun;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Nightly, in-app only. Idempotent per row through last_reminded_on; never touches updated_at. */
class ReminderService
{
    private const STALE_AFTER_DAYS = 7;
    private const STALE_HEARTBEAT_HOURS = 36;

    public function __construct(private FollowUpService $followUp) {}

    public function run(?\Carbon\CarbonInterface $now = null): int
    {
        $now = Carbon::instance($now ?? now());
        $today = $now->copy()->startOfDay();
        $sent = $this->actions($today) + $this->conferences($today) + $this->stalledPlans($now, $today);

        ReminderRun::create(['ran_at' => $now, 'sent_count' => $sent]);

        return $sent;
    }

    public function lastRun(): ?ReminderRun
    {
        return ReminderRun::orderByDesc('id')->first();
    }

    public function isStale(?\Carbon\CarbonInterface $now = null): bool
    {
        $last = $this->lastRun();

        return $last === null || $last->ran_at->lt(Carbon::instance($now ?? now())->subHours(self::STALE_HEARTBEAT_HOURS));
    }

    private function actions(Carbon $today): int
    {
        $sent = 0;
        $actions = PlanAction::with(['plan.teacher', 'plan.period'])
            ->whereHas('plan', fn ($q) => $q->where('status', 'approved'))
            ->whereIn('status', ['pending', 'in_progress'])->whereNotNull('due_date')->get();

        foreach ($actions as $action) {
            $due = Carbon::parse($action->due_date)->startOfDay();
            $last = $action->last_reminded_on ? Carbon::parse($action->last_reminded_on)->startOfDay() : null;

            if ($due->lt($today)) {
                $send = $last === null || $last->lte($due) || $last->lte($today->copy()->subDays(self::STALE_AFTER_DAYS));
                $text = "Overdue: {$action->action} (was due {$due->format('F j, Y')})";
            } elseif ($due->lte($today->copy()->addDays(3))) {
                $send = $last === null;
                $text = "Due {$due->format('F j')}: {$action->action}";
            } else {
                continue;
            }
            if (! $send) {
                continue;
            }

            $plan = $action->plan;
            $sent += $this->tell(
                collect([$plan->teacher])->merge($this->followUp->auhRecipients($plan->auh_id ? (int) $plan->auh_id : null)),
                $plan->teacher->name.' — '.$plan->period->name, $text, "/my-evaluations/{$plan->period_id}",
            );
            $this->mark($action, $today);
        }

        return $sent;
    }

    private function conferences(Carbon $today): int
    {
        $sent = 0;
        $tomorrow = $today->copy()->addDay()->toDateString();
        $conferences = Conference::with(['teacher', 'period'])->where('status', 'scheduled')
            ->whereDate('scheduled_at', $tomorrow)->get();

        foreach ($conferences as $c) {
            if ($c->last_reminded_on && Carbon::parse($c->last_reminded_on)->startOfDay()->gte($today)) {
                continue;
            }
            $recipients = collect([$c->teacher])
                ->merge($this->followUp->auhRecipients($c->auh_id ? (int) $c->auh_id : null))
                ->merge($this->followUp->chiefs());
            $sent += $this->tell($recipients, $c->teacher->name.' — '.$c->period->name,
                'Evaluation conference tomorrow at '.$c->scheduled_at->format('g:i A').($c->venue ? " — {$c->venue}" : ''),
                "/my-evaluations/{$c->period_id}");
            $this->mark($c, $today);
        }

        return $sent;
    }

    private function stalledPlans(Carbon $now, Carbon $today): int
    {
        $sent = 0;
        $plans = ImprovementPlan::with(['teacher', 'period'])
            ->whereIn('status', ['draft', 'awaiting_teacher', 'awaiting_auh', 'awaiting_chief'])
            ->where('updated_at', '<=', $now->copy()->subDays(self::STALE_AFTER_DAYS))->get();

        foreach ($plans as $plan) {
            $last = $plan->last_reminded_on ? Carbon::parse($plan->last_reminded_on)->startOfDay() : null;
            if ($last !== null && $last->gt($today->copy()->subDays(self::STALE_AFTER_DAYS))) {
                continue;
            }
            $auhId = $plan->auh_id ? (int) $plan->auh_id : null;
            [$who, $path] = match ($plan->status) {
                'awaiting_teacher' => [collect([$plan->teacher]), "/my-evaluations/{$plan->period_id}"],
                'awaiting_chief' => [$this->followUp->chiefs(), "/cid/teacher-evaluations/{$plan->period_id}"],
                default => [$this->followUp->auhRecipients($auhId), $auhId ? "/unit-evaluations/{$plan->period_id}" : "/cid/teacher-evaluations/{$plan->period_id}"],
            };
            $sent += $this->tell($who, $plan->teacher->name.' — '.$plan->period->name, 'An improvement plan has been waiting a week for your action', $path);
            $this->mark($plan, $today);
        }

        return $sent;
    }

    /** @param iterable<User> $users */
    private function tell(iterable $users, string $reference, string $text, string $path): int
    {
        $count = 0;
        foreach (Collection::make($users)->filter()->unique('id') as $user) {
            if ($user->status === 'inactive') {
                continue;
            }
            NotificationService::notifyUser($user, 'Improvement Plan Reminder', $reference, $text, url($path));
            $count++;
        }

        return $count;
    }

    /** Direct query: stamping a reminder must not move updated_at (it drives the staleness clock). */
    private function mark(Model $model, Carbon $today): void
    {
        $model->newQuery()->whereKey($model->getKey())->toBase()->update(['last_reminded_on' => $today->toDateString()]);
    }
}
```

`app/Console/Commands/TeacherEvalSendReminders.php`:

```php
<?php

namespace App\Console\Commands;

use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Console\Command;

class TeacherEvalSendReminders extends Command
{
    protected $signature = 'teacher-eval:send-reminders';

    protected $description = 'Send in-app reminders for improvement-plan actions, conferences and stalled plans';

    public function handle(ReminderService $reminders): int
    {
        $this->info('Sent '.$reminders->run().' reminder(s).');

        return self::SUCCESS;
    }
}
```

In `routes/console.php`, after the `Schedule::command('log:health')->dailyAt('06:00');` line add:

```php
Schedule::command('teacher-eval:send-reminders')->dailyAt('06:30')->withoutOverlapping(); // in-app reminders; CID board shows the last run
```

- [ ] **Step 5: Run tests** — test command on `PlanProgressTest.php` and `ReminderTest.php`. Expected: PASS (3 + 10). If `test_the_command_is_registered_and_scheduled_daily` cannot find the command in `schedule:list`, check that `routes/console.php` is the scheduler registration file in this app (it is where `Schedule::command('log:health')` lives).

- [ ] **Step 6: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/PlanService.php app/Services/TeacherEvaluation/ReminderService.php \
  app/Console/Commands/TeacherEvalSendReminders.php routes/console.php \
  tests/Feature/TeacherEvaluation/PlanProgressTest.php tests/Feature/TeacherEvaluation/ReminderTest.php
git commit -m "feat(teacher-eval): plan progress updates and nightly in-app reminders with heartbeat

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 5: Filing under R-13-CID-206, packet PDF, HR notice, signed scan

**Files:**
- Create: `app/Services/TeacherEvaluation/FilingService.php`, `app/Services/TeacherEvaluation/IncompleteFilingException.php`
- Create: `app/Mail/TeacherEvaluationFilingHrMail.php`, `resources/views/emails/teacher_evaluation_filing.blade.php`
- Create: `resources/views/teacher-evaluation/pdf/filing_cover.blade.php`, `resources/views/teacher-evaluation/pdf/filing_teacher.blade.php`
- Modify: `app/Services/TeacherEvaluation/ReportService.php` (add `followUpData`, `filingPacketPdf`)
- Test: `tests/Feature/TeacherEvaluation/FilingTest.php`

**Interfaces:**
- Consumes: `ReportService::consolidatedData/pdf()` (the private `pdf(array $pages, string $orientation)`), `FollowUpService::hrRecipients`, `AuditLogger::log`
- Produces:
  - `FilingService::checklist(Period): array{teachers:int, unreleased:int, conference_missing:string[], plan_missing:string[], incomplete:int}`
  - `FilingService::file(Period $period, User $by, bool $force = false): Filing` (needs a finalized period and at least one result; throws `IncompleteFilingException{incomplete,unreleased}` unless `$force`; re-filing bumps `version`; HR notified in-app + email attachment; zero HR recipients is allowed and recorded)
  - `FilingService::uploadScan(Filing $filing, string $dataUri, User $by): Filing` (PDF/JPEG/PNG data URI ≤ 10 MB)
  - `FilingService::packetBytes(Filing): string`, `::scanBytes(Filing): ?string`
  - `ReportService::followUpData(Period): array` (**never** contains conference `notes` or `teacher_comment`), `::filingPacketPdf(Period): string`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/FilingTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Mail\TeacherEvaluationFilingHrMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Services\TeacherEvaluation\FilingService;
use App\Services\TeacherEvaluation\IncompleteFilingException;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FilingTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private array $teachers;
    private $secretary;
    private $hr;
    private $hrInactive;
    private $notHr;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        [$this->period, $this->teachers] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);
        $this->hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $this->hrInactive = $this->userWithRole('HR', [], ['status' => 'inactive']);
        $this->notHr = $this->userWithRole('Faculty');
    }

    private function complete(int $teacherId): void
    {
        Conference::where('teacher_id', $teacherId)->update(['status' => 'held', 'held_at' => now()]);
        ImprovementPlan::where('teacher_id', $teacherId)->update(['status' => 'approved']);
    }

    public function test_checklist_lists_teachers_missing_a_conference_or_an_approved_plan(): void
    {
        $svc = app(FilingService::class);

        $check = $svc->checklist($this->period);
        $this->assertSame(2, $check['teachers']);
        $this->assertSame(2, $check['incomplete']);
        $this->assertCount(2, $check['conference_missing']);
        $this->assertCount(2, $check['plan_missing']);

        $this->complete($this->teachers[0]->id);
        Conference::where('teacher_id', $this->teachers[1]->id)->update(['status' => 'held']);

        $check = $svc->checklist($this->period);
        $this->assertSame(1, $check['incomplete']);
        $this->assertSame([], $check['conference_missing']);
        $this->assertSame(['Darrell Abando'], $check['plan_missing']);
    }

    public function test_filing_is_blocked_while_incomplete_unless_forced(): void
    {
        $svc = app(FilingService::class);

        try {
            $svc->file($this->period, $this->secretary);
            $this->fail('incomplete filing should be blocked');
        } catch (IncompleteFilingException $e) {
            $this->assertSame(2, $e->incomplete);
        }
        $this->assertSame(0, Filing::count());

        $filing = $svc->file($this->period, $this->secretary, force: true);

        $this->assertSame(2, $filing->incomplete_count);
        $this->assertSame('R-13-CID-206', $filing->file_code);
        $this->assertSame(1, $filing->version);
        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/filing/R-13-CID-206-v1.pdf");
        $this->assertStringStartsWith('%PDF', $svc->packetBytes($filing));
    }

    public function test_a_complete_period_files_without_force(): void
    {
        foreach ($this->teachers as $t) {
            $this->complete($t->id);
        }

        $filing = app(FilingService::class)->file($this->period, $this->secretary);

        $this->assertSame(0, $filing->incomplete_count);
    }

    public function test_only_active_hr_accounts_are_notified_in_app_and_by_email(): void
    {
        $filing = app(FilingService::class)->file($this->period, $this->secretary, force: true);

        $this->assertSame(1, $filing->hr_recipient_count);
        $this->assertNotNull($filing->hr_notified_at);
        $this->assertSame(1, $this->hr->notifications()->count());
        $this->assertSame(0, $this->hrInactive->notifications()->count());
        $this->assertSame(0, $this->notHr->notifications()->count());
        Mail::assertSent(TeacherEvaluationFilingHrMail::class, 1);
        Mail::assertSent(TeacherEvaluationFilingHrMail::class, fn ($m) => $m->hasTo($this->hr->email));
    }

    public function test_filing_still_succeeds_when_there_is_no_hr_account(): void
    {
        DB::table('users')->where('id', $this->hr->id)->update(['status' => 'inactive']);

        $filing = app(FilingService::class)->file($this->period, $this->secretary, force: true);

        $this->assertSame(0, $filing->hr_recipient_count);
        $this->assertNull($filing->hr_notified_at);
        Mail::assertNothingSent();
    }

    public function test_refiling_bumps_the_version_and_notifies_hr_again(): void
    {
        $svc = app(FilingService::class);
        $svc->file($this->period, $this->secretary, force: true);

        $second = $svc->file($this->period, $this->secretary, force: true);

        $this->assertSame(2, $second->version);
        $this->assertSame(1, Filing::count());
        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/filing/R-13-CID-206-v2.pdf");
        $this->assertSame(2, $this->hr->notifications()->count());
    }

    public function test_filing_needs_a_finalized_period_with_results(): void
    {
        $this->period->update(['status' => 'closed']);
        try {
            app(FilingService::class)->file($this->period, $this->secretary, force: true);
            $this->fail('a closed period cannot be filed');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Finalize', $e->getMessage());
        }

        $empty = $this->period();
        $empty->update(['status' => 'finalized']);
        $this->expectException(\DomainException::class);
        app(FilingService::class)->file($empty, $this->secretary, force: true);
    }

    public function test_the_packet_never_carries_conference_notes_or_the_teachers_comment(): void
    {
        Conference::where('teacher_id', $this->teachers[0]->id)->update([
            'status' => 'held', 'held_at' => now(), 'notes' => 'TOPSECRET-NOTES', 'teacher_comment' => 'PRIVATE-COMMENT', 'teacher_ack_at' => now(),
        ]);

        $data = app(ReportService::class)->followUpData($this->period);
        $json = json_encode($data);
        $this->assertStringNotContainsString('TOPSECRET-NOTES', $json);
        $this->assertStringNotContainsString('PRIVATE-COMMENT', $json);

        foreach ($data['rows'] as $row) {
            $html = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
            $this->assertStringNotContainsString('TOPSECRET-NOTES', $html);
            $this->assertStringNotContainsString('PRIVATE-COMMENT', $html);
        }
        $this->assertStringStartsWith('%PDF', app(ReportService::class)->filingPacketPdf($this->period));
    }

    public function test_a_valid_signed_scan_is_stored_and_replaced_cleanly(): void
    {
        $svc = app(FilingService::class);
        $filing = $svc->file($this->period, $this->secretary, force: true);
        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nfake");

        $filing = $svc->uploadScan($filing, $png, $this->secretary);
        $first = $filing->scan_s3_key;
        $this->assertStringEndsWith('.png', $first);
        Storage::disk('s3')->assertExists($first);
        $this->assertNotNull($svc->scanBytes($filing));

        $filing = $svc->uploadScan($filing, 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 fake'), $this->secretary);
        $this->assertStringEndsWith('.pdf', $filing->scan_s3_key);
        Storage::disk('s3')->assertMissing($first);
    }

    public function test_a_bad_scan_is_rejected(): void
    {
        $svc = app(FilingService::class);
        $filing = $svc->file($this->period, $this->secretary, force: true);

        foreach ([
            'data:text/html;base64,'.base64_encode('<script>'),     // wrong mime
            'data:image/png;base64,@@@not-base64@@@',              // not base64
            'plain text',                                          // not a data URI
            'data:image/png;base64,'.base64_encode(str_repeat('a', 10 * 1024 * 1024 + 1)), // over 10 MB
        ] as $bad) {
            try {
                $svc->uploadScan($filing, $bad, $this->secretary);
                $this->fail('bad scan accepted');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull($filing->fresh()->scan_s3_key);
    }
}
```

- [ ] **Step 2: Run to verify it fails** — test command on `FilingTest.php`. Expected: FAIL.

- [ ] **Step 3: Exception, `ReportService` additions, views**

`app/Services/TeacherEvaluation/IncompleteFilingException.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

class IncompleteFilingException extends \DomainException
{
    public function __construct(public readonly int $incomplete, public readonly int $unreleased)
    {
        parent::__construct("{$incomplete} teacher(s) have no held conference or approved plan, and {$unreleased} result(s) are unreleased.");
    }
}
```

In `ReportService` add imports (`App\Models\TeacherEvaluation\Conference`, `App\Models\TeacherEvaluation\ImprovementPlan`) and these methods (the new data method must not read `notes` or `teacher_comment`):

```php
    /** One row per teacher for the filing packet. Conference notes and the teacher's comment are confidential and excluded. */
    public function followUpData(Period $period): array
    {
        $teacherIds = Result::where('period_id', $period->id)->pluck('teacher_id')->unique();
        $teachers = User::whereIn('id', $teacherIds)->orderBy('name')->get();
        $conferences = Conference::where('period_id', $period->id)->get(['teacher_id', 'auh_id', 'status', 'scheduled_at', 'venue', 'held_at', 'conducted_by', 'teacher_ack_at'])->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->with('actions')->get()->keyBy('teacher_id');
        $names = User::whereIn('id', $conferences->pluck('conducted_by')->merge($conferences->pluck('auh_id'))->filter()->unique())->pluck('name', 'id');

        $rows = $teachers->map(function (User $t) use ($conferences, $plans, $names) {
            $c = $conferences[$t->id] ?? null;
            $p = $plans[$t->id] ?? null;

            return [
                'teacher' => $t->name,
                'conference' => $c ? [
                    'status' => $c->status,
                    'held_at' => $c->held_at?->format('F j, Y g:i A'),
                    'venue' => $c->venue,
                    'conducted_by' => $names[$c->conducted_by] ?? null,
                    'auh' => $names[$c->auh_id] ?? null,
                    'acknowledged' => $c->teacher_ack_at !== null,
                ] : null,
                'plan' => $p ? [
                    'status' => $p->status,
                    'actions' => $p->actions->map(fn ($a) => [
                        'focus' => $a->focus, 'action' => $a->action, 'timeline' => $a->timeline,
                        'due' => $a->due_date?->format('F j, Y'), 'status' => $a->status,
                    ])->all(),
                ] : null,
            ];
        })->values()->all();

        return ['period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name], 'rows' => $rows];
    }

    /** The R-13-CID-206 packet: cover, consolidated report, then per-teacher conference record and approved plan. Landscape. */
    public function filingPacketPdf(Period $period): string
    {
        $data = $this->followUpData($period);
        $pages = [
            view('teacher-evaluation.pdf.filing_cover', ['d' => $data + ['file_code' => 'R-13-CID-206', 'filed_on' => now()->format('F j, Y')]])->render(),
            view('teacher-evaluation.pdf.consolidated', ['d' => $this->consolidatedData($period, null, false)])->render(),
        ];
        foreach ($data['rows'] as $row) {
            $pages[] = view('teacher-evaluation.pdf.filing_teacher', ['d' => $row])->render();
        }

        return $this->pdf($pages, 'L');
    }
```

`resources/views/teacher-evaluation/pdf/filing_cover.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:12pt;">RECORDS FILING — {{ $d['file_code'] }}</div>
  <div style="text-align:center; font-weight:bold;">Student Evaluation of Teaching Performance</div>
  <div style="text-align:center; margin-bottom:10px;">{{ $d['period']['name'] }} @if($d['period']['school_year']) — SY {{ $d['period']['school_year'] }} @endif @if($d['period']['range']) · {{ $d['period']['range'] }} @endif</div>
  <p style="margin:4px 0;">Filed on {{ $d['filed_on'] }} · Copy furnished to the Human Resource Management Unit.</p>
  <table width="100%" cellspacing="0" cellpadding="4" style="border-collapse:collapse; margin-top:8px;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Teacher</b></td><td style="border:1px solid #333;"><b>Conference</b></td><td style="border:1px solid #333;"><b>Improvement plan</b></td></tr>
    @foreach ($d['rows'] as $r)
      <tr>
        <td style="border:1px solid #333;">{{ $r['teacher'] }}</td>
        <td style="border:1px solid #333;">{{ $r['conference'] ? ucfirst(str_replace('_', ' ', $r['conference']['status'])).($r['conference']['held_at'] ? ' — '.$r['conference']['held_at'] : '') : '—' }}</td>
        <td style="border:1px solid #333;">{{ $r['plan'] ? ucfirst(str_replace('_', ' ', $r['plan']['status'])) : '—' }}</td>
      </tr>
    @endforeach
  </table>
</div>
```

`resources/views/teacher-evaluation/pdf/filing_teacher.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #111;">
  <div style="font-weight:bold; font-size:11pt; margin-bottom:6px;">{{ $d['teacher'] }}</div>
  <p style="margin:0 0 3px 0;"><b>Conference</b></p>
  @if ($d['conference'])
    <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse; margin-bottom:8px;">
      <tr><td style="border:1px solid #333;" width="22%">Status</td><td style="border:1px solid #333;">{{ ucfirst(str_replace('_', ' ', $d['conference']['status'])) }}</td></tr>
      <tr><td style="border:1px solid #333;">Held</td><td style="border:1px solid #333;">{{ $d['conference']['held_at'] ?? '—' }} @if($d['conference']['venue']) · {{ $d['conference']['venue'] }} @endif</td></tr>
      <tr><td style="border:1px solid #333;">Conducted by</td><td style="border:1px solid #333;">{{ $d['conference']['conducted_by'] ?? '—' }}; Academic Unit Head: {{ $d['conference']['auh'] ?? '—' }}</td></tr>
      <tr><td style="border:1px solid #333;">Teacher acknowledged</td><td style="border:1px solid #333;">{{ $d['conference']['acknowledged'] ? 'Yes' : 'No' }}</td></tr>
    </table>
  @else
    <p>—</p>
  @endif
  <p style="margin:0 0 3px 0;"><b>Improvement plan</b> @if($d['plan']) ({{ ucfirst(str_replace('_', ' ', $d['plan']['status'])) }}) @endif</p>
  @if ($d['plan'] && count($d['plan']['actions']))
    <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
      <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Focus</b></td><td style="border:1px solid #333;"><b>Action</b></td><td style="border:1px solid #333;"><b>Timeline</b></td><td style="border:1px solid #333;"><b>Due</b></td><td style="border:1px solid #333;"><b>Status</b></td></tr>
      @foreach ($d['plan']['actions'] as $a)
        <tr><td style="border:1px solid #333;">{{ $a['focus'] }}</td><td style="border:1px solid #333;">{{ $a['action'] }}</td><td style="border:1px solid #333;">{{ $a['timeline'] }}</td><td style="border:1px solid #333;">{{ $a['due'] }}</td><td style="border:1px solid #333;">{{ ucfirst(str_replace('_', ' ', $a['status'])) }}</td></tr>
      @endforeach
    </table>
  @else
    <p>—</p>
  @endif
</div>
```

(`ReportService::pdf()` already joins pages with `<pagebreak />`, so the views must not add their own.)

- [ ] **Step 4: FilingService and HR mail**

`app/Services/TeacherEvaluation/FilingService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationFilingHrMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FilingService
{
    public const FILE_CODE = 'R-13-CID-206';
    private const MAX_SCAN_BYTES = 10 * 1024 * 1024;
    private const SCAN_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private ReportService $reports, private FollowUpService $followUp) {}

    /** @return array{teachers:int, unreleased:int, conference_missing:string[], plan_missing:string[], incomplete:int} */
    public function checklist(Period $period): array
    {
        $results = Result::where('period_id', $period->id)->get(['teacher_id', 'released_at']);
        $teacherIds = $results->pluck('teacher_id')->unique()->values();
        $names = User::whereIn('id', $teacherIds)->pluck('name', 'id');
        $conferences = Conference::where('period_id', $period->id)->get()->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->get()->keyBy('teacher_id');

        $conferenceMissing = [];
        $planMissing = [];
        $incomplete = [];
        foreach ($teacherIds as $id) {
            $name = $names[$id] ?? "#{$id}";
            if (($conferences[$id]->status ?? null) !== 'held') {
                $conferenceMissing[] = $name;
                $incomplete[$id] = true;
            }
            if (! in_array($plans[$id]->status ?? null, ['approved', 'completed'], true)) {
                $planMissing[] = $name;
                $incomplete[$id] = true;
            }
        }
        sort($conferenceMissing);
        sort($planMissing);

        return [
            'teachers' => $teacherIds->count(),
            'unreleased' => $results->whereNull('released_at')->count(),
            'conference_missing' => $conferenceMissing,
            'plan_missing' => $planMissing,
            'incomplete' => count($incomplete),
        ];
    }

    public function file(Period $period, User $by, bool $force = false): Filing
    {
        if ($period->status !== 'finalized') {
            throw new \DomainException('Finalize the results before filing.');
        }
        $check = $this->checklist($period);
        if ($check['teachers'] === 0) {
            throw new \DomainException('There are no evaluation results to file.');
        }
        if (($check['incomplete'] > 0 || $check['unreleased'] > 0) && ! $force) {
            throw new IncompleteFilingException($check['incomplete'], $check['unreleased']);
        }

        $existing = Filing::where('period_id', $period->id)->first();
        $version = $existing ? $existing->version + 1 : 1;
        $pdf = $this->reports->filingPacketPdf($period);
        $key = "teacher-evaluations/{$period->id}/filing/".self::FILE_CODE."-v{$version}.pdf";
        Storage::disk('s3')->put($key, $pdf);

        $filing = $existing ?? new Filing(['period_id' => $period->id]);
        $filing->fill([
            'file_code' => self::FILE_CODE, 'filed_at' => now(), 'filed_by' => $by->id,
            'incomplete_count' => $check['incomplete'], 'version' => $version, 'packet_s3_key' => $key,
            'hr_notified_at' => null, 'hr_recipient_count' => 0,
        ])->save();

        $this->notifyHr($filing, $period, $pdf);
        AuditLogger::log([
            'action' => 'teacher_eval.filing.file', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
            'new_values' => ['version' => $version, 'incomplete' => $check['incomplete'], 'forced' => $force],
        ]);

        return $filing->fresh();
    }

    public function uploadScan(Filing $filing, string $dataUri, User $by): Filing
    {
        // Parsed by hand: a regex over a ~13 MB base64 string can hit PCRE backtrack/JIT limits.
        $sep = strpos($dataUri, ';base64,');
        $mime = ($sep !== false && str_starts_with($dataUri, 'data:')) ? substr($dataUri, 5, $sep - 5) : '';
        if (! isset(self::SCAN_TYPES[$mime])) {
            throw new \DomainException('Upload the signed copy as a PDF, JPEG or PNG.');
        }
        $bytes = base64_decode(substr($dataUri, $sep + 8), true);
        if ($bytes === false || $bytes === '') {
            throw new \DomainException('The file could not be read.');
        }
        if (strlen($bytes) > self::MAX_SCAN_BYTES) {
            throw new \DomainException('The file is larger than 10 MB.');
        }

        $key = "teacher-evaluations/{$filing->period_id}/filing/scan-v{$filing->version}-".Str::random(10).'.'.self::SCAN_TYPES[$mime];
        Storage::disk('s3')->put($key, $bytes);
        if ($filing->scan_s3_key) {
            Storage::disk('s3')->delete($filing->scan_s3_key);
        }
        $filing->update(['scan_s3_key' => $key]);
        AuditLogger::log(['action' => 'teacher_eval.filing.scan', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return $filing->fresh();
    }

    public function packetBytes(Filing $filing): string
    {
        return Storage::disk('s3')->get($filing->packet_s3_key);
    }

    public function scanBytes(Filing $filing): ?string
    {
        return $filing->scan_s3_key ? Storage::disk('s3')->get($filing->scan_s3_key) : null;
    }

    private function notifyHr(Filing $filing, Period $period, string $pdf): void
    {
        $recipients = $this->followUp->hrRecipients();
        foreach ($recipients as $user) {
            NotificationService::notifyUser(
                $user, 'Records Filing', $period->name, 'Evaluation records filed under '.self::FILE_CODE.' (v'.$filing->version.')',
                url("/cid/teacher-evaluations/{$period->id}/filing/packet"),
            );
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationFilingHrMail($filing, $period, $pdf));
                } catch (\Throwable $e) {
                    logger()->error('Filing HR email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }
        if ($recipients->isNotEmpty()) {
            $filing->update(['hr_notified_at' => now(), 'hr_recipient_count' => $recipients->count()]);
        }
    }
}
```

`app/Mail/TeacherEvaluationFilingHrMail.php`:

```php
<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\Period;
use Illuminate\Mail\Mailable;

class TeacherEvaluationFilingHrMail extends Mailable
{
    public function __construct(public Filing $filing, public Period $period, public string $pdf) {}

    public function build(): static
    {
        return $this
            ->subject("[CID] Records filing {$this->filing->file_code} — {$this->period->name}")
            ->view('emails.teacher_evaluation_filing')
            ->with(['filing' => $this->filing, 'period' => $this->period])
            ->attachData($this->pdf, "{$this->filing->file_code}-v{$this->filing->version}.pdf", ['mime' => 'application/pdf']);
    }
}
```

`resources/views/emails/teacher_evaluation_filing.blade.php`:

```blade
@extends('emails.layouts.base')

@section('header-title')Records Filing — {{ $filing->file_code }}@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear Human Resource Management Unit,</p>
<p class="lead">The Curriculum and Instruction Division has filed the records of the student evaluation of teaching performance — <strong>{{ $period->name }}</strong> — under file code <strong>{{ $filing->file_code }}</strong>. Your copy is attached as a PDF.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">File code</td><td class="val">{{ $filing->file_code }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $filing->version }}</td></tr>
    <tr><td class="lbl">Filed</td><td class="val">{{ $filing->filed_at->format('F j, Y') }}</td></tr>
</table>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    The packet contains the consolidated results, conference records and approved improvement plans. Conference discussion notes are not included.
</div>
@endsection
```

- [ ] **Step 5: Run tests** — test command on `FilingTest.php`. Expected: PASS (10 tests). Then run `tests/Feature/TeacherEvaluation/ReportServiceTest.php` (the packet reuses `consolidatedData` and the private `pdf`).

- [ ] **Step 6: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/FilingService.php app/Services/TeacherEvaluation/IncompleteFilingException.php \
  app/Services/TeacherEvaluation/ReportService.php app/Mail/TeacherEvaluationFilingHrMail.php \
  resources/views/emails/teacher_evaluation_filing.blade.php resources/views/teacher-evaluation/pdf/filing_cover.blade.php \
  resources/views/teacher-evaluation/pdf/filing_teacher.blade.php tests/Feature/TeacherEvaluation/FilingTest.php
git commit -m "feat(teacher-eval): R-13-CID-206 filing packet, HR notice and signed scan

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 6: CID follow-up board, detail, conference/plan/filing endpoints

**Files:**
- Create: `app/Services/TeacherEvaluation/BoardService.php`, `app/Services/TeacherEvaluation/FollowUpPresenter.php`
- Create: `app/Http/Controllers/CID/TeacherEvaluationFollowUpController.php`
- Modify: `routes/cid.php`
- Test: `tests/Feature/TeacherEvaluation/FollowUpEndpointsTest.php`

**Interfaces:**
- Consumes: `ConferenceService`, `PlanService`, `FilingService`, `ReminderService`, `UnitResolver`, `ResultService::rollup`, `ScoringService::round`
- Produces:
  - `BoardService::build(Period): array{rows: array<array{teacher_id,teacher,unit,gwa,released,conference:?array,plan:?array}>, reminders: array{last_ran_at:?string, stale:bool}}` (rows sorted lowest GWA first)
  - `FollowUpPresenter::detail(Period $period, User $teacher, User $viewer, bool $withSuggestions = false): array{conference:?array, plan:?array, suggestions:array}` — conference `notes` and `teacher_comment` are included **only when `ConferenceService::canViewNotes`** allows the viewer (via `notesFor`, which audit-logs the view)
  - routes (all under `/cid/teacher-evaluations`): `GET /{period}/followup` (`cid.teacher-evaluations.followup`), `GET /{period}/followup/{teacher}` (`.followup.detail`), `POST /{period}/conferences/{conference}/{schedule|record|cancel}` (`.conferences.*`), `POST /{period}/plans/{plan}/{approve|return}` (`.plans.*`), `GET|POST /{period}/filing` (`.filing`, `.filing.file`), `POST /{period}/filing/scan` (`.filing.scan`), and — for `manage` **or** `view-filing` — `GET /{period}/filing/packet` (`.filing.packet`), `GET /{period}/filing/scan` (`.filing.scan.download`)

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/FollowUpEndpointsTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\AuditLog;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpEndpointsTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $ganzon;
    private $abando;
    private $auh;
    private $chief;
    private $hr;
    private $nobody;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
        [$this->period, [$this->ganzon, $this->abando], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage']);
        $this->hr = $this->userWithRole('HR', ['cid.teacher-eval.view-filing']);
        $this->nobody = $this->userWithRole('Faculty');
    }

    private function url(string $name, array $extra = []): string
    {
        return route("cid.teacher-evaluations.$name", array_merge([$this->period], $extra));
    }

    public function test_board_lists_teachers_lowest_gwa_first_and_flags_a_stale_reminder_heartbeat(): void
    {
        Result::where('teacher_id', $this->abando->id)->update(['gwa' => 3.0]);

        $response = $this->actingAs($this->chief)->getJson($this->url('followup'))->assertOk();

        $response->assertJsonPath('rows.0.teacher', 'Darrell Abando')
            ->assertJsonPath('rows.0.gwa', 3)
            ->assertJsonPath('rows.0.conference.status', 'to_schedule')
            ->assertJsonPath('rows.0.plan.status', 'draft')
            ->assertJsonPath('rows.1.teacher', 'Mary Ann Ganzon')
            ->assertJsonPath('reminders.stale', true)
            ->assertJsonPath('reminders.last_ran_at', null);

        app(ReminderService::class)->run();
        $this->actingAs($this->chief)->getJson($this->url('followup'))->assertJsonPath('reminders.stale', false);
    }

    public function test_board_counts_plan_actions_and_overdue_ones(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $plan->update(['status' => 'approved']);
        $plan->actions()->create(['focus' => 'a', 'action' => 'x', 'due_date' => now()->subDays(2)->toDateString(), 'status' => 'pending']);
        $plan->actions()->create(['focus' => 'b', 'action' => 'y', 'due_date' => now()->addDays(9)->toDateString(), 'status' => 'pending']);
        $plan->actions()->create(['focus' => 'c', 'action' => 'z', 'status' => 'done']);

        $row = collect($this->actingAs($this->chief)->getJson($this->url('followup'))->json('rows'))->firstWhere('teacher', 'Mary Ann Ganzon');

        $this->assertSame(3, $row['plan']['actions_total']);
        $this->assertSame(1, $row['plan']['actions_done']);
        $this->assertSame(1, $row['plan']['actions_overdue']);
    }

    public function test_board_and_detail_require_the_manage_permission(): void
    {
        foreach ([$this->nobody, $this->hr, $this->auh, $this->ganzon] as $user) {
            $this->actingAs($user)->getJson($this->url('followup'))->assertForbidden();
            $this->actingAs($user)->getJson($this->url('followup.detail', [$this->ganzon]))->assertForbidden();
        }
    }

    public function test_detail_includes_notes_for_the_cid_and_audits_the_view(): void
    {
        Conference::where('teacher_id', $this->ganzon->id)->update([
            'status' => 'held', 'held_at' => now(), 'notes' => 'Frank discussion', 'teacher_comment' => 'Thanks', 'teacher_ack_at' => now(),
        ]);

        $this->actingAs($this->chief)->getJson($this->url('followup.detail', [$this->ganzon]))
            ->assertOk()
            ->assertJsonPath('conference.notes', 'Frank discussion')
            ->assertJsonPath('conference.teacher_comment', 'Thanks')
            ->assertJsonPath('plan.status', 'draft')
            ->assertJsonStructure(['suggestions']);

        $this->assertSame(1, AuditLog::where('action', 'teacher_eval.conference.notes_view')->count());
    }

    public function test_detail_is_404_for_someone_without_results(): void
    {
        $this->actingAs($this->chief)->getJson($this->url('followup.detail', [$this->nobody]))->assertNotFound();
    }

    public function test_schedule_record_and_cancel_a_conference(): void
    {
        $conference = Conference::where('teacher_id', $this->ganzon->id)->first();
        $this->actingAs($this->chief);

        $this->postJson($this->url('conferences.record', [$conference]), ['notes' => 'too early'])->assertStatus(422);
        $this->postJson($this->url('conferences.schedule', [$conference]), [])->assertStatus(422); // scheduled_at required

        $this->postJson($this->url('conferences.schedule', [$conference]), ['scheduled_at' => '2026-10-20 09:00', 'venue' => 'CID Office'])->assertOk();
        $this->assertSame('scheduled', $conference->fresh()->status);

        $this->postJson($this->url('conferences.record', [$conference]), ['notes' => 'Discussed pacing', 'held_at' => '2026-10-20 10:00'])->assertOk();
        $this->assertSame('held', $conference->fresh()->status);

        $this->postJson($this->url('conferences.cancel', [$conference]))->assertStatus(422); // held cannot be cancelled
    }

    public function test_a_conference_of_another_period_is_not_reachable_through_this_one(): void
    {
        $other = $this->period();
        $foreign = Conference::create(['period_id' => $other->id, 'teacher_id' => $this->abando->id, 'status' => 'to_schedule']);

        $this->actingAs($this->chief)
            ->postJson($this->url('conferences.schedule', [$foreign]), ['scheduled_at' => '2026-10-20 09:00'])
            ->assertNotFound();
    }

    public function test_chief_approves_and_returns_plans_through_the_endpoints(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $this->actingAs($this->chief);

        $this->postJson($this->url('plans.approve', [$plan]))->assertStatus(422); // still a draft

        $plan->update(['status' => 'awaiting_chief']);
        $this->postJson($this->url('plans.return', [$plan]), [])->assertStatus(422); // note required
        $this->postJson($this->url('plans.return', [$plan]), ['note' => 'Add measurable targets'])->assertOk();
        $this->assertSame('draft', $plan->fresh()->status);

        $plan->refresh()->update(['status' => 'awaiting_chief']); // refresh: the controller changed the row behind this instance
        $this->postJson($this->url('plans.approve', [$plan]))->assertOk();
        $this->assertSame('approved', $plan->fresh()->status);
    }

    public function test_an_auh_cannot_approve_even_with_the_plan_permission(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $plan->update(['status' => 'awaiting_chief']);

        $this->actingAs($this->auh)->postJson($this->url('plans.approve', [$plan]))->assertForbidden(); // manage route
        $this->assertSame('awaiting_chief', $plan->fresh()->status);
    }

    public function test_a_chief_approving_their_own_plan_is_refused_by_the_service(): void
    {
        $plan = ImprovementPlan::where('teacher_id', $this->abando->id)->first();
        $plan->update(['teacher_id' => $this->chief->id, 'status' => 'awaiting_chief']);

        $this->actingAs($this->chief)->postJson($this->url('plans.approve', [$plan]))->assertForbidden();
    }

    public function test_filing_flow_checklist_force_packet_and_scan(): void
    {
        $secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $this->actingAs($this->hr)->getJson($this->url('filing.packet'))->assertNotFound(); // nothing filed yet

        $this->actingAs($secretary)->getJson($this->url('filing'))
            ->assertOk()->assertJsonPath('checklist.incomplete', 2)->assertJsonPath('filing', null);

        $this->actingAs($secretary)->postJson($this->url('filing.file'))
            ->assertStatus(422)->assertJsonPath('incomplete', 2);

        $this->actingAs($secretary)->postJson($this->url('filing.file'), ['force' => true])
            ->assertOk()->assertJsonPath('filing.version', 1)->assertJsonPath('filing.hr_recipient_count', 1)->assertJsonPath('filing.incomplete_count', 2);

        // HR may read the packet but cannot file; others cannot read it.
        $this->actingAs($this->hr)->get($this->url('filing.packet'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->hr)->postJson($this->url('filing.file'), ['force' => true])->assertForbidden();
        $this->actingAs($this->nobody)->get($this->url('filing.packet'))->assertForbidden();
        $this->actingAs($this->ganzon)->get($this->url('filing.packet'))->assertForbidden();

        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nfake");
        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => $png])->assertOk()->assertJsonPath('filing.has_scan', true);
        $this->actingAs($this->hr)->get($this->url('filing.scan.download'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => 'data:text/html;base64,PGI+'])->assertStatus(422);
    }

    public function test_scan_upload_needs_a_filing_first(): void
    {
        $secretary = $this->userWithRole('CID Secretary', ['cid.teacher-eval.manage']);

        $this->actingAs($secretary)->postJson($this->url('filing.scan'), ['file' => 'data:image/png;base64,AAAA'])->assertStatus(422);
    }
}
```

- [ ] **Step 2: Run to verify it fails** — test command on `FollowUpEndpointsTest.php`. Expected: FAIL (route not defined).

- [ ] **Step 3: BoardService and FollowUpPresenter**

`app/Services/TeacherEvaluation/BoardService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Support\Carbon;

class BoardService
{
    public function __construct(
        private ResultService $results,
        private UnitResolver $units,
        private ScoringService $scoring,
        private ReminderService $reminders,
    ) {}

    public function build(Period $period): array
    {
        $groups = Result::where('period_id', $period->id)->get()->groupBy('teacher_id');
        $teachers = User::whereIn('id', $groups->keys())->get()->keyBy('id');
        $conferences = Conference::where('period_id', $period->id)->get()->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->with('actions')->get()->keyBy('teacher_id');
        $today = Carbon::today();

        $rows = $groups->map(function ($group, $teacherId) use ($teachers, $conferences, $plans, $today) {
            $teacher = $teachers[$teacherId] ?? null;
            if (! $teacher) {
                return null; // a deleted account must not break the board
            }
            $c = $conferences[$teacherId] ?? null;
            $p = $plans[$teacherId] ?? null;

            return [
                'teacher_id' => (int) $teacherId,
                'teacher' => $teacher->name,
                'unit' => $this->units->unitFor($teacher)?->name,
                'gwa' => $this->scoring->round($this->results->rollup($group)['overall']),
                'released' => $group->every(fn ($r) => $r->isReleased()),
                'conference' => $c ? [
                    'id' => $c->id, 'status' => $c->status, 'venue' => $c->venue,
                    'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'held_at' => $c->held_at?->toIso8601String(),
                    'acknowledged' => $c->teacher_ack_at !== null,
                ] : null,
                'plan' => $p ? [
                    'id' => $p->id, 'status' => $p->status,
                    'actions_total' => $p->actions->count(),
                    'actions_done' => $p->actions->whereIn('status', ['done', 'dropped'])->count(),
                    'actions_overdue' => $p->actions->filter(fn ($a) => in_array($a->status, ['pending', 'in_progress'], true)
                        && $a->due_date && $a->due_date->lt($today))->count(),
                ] : null,
            ];
        })->filter()->sortBy(fn ($r) => $r['gwa'] ?? 99)->values()->all();

        $last = $this->reminders->lastRun();

        return [
            'rows' => $rows,
            'reminders' => ['last_ran_at' => $last?->ran_at?->toIso8601String(), 'stale' => $this->reminders->isStale()],
        ];
    }
}
```

`app/Services/TeacherEvaluation/FollowUpPresenter.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;

/** One shape of conference + plan for every audience; confidential fields only when the viewer is allowed. */
class FollowUpPresenter
{
    public function __construct(private ConferenceService $conferences, private PlanService $plans) {}

    public function detail(Period $period, User $teacher, User $viewer, bool $withSuggestions = false): array
    {
        $keys = ['period_id' => $period->id, 'teacher_id' => $teacher->id];
        $c = Conference::where($keys)->first();
        $p = ImprovementPlan::where($keys)->with('actions')->first();

        return [
            'conference' => $c ? $this->conference($c, $viewer) : null,
            'plan' => $p ? $this->plan($p) : null,
            'suggestions' => $withSuggestions && $p ? $this->plans->suggestedFocus($p) : [],
        ];
    }

    private function conference(Conference $c, User $viewer): array
    {
        $allowed = $this->conferences->canViewNotes($c, $viewer);

        return [
            'id' => $c->id, 'status' => $c->status, 'venue' => $c->venue,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'held_at' => $c->held_at?->toIso8601String(),
            'acknowledged' => $c->teacher_ack_at !== null,
            'notes' => ($allowed && $c->status === 'held') ? $this->conferences->notesFor($c, $viewer) : null,
            'teacher_comment' => $allowed ? $c->teacher_comment : null,
        ];
    }

    private function plan(ImprovementPlan $p): array
    {
        return [
            'id' => $p->id, 'status' => $p->status, 'return_note' => $p->return_note,
            'teacher_agreed_at' => $p->teacher_agreed_at?->toIso8601String(),
            'auh_confirmed_at' => $p->auh_confirmed_at?->toIso8601String(),
            'chief_approved_at' => $p->chief_approved_at?->toIso8601String(),
            'completed_at' => $p->completed_at?->toIso8601String(),
            'actions' => $p->actions->map(fn ($a) => [
                'id' => $a->id, 'section_id' => $a->section_id, 'focus' => $a->focus, 'action' => $a->action, 'timeline' => $a->timeline,
                'due_date' => $a->due_date?->toDateString(), 'status' => $a->status, 'progress_note' => $a->progress_note,
            ])->values()->all(),
        ];
    }
}
```

- [ ] **Step 4: Controller and routes**

`app/Http/Controllers/CID/TeacherEvaluationFollowUpController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\BoardService;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\FilingService;
use App\Services\TeacherEvaluation\FollowUpPresenter;
use App\Services\TeacherEvaluation\IncompleteFilingException;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TeacherEvaluationFollowUpController extends Controller
{
    public function __construct(
        private BoardService $board,
        private FollowUpPresenter $presenter,
        private ConferenceService $conferences,
        private PlanService $plans,
        private FilingService $filing,
    ) {}

    public function board(Period $period): JsonResponse
    {
        return response()->json($this->board->build($period));
    }

    public function detail(Request $request, Period $period, User $teacher): JsonResponse
    {
        abort_unless(Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)->exists(), 404);

        return response()->json($this->presenter->detail($period, $teacher, $request->user(), true));
    }

    public function schedule(Request $request, Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);
        $d = $request->validate(['scheduled_at' => 'required|date', 'venue' => 'nullable|string|max:160']);

        return $this->run('conference.schedule', $period, fn () => $this->conferences->schedule($conference, $request->user(), $d['scheduled_at'], $d['venue'] ?? null));
    }

    public function record(Request $request, Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);
        $d = $request->validate(['notes' => 'nullable|string|max:5000', 'held_at' => 'nullable|date']);

        return $this->run('conference.record', $period, fn () => $this->conferences->record($conference, $request->user(), $d['notes'] ?? null, $d['held_at'] ?? null));
    }

    public function cancel(Period $period, Conference $conference): JsonResponse
    {
        abort_unless($conference->period_id === $period->id, 404);

        return $this->run('conference.cancel', $period, fn () => $this->conferences->cancel($conference));
    }

    public function approve(Request $request, Period $period, ImprovementPlan $plan): JsonResponse
    {
        abort_unless($plan->period_id === $period->id, 404);

        return $this->run('plan.approve', $period, fn () => $this->plans->approve($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period, ImprovementPlan $plan): JsonResponse
    {
        abort_unless($plan->period_id === $period->id, 404);
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    public function filing(Period $period): JsonResponse
    {
        return response()->json([
            'checklist' => $this->filing->checklist($period),
            'filing' => $this->filingPayload(Filing::where('period_id', $period->id)->first()),
        ]);
    }

    public function file(Request $request, Period $period): JsonResponse
    {
        return $this->run('filing.file', $period, fn () => [
            'filing' => $this->filingPayload($this->filing->file($period, $request->user(), $request->boolean('force'))),
        ]);
    }

    public function scan(Request $request, Period $period): JsonResponse
    {
        $data = $request->validate(['file' => 'required|string']);

        return $this->run('filing.scan', $period, function () use ($request, $period, $data) {
            $filing = Filing::where('period_id', $period->id)->first();
            if (! $filing) {
                throw new \DomainException('File the records before uploading the signed copy.');
            }

            return ['filing' => $this->filingPayload($this->filing->uploadScan($filing, $data['file'], $request->user()))];
        });
    }

    public function packet(Period $period): Response
    {
        $filing = Filing::where('period_id', $period->id)->first();
        abort_unless($filing && $filing->packet_s3_key, 404);
        AuditLogger::log(['action' => 'teacher_eval.filing.packet_view', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return response($this->filing->packetBytes($filing), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filing->file_code}-v{$filing->version}.pdf\"",
        ]);
    }

    public function scanDownload(Period $period): Response
    {
        $filing = Filing::where('period_id', $period->id)->first();
        abort_unless($filing && $filing->scan_s3_key, 404);
        $type = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($filing->scan_s3_key, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
        AuditLogger::log(['action' => 'teacher_eval.filing.scan_view', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return response($this->filing->scanBytes($filing), 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline']);
    }

    private function filingPayload(?Filing $f): ?array
    {
        return $f ? [
            'id' => $f->id, 'file_code' => $f->file_code, 'version' => $f->version, 'filed_at' => $f->filed_at?->toIso8601String(),
            'incomplete_count' => $f->incomplete_count, 'hr_recipient_count' => $f->hr_recipient_count,
            'hr_notified_at' => $f->hr_notified_at?->toIso8601String(), 'has_scan' => $f->scan_s3_key !== null,
        ] : null;
    }

    /** @param callable(): mixed $fn */
    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (IncompleteFilingException $e) {
            return response()->json(['message' => $e->getMessage(), 'incomplete' => $e->incomplete, 'unreleased' => $e->unreleased], 422);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
```

In `routes/cid.php` add `use App\Http\Controllers\CID\TeacherEvaluationFollowUpController;` and, **inside** the existing `cid/teacher-evaluations` `manage` group (before its closing `});`):

```php
        Route::get('/{period}/followup',                           [TeacherEvaluationFollowUpController::class, 'board'])->name('followup')->whereNumber('period');
        Route::get('/{period}/followup/{teacher}',                 [TeacherEvaluationFollowUpController::class, 'detail'])->name('followup.detail')->whereNumber(['period', 'teacher']);
        Route::post('/{period}/conferences/{conference}/schedule', [TeacherEvaluationFollowUpController::class, 'schedule'])->name('conferences.schedule')->whereNumber(['period', 'conference']);
        Route::post('/{period}/conferences/{conference}/record',   [TeacherEvaluationFollowUpController::class, 'record'])->name('conferences.record')->whereNumber(['period', 'conference']);
        Route::post('/{period}/conferences/{conference}/cancel',   [TeacherEvaluationFollowUpController::class, 'cancel'])->name('conferences.cancel')->whereNumber(['period', 'conference']);
        Route::post('/{period}/plans/{plan}/approve',              [TeacherEvaluationFollowUpController::class, 'approve'])->name('plans.approve')->whereNumber(['period', 'plan']);
        Route::post('/{period}/plans/{plan}/return',               [TeacherEvaluationFollowUpController::class, 'returnPlan'])->name('plans.return')->whereNumber(['period', 'plan']);
        Route::get('/{period}/filing',                             [TeacherEvaluationFollowUpController::class, 'filing'])->name('filing')->whereNumber('period');
        Route::post('/{period}/filing',                            [TeacherEvaluationFollowUpController::class, 'file'])->name('filing.file')->whereNumber('period');
        Route::post('/{period}/filing/scan',                       [TeacherEvaluationFollowUpController::class, 'scan'])->name('filing.scan')->whereNumber('period');
```

and **after** that group (a separate group, so HR can download without the manage permission):

```php
Route::middleware(['auth', 'permission:cid.teacher-eval.manage|cid.teacher-eval.view-filing'])
    ->prefix('cid/teacher-evaluations')->name('cid.teacher-evaluations.')
    ->group(function () {
        Route::get('/{period}/filing/packet', [TeacherEvaluationFollowUpController::class, 'packet'])->name('filing.packet')->whereNumber('period');
        Route::get('/{period}/filing/scan',   [TeacherEvaluationFollowUpController::class, 'scanDownload'])->name('filing.scan.download')->whereNumber('period');
    });
```

Request-size check: a 10 MB scan is ~13.4 MB as base64 JSON. Confirm `client_max_body_size` in `nginx/default.conf` and the production nginx config, and PHP `post_max_size`/`upload_max_filesize`, are each ≥ 16 MB; raise them if not (note it in the ledger).

- [ ] **Step 5: Run tests** — test command on `FollowUpEndpointsTest.php`. Expected: PASS (11 tests). Also re-run `tests/Feature/TeacherEvaluation/PeriodLifecycleTest.php` (shares the route group).

- [ ] **Step 6: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/BoardService.php app/Services/TeacherEvaluation/FollowUpPresenter.php \
  app/Http/Controllers/CID/TeacherEvaluationFollowUpController.php routes/cid.php \
  tests/Feature/TeacherEvaluation/FollowUpEndpointsTest.php
git commit -m "feat(teacher-eval): CID follow-up board, conference/plan/filing endpoints

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 7: Teacher and AUH follow-up endpoints

**Files:**
- Create: `app/Http/Controllers/CID/MyFollowUpController.php`, `app/Http/Controllers/CID/UnitFollowUpController.php`
- Modify: `app/Http/Controllers/CID/MyTeacherEvaluationController.php` (`show` props), `app/Http/Controllers/CID/UnitTeacherEvaluationController.php` (`show` props), `app/Services/TeacherEvaluation/ReportService.php` (`teacher_id` on consolidated rows), `routes/cid.php`
- Test: `tests/Feature/TeacherEvaluation/FollowUpAccessTest.php`

**Interfaces:**
- Consumes: `FollowUpPresenter`, `ConferenceService`, `PlanService`, `FollowUpService::actsAsAuh`
- Produces:
  - Teacher routes (`cid.teacher-eval.view-own`; always scoped to the signed-in user, so no id of another teacher is ever accepted): `POST /my-evaluations/{period}/conference/acknowledge` (`my-evaluations.conference.acknowledge`), `POST /my-evaluations/{period}/plan/agree` (`.plan.agree`), `POST /my-evaluations/{period}/plan/return` (`.plan.return`, body `note`), `PUT /my-evaluations/{period}/plan/actions/{action}/progress` (`.plan.progress`, body `status`, `note`)
  - AUH routes (`cid.teacher-eval.plan`; the service decides ownership through `actsAsAuh`): `GET /unit-evaluations/{period}/teachers/{teacher}/followup` (`unit-evaluations.followup`), `POST …/plan/actions` (`.plan.actions.store`), `PUT …/plan/actions/{action}` (`.plan.actions.update`), `DELETE …/plan/actions/{action}` (`.plan.actions.destroy`), `POST …/plan/{send|confirm|return|complete}` (`.plan.send` …), `PUT …/plan/actions/{action}/progress` (`.plan.progress`)
  - Inertia props: `my-evaluations.show` gains `followup` (`FollowUpPresenter::detail` for the signed-in teacher); `unit-evaluations.show` gains `followups` (map `teacher_id → {conference_status, plan_status}`); consolidated rows gain `teacher_id`.

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/FollowUpAccessTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FollowUpAccessTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private $period;
    private $ganzon;
    private $abando;
    private $auh;
    private $otherAuh;
    private $chief;
    private ImprovementPlan $plan;
    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        [$this->period, [$this->ganzon, $this->abando], $this->auh] = $this->releasedTeachers(['Mary Ann Ganzon', 'Darrell Abando']);
        foreach ([$this->ganzon, $this->abando] as $t) {
            $this->userRoleFor($t, 'Faculty', ['cid.teacher-eval.view-own']);
        }
        $this->otherAuh = $this->userWithRole('AUH', ['cid.teacher-eval.plan', 'cid.teacher-eval.view-unit']);
        $this->chief = $this->userWithRole('CID Chief', ['cid.teacher-eval.manage', 'cid.teacher-eval.view-unit']);
        $this->plan = ImprovementPlan::where('teacher_id', $this->ganzon->id)->first();
        $this->conference = Conference::where('teacher_id', $this->ganzon->id)->first();
    }

    /** Give an existing user a role + permissions (the fixture releasedTeachers creates plain teachers). */
    private function userRoleFor($user, string $role, array $permissions): void
    {
        $roleModel = \App\Models\Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $name) {
            $roleModel->permissions()->syncWithoutDetaching([\App\Models\Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $name])->id]);
        }
        $user->roles()->syncWithoutDetaching([$roleModel->id]);
    }

    private function mine(string $name, array $extra = []): string
    {
        return route("my-evaluations.$name", array_merge([$this->period], $extra));
    }

    private function unit(string $name, array $extra = [], $teacher = null): string
    {
        return route("unit-evaluations.$name", array_merge([$this->period, $teacher ?? $this->ganzon], $extra));
    }

    private function hold(string $notes = 'Confidential discussion'): void
    {
        $this->conference->update(['status' => 'held', 'held_at' => now(), 'notes' => $notes]);
    }

    public function test_a_teacher_sees_their_own_conference_notes_and_plan_on_the_evaluation_page(): void
    {
        $this->hold();
        $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers']);

        $this->actingAs($this->ganzon)->get($this->mine('show'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('followup.conference.status', 'held')
                ->where('followup.conference.notes', 'Confidential discussion')
                ->where('followup.plan.status', 'draft')
                ->has('followup.plan.actions', 1));
    }

    public function test_another_teacher_never_sees_those_notes(): void
    {
        $this->hold('Ganzon only');
        Conference::where('teacher_id', $this->abando->id)->update(['status' => 'held', 'notes' => 'Abando only']);

        $this->actingAs($this->abando)->get($this->mine('show'))
            ->assertInertia(fn ($p) => $p->where('followup.conference.notes', 'Abando only'));
    }

    public function test_teacher_acknowledges_agrees_returns_and_records_progress_through_the_endpoints(): void
    {
        $this->actingAs($this->ganzon);

        $this->postJson($this->mine('conference.acknowledge'), ['comment' => 'Thanks'])->assertStatus(422); // not held yet
        $this->hold();
        $this->postJson($this->mine('conference.acknowledge'), ['comment' => 'Thanks'])->assertOk();
        $this->assertNotNull($this->conference->fresh()->teacher_ack_at);

        $this->postJson($this->mine('plan.agree'))->assertStatus(422); // draft
        $this->plan->update(['status' => 'awaiting_teacher']);
        $this->postJson($this->mine('plan.return'), [])->assertStatus(422); // note required
        $this->postJson($this->mine('plan.return'), ['note' => 'Dates are too tight'])->assertOk();
        $this->assertSame('draft', $this->plan->fresh()->status);

        $this->plan->refresh()->update(['status' => 'awaiting_teacher']); // refresh: the endpoint changed the row behind this instance
        $this->postJson($this->mine('plan.agree'))->assertOk();
        $this->assertSame('awaiting_auh', $this->plan->fresh()->status);

        $action = $this->plan->actions()->create(['focus' => 'Mastery', 'action' => 'Read two papers']);
        $this->plan->update(['status' => 'approved']);
        $this->putJson($this->mine('plan.progress', [$action]), ['status' => 'in_progress', 'note' => 'Started'])->assertOk();
        $this->assertSame('in_progress', $action->fresh()->status);
    }

    public function test_teacher_endpoints_only_ever_touch_the_signed_in_teachers_rows(): void
    {
        $this->hold();
        $this->plan->update(['status' => 'awaiting_teacher']);

        // Abando posts to the same period URLs: only Abando's own (draft) plan is in scope.
        $this->actingAs($this->abando)->postJson($this->mine('plan.agree'))->assertStatus(422);
        $this->actingAs($this->abando)->postJson($this->mine('conference.acknowledge'))->assertStatus(422);
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);
        $this->assertNull($this->conference->fresh()->teacher_ack_at);

        $foreignAction = $this->plan->actions()->create(['focus' => 'x', 'action' => 'y']);
        $this->plan->update(['status' => 'approved']);
        ImprovementPlan::where('teacher_id', $this->abando->id)->update(['status' => 'approved']); // so the lookup, not the stage, is what fails
        $this->actingAs($this->abando)->putJson($this->mine('plan.progress', [$foreignAction]), ['status' => 'done'])->assertNotFound();
    }

    public function test_teacher_endpoints_need_the_view_own_permission(): void
    {
        $this->actingAs($this->userWithRole('Staff'))->postJson($this->mine('plan.agree'))->assertForbidden();
    }

    public function test_the_auh_reads_notes_and_authors_a_plan_end_to_end(): void
    {
        $this->hold();
        $this->actingAs($this->auh);

        $this->getJson($this->unit('followup'))->assertOk()
            ->assertJsonPath('conference.notes', 'Confidential discussion')
            ->assertJsonStructure(['plan' => ['actions'], 'suggestions']);

        $this->postJson($this->unit('plan.send'))->assertStatus(422); // no actions yet
        $created = $this->postJson($this->unit('plan.actions.store'), ['focus' => 'Presentation', 'action' => 'Use icebreakers', 'timeline' => '2 weeks', 'due_date' => '2026-11-15'])->assertOk();
        $actionId = $created->json('action.id');
        $this->putJson($this->unit('plan.actions.update', [$actionId]), ['focus' => 'Presentation', 'action' => 'Use two icebreakers per week'])->assertOk();
        $this->postJson($this->unit('plan.actions.store'), ['focus' => '', 'action' => 'x'])->assertStatus(422);
        $this->deleteJson($this->unit('plan.actions.destroy', [$actionId]))->assertOk();
        $this->postJson($this->unit('plan.actions.store'), ['focus' => 'Presentation', 'action' => 'Use icebreakers'])->assertOk();

        $this->postJson($this->unit('plan.send'))->assertOk();
        $this->assertSame('awaiting_teacher', $this->plan->fresh()->status);

        $this->plan->update(['status' => 'awaiting_auh']);
        $this->postJson($this->unit('plan.confirm'))->assertOk();
        $this->assertSame('awaiting_chief', $this->plan->fresh()->status);

        $this->postJson($this->unit('plan.return'), ['note' => 'Reword the first action'])->assertForbidden(); // awaiting_chief: only the chief may return
        $this->plan->update(['status' => 'approved']);
        $this->plan->actions()->update(['status' => 'done']);
        $this->postJson($this->unit('plan.complete'))->assertOk();
        $this->assertSame('completed', $this->plan->fresh()->status);
    }

    public function test_another_auh_and_a_plain_teacher_are_locked_out_of_a_unit_teachers_follow_up(): void
    {
        $this->hold();

        $this->actingAs($this->otherAuh)->getJson($this->unit('followup'))->assertForbidden(); // not their unit: no plan, no notes
        $this->actingAs($this->otherAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertForbidden();
        $this->actingAs($this->otherAuh)->postJson($this->unit('plan.send'))->assertForbidden();
        $this->actingAs($this->ganzon)->getJson($this->unit('followup'))->assertForbidden(); // no plan permission
        $this->actingAs($this->abando)->postJson($this->unit('plan.send'))->assertForbidden();
        $this->assertSame('draft', $this->plan->fresh()->status);
    }

    public function test_the_chief_acts_as_auh_only_when_the_teacher_has_none(): void
    {
        $chiefAuh = $this->userWithRole('CID Chief', ['cid.teacher-eval.plan']);
        $this->plan->update(['auh_id' => null]);

        $this->actingAs($chiefAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertOk();

        $this->plan->update(['auh_id' => $this->auh->id]);
        $this->actingAs($chiefAuh)->postJson($this->unit('plan.actions.store'), ['focus' => 'x', 'action' => 'y'])->assertForbidden();
    }

    public function test_unit_page_lists_follow_up_stages_and_rows_carry_teacher_ids(): void
    {
        $this->plan->update(['status' => 'awaiting_teacher']);

        $this->actingAs($this->auh)->get(route('unit-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where("followups.{$this->ganzon->id}.plan_status", 'awaiting_teacher')
                ->where("followups.{$this->ganzon->id}.conference_status", 'to_schedule')
                ->where('data.units.0.rows.1.teacher_id', $this->ganzon->id)); // rows are sorted by name: Abando, then Ganzon
    }
}
```

- [ ] **Step 2: Run to verify it fails** — test command on `FollowUpAccessTest.php`. Expected: FAIL.

- [ ] **Step 3: Teacher controller**

`app/Http/Controllers/CID/MyFollowUpController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every action is scoped to the signed-in teacher; no teacher id is ever taken from the request. */
class MyFollowUpController extends Controller
{
    public function __construct(private ConferenceService $conferences, private PlanService $plans) {}

    public function acknowledge(Request $request, Period $period): JsonResponse
    {
        $comment = $request->validate(['comment' => 'nullable|string|max:2000'])['comment'] ?? null;
        $conference = Conference::where('period_id', $period->id)->where('teacher_id', $request->user()->id)->firstOrFail();

        return $this->run('conference.acknowledge', $period, fn () => $this->conferences->acknowledge($conference, $request->user(), $comment));
    }

    public function agree(Request $request, Period $period): JsonResponse
    {
        $plan = $this->plan($request, $period);

        return $this->run('plan.agree', $period, fn () => $this->plans->agree($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];
        $plan = $this->plan($request, $period);

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    public function progress(Request $request, Period $period, int $action): JsonResponse
    {
        $d = $request->validate(['status' => 'nullable|string|max:20', 'note' => 'nullable|string|max:1000']);
        $plan = $this->plan($request, $period);

        return $this->run('plan.progress', $period, fn () => $this->plans->updateProgress($plan, $request->user(), $action, $d['status'] ?? null, $d['note'] ?? null));
    }

    private function plan(Request $request, Period $period): ImprovementPlan
    {
        return ImprovementPlan::where('period_id', $period->id)->where('teacher_id', $request->user()->id)->firstOrFail();
    }

    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true]);
    }
}
```

- [ ] **Step 4: AUH controller**

`app/Http/Controllers/CID/UnitFollowUpController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\FollowUpPresenter;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Route middleware only checks the plan permission; ownership (the plan's AUH) is enforced by PlanService. */
class UnitFollowUpController extends Controller
{
    public function __construct(private FollowUpPresenter $presenter, private PlanService $plans, private FollowUpService $followUp) {}

    public function show(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher); // 404 when the teacher has no follow-up in this period
        $viewer = $request->user();
        if (! $this->followUp->actsAsAuh($viewer, $plan->auh_id ? (int) $plan->auh_id : null) && ! $viewer->hasPermission('cid.teacher-eval.manage')) {
            return response()->json(['message' => 'This teacher is not in your unit.'], 403);
        }

        return response()->json($this->presenter->detail($period, $teacher, $request->user(), true));
    }

    public function storeAction(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);
        $data = $this->actionData($request);

        return $this->run('plan.action_add', $period, fn () => ['action' => $this->plans->addAction($plan, $request->user(), $data)->only('id')]);
    }

    public function updateAction(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $plan = $this->plan($period, $teacher);
        $data = $this->actionData($request);

        return $this->run('plan.action_update', $period, fn () => $this->plans->updateAction($plan, $request->user(), $action, $data));
    }

    public function destroyAction(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.action_remove', $period, fn () => $this->plans->removeAction($plan, $request->user(), $action));
    }

    public function send(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.send', $period, fn () => $this->plans->send($plan, $request->user()));
    }

    public function confirm(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.confirm', $period, fn () => $this->plans->confirm($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period, User $teacher): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    public function complete(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.complete', $period, fn () => $this->plans->complete($plan, $request->user()));
    }

    public function progress(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $d = $request->validate(['status' => 'nullable|string|max:20', 'note' => 'nullable|string|max:1000']);
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.progress', $period, fn () => $this->plans->updateProgress($plan, $request->user(), $action, $d['status'] ?? null, $d['note'] ?? null));
    }

    private function plan(Period $period, User $teacher): ImprovementPlan
    {
        return ImprovementPlan::where('period_id', $period->id)->where('teacher_id', $teacher->id)->firstOrFail();
    }

    private function actionData(Request $request): array
    {
        return $request->only(['focus', 'action', 'timeline', 'due_date', 'section_id']);
    }

    /** @param callable(): mixed $fn */
    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
```

- [ ] **Step 5: Routes and props**

In `routes/cid.php` add imports for both controllers. Inside the existing `my-evaluations` group (permission `view-own`):

```php
        Route::post('/{period}/conference/acknowledge',                  [MyFollowUpController::class, 'acknowledge'])->name('conference.acknowledge')->whereNumber('period');
        Route::post('/{period}/plan/agree',                              [MyFollowUpController::class, 'agree'])->name('plan.agree')->whereNumber('period');
        Route::post('/{period}/plan/return',                             [MyFollowUpController::class, 'returnPlan'])->name('plan.return')->whereNumber('period');
        Route::put('/{period}/plan/actions/{action}/progress',           [MyFollowUpController::class, 'progress'])->name('plan.progress')->whereNumber(['period', 'action']);
```

and a new group after the existing `unit-evaluations` group (permission `plan`):

```php
Route::middleware(['auth', 'permission:cid.teacher-eval.plan'])
    ->prefix('unit-evaluations/{period}/teachers/{teacher}')->name('unit-evaluations.')
    ->whereNumber(['period', 'teacher'])
    ->group(function () {
        Route::get('/followup',                            [UnitFollowUpController::class, 'show'])->name('followup');
        Route::post('/plan/actions',                       [UnitFollowUpController::class, 'storeAction'])->name('plan.actions.store');
        Route::put('/plan/actions/{action}',               [UnitFollowUpController::class, 'updateAction'])->name('plan.actions.update')->whereNumber('action');
        Route::delete('/plan/actions/{action}',            [UnitFollowUpController::class, 'destroyAction'])->name('plan.actions.destroy')->whereNumber('action');
        Route::put('/plan/actions/{action}/progress',      [UnitFollowUpController::class, 'progress'])->name('plan.progress')->whereNumber('action');
        Route::post('/plan/send',                          [UnitFollowUpController::class, 'send'])->name('plan.send');
        Route::post('/plan/confirm',                       [UnitFollowUpController::class, 'confirm'])->name('plan.confirm');
        Route::post('/plan/return',                        [UnitFollowUpController::class, 'returnPlan'])->name('plan.return');
        Route::post('/plan/complete',                      [UnitFollowUpController::class, 'complete'])->name('plan.complete');
    });
```

`ReportService::consolidatedData` — add `'teacher_id' => (int) $r->teacher_id,` to each row (next to `'result_id'`).

`MyTeacherEvaluationController::show` — inject `FollowUpPresenter` in the constructor and add to the Inertia props: `'followup' => $this->presenter->detail($period, $user, $user),`.

`UnitTeacherEvaluationController::show` — add prop `'followups'`:

```php
        $teacherIds = $rows->pluck('teacher_id')->unique()->all();
        $followups = [
            'conference' => \App\Models\TeacherEvaluation\Conference::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)->pluck('status', 'teacher_id'),
            'plan' => \App\Models\TeacherEvaluation\ImprovementPlan::where('period_id', $period->id)->whereIn('teacher_id', $teacherIds)->pluck('status', 'teacher_id'),
        ];
        // ...in the props array:
        'followups' => collect($teacherIds)->mapWithKeys(fn ($id) => [$id => [
            'conference_status' => $followups['conference'][$id] ?? null,
            'plan_status' => $followups['plan'][$id] ?? null,
        ]]),
```

- [ ] **Step 6: Run tests** — test command on `FollowUpAccessTest.php`, then on `TeacherViewsTest.php` and `ReportServiceTest.php` (the two edited Plan A controllers/service). Expected: PASS (9 access tests; Plan A tests unchanged).

- [ ] **Step 7: Commit**

```bash
git status --short
git add app/Http/Controllers/CID/MyFollowUpController.php app/Http/Controllers/CID/UnitFollowUpController.php \
  app/Http/Controllers/CID/MyTeacherEvaluationController.php app/Http/Controllers/CID/UnitTeacherEvaluationController.php \
  app/Services/TeacherEvaluation/ReportService.php routes/cid.php tests/Feature/TeacherEvaluation/FollowUpAccessTest.php
git commit -m "feat(teacher-eval): teacher and AUH follow-up endpoints with notes gating

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 8: UI — CID Follow-up and Filing tabs, teacher cards, AUH panel

**Files:**
- Create: `resources/js/Pages/CID/TeacherEvaluation/Partials/FollowUpTab.vue`, `resources/js/Pages/CID/TeacherEvaluation/Partials/FilingTab.vue`, `resources/js/Pages/CID/TeacherEvaluation/Partials/UnitFollowUpPanel.vue`
- Modify: `resources/js/Pages/CID/TeacherEvaluation/Show.vue`, `resources/js/Pages/CID/TeacherEvaluation/MyEvaluation.vue`, `resources/js/Pages/CID/TeacherEvaluation/UnitResults.vue`

**Interfaces:**
- Consumes: the Task 6/7 JSON endpoints and Inertia props (`followup` on `MyEvaluation`, `followups` on `UnitResults`, `teacher_id` on consolidated rows).
- Produces: UI only. No backend changes.

- [ ] **Step 1: CID Follow-up tab**

`resources/js/Pages/CID/TeacherEvaluation/Partials/FollowUpTab.vue`:

```vue
<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const rows = ref([])
const reminders = ref({ last_ran_at: null, stale: false })
const loading = ref(true)
const search = ref('')
const page = ref(1)

const open = ref(null) // board row being worked on
const detail = ref(null)
const busy = ref('')
const error = ref('')
const sched = ref({ scheduled_at: '', venue: '' })
const notes = ref('')
const heldAt = ref('')
const returnNote = ref('')

const CONF = { to_schedule: 'To schedule', scheduled: 'Scheduled', held: 'Held', cancelled: 'Cancelled' }
const PLAN = { draft: 'Draft', awaiting_teacher: 'Awaiting teacher', awaiting_auh: 'Awaiting AUH', awaiting_chief: 'Awaiting Chief', approved: 'Approved', completed: 'Completed' }
const CHIP = {
  to_schedule: 'bg-slate-100 text-slate-600', scheduled: 'bg-sky-50 text-sky-700', held: 'bg-emerald-50 text-emerald-700', cancelled: 'bg-slate-100 text-slate-400',
  draft: 'bg-slate-100 text-slate-600', awaiting_teacher: 'bg-amber-50 text-amber-700', awaiting_auh: 'bg-amber-50 text-amber-700',
  awaiting_chief: 'bg-amber-50 text-amber-700', approved: 'bg-emerald-50 text-emerald-700', completed: 'bg-emerald-50 text-emerald-700',
}
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

async function load() {
  loading.value = true
  const { data } = await axios.get(route('cid.teacher-evaluations.followup', props.period.id))
  rows.value = data.rows
  reminders.value = data.reminders
  loading.value = false
}
onMounted(load)

const filtered = computed(() => rows.value.filter((r) => !search.value || `${r.teacher} ${r.unit ?? ''}`.toLowerCase().includes(search.value.toLowerCase())))
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch(search, () => { page.value = 1 })

async function openRow(r) {
  open.value = r
  detail.value = null
  error.value = ''
  const { data } = await axios.get(route('cid.teacher-evaluations.followup.detail', [props.period.id, r.teacher_id]))
  detail.value = data
}

async function act(label, fn) {
  busy.value = label
  error.value = ''
  try {
    await fn()
    await load()
    if (open.value) await openRow(rows.value.find((r) => r.teacher_id === open.value.teacher_id) ?? open.value)
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Something went wrong.'
  } finally {
    busy.value = ''
  }
}

const conf = (name) => route(`cid.teacher-evaluations.conferences.${name}`, [props.period.id, detail.value.conference.id])
const schedule = () => act('schedule', () => axios.post(conf('schedule'), sched.value))
const record = () => act('record', () => axios.post(conf('record'), { notes: notes.value, held_at: heldAt.value || null }))
const cancel = () => act('cancel', () => axios.post(conf('cancel')))
const plan = (name) => route(`cid.teacher-evaluations.plans.${name}`, [props.period.id, detail.value.plan.id])
const approve = () => act('approve', () => axios.post(plan('approve')))
const returnPlan = () => act('return', () => axios.post(plan('return'), { note: returnNote.value }))
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <input v-model="search" placeholder="Search teacher or unit…" class="w-64 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p class="rounded-full px-3 py-1 text-xs" :class="reminders.stale ? 'bg-amber-50 text-amber-800' : 'bg-slate-100 text-slate-600'">
        Reminders last ran: {{ reminders.last_ran_at ? when(reminders.last_ran_at) : 'never' }}<span v-if="reminders.stale"> — check the scheduler</span>
      </p>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
      <table v-else class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3 text-right">GWA</th><th class="px-4 py-3">Conference</th><th class="px-4 py-3">Plan</th><th class="px-4 py-3">Monitoring</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in displayed" :key="r.teacher_id" class="cursor-pointer hover:bg-slate-50" @click="openRow(r)">
            <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ r.teacher }}</div><div class="text-xs text-slate-400">{{ r.unit }}</div></td>
            <td class="px-4 py-3 text-right font-semibold text-slate-900">{{ fmt(r.gwa) }}</td>
            <td class="px-4 py-3"><span v-if="r.conference" class="rounded-full px-2 py-0.5 text-xs font-medium" :class="CHIP[r.conference.status]">{{ CONF[r.conference.status] }}</span><span v-if="r.conference?.status === 'scheduled'" class="ml-2 text-xs text-slate-500">{{ when(r.conference.scheduled_at) }}</span></td>
            <td class="px-4 py-3"><span v-if="r.plan" class="rounded-full px-2 py-0.5 text-xs font-medium" :class="CHIP[r.plan.status]">{{ PLAN[r.plan.status] }}</span></td>
            <td class="px-4 py-3 text-xs text-slate-600"><template v-if="r.plan?.actions_total">{{ r.plan.actions_done }} / {{ r.plan.actions_total }} done<span v-if="r.plan.actions_overdue" class="ml-1 rounded-full bg-rose-50 px-2 py-0.5 text-rose-700">{{ r.plan.actions_overdue }} overdue</span></template><template v-else>—</template></td>
          </tr>
        </tbody>
      </table>
      <p v-if="!loading && !filtered.length" class="p-6 text-center text-sm text-slate-500">No teachers to follow up yet. Release results first.</p>
    </div>

    <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
      <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
      <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
      <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
    </div>

    <div v-if="open" class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" @click.self="open = null">
      <aside class="flex h-full w-full max-w-xl flex-col overflow-y-auto bg-white shadow-2xl">
        <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
          <div><h2 class="text-lg font-semibold text-slate-900">{{ open.teacher }}</h2><p class="text-sm text-slate-500">GWA {{ fmt(open.gwa) }} · {{ open.unit }}</p></div>
          <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="open = null"><XMarkIcon class="h-5 w-5" /></button>
        </header>
        <div v-if="!detail" class="p-6 text-sm text-slate-500">Loading…</div>
        <div v-else class="space-y-8 p-5">
          <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

          <section class="space-y-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Conference <span class="ml-1 rounded-full px-2 py-0.5 normal-case tracking-normal" :class="CHIP[detail.conference.status]">{{ CONF[detail.conference.status] }}</span></h3>
            <template v-if="['to_schedule', 'scheduled', 'cancelled'].includes(detail.conference.status)">
              <p v-if="detail.conference.status === 'scheduled'" class="text-sm text-slate-600">{{ when(detail.conference.scheduled_at) }} · {{ detail.conference.venue || 'No venue' }}</p>
              <div class="grid grid-cols-2 gap-3">
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Date and time<input v-model="sched.scheduled_at" type="datetime-local" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Venue<input v-model="sched.venue" maxlength="160" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
              </div>
              <div class="flex gap-2">
                <button :disabled="!sched.scheduled_at || !!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="schedule">{{ detail.conference.status === 'scheduled' ? 'Reschedule' : 'Schedule' }}</button>
                <button v-if="detail.conference.status === 'scheduled'" :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="cancel">Cancel conference</button>
              </div>
              <template v-if="detail.conference.status === 'scheduled'">
                <label class="block text-sm font-medium text-slate-700">Record the conference (notes are confidential)
                  <textarea v-model="notes" rows="4" maxlength="5000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                </label>
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Held on (optional)<input v-model="heldAt" type="datetime-local" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800" /></label>
                <button :disabled="!!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="record">Mark as held</button>
              </template>
            </template>
            <template v-else>
              <p class="text-sm text-slate-600">Held {{ when(detail.conference.held_at) }} · Teacher {{ detail.conference.acknowledged ? 'acknowledged' : 'has not acknowledged yet' }}</p>
              <div v-if="detail.conference.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notes (confidential)</span>{{ detail.conference.notes }}</div>
              <p v-if="detail.conference.teacher_comment" class="rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Teacher's comment</span>{{ detail.conference.teacher_comment }}</p>
            </template>
          </section>

          <section class="space-y-3">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Improvement plan <span class="ml-1 rounded-full px-2 py-0.5 normal-case tracking-normal" :class="CHIP[detail.plan.status]">{{ PLAN[detail.plan.status] }}</span></h3>
            <p v-if="detail.plan.return_note" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ detail.plan.return_note }}</p>
            <ul class="space-y-2">
              <li v-for="a in detail.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
                <div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
                <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
                <div v-if="a.progress_note" class="mt-1 text-xs text-slate-500">Progress: {{ a.progress_note }}</div>
              </li>
              <li v-if="!detail.plan.actions.length" class="text-sm text-slate-400">The Academic Unit Head has not drafted the plan yet.</li>
            </ul>
            <div v-if="detail.plan.status === 'awaiting_chief'" class="space-y-2">
              <textarea v-model="returnNote" rows="2" placeholder="If returning, say what needs to change…" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <div class="flex gap-2">
                <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="approve">Approve plan</button>
                <button :disabled="!returnNote || !!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="returnPlan">Return to draft</button>
              </div>
            </div>
          </section>
        </div>
      </aside>
    </div>
  </div>
</template>
```

- [ ] **Step 2: Filing tab**

`resources/js/Pages/CID/TeacherEvaluation/Partials/FilingTab.vue`:

```vue
<script setup>
import { ref, onMounted } from 'vue'
import axios from 'axios'

const props = defineProps({ period: Object })
const MAX = 10 * 1024 * 1024

const checklist = ref(null)
const filing = ref(null)
const busy = ref(false)
const error = ref('')
const confirmForce = ref(false)

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

async function load() {
  const { data } = await axios.get(route('cid.teacher-evaluations.filing', props.period.id))
  checklist.value = data.checklist
  filing.value = data.filing
}
onMounted(load)

async function file(force = false) {
  busy.value = true
  error.value = ''
  try {
    await axios.post(route('cid.teacher-evaluations.filing.file', props.period.id), { force })
    confirmForce.value = false
    await load()
  } catch (e) {
    if (e.response?.data?.incomplete !== undefined && !force) confirmForce.value = true
    else error.value = e.response?.data?.message ?? 'Filing failed.'
  } finally {
    busy.value = false
  }
}

function pickScan(e) {
  const f = e.target.files?.[0]
  if (!f) return
  if (f.size > MAX) { error.value = 'The file is larger than 10 MB.'; return }
  const reader = new FileReader()
  reader.onload = async () => {
    busy.value = true
    error.value = ''
    try { await axios.post(route('cid.teacher-evaluations.filing.scan', props.period.id), { file: reader.result }); await load() }
    catch (err) { error.value = err.response?.data?.message ?? 'Upload failed.' }
    finally { busy.value = false; e.target.value = '' }
  }
  reader.readAsDataURL(f)
}
</script>

<template>
  <div v-if="checklist" class="space-y-5">
    <div class="rounded-xl border border-slate-200 bg-white p-5">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Checklist — {{ checklist.teachers }} teachers</h3>
      <ul class="mt-3 space-y-1.5 text-sm">
        <li :class="checklist.unreleased ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.unreleased ? `${checklist.unreleased} result(s) not released yet` : 'All results released' }}</li>
        <li :class="checklist.conference_missing.length ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.conference_missing.length ? `${checklist.conference_missing.length} without a held conference: ${checklist.conference_missing.join(', ')}` : 'Every conference held' }}</li>
        <li :class="checklist.plan_missing.length ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.plan_missing.length ? `${checklist.plan_missing.length} without an approved plan: ${checklist.plan_missing.join(', ')}` : 'Every plan approved' }}</li>
      </ul>
      <div class="mt-4 flex flex-wrap items-center gap-3">
        <button :disabled="busy || period.status !== 'finalized'" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="file(false)">{{ filing ? 'File again (new version)' : 'File under R-13-CID-206' }}</button>
        <span v-if="period.status !== 'finalized'" class="text-xs text-slate-500">Finalize the results first.</span>
      </div>
      <p v-if="error" class="mt-3 rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>
    </div>

    <div v-if="filing" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Filed — {{ filing.file_code }} v{{ filing.version }}</h3>
      <p class="text-sm text-slate-600">{{ fmt(filing.filed_at) }}<span v-if="filing.incomplete_count"> · filed with {{ filing.incomplete_count }} incomplete teacher(s)</span></p>
      <p class="text-sm" :class="filing.hr_recipient_count ? 'text-slate-600' : 'text-amber-700'">{{ filing.hr_recipient_count ? `HR notified (${filing.hr_recipient_count} account${filing.hr_recipient_count === 1 ? '' : 's'}) on ${fmt(filing.hr_notified_at)}` : 'No active HR account was found — nobody was notified.' }}</p>
      <div class="flex flex-wrap items-center gap-3">
        <a :href="route('cid.teacher-evaluations.filing.packet', period.id)" target="_blank" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">Open packet PDF</a>
        <a v-if="filing.has_scan" :href="route('cid.teacher-evaluations.filing.scan.download', period.id)" target="_blank" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">Open signed copy</a>
        <label class="cursor-pointer rounded-lg border border-dashed border-slate-300 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50">{{ filing.has_scan ? 'Replace signed copy' : 'Attach signed copy' }} (PDF/JPEG/PNG, ≤ 10 MB)
          <input type="file" accept="application/pdf,image/jpeg,image/png" class="hidden" @change="pickScan" />
        </label>
      </div>
    </div>

    <div v-if="confirmForce" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="confirmForce = false">
      <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
        <h2 class="text-lg font-semibold text-slate-900">File with incomplete follow-up?</h2>
        <p class="text-sm text-slate-600">Some teachers have no held conference or approved plan, or some results are unreleased. The packet will show what exists, and the filing records how many were incomplete. You can file again later.</p>
        <div class="flex justify-end gap-2">
          <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="confirmForce = false">Not yet</button>
          <button :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="file(true)">File anyway</button>
        </div>
      </div>
    </div>
  </div>
  <p v-else class="text-sm text-slate-500">Loading…</p>
</template>
```

- [ ] **Step 3: Wire the tabs into `Show.vue`**

Add `import FollowUpTab from './Partials/FollowUpTab.vue'` and `import FilingTab from './Partials/FilingTab.vue'`; extend `TABS` with `{ key: 'followup', label: 'Follow-up' }` and `{ key: 'filing', label: 'Filing' }` (keep Results before them); render after the Results tab line:

```vue
      <FollowUpTab v-else-if="tab === 'followup'" :period="period" :key="period.status" />
      <FilingTab v-else-if="tab === 'filing'" :period="period" :key="period.status" />
```

Both tabs call endpoints that work only on a finalized period; when `period.status !== 'finalized'` show an amber note instead (same pattern as the Results tab):
`<p v-if="period.status !== 'finalized'" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">Follow-up starts once results are finalized and released.</p>` wrapped around the two tab components with `v-else-if` chains adjusted accordingly.

- [ ] **Step 4: Teacher cards in `MyEvaluation.vue`**

Add `followup: Object` to `defineProps`, import `ref` from `vue`, `router` from `@inertiajs/vue3` and `axios`, and append (after the sheets `<article>` loop, inside the page container) the two cards. Script additions:

```js
const busy = ref('')
const error = ref('')
const comment = ref('')
const returnNote = ref('')
const showReturn = ref(false)
const PLAN = { draft: 'Being drafted by your Academic Unit Head', awaiting_teacher: 'Waiting for your agreement', awaiting_auh: 'Waiting for the Academic Unit Head', awaiting_chief: 'Waiting for the CID Chief', approved: 'Approved — in progress', completed: 'Completed' }
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); router.reload({ preserveScroll: true }) }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}
const ack = () => call('ack', () => axios.post(route('my-evaluations.conference.acknowledge', props.period.id), { comment: comment.value }))
const agree = () => call('agree', () => axios.post(route('my-evaluations.plan.agree', props.period.id)))
const sendBack = () => call('return', async () => { await axios.post(route('my-evaluations.plan.return', props.period.id), { note: returnNote.value }); showReturn.value = false })
const progress = (a, status) => call('progress', () => axios.put(route('my-evaluations.plan.progress', [props.period.id, a.id]), { status }))
```

Template (conference card, then plan card):

```vue
      <section v-if="followup?.conference" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold text-slate-900">Post-evaluation conference</h2>
        <p v-if="followup.conference.status === 'to_schedule'" class="text-sm text-slate-500">The CID will schedule a conference with you and your Academic Unit Head.</p>
        <p v-else-if="followup.conference.status === 'scheduled'" class="text-sm text-slate-700">Scheduled for <strong>{{ when(followup.conference.scheduled_at) }}</strong><span v-if="followup.conference.venue"> at {{ followup.conference.venue }}</span>.</p>
        <p v-else-if="followup.conference.status === 'cancelled'" class="text-sm text-slate-500">The conference was cancelled and will be rescheduled.</p>
        <template v-else>
          <p class="text-sm text-slate-700">Held {{ when(followup.conference.held_at) }}.</p>
          <div v-if="followup.conference.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Conference notes (visible only to you, your Academic Unit Head and the CID)</span>{{ followup.conference.notes }}</div>
          <div v-if="!followup.conference.acknowledged" class="space-y-2">
            <textarea v-model="comment" rows="2" maxlength="2000" placeholder="Optional comment…" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="ack">I acknowledge this conference</button>
          </div>
          <p v-else class="text-sm text-emerald-700">You acknowledged this conference.</p>
        </template>
      </section>

      <section v-if="followup?.plan" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold text-slate-900">Improvement plan</h2>
        <p class="text-sm text-slate-600">{{ PLAN[followup.plan.status] }}</p>
        <p v-if="followup.plan.return_note && followup.plan.status === 'draft'" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ followup.plan.return_note }}</p>
        <ul v-if="followup.plan.status !== 'draft'" class="space-y-2">
          <li v-for="a in followup.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
            <div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
            <div v-if="followup.plan.status === 'approved'" class="mt-2 flex gap-2">
              <button v-for="s in ['in_progress', 'done']" :key="s" :disabled="!!busy || a.status === s" class="rounded-lg border border-slate-200 bg-white px-3 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="progress(a, s)">{{ s === 'done' ? 'Mark done' : 'Mark in progress' }}</button>
            </div>
          </li>
        </ul>
        <div v-if="followup.plan.status === 'awaiting_teacher'" class="space-y-2">
          <div class="flex gap-2">
            <button :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="agree">I agree to this plan</button>
            <button :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50" @click="showReturn = !showReturn">Ask for changes</button>
          </div>
          <div v-if="showReturn" class="space-y-2">
            <textarea v-model="returnNote" rows="2" placeholder="What should change?" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            <button :disabled="!returnNote || !!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="sendBack">Send back to the Academic Unit Head</button>
          </div>
        </div>
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>
      </section>
```

- [ ] **Step 5: AUH panel and `UnitResults.vue`**

`resources/js/Pages/CID/TeacherEvaluation/Partials/UnitFollowUpPanel.vue`:

```vue
<script setup>
import { ref, onMounted } from 'vue'
import axios from 'axios'
import { XMarkIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periodId: Number, teacherId: Number, name: String })
const emit = defineEmits(['close', 'changed'])

const data = ref(null)
const error = ref('')
const busy = ref('')
const draft = ref({ focus: '', action: '', timeline: '', due_date: '' })
const returnNote = ref('')
const PLAN = { draft: 'Draft', awaiting_teacher: 'Awaiting teacher', awaiting_auh: 'Awaiting your confirmation', awaiting_chief: 'Awaiting CID Chief', approved: 'Approved', completed: 'Completed' }
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

const u = (name, extra = []) => route(`unit-evaluations.${name}`, [props.periodId, props.teacherId, ...extra])

async function load() {
  const res = await axios.get(u('followup'))
  data.value = res.data
}
onMounted(load)

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); await load(); emit('changed') }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}

const addAction = () => call('add', async () => { await axios.post(u('plan.actions.store'), draft.value); draft.value = { focus: '', action: '', timeline: '', due_date: '' } })
const suggest = (s) => { draft.value.focus = s.title }
const remove = (a) => call('remove', () => axios.delete(u('plan.actions.destroy', [a.id])))
const send = () => call('send', () => axios.post(u('plan.send')))
const confirm = () => call('confirm', () => axios.post(u('plan.confirm')))
const returnPlan = () => call('return', async () => { await axios.post(u('plan.return'), { note: returnNote.value }); returnNote.value = '' })
const complete = () => call('complete', () => axios.post(u('plan.complete')))
const progress = (a, status) => call('progress', () => axios.put(u('plan.progress', [a.id]), { status }))
</script>

<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" @click.self="emit('close')">
    <aside class="flex h-full w-full max-w-xl flex-col overflow-y-auto bg-white shadow-2xl">
      <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold text-slate-900">{{ name }} — follow-up</h2>
        <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
      </header>
      <div v-if="!data" class="p-6 text-sm text-slate-500">Loading…</div>
      <div v-else class="space-y-8 p-5">
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

        <section class="space-y-2">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Conference</h3>
          <p class="text-sm text-slate-700">{{ data.conference?.status === 'scheduled' ? `Scheduled ${when(data.conference.scheduled_at)}${data.conference.venue ? ' at ' + data.conference.venue : ''}` : (data.conference?.status ?? '—').replace('_', ' ') }}</p>
          <div v-if="data.conference?.notes" class="whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notes (confidential)</span>{{ data.conference.notes }}</div>
          <p v-if="data.conference?.teacher_comment" class="rounded-lg border border-slate-200 p-3 text-sm text-slate-700"><span class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Teacher's comment</span>{{ data.conference.teacher_comment }}</p>
        </section>

        <section class="space-y-3">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Improvement plan <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 normal-case tracking-normal text-slate-600">{{ PLAN[data.plan.status] }}</span></h3>
          <p v-if="data.plan.return_note && data.plan.status === 'draft'" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Returned: {{ data.plan.return_note }}</p>

          <ul class="space-y-2">
            <li v-for="a in data.plan.actions" :key="a.id" class="rounded-lg border border-slate-200 p-3 text-sm">
              <div class="flex items-start justify-between gap-2">
                <div><div class="font-medium text-slate-800">{{ a.focus }}</div><div class="text-slate-600">{{ a.action }}</div>
                  <div class="mt-1 text-xs text-slate-500">{{ a.timeline }}<span v-if="a.due_date"> · due {{ a.due_date }}</span> · {{ a.status.replace('_', ' ') }}</div>
                  <div v-if="a.progress_note" class="mt-1 text-xs text-slate-500">Progress: {{ a.progress_note }}</div></div>
                <button v-if="data.plan.status === 'draft'" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-rose-600" @click="remove(a)"><TrashIcon class="h-4 w-4" /></button>
              </div>
              <div v-if="data.plan.status === 'approved'" class="mt-2 flex gap-2">
                <button v-for="s in ['in_progress', 'done', 'dropped']" :key="s" :disabled="!!busy || a.status === s" class="rounded-lg border border-slate-200 bg-white px-3 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="progress(a, s)">{{ s.replace('_', ' ') }}</button>
              </div>
            </li>
            <li v-if="!data.plan.actions.length" class="text-sm text-slate-400">No actions yet.</li>
          </ul>

          <form v-if="data.plan.status === 'draft'" class="space-y-2 rounded-lg bg-slate-50 p-3" @submit.prevent="addAction">
            <div v-if="data.suggestions.length" class="flex flex-wrap items-center gap-2 text-xs text-slate-500">Lowest-rated: <button v-for="s in data.suggestions" :key="s.section_id" type="button" class="rounded-full bg-white px-2 py-0.5 text-slate-700 ring-1 ring-slate-200 hover:bg-slate-100" @click="suggest(s)">{{ s.title }} ({{ s.mean }})</button></div>
            <input v-model="draft.focus" required maxlength="200" placeholder="Focus area" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" />
            <textarea v-model="draft.action" required rows="2" placeholder="Action to take" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" />
            <div class="grid grid-cols-2 gap-2"><input v-model="draft.timeline" maxlength="160" placeholder="Timeline (e.g. 2 weeks)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" /><input v-model="draft.due_date" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" /></div>
            <button type="submit" :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-100 disabled:opacity-50">Add action</button>
          </form>

          <div class="flex flex-wrap gap-2">
            <button v-if="data.plan.status === 'draft'" :disabled="!!busy || !data.plan.actions.length" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="send">Send to teacher</button>
            <button v-if="data.plan.status === 'awaiting_auh'" :disabled="!!busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="confirm">Confirm and forward to the CID Chief</button>
            <button v-if="data.plan.status === 'approved'" :disabled="!!busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-50" @click="complete">Complete plan</button>
          </div>
          <div v-if="data.plan.status === 'awaiting_auh'" class="space-y-2">
            <textarea v-model="returnNote" rows="2" placeholder="Or return it to draft with a note…" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" />
            <button :disabled="!returnNote || !!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="returnPlan">Return to draft</button>
          </div>
        </section>
      </div>
    </aside>
  </div>
</template>
```

In `UnitResults.vue`: add `followups: Object` to `defineProps`; `import UnitFollowUpPanel from './Partials/UnitFollowUpPanel.vue'` and `import { ref } from 'vue'`; add `const panel = ref(null)`; add a "Follow-up" column header and a cell per row:

```vue
<td class="px-4 py-2.5 text-xs text-slate-600">
  <span v-if="followups?.[r.teacher_id]" class="mr-2">{{ (followups[r.teacher_id].conference_status ?? '—').replace('_', ' ') }} · plan {{ (followups[r.teacher_id].plan_status ?? '—').replace('_', ' ') }}</span>
  <button class="font-medium text-indigo-600 hover:underline" @click="panel = { id: r.teacher_id, name: r.teacher }">Open</button>
</td>
```

and, at the end of the root `<div>`, `<UnitFollowUpPanel v-if="panel" :period-id="selected.id" :teacher-id="panel.id" :name="panel.name" @close="panel = null" />`.

- [ ] **Step 6: Build and commit**

Run the `/build` skill (Vite). Expected: success. Then:

```bash
git status --short
git add resources/js/Pages/CID/TeacherEvaluation/Partials/FollowUpTab.vue resources/js/Pages/CID/TeacherEvaluation/Partials/FilingTab.vue \
  resources/js/Pages/CID/TeacherEvaluation/Partials/UnitFollowUpPanel.vue resources/js/Pages/CID/TeacherEvaluation/Show.vue \
  resources/js/Pages/CID/TeacherEvaluation/MyEvaluation.vue resources/js/Pages/CID/TeacherEvaluation/UnitResults.vue
git commit -m "feat(teacher-eval): follow-up UI — CID board and filing, teacher cards, AUH plan panel

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 9: Whole-module verification and hand-off notes

**Files:** none new (fixes only if verification finds problems).

- [ ] **Step 1: Run the whole module together**

Run the test command with `tests/Feature/TeacherEvaluation tests/Unit/TeacherEvaluation`. Expected: all PASS (Plan A's 111 plus Plan B's follow-up tests). Any failure is fixed at its cause (use systematic debugging), not by loosening a test.

- [ ] **Step 2: Neighbour regressions and static checks**

Run `tests/Feature/StudentPortal` (unchanged routes must still pass) and `tests/Feature/ClassRecord` (the 16 known pre-existing WAT/ILA failures must be exactly the same set; list any new one). Run the `/lint` skill and `/build`. Expected: clean.

- [ ] **Step 3: Scheduler and request-size checks**

On dev: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan schedule:list | grep teacher-eval && php artisan teacher-eval:send-reminders"` shows the 06:30 entry and a successful run. Confirm nginx `client_max_body_size` (dev `nginx/default.conf`, and the production nginx config in the repo) and PHP `post_max_size` are ≥ 16 MB so the 10 MB signed-scan upload works; raise them in the config files if not.

- [ ] **Step 4: End-to-end walk-through with the owner (dev, real browser)**

Dev student login is Google-only; no session forging. With the log mailer (`MAIL_MAILER=log`), using the existing released test period:
1. CID: **Follow-up** tab → each teacher shows *To schedule / Draft*; schedule a conference; the teacher and AUH get a bell notification.
2. Record the conference with notes; the teacher opens **My Evaluations** and sees the notes and the acknowledge button; another teacher cannot see them.
3. AUH: **Unit Results → Open**: add actions (try the "lowest-rated" suggestions), send; teacher agrees; AUH confirms; CID Chief approves; teacher/AUH get the approval notice (+ email in the log).
4. Teacher/AUH record progress; set a due date in the past and run `php artisan teacher-eval:send-reminders` → in-app overdue notice once; the Follow-up tab shows the "Reminders last ran" line.
5. **Filing** tab: checklist, file (anyway if needed), open the packet PDF (check the letterhead, landscape layout, no conference notes), attach a signed PNG/PDF, and as an HR account confirm the notice and packet download.
6. Check the browser console for errors; screenshot the board, the AUH panel and the teacher cards at desktop and mobile widths.

- [ ] **Step 5: Hand-off notes (do not deploy)**

Report to the owner, per the project rules (deploy only when told): migrations are additive and run in the pre-deploy task; run `TeacherEvaluationPermissionSeeder` once after deploy (adds `cid.teacher-eval.plan` for AUH and `cid.teacher-eval.view-filing` for HR/CID); the cron/scheduler must be running for reminders (watch the board's "Reminders last ran" line); the queue worker must run for emails; an active account with the `HR` role must exist or the filing reports "nobody was notified"; a version bump re-emails all employees. List any open question the owner still has to answer.

- [ ] **Step 6: Update the project memory** (`project_teacher_evaluation_module.md`): add the Plan B scope, the confidentiality rules (notes, HR packet), the reminder heartbeat, the new permissions, and any gotchas hit. Do not commit memory files into the repo.

---

## Self-Review (spec coverage)

| Spec requirement | Task |
|---|---|
| Conference + plan rows for every released teacher, one per teacher per period, idempotent | 1, 2 |
| Schedule / hold / cancel / reschedule a conference; teacher acknowledges; emails + in-app | 2, 6, 7, 8 |
| Notes visible only to the teacher, their AUH and the CID; never in the HR packet; views audited | 2, 5, 6, 7 |
| Plan authored by the AUH from lowest-rated sections; three sign-offs in order; return with note; AUH-is-teacher and Chief-is-teacher rules | 3, 7, 8 |
| Plan approved → in-app + email to teacher and AUH | 3 |
| Progress updates by teacher/AUH/CID; plan completion | 4, 7, 8 |
| Nightly in-app reminders (3-day heads-up, overdue next day then weekly, conference day-before, 7-day stalled nudge), idempotent, heartbeat, stale warning | 4, 6, 8 |
| Filing under R-13-CID-206: checklist, "file anyway", packet PDF (consolidated + conference records + plans, no notes), HR notice in-app + email, re-file versions, signed scan via base64 JSON | 5, 6, 8 |
| HR (role `HR`) can read the packet; cannot file | 1, 5, 6 |
| New permissions `cid.teacher-eval.plan`, `cid.teacher-eval.view-filing`; Chief-only approval enforced in the service | 1, 3, 6, 7 |
| CID board (stage chips, GWA low-first, overdue counts, reminder heartbeat); AUH panel; teacher cards | 6, 7, 8 |
| Out of scope: IPCR/PMS feed, AtlasGo, score thresholds, retention policy | — |

Deviation from the spec text: the spec estimates ~7 tasks; the work splits into 9 (endpoints, reminders and filing each carry their own authorization matrix and are easier to verify separately). Behavior is unchanged.
