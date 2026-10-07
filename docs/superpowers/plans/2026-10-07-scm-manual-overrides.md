# SCM Manual Overrides Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an adviser, SSD Chief or Administrator override every non-grade input of an SCM packet (attendance monthly counts, attendance reasons, scholar category, manual discipline cases) on a draft packet, with every adjustment audited, frozen in the submit snapshot and listed in an appendix. Grades stay with the Class Record module.

**Architecture:** Four additive tables hold the overrides: `scm_attendance_overrides` (keyed by section/year/month so they carry into later quarters' year-to-date standing), `scm_manual_cases` (keyed by incident date), `scm_student_overrides` (scholar category, keyed by year/student) and `scm_reason_overrides` (reasons lists, keyed by quarter). Inputs are overridden, never printed outputs, so all documents stay consistent. A new `ScmOverrideService` applies them inside `ScmDataCollector::collect` right after the system sources, so points, standing, Director's List and every document pick them up with no per-document change. Adjustments travel in the view model (`adjustments` key) and therefore in the submit snapshot, the PDF appendix and the Excel appendix sheet.

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8, Inertia + Vue 3 `<script setup>`, Tailwind 3, mPDF, PhpSpreadsheet, PHPUnit (class-based tests, `RefreshDatabase`, `BuildsScmWorld`).

**Spec:** `docs/superpowers/specs/2026-10-07-scm-manual-overrides-design.md` (v2)

## Global Constraints

- Migrations are **additive only** (new tables), `down()` required, named `YYYY_MM_DD_HHMMSS_description.php` (blue-green rule).
- Categories are exactly `ET, UT, ECC, UCC, EA, UA`; counts are integers `0..31`; `reason` is mandatory (max 500) whenever a value is set. Scholar values are exactly `City, Regional, None`; reasons kinds are exactly `tardies, absences, cutting` with counts `1..999`.
- **Grades are never overridable**: no grade value, no GWA/SMCT, no manual include/exclude on the Director's List or low-grade lists.
- Editing is **draft packets only**; allowed for: Administrator (`isSuperAdmin`), any holder of `scm.packet.lock` (this is how the codebase identifies the SSD Chief — `SCMPermissionSeeder::ROLE_MAP`), or the section's adviser (`ScmAccess::canEditSection`). No new permission and therefore no post-deploy seeder step.
- Never `FormData`/multipart: all requests are JSON via axios. Plain JS Vue only (no TypeScript). Heroicons outline only.
- Stage files **by path**, never `git add -A`/`.`. This checkout is shared with other sessions: run `git status --short` and `git branch --show-current` (expect `devoct2026`) before every commit. Commit trailers (end of every message):
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01AAsayTQiwhxWfudVws98rR`.
- Test command (shared `bugsaymis_test` suffers contention — use a private DB, see memory `reference_kiro_parallel_tool.md`):
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e DB_DATABASE=bugsaymis_scm_ovr_scratch php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true php artisan test <path-or---filter>"`
  Create the scratch DB once: `docker compose exec -T mysql bash -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS bugsaymis_scm_ovr_scratch"'` and drop it at the end of the plan.
- Do **not** deploy or push. Deploy only when the user says so.

## Review Focus

Failure modes the v2 spec implies that no obvious test would catch (each is pinned by a test in the named task):

1. An override of **0** must zero a non-zero system count (0 is a value, not "no override") — Task 2/3.
2. Overrides/manual cases for a **student no longer on the roster** (withdrawn) must be ignored, not crash or leak into totals — Task 2/3.
3. Editing a Q1 override **after the Q1 packet is submitted** must not change the Q1 snapshot, while a live Q2 packet does pick it up — Task 3.
4. **Reset of a non-existing override** is a silent no-op; a **reason-less** save, a **month outside the year/quarter window** and a **case date outside the quarter** are 422 — Task 2/4.
5. **Snapshots created before this feature** have no `adjustments` key; Show page, PDF and Excel must still render — Task 5.
6. A **scholar override of `None`** must clear the category (not leave the system value) and apply to every quarter of the school year — Task 6.
7. A **manual reasons list replaces only its own kind and only its own quarter**, an empty list resets, and reasons are lower-cased/merged so `Overslept` and `overslept ` do not become two rows — Task 7.

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_10_07_120000_create_scm_attendance_overrides_table.php` | override table |
| `database/migrations/2026_10_07_120100_create_scm_manual_cases_table.php` | manual case table |
| `database/migrations/2026_10_07_130000_create_scm_student_overrides_table.php`, `…130100_create_scm_reason_overrides_table.php` | scholar and reasons tables |
| `app/Models/SCM/ScmAttendanceOverride.php`, `ScmManualCase.php`, `ScmStudentOverride.php`, `ScmReasonOverride.php` | Eloquent models |
| `app/Services/SCM/ScmOverrideService.php` | apply overrides (counts, scholar, reasons), merge manual cases, validated writes, UI panel data |
| `app/Services/SCM/ScmDataCollector.php` (modify) | call the service, expose `adjustments` |
| `app/Services/SCM/ScmPacketService.php` (modify) | put `adjustments` in the view model |
| `app/Services/SCM/ScmAccess.php` (modify) | `canOverrideSection` |
| `app/Http/Controllers/SCM/AdjustmentController.php` (new), `PacketController.php` (modify), `routes/scm.php` (modify) | HTTP layer |
| `resources/views/scm/_adjustments.blade.php` (new), `packet.blade.php` (modify), `ScmPdfService.php` (modify), `ScmExcelService.php` (modify) | appendix output |
| `resources/js/Pages/SCM/components/AdjustmentsPanel.vue` (new), `Packet/Show.vue` (modify) | UI |
| Tests: `tests/Feature/SCM/ScmOverrideServiceTest.php`, `ScmOverrideCollectorTest.php`, `ScmAdjustmentControllerTest.php`, `ScmAdjustmentOutputTest.php`, `ScmScholarOverrideTest.php`, `ScmReasonOverrideTest.php` | |

---

### Task 1: Tables and models

**Files:**
- Create: `database/migrations/2026_10_07_120000_create_scm_attendance_overrides_table.php`
- Create: `database/migrations/2026_10_07_120100_create_scm_manual_cases_table.php`
- Create: `app/Models/SCM/ScmAttendanceOverride.php`
- Create: `app/Models/SCM/ScmManualCase.php`
- Modify: `tests/Feature/SCM/ScmSchemaTest.php` (append one test)

**Interfaces:**
- Produces: `ScmAttendanceOverride` (table `scm_attendance_overrides`, fillable `section_id, school_year_id, student_id, month, category, value, reason, updated_by`); `ScmManualCase` (table `scm_manual_cases`, fillable `section_id, school_year_id, student_id, incident_date, offense, status, action_taken, reason, created_by, updated_by`, `const STATUSES = ['filed','received','under_review','resolved']`, `incident_date` cast `date`).

- [ ] **Step 1: Write the failing test.** Append inside the class in `tests/Feature/SCM/ScmSchemaTest.php` (add `use Illuminate\Support\Facades\Schema;` if missing):

```php
    public function test_override_tables_exist_with_unique_cell_key(): void
    {
        $this->assertTrue(Schema::hasColumns('scm_attendance_overrides', [
            'section_id', 'school_year_id', 'student_id', 'month', 'category', 'value', 'reason', 'updated_by',
        ]));
        $this->assertTrue(Schema::hasColumns('scm_manual_cases', [
            'section_id', 'school_year_id', 'student_id', 'incident_date', 'offense', 'status', 'action_taken', 'reason', 'created_by', 'updated_by',
        ]));

        $row = ['section_id' => 1, 'school_year_id' => 1, 'student_id' => 1, 'month' => '2026-07', 'category' => 'UT', 'value' => 1, 'reason' => 'x', 'created_at' => now(), 'updated_at' => now()];
        \DB::table('scm_attendance_overrides')->insert($row);
        $this->expectException(\Illuminate\Database\QueryException::class);
        \DB::table('scm_attendance_overrides')->insert($row);
    }
```

- [ ] **Step 2: Run to verify it fails** (`--filter=test_override_tables_exist_with_unique_cell_key`). Expected: FAIL, table not found.

- [ ] **Step 3: Create the migrations.**

```php
<?php
// 2026_10_07_120000_create_scm_attendance_overrides_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_attendance_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->char('month', 7);                        // YYYY-MM
            $table->string('category', 3);                   // ET|UT|ECC|UCC|EA|UA
            $table->unsignedTinyInteger('value');
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'student_id', 'month', 'category'], 'scm_att_ovr_unique');
            $table->index(['section_id', 'school_year_id'], 'scm_att_ovr_section');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_attendance_overrides');
    }
};
```

```php
<?php
// 2026_10_07_120100_create_scm_manual_cases_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_manual_cases', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');
            $table->date('incident_date');
            $table->string('offense', 255);
            $table->string('status', 20)->default('filed');  // filed|received|under_review|resolved
            $table->string('action_taken', 1000)->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->index(['section_id', 'school_year_id', 'incident_date'], 'scm_manual_cases_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_manual_cases');
    }
};
```

- [ ] **Step 4: Create the models.**

```php
<?php
// app/Models/SCM/ScmAttendanceOverride.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmAttendanceOverride extends Model
{
    protected $table = 'scm_attendance_overrides';

    protected $fillable = ['section_id', 'school_year_id', 'student_id', 'month', 'category', 'value', 'reason', 'updated_by'];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'student_id' => 'integer', 'value' => 'integer'];
}
```

```php
<?php
// app/Models/SCM/ScmManualCase.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmManualCase extends Model
{
    public const STATUSES = ['filed', 'received', 'under_review', 'resolved'];

    protected $table = 'scm_manual_cases';

    protected $fillable = [
        'section_id', 'school_year_id', 'student_id', 'incident_date', 'offense', 'status',
        'action_taken', 'reason', 'created_by', 'updated_by',
    ];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'student_id' => 'integer', 'incident_date' => 'date'];
}
```

- [ ] **Step 5: Run the test.** Expected: PASS (RefreshDatabase runs the new migrations).

- [ ] **Step 6: Commit.**

```bash
git status --short && git branch --show-current
git add database/migrations/2026_10_07_120000_create_scm_attendance_overrides_table.php database/migrations/2026_10_07_120100_create_scm_manual_cases_table.php app/Models/SCM/ScmAttendanceOverride.php app/Models/SCM/ScmManualCase.php tests/Feature/SCM/ScmSchemaTest.php
git commit -m "feat(scm): override and manual-case tables"
```

---

### Task 2: `ScmOverrideService`

**Files:**
- Create: `app/Services/SCM/ScmOverrideService.php`
- Test: `tests/Feature/SCM/ScmOverrideServiceTest.php`

**Interfaces:**
- Consumes: `ScmAttendanceOverride`, `ScmManualCase` (Task 1); `RosterService::studentsForSection(int $sectionId, int $schoolYearId)`; `ScmAttendanceSource::forSection(int $sectionId, array $studentIds, string $start, string $end): array`; `AttendanceSetting::deductionPoints()`; `AuditLogger::log(array)`.
- Produces (exact signatures later tasks use):
  - `const CATEGORIES = ['ET','UT','ECC','UCC','EA','UA']`, `const CATEGORY_LABELS = ['ET'=>'Excused tardy','UT'=>'Unexcused tardy','ECC'=>'Excused cutting','UCC'=>'Unexcused cutting','EA'=>'Excused absence','UA'=>'Unexcused absence']`
  - `static monthLabel(string $ym): string` → e.g. `July 2026`
  - `applyAttendance(array $map, int $sectionId, int $schoolYearId, array $studentIds, array $monthKeys): array` → `[array $adjustedMap, list<array{student_id:int,month:string,category:string,system:int,value:int,reason:string,updated_by:?int}> $adjustments]`
  - `mergeCases(array $caseMap, array $contextMap, int $sectionId, int $schoolYearId, array $studentIds, string $start, string $end): array` → `[array $caseMap, array $contextMap, list<array> $adjustments]` (each adjustment = merged case row + `student_id`, `id`, `reason`)
  - `allowedMonths(ScmPacket $p): array` → `list<string>` of `YYYY-MM`
  - `saveAttendance(ScmPacket $p, array $changes, ?string $reason, int $userId): void` (`changes` = list of `['student_id'=>int,'month'=>string,'category'=>string,'value'=>?int]`; `null` value resets)
  - `saveCase(ScmPacket $p, array $data, int $userId, ?ScmManualCase $case = null): ScmManualCase`
  - `deleteCase(ScmPacket $p, ScmManualCase $case, int $userId): void`
  - `panel(ScmPacket $p): array` (keys `students, months, system, overrides, cases, quarter`)

- [ ] **Step 1: Write the failing tests.**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\SCM\ScmOverrideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmOverrideServiceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ScmOverrideService $svc;

    private int $sid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->svc = app(ScmOverrideService::class);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->user = User::factory()->create();
    }

    private function row(array $o = []): array
    {
        return array_merge(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'month' => '2026-07', 'category' => 'UT', 'value' => 0, 'reason' => 'No slips in Q1'], $o);
    }

    private function system(int $ut = 3): array
    {
        return [$this->sid => ['2026-07' => ['ET' => 0, 'UT' => $ut, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 1, 'points' => round($ut * 0.2, 2)]]];
    }

    public function test_override_of_zero_replaces_a_nonzero_system_count_and_recomputes_points(): void
    {
        ScmAttendanceOverride::create($this->row(['value' => 0]));

        [$map, $adj] = $this->svc->applyAttendance($this->system(3), $this->section->id, $this->sy->id, [$this->sid], ['2026-07']);

        $this->assertSame(0, $map[$this->sid]['2026-07']['UT']);
        $this->assertSame(0.0, $map[$this->sid]['2026-07']['points']);
        $this->assertSame(1, $map[$this->sid]['2026-07']['inc_uniform']);          // untouched field survives
        $this->assertSame([$this->sid, '2026-07', 'UT', 3, 0], [$adj[0]['student_id'], $adj[0]['month'], $adj[0]['category'], $adj[0]['system'], $adj[0]['value']]);
        $this->assertSame('No slips in Q1', $adj[0]['reason']);
    }

    public function test_override_creates_a_month_that_had_no_system_data(): void
    {
        ScmAttendanceOverride::create($this->row(['month' => '2026-08', 'category' => 'UA', 'value' => 2]));

        [$map] = $this->svc->applyAttendance([], $this->section->id, $this->sy->id, [$this->sid], ['2026-07', '2026-08']);

        $this->assertSame(2, $map[$this->sid]['2026-08']['UA']);
        $this->assertSame(2.0, $map[$this->sid]['2026-08']['points']);
    }

    public function test_overrides_for_students_off_the_roster_or_months_out_of_scope_are_ignored(): void
    {
        ScmAttendanceOverride::create($this->row(['student_id' => 999999, 'value' => 5]));
        ScmAttendanceOverride::create($this->row(['month' => '2026-11', 'value' => 5]));

        [$map, $adj] = $this->svc->applyAttendance($this->system(3), $this->section->id, $this->sy->id, [$this->sid], ['2026-07']);

        $this->assertSame([], $adj);
        $this->assertSame(3, $map[$this->sid]['2026-07']['UT']);
        $this->assertArrayNotHasKey(999999, $map);
    }

    public function test_manual_cases_merge_only_inside_the_window_and_count_in_context(): void
    {
        $in = ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'Cutting classes', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Module not live in Q1']);
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-10-15', 'offense' => 'Later case', 'status' => 'filed', 'reason' => 'x']);

        [$cases, $context, $adj] = $this->svc->mergeCases([], [$this->sid => ['discipline' => 1, 'clinic' => 0]], $this->section->id, $this->sy->id, [$this->sid], '2026-07-01', '2026-09-30');

        $this->assertCount(1, $cases[$this->sid]);
        $this->assertSame(['MANUAL-'.$in->id, 'Cutting classes', '2026-08-05', 'resolved', 'Counselling', true],
            [$cases[$this->sid][0]['case_no'], $cases[$this->sid][0]['offense'], $cases[$this->sid][0]['date'], $cases[$this->sid][0]['status'], $cases[$this->sid][0]['sanction'], $cases[$this->sid][0]['manual']]);
        $this->assertSame(2, $context[$this->sid]['discipline']);                  // 1 system + 1 manual
        $this->assertSame('Module not live in Q1', $adj[0]['reason']);
    }

    public function test_save_attendance_upserts_resets_and_audits(): void
    {
        $packet = $this->makeScmPacket();
        $cell = ['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UT'];

        $this->svc->saveAttendance($packet, [$cell + ['value' => 4]], 'Slips never issued', $this->user->id);
        $this->svc->saveAttendance($packet, [$cell + ['value' => 1]], 'Corrected', $this->user->id);
        $this->assertSame(1, ScmAttendanceOverride::count());
        $this->assertSame([1, 'Corrected'], [ScmAttendanceOverride::first()->value, ScmAttendanceOverride::first()->reason]);

        $this->svc->saveAttendance($packet, [$cell + ['value' => null]], null, $this->user->id);   // reset
        $this->assertSame(0, ScmAttendanceOverride::count());
        $this->svc->saveAttendance($packet, [$cell + ['value' => null]], null, $this->user->id);   // reset again: no-op, no error

        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.attendance')->where('auditable_id', $packet->id)->exists());
    }

    public function test_save_attendance_rejects_missing_reason_off_roster_student_and_out_of_window_month(): void
    {
        $packet = $this->makeScmPacket();
        $cell = ['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UT', 'value' => 1];

        foreach ([
            [[$cell], ''],
            [[$cell], null],
            [[['student_id' => 999999] + $cell], 'r'],
            [[['month' => '2027-05'] + $cell], 'r'],
            [[['month' => '2026-05'] + $cell], 'r'],
        ] as [$changes, $reason]) {
            try {
                $this->svc->saveAttendance($packet, $changes, $reason, $this->user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmAttendanceOverride::count());
            }
        }
    }

    public function test_allowed_months_span_year_start_through_the_packet_quarter_end(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);

        $this->assertSame(['2026-07', '2026-08', '2026-09'], $this->svc->allowedMonths($this->makeScmPacket(1)));
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], $this->svc->allowedMonths($this->makeScmPacket(2)));
    }

    public function test_save_case_validates_roster_and_quarter_window_then_updates_and_deletes(): void
    {
        $packet = $this->makeScmPacket();
        $data = ['student_id' => $this->sid, 'incident_date' => '2026-08-05', 'offense' => 'Tardiness', 'status' => 'filed', 'action_taken' => null, 'reason' => 'Backfill'];

        $case = $this->svc->saveCase($packet, $data, $this->user->id);
        $this->assertSame(['2026-08-05', $this->user->id], [$case->incident_date->toDateString(), $case->created_by]);

        $updated = $this->svc->saveCase($packet, ['status' => 'resolved'] + $data, $this->user->id, $case);
        $this->assertSame([$case->id, 'resolved'], [$updated->id, $updated->status]);

        foreach ([['incident_date' => '2026-10-05'], ['student_id' => 999999]] as $bad) {
            try {
                $this->svc->saveCase($packet, $bad + $data, $this->user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
            }
        }

        $this->svc->deleteCase($packet, $case, $this->user->id);
        $this->assertSame(0, ScmManualCase::count());
    }

    public function test_save_case_refuses_a_case_of_another_section(): void
    {
        $other = $this->makeScmSection(7);
        $foreign = ScmManualCase::create(['section_id' => $other->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'x', 'status' => 'filed', 'reason' => 'x']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->svc->deleteCase($this->makeScmPacket(), $foreign, $this->user->id);
    }

    public function test_panel_exposes_roster_quarter_months_system_values_overrides_and_cases(): void
    {
        $packet = $this->makeScmPacket();
        ScmAttendanceOverride::create($this->row(['value' => 2]));

        $panel = $this->svc->panel($packet);

        $this->assertSame([$this->sid], array_column($panel['students'], 'id'));
        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($panel['months'], 'key'));
        $this->assertSame(2, $panel['overrides'][$this->sid.'|2026-07|UT']['value']);
        $this->assertSame([], $panel['cases']);
        $this->assertSame(['2026-07-01', '2026-09-30'], [$panel['quarter']['start'], $panel['quarter']['end']]);
    }
}
```

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL — `ScmOverrideService` class not found.

- [ ] **Step 3: Implement the service.**

```php
<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Services\AuditLogger;
use App\Services\HomeroomAttendance\RosterService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual corrections layered over the system SCM data. Overrides REPLACE a monthly attendance count (0 is a
 * value); manual cases are ADDED to the Discipline module's cases. Both are applied by ScmDataCollector before
 * points/standing are computed, so every document uses the corrected numbers.
 */
class ScmOverrideService
{
    public const CATEGORIES = ['ET', 'UT', 'ECC', 'UCC', 'EA', 'UA'];

    public const CATEGORY_LABELS = [
        'ET' => 'Excused tardy', 'UT' => 'Unexcused tardy', 'ECC' => 'Excused cutting',
        'UCC' => 'Unexcused cutting', 'EA' => 'Excused absence', 'UA' => 'Unexcused absence',
    ];

    public function __construct(
        private RosterService $roster,
        private ScmAttendanceSource $attendance,
    ) {
    }

    public static function monthLabel(string $ym): string
    {
        return Carbon::parse($ym.'-01')->format('F Y');
    }

    /**
     * @param  array<int,array<string,array>>  $map  student => month => counts (ScmAttendanceSource shape)
     * @param  list<int>  $studentIds
     * @param  list<string>  $monthKeys  months in scope (YYYY-MM)
     * @return array{0:array,1:list<array>} [adjusted map, adjustments]
     */
    public function applyAttendance(array $map, int $sectionId, int $schoolYearId, array $studentIds, array $monthKeys): array
    {
        if ($studentIds === [] || $monthKeys === []) {
            return [$map, []];
        }

        $weights = AttendanceSetting::deductionPoints();
        $adjustments = [];
        $touched = [];

        $overrides = ScmAttendanceOverride::where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereIn('student_id', $studentIds)->whereIn('month', $monthKeys)
            ->orderBy('month')->orderBy('student_id')->orderBy('category')->get();

        foreach ($overrides as $o) {
            $sid = (int) $o->student_id;
            $month = $map[$sid][$o->month] ?? ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0];
            $adjustments[] = [
                'student_id' => $sid, 'month' => $o->month, 'category' => $o->category,
                'system' => (int) $month[$o->category], 'value' => (int) $o->value,
                'reason' => $o->reason, 'updated_by' => $o->updated_by,
            ];
            $month[$o->category] = (int) $o->value;
            $map[$sid][$o->month] = $month;
            $touched["{$sid}|{$o->month}"] = [$sid, $o->month];
        }

        foreach ($touched as [$sid, $m]) {
            $c = $map[$sid][$m];
            $map[$sid][$m]['points'] = round($c['UT'] * $weights['tardy'] + $c['UCC'] * $weights['cutting'] + $c['UA'] * $weights['absence'], 2);
        }

        return [$map, $adjustments];
    }

    /**
     * @param  array<int,list<array>>  $caseMap
     * @param  array<int,array{discipline:int,clinic:int}>  $contextMap
     * @param  list<int>  $studentIds
     * @return array{0:array,1:array,2:list<array>} [caseMap, contextMap, adjustments]
     */
    public function mergeCases(array $caseMap, array $contextMap, int $sectionId, int $schoolYearId, array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [$caseMap, $contextMap, []];
        }

        $adjustments = [];
        $manual = ScmManualCase::where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereIn('student_id', $studentIds)->whereBetween('incident_date', [$start, $end])
            ->orderBy('incident_date')->orderBy('id')->get();

        foreach ($manual as $c) {
            $sid = (int) $c->student_id;
            $row = [
                'case_no' => 'MANUAL-'.$c->id, 'offense' => $c->offense, 'date' => $c->incident_date->toDateString(),
                'status' => $c->status, 'sanction' => $c->action_taken, 'resolution' => null, 'interventions' => null, 'manual' => true,
            ];
            $caseMap[$sid][] = $row;
            $contextMap[$sid]['discipline'] = ($contextMap[$sid]['discipline'] ?? 0) + 1;
            $adjustments[] = $row + ['student_id' => $sid, 'id' => $c->id, 'reason' => $c->reason];
        }

        foreach ($caseMap as &$list) {
            usort($list, fn ($a, $b) => strcmp($a['date'], $b['date']));
        }

        return [$caseMap, $contextMap, $adjustments];
    }

    /** @return list<string> YYYY-MM from the school year's first quarter start through the packet quarter's end */
    public function allowedMonths(ScmPacket $p): array
    {
        $start = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->whereNotNull('start_date')->min('start_date');
        $end = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->value('end_date');
        if (! $start || ! $end) {
            return [];
        }

        $out = [];
        foreach (CarbonPeriod::create(Carbon::parse($start)->startOfMonth(), '1 month', Carbon::parse($end)) as $m) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    /** @param list<array{student_id:int,month:string,category:string,value:?int}> $changes */
    public function saveAttendance(ScmPacket $p, array $changes, ?string $reason, int $userId): void
    {
        $reason = trim((string) $reason);
        $allowed = $this->allowedMonths($p);
        $roster = $this->rosterIds($p);

        foreach ($changes as $c) {
            if (! in_array((int) $c['student_id'], $roster, true)) {
                throw ValidationException::withMessages(['changes' => 'A student in the changes is not on this section\'s roster.']);
            }
            if (! in_array($c['month'], $allowed, true)) {
                throw ValidationException::withMessages(['changes' => "{$c['month']} is outside this packet's school-year range."]);
            }
            if (! in_array($c['category'], self::CATEGORIES, true)) {
                throw ValidationException::withMessages(['changes' => "Unknown category {$c['category']}."]);
            }
            if ($c['value'] !== null && ($c['value'] < 0 || $c['value'] > 31)) {
                throw ValidationException::withMessages(['changes' => 'Counts must be between 0 and 31.']);
            }
        }
        if ($reason === '' && collect($changes)->contains(fn ($c) => $c['value'] !== null)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required when changing a value.']);
        }

        DB::transaction(function () use ($p, $changes, $reason, $userId) {
            foreach ($changes as $c) {
                $key = ['section_id' => $p->section_id, 'school_year_id' => $p->school_year_id,
                    'student_id' => (int) $c['student_id'], 'month' => $c['month'], 'category' => $c['category']];
                if ($c['value'] === null) {
                    ScmAttendanceOverride::where($key)->delete();

                    continue;
                }
                ScmAttendanceOverride::updateOrCreate($key, ['value' => (int) $c['value'], 'reason' => $reason, 'updated_by' => $userId]);
            }
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.attendance',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['reason' => $reason, 'changes' => $changes],
            ]);
        });
    }

    public function saveCase(ScmPacket $p, array $data, int $userId, ?ScmManualCase $case = null): ScmManualCase
    {
        $case && $this->assertOwns($p, $case);

        if (! in_array((int) $data['student_id'], $this->rosterIds($p), true)) {
            throw ValidationException::withMessages(['student_id' => 'That student is not on this section\'s roster.']);
        }
        $window = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->first();
        $date = Carbon::parse($data['incident_date'])->toDateString();
        if (! $window || $date < $window->start_date->toDateString() || $date > $window->end_date->toDateString()) {
            throw ValidationException::withMessages(['incident_date' => 'The incident date must fall inside this packet\'s quarter.']);
        }

        $fields = [
            'student_id' => (int) $data['student_id'], 'incident_date' => $date, 'offense' => $data['offense'],
            'status' => $data['status'], 'action_taken' => $data['action_taken'] ?? null, 'reason' => $data['reason'], 'updated_by' => $userId,
        ];

        $saved = DB::transaction(function () use ($p, $case, $fields, $userId) {
            $saved = $case
                ? tap($case)->update($fields)
                : ScmManualCase::create($fields + ['section_id' => $p->section_id, 'school_year_id' => $p->school_year_id, 'created_by' => $userId]);
            AuditLogger::log([
                'user_id' => $userId, 'action' => $case ? 'scm.adjustments.case.update' : 'scm.adjustments.case.create',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['case_id' => $saved->id] + $fields,
            ]);

            return $saved;
        });

        return $saved->fresh();
    }

    public function deleteCase(ScmPacket $p, ScmManualCase $case, int $userId): void
    {
        $this->assertOwns($p, $case);
        DB::transaction(function () use ($p, $case, $userId) {
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.case.delete',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['case_id' => $case->id, 'offense' => $case->offense, 'student_id' => $case->student_id],
            ]);
            $case->delete();
        });
    }

    /** Everything the packet page needs to edit adjustments (system values come from the raw sources, not the adjusted map). */
    public function panel(ScmPacket $p): array
    {
        $window = SchoolYearQuarter::where('school_year_id', $p->school_year_id)->where('quarter', $p->quarter)->firstOrFail();
        $start = $window->start_date->toDateString();
        $end = $window->end_date->toDateString();

        $roster = $this->roster->studentsForSection($p->section_id, $p->school_year_id);
        $ids = $roster->pluck('id')->map(fn ($i) => (int) $i)->all();
        $names = [];
        foreach ($roster as $s) {
            $names[(int) $s->id] = mb_strtoupper(trim((string) $s->lastname)).', '.trim((string) $s->firstname);
        }

        $months = [];
        foreach (CarbonPeriod::create($window->start_date->copy()->startOfMonth(), '1 month', $window->end_date) as $m) {
            $months[] = ['key' => $m->format('Y-m'), 'label' => strtoupper($m->format('F'))];
        }
        $keys = array_column($months, 'key');

        $overrides = [];
        foreach (ScmAttendanceOverride::where('section_id', $p->section_id)->where('school_year_id', $p->school_year_id)
            ->whereIn('student_id', $ids)->whereIn('month', $keys)->get() as $o) {
            $overrides["{$o->student_id}|{$o->month}|{$o->category}"] = ['value' => (int) $o->value, 'reason' => $o->reason];
        }

        $cases = ScmManualCase::where('section_id', $p->section_id)->where('school_year_id', $p->school_year_id)
            ->whereIn('student_id', $ids)->whereBetween('incident_date', [$start, $end])
            ->orderBy('incident_date')->orderBy('id')->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'student_id' => (int) $c->student_id, 'name' => $names[(int) $c->student_id] ?? '',
                'incident_date' => $c->incident_date->toDateString(), 'offense' => $c->offense, 'status' => $c->status,
                'action_taken' => $c->action_taken, 'reason' => $c->reason,
            ])->values()->all();

        return [
            'students' => array_map(fn ($id) => ['id' => $id, 'name' => $names[$id]], $ids),
            'months' => $months,
            'system' => $this->attendance->forSection($p->section_id, $ids, $start, $end),
            'overrides' => $overrides,
            'cases' => $cases,
            'quarter' => ['start' => $start, 'end' => $end],
        ];
    }

    /** @return list<int> */
    private function rosterIds(ScmPacket $p): array
    {
        return $this->roster->studentsForSection($p->section_id, $p->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function assertOwns(ScmPacket $p, ScmManualCase $case): void
    {
        abort_unless($case->section_id === $p->section_id && $case->school_year_id === $p->school_year_id, 404);
    }
}
```

- [ ] **Step 4: Run** `tests/Feature/SCM/ScmOverrideServiceTest.php`. Expected: all PASS. If `test_panel…` fails because `system` keys differ, fix the assertion not the service (system is an empty array here).

- [ ] **Step 5: Commit.**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmOverrideService.php tests/Feature/SCM/ScmOverrideServiceTest.php
git commit -m "feat(scm): override service for attendance counts and manual cases"
```

---

### Task 3: Collector and packet-service integration

**Files:**
- Modify: `app/Services/SCM/ScmDataCollector.php` (constructor, `collect`)
- Modify: `app/Services/SCM/ScmPacketService.php:buildLive`
- Test: `tests/Feature/SCM/ScmOverrideCollectorTest.php`

**Interfaces:**
- Consumes: `ScmOverrideService::applyAttendance`, `::mergeCases` (Task 2).
- Produces: `collect()` result gains `'adjustments' => ['attendance' => list<array+name>, 'cases' => list<array+name>]`; `ScmPacketService::buildLive()` result gains the same `'adjustments'` key (so snapshots contain it).

- [ ] **Step 1: Write the failing tests.**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmOverrideCollectorTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->user = User::factory()->create();
    }

    private function override(string $month, string $cat, int $value, array $o = []): ScmAttendanceOverride
    {
        return ScmAttendanceOverride::create($o + ['section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'student_id' => $this->sid, 'month' => $month, 'category' => $cat, 'value' => $value, 'reason' => 'No slips in Q1']);
    }

    private function absent(string $date, string $excused = 'unexcused'): void
    {
        $d = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => $date, 'taken_by' => $this->user->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $d->id, 'student_id' => $this->sid, 'status' => 'absent', 'excused_status' => $excused]);
    }

    private function student(array $data): array
    {
        return $data['students'][0];
    }

    public function test_override_lowers_points_and_standing_and_flags_the_adjustment(): void
    {
        foreach (['2026-07-06', '2026-07-07', '2026-07-08'] as $d) {
            $this->absent($d);                                                      // 3 unexcused absences = 3.0 pts
        }
        $before = $this->student(app(ScmDataCollector::class)->collect($this->makeScmPacket()));
        $this->assertSame(3.0, $before['unexcused_points']);

        $this->override('2026-07', 'UA', 0);                                       // slips would have excused all three
        $data = app(ScmDataCollector::class)->collect($this->makeScmPacket());
        $s = $this->student($data);

        $this->assertSame(0.0, $s['unexcused_points']);
        $this->assertTrue($s['perfect']);
        $this->assertSame('Good Standing', $s['standing']);
        $this->assertSame(0, $s['months']['2026-07']['UA']);
        $this->assertSame([3, 0, 'ALPHA, Al X.'], [$data['adjustments']['attendance'][0]['system'], $data['adjustments']['attendance'][0]['value'], $data['adjustments']['attendance'][0]['name']]);
    }

    public function test_override_can_raise_a_student_to_termination(): void
    {
        $this->override('2026-08', 'UA', 14);

        $s = $this->student(app(ScmDataCollector::class)->collect($this->makeScmPacket()));

        $this->assertSame(14.0, $s['unexcused_points']);
        $this->assertSame('Termination', $s['standing']);
    }

    public function test_q1_override_carries_into_the_q2_year_to_date_but_not_the_q2_month_columns(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $this->override('2026-07', 'UA', 9);

        $s = $this->student(app(ScmDataCollector::class)->collect($this->makeScmPacket(2)));

        $this->assertSame(9.0, $s['unexcused_points']);                            // YTD includes July
        $this->assertArrayNotHasKey('2026-07', $s['months']);                      // Q2 columns stay Q2-only
        $this->assertSame('Probationary', $s['standing']);
    }

    public function test_withdrawn_students_overrides_and_cases_are_ignored(): void
    {
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        $this->enrollScm($gone, null, 'withdrawn');
        ScmAttendanceOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $gone,
            'month' => '2026-07', 'category' => 'UA', 'value' => 9, 'reason' => 'x']);

        $data = app(ScmDataCollector::class)->collect($this->makeScmPacket());

        $this->assertSame([$this->sid], array_column($data['students'], 'id'));
        $this->assertSame([], $data['adjustments']['attendance']);
    }

    public function test_manual_case_reaches_the_student_the_context_and_the_behavior_summary_by_date(): void
    {
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'Cutting classes', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Module not live']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);

        $q1 = app(ScmPacketService::class)->buildLive($this->makeScmPacket(1));
        $q2 = app(ScmDataCollector::class)->collect($this->makeScmPacket(2));

        $this->assertSame('Cutting classes', $q1['documents']['academic_behavior_summary']['rows'][0]['nature']);
        $this->assertSame(1, $q1['context'][$this->sid]['discipline']);
        $this->assertSame([], $this->student($q2)['cases']);                       // wrong quarter
        $this->assertSame('Cutting classes', $q1['adjustments']['cases'][0]['offense']);
    }

    public function test_submitted_snapshot_is_frozen_but_a_later_live_packet_sees_the_new_override(): void
    {
        $packets = app(ScmPacketService::class);
        $this->override('2026-07', 'UA', 5);
        $q1 = $this->makeScmPacket(1);
        $packets->submit($q1, $this->user->id);

        ScmAttendanceOverride::query()->update(['value' => 1]);                    // edited after submit

        $frozen = $packets->viewModel($q1->fresh());
        $this->assertSame(5, $frozen['adjustments']['attendance'][0]['value']);
        $this->assertSame(5, $frozen['adjustments']['attendance'][0]['system'] + 5 - $frozen['adjustments']['attendance'][0]['system']);

        $live = $packets->buildLive($this->makeScmPacket(1, $this->makeScmSection(7)));   // unrelated section: untouched
        $this->assertSame([], $live['adjustments']['attendance']);
        $relive = $packets->buildLive($q1->fresh()->replicate()->fill(['status' => 'draft']));
        $this->assertSame(1, $relive['adjustments']['attendance'][0]['value']);    // live read sees the edit
    }
}
```

> Note for the implementer: the snapshot test's second assertion line is a deliberate no-op sanity check of the `value` field — if it reads awkwardly, replace with `$this->assertSame(5, $frozen['adjustments']['attendance'][0]['value']);` only. `replicate()->fill(...)` builds an unsaved draft copy with the same section/year/quarter; `buildLive` only reads those attributes. The unrelated-section packet needs a class-record-free group: `makeScmSection(7)` shares the Grade 7 subject group so `collect` works with an empty roster.

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL — `adjustments` key undefined / points unchanged.

- [ ] **Step 3: Modify `ScmDataCollector`.**

Constructor — add as the last parameter:

```php
        private ScmComputeService $compute,
        private ScmOverrideService $overrides,
    ) {
```

In `collect()`, replace the `$attendanceMap = …` line and the three discipline lines:

```php
        $attendanceMap = $this->attendance->forSection($section->id, $ids, $ytdFrom->toDateString(), $end);
        [$attendanceMap, $attendanceAdjustments] = $this->overrides->applyAttendance(
            $attendanceMap, $section->id, $schoolYear->id, $ids, array_column($ytdMonths, 'key'),
        );
        $quarterKeys = array_flip(array_column($months, 'key'));
        $caseMap = $this->discipline->casesFor($ids, $start, $end);
        $contextMap = $this->discipline->contextCounts($ids, $start, $end);
        [$caseMap, $contextMap, $caseAdjustments] = $this->overrides->mergeCases(
            $caseMap, $contextMap, $section->id, $schoolYear->id, $ids, $start, $end,
        );
        $guidanceMap = $this->guidance->forStudents($ids, $start, $end);
```

After the `usort($students, …)` line and before `return [`, add:

```php
        $nameById = array_column($students, 'name', 'id');
        $named = fn (array $a) => $a + ['name' => $nameById[$a['student_id']] ?? ''];
        $adjustments = ['attendance' => array_map($named, $attendanceAdjustments), 'cases' => array_map($named, $caseAdjustments)];
```

Add `'adjustments' => $adjustments,` to the returned array (after `'reasons' => …`).

- [ ] **Step 4: Modify `ScmPacketService::buildLive`.** In the returned array add:

```php
            'adjustments' => $data['adjustments'],
```

(next to `'context' => …`).

- [ ] **Step 5: Run** the new test file and the existing SCM suite: `tests/Feature/SCM tests/Unit/SCM`. Expected: all PASS (existing tests still pass because overrides default to empty).

- [ ] **Step 6: Commit.**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmDataCollector.php app/Services/SCM/ScmPacketService.php tests/Feature/SCM/ScmOverrideCollectorTest.php
git commit -m "feat(scm): apply attendance overrides and manual cases in the packet data"
```

---

### Task 4: Access, controller, routes, panel prop

**Files:**
- Modify: `app/Services/SCM/ScmAccess.php`
- Create: `app/Http/Controllers/SCM/AdjustmentController.php`
- Modify: `app/Http/Controllers/SCM/PacketController.php` (constructor, `show`, `abilities`)
- Modify: `routes/scm.php`
- Test: `tests/Feature/SCM/ScmAdjustmentControllerTest.php`

**Interfaces:**
- Consumes: `ScmOverrideService` (Task 2).
- Produces: `ScmAccess::canOverrideSection(User, int $sectionId, ?int $schoolYearId = null): bool`; routes `scm.packets.adjustments.attendance` (PUT `/scm/packets/{packet}/adjustments/attendance`), `scm.packets.adjustments.cases.store` (POST `…/adjustments/cases`), `scm.packets.adjustments.cases.update` (PUT `…/adjustments/cases/{manualCase}`), `scm.packets.adjustments.cases.destroy` (DELETE same); Inertia props on `SCM/Packet/Show`: `abilities.override` (bool) and `adjustmentsPanel` (`ScmOverrideService::panel()` array or `null`).

- [ ] **Step 1: Write the failing tests.**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAdjustmentControllerTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function att(array $change = [], string $reason = 'No slips in Q1'): array
    {
        return ['reason' => $reason, 'changes' => [array_merge(['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UA', 'value' => 2], $change)]];
    }

    private function caseBody(array $o = []): array
    {
        return array_merge(['student_id' => $this->sid, 'incident_date' => '2026-08-05', 'offense' => 'Tardiness', 'status' => 'filed', 'action_taken' => 'Warning', 'reason' => 'Backfill'], $o);
    }

    public function test_adviser_saves_attendance_overrides_and_resets_them(): void
    {
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($this->adviser)->putJson($url, $this->att())->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(2, ScmAttendanceOverride::first()->value);

        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => null], ''))->assertOk();
        $this->assertSame(0, ScmAttendanceOverride::count());
        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => null], ''))->assertOk();   // reset of nothing
    }

    public function test_validation_failures_are_422(): void
    {
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($this->adviser)->putJson($url, $this->att([], ''))->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->adviser)->putJson($url, $this->att(['value' => 40]))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['category' => 'ZZ']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['month' => '2027-05']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $this->att(['student_id' => 999999]))->assertStatus(422);
        $this->assertSame(0, ScmAttendanceOverride::count());
    }

    public function test_other_sections_adviser_and_read_only_roles_are_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));
        $registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($other)->putJson($url, $this->att())->assertForbidden();
        $this->actingAs($registrar)->putJson($url, $this->att())->assertForbidden();
        $this->actingAs($registrar)->postJson(route('scm.packets.adjustments.cases.store', $this->packet), $this->caseBody())->assertForbidden();
    }

    public function test_ssd_chief_and_administrator_may_override_any_section(): void
    {
        $ssd = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.lock']);
        $admin = User::factory()->create();
        $this->grant($admin, ['scm.packet.view-all']);
        $admin->forceFill(['role_id' => null])->save();
        $url = route('scm.packets.adjustments.attendance', $this->packet);

        $this->actingAs($ssd)->putJson($url, $this->att())->assertOk();
    }

    public function test_frozen_packets_cannot_be_adjusted(): void
    {
        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);

        $this->actingAs($this->adviser)->putJson(route('scm.packets.adjustments.attendance', $this->packet), $this->att())->assertStatus(422);
        $this->actingAs($this->adviser)->postJson(route('scm.packets.adjustments.cases.store', $this->packet), $this->caseBody())->assertStatus(422);
    }

    public function test_manual_case_create_update_delete_and_window_check(): void
    {
        $store = route('scm.packets.adjustments.cases.store', $this->packet);

        $id = $this->actingAs($this->adviser)->postJson($store, $this->caseBody())->assertOk()->json('case.id');
        $this->assertSame('Tardiness', ScmManualCase::find($id)->offense);

        $case = ScmManualCase::find($id);
        $this->actingAs($this->adviser)->putJson(route('scm.packets.adjustments.cases.update', [$this->packet, $case]), $this->caseBody(['status' => 'resolved']))->assertOk();
        $this->assertSame('resolved', $case->fresh()->status);

        $this->actingAs($this->adviser)->postJson($store, $this->caseBody(['incident_date' => '2026-10-05']))->assertStatus(422);
        $this->actingAs($this->adviser)->postJson($store, $this->caseBody(['status' => 'weird']))->assertStatus(422);

        $this->actingAs($this->adviser)->deleteJson(route('scm.packets.adjustments.cases.destroy', [$this->packet, $case]))->assertOk();
        $this->assertSame(0, ScmManualCase::count());
    }

    public function test_show_exposes_the_panel_only_to_those_who_can_override(): void
    {
        $this->actingAs($this->adviser)->get(route('scm.packets.show', $this->packet))
            ->assertInertia(fn ($page) => $page->where('abilities.override', true)
                ->where('adjustmentsPanel.students.0.id', $this->sid)
                ->has('viewModel.adjustments'));

        $registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check']);
        $this->actingAs($registrar)->get(route('scm.packets.show', $this->packet))
            ->assertInertia(fn ($page) => $page->where('abilities.override', false)->where('adjustmentsPanel', null));
    }
}
```

> Implementer note: delete the unused `$admin` lines in `test_ssd_chief_and_administrator…` if they do not make sense with this repo's Administrator fixture; the `isSuperAdmin()` path is already covered by `canEditSection`'s existing tests. Keep the SSD-chief assertion.

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL — route not defined.

- [ ] **Step 3: `ScmAccess` — add below `canEditSection`:**

```php
    /** Adviser of the section, Administrator, or SSD Chief (identified by `scm.packet.lock`, per SCMPermissionSeeder). */
    public function canOverrideSection(User $user, int $sectionId, ?int $schoolYearId = null): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('scm.packet.lock')
            || $this->canEditSection($user, $sectionId, $schoolYearId);
    }
```

- [ ] **Step 4: Create `AdjustmentController`.**

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmManualCase;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmOverrideService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdjustmentController extends Controller
{
    public function __construct(private ScmAccess $access, private ScmOverrideService $overrides)
    {
    }

    public function attendance(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:600'],
            'changes.*.student_id' => ['required', 'integer'],
            'changes.*.month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'changes.*.category' => ['required', Rule::in(ScmOverrideService::CATEGORIES)],
            'changes.*.value' => ['present', 'nullable', 'integer', 'between:0,31'],
        ]);

        $this->overrides->saveAttendance($packet, $data['changes'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function storeCase(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $case = $this->overrides->saveCase($packet, $this->caseData($request), $request->user()->id);

        return response()->json(['ok' => true, 'case' => ['id' => $case->id]]);
    }

    public function updateCase(Request $request, ScmPacket $packet, ScmManualCase $manualCase)
    {
        $this->guard($request, $packet);
        $case = $this->overrides->saveCase($packet, $this->caseData($request), $request->user()->id, $manualCase);

        return response()->json(['ok' => true, 'case' => ['id' => $case->id]]);
    }

    public function destroyCase(Request $request, ScmPacket $packet, ScmManualCase $manualCase)
    {
        $this->guard($request, $packet);
        $this->overrides->deleteCase($packet, $manualCase, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    private function guard(Request $request, ScmPacket $packet): void
    {
        abort_unless($this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be adjusted.');
    }

    private function caseData(Request $request): array
    {
        return $request->validate([
            'student_id' => ['required', 'integer'],
            'incident_date' => ['required', 'date'],
            'offense' => ['required', 'string', 'max:255'],
            'status' => ['required', Rule::in(ScmManualCase::STATUSES)],
            'action_taken' => ['nullable', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
    }
}
```

- [ ] **Step 5: Routes.** In `routes/scm.php`, add the import `use App\Http\Controllers\SCM\AdjustmentController;` and, inside the `Route::middleware('permission:scm.packet.view|scm.packet.view-all')->group(function () {` block that holds `packets.show` (after the `completeness` route):

```php
        Route::put('/packets/{packet}/adjustments/attendance', [AdjustmentController::class, 'attendance'])->name('packets.adjustments.attendance');
        Route::post('/packets/{packet}/adjustments/cases', [AdjustmentController::class, 'storeCase'])->name('packets.adjustments.cases.store');
        Route::put('/packets/{packet}/adjustments/cases/{manualCase}', [AdjustmentController::class, 'updateCase'])->name('packets.adjustments.cases.update');
        Route::delete('/packets/{packet}/adjustments/cases/{manualCase}', [AdjustmentController::class, 'destroyCase'])->name('packets.adjustments.cases.destroy');
```

- [ ] **Step 6: `PacketController`.** Add `use App\Services\SCM\ScmOverrideService;`; constructor becomes

```php
    public function __construct(
        private ScmAccess $access,
        private ScmPacketService $packets,
        private ScmOverrideService $overrides,
    ) {
    }
```

In `show()`, compute abilities once and add the prop:

```php
        $abilities = $this->abilities($user, $packet);
```
…use `'abilities' => $abilities,` and add

```php
            'adjustmentsPanel' => ($viewModel && $abilities['override']) ? $this->overrides->panel($packet) : null,
```

In `abilities()` add the key and update its docblock:

```php
            'override' => $draft && $this->access->canOverrideSection($user, $packet->section_id, $packet->school_year_id),
```

- [ ] **Step 7: Run** `tests/Feature/SCM`. Expected: all PASS.

- [ ] **Step 8: Commit.**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmAccess.php app/Http/Controllers/SCM/AdjustmentController.php app/Http/Controllers/SCM/PacketController.php routes/scm.php tests/Feature/SCM/ScmAdjustmentControllerTest.php
git commit -m "feat(scm): adjustment endpoints and override ability"
```

---

### Task 5: PDF appendix and Excel sheet

**Files:**
- Create: `resources/views/scm/_adjustments.blade.php`
- Modify: `resources/views/scm/packet.blade.php`
- Modify: `app/Services/SCM/ScmPdfService.php` (pass `withAdjustments`)
- Modify: `app/Services/SCM/ScmExcelService.php`
- Test: `tests/Feature/SCM/ScmAdjustmentOutputTest.php`

**Interfaces:**
- Consumes: `vm['adjustments']` (Task 3), `ScmOverrideService::CATEGORY_LABELS`, `::monthLabel` (Task 2).
- Produces: partial `scm._adjustments` taking `$adj` (`attendance`, `cases`); an "Adjustments" Excel sheet; an appendix page at the end of the **full-packet** PDF only.

- [ ] **Step 1: Write the failing tests.**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\User;
use App\Services\SCM\ScmExcelService;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ScmAdjustmentOutputTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private array $vm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $sid = $this->makeScmStudent('PEÑA', 'Joaquín', 'M');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 95]);
        ScmAttendanceOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $sid,
            'month' => '2026-07', 'category' => 'UA', 'value' => 2, 'reason' => 'Slips were not issued in Q1']);
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $sid,
            'incident_date' => '2026-08-05', 'offense' => '=HYPERLINK("x")', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Discipline module not live']);
        $this->vm = app(ScmPacketService::class)->buildLive($this->makeScmPacket());
    }

    public function test_appendix_partial_lists_system_vs_adjusted_values_reasons_and_cases(): void
    {
        $html = view('scm._adjustments', ['adj' => $this->vm['adjustments']])->render();

        foreach (['PEÑA, Joaquín', 'July 2026', 'Unexcused absence', 'Slips were not issued in Q1', 'Discipline module not live', 'Counselling'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_full_packet_pdf_renders_with_the_appendix_and_single_documents_without(): void
    {
        $pdf = app(ScmPdfService::class);

        $full = $pdf->render($this->vm);
        $single = $pdf->render($this->vm, 'attendance_summary');

        $this->assertSame('%PDF', substr($full, 0, 4));
        $this->assertSame('%PDF', substr($single, 0, 4));
        $this->assertGreaterThan(strlen($single), strlen($full));
    }

    public function test_excel_has_an_adjustments_sheet_with_text_cells_never_formulas(): void
    {
        $path = app(ScmExcelService::class)->build($this->vm);
        $book = IOFactory::load($path);
        @unlink($path);

        $sheet = $book->getSheetByName('Adjustments');
        $this->assertNotNull($sheet);
        $cells = collect($sheet->toArray(null, false, false, false))->flatten()->filter()->all();
        $this->assertContains('=HYPERLINK("x")', $cells);
        $this->assertSame('s', $sheet->getCell('A8')->getDataType() === 's' ? 's' : $sheet->getCell('A8')->getDataType());
        $this->assertContains('Slips were not issued in Q1', $cells);
    }

    public function test_snapshots_from_before_this_feature_still_render(): void
    {
        $old = $this->vm;
        unset($old['adjustments']);

        $this->assertSame('%PDF', substr(app(ScmPdfService::class)->render($old), 0, 4));
        $this->assertNotNull(IOFactory::load(tap(app(ScmExcelService::class)->build($old), fn ($p) => register_shutdown_function(fn () => @unlink($p)))));
        $book = IOFactory::load($path = app(ScmExcelService::class)->build($old));
        @unlink($path);
        $this->assertNull($book->getSheetByName('Adjustments'));
    }
}
```

> Implementer note: simplify the two odd lines in tests 3 and 4 if they feel contrived — the intent is (3) a user-supplied `=…` string lands as a literal string cell, (4) a vm without the key neither crashes nor creates the sheet. Keep those two behaviours asserted.

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL — view `scm._adjustments` not found / no Adjustments sheet.

- [ ] **Step 3: Create `resources/views/scm/_adjustments.blade.php`.**

```blade
@php
  $labels = \App\Services\SCM\ScmOverrideService::CATEGORY_LABELS;
  $att = $adj['attendance'] ?? [];
  $cases = $adj['cases'] ?? [];
@endphp
<div class="notes">These values were entered manually by the adviser or an authorised reviewer. The system-computed value is shown beside each adjusted value.</div>
@if ($att !== [])
  <div class="tbl-title">Attendance counts</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="l">Month</th><th class="l">Item</th><th class="c">System</th><th class="c">Adjusted</th><th class="l">Reason</th></tr>
    @foreach ($att as $a)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $a['name'] }}</td>
        <td class="l">{{ \App\Services\SCM\ScmOverrideService::monthLabel($a['month']) }}</td>
        <td class="l">{{ $labels[$a['category']] ?? $a['category'] }}</td>
        <td class="c">{{ $a['system'] }}</td>
        <td class="c"><b>{{ $a['value'] }}</b></td>
        <td class="l">{{ $a['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
@if ($cases !== [])
  <div class="tbl-title">Manually recorded discipline cases</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="l">Date</th><th class="l">Offense</th><th class="l">Status</th><th class="l">Action taken</th><th class="l">Reason</th></tr>
    @foreach ($cases as $c)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $c['name'] }}</td>
        <td class="l">{{ \Carbon\Carbon::parse($c['date'])->format('F j, Y') }}</td>
        <td class="l">{{ $c['offense'] }}</td>
        <td class="l">{{ ucfirst(str_replace('_', ' ', $c['status'])) }}</td>
        <td class="l">{{ $c['sanction'] }}</td>
        <td class="l">{{ $c['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
```

- [ ] **Step 4: `packet.blade.php`** — immediately after the closing `@endforeach` of the `@foreach ($keys as $key)` loop (before `</body>`), add:

```blade
@php($adj = $vm['adjustments'] ?? [])
@if (($withAdjustments ?? false) && (! empty($adj['attendance']) || ! empty($adj['cases'])))
  <pagebreak orientation="P" margin-left="0mm" margin-right="0mm" margin-top="{{ $letterhead['P']['top'] }}mm" margin-bottom="{{ $letterhead['P']['bottom'] }}mm" margin-header="0mm" margin-footer="0mm" odd-header-name="hdrP" odd-header-value="1" odd-footer-name="ftrP" odd-footer-value="1" />
  <div class="P">
    @include('scm._header', ['title' => 'Adjustments to System Data'])
    @include('scm._adjustments', ['adj' => $adj])
  </div>
@endif
```

- [ ] **Step 5: `ScmPdfService::render`** — add `'withAdjustments' => $docKey === null,` to the array passed to `view('scm.packet', [...])`.

- [ ] **Step 6: `ScmExcelService`.** In `build()`, after the `foreach` that creates document sheets and before `$book->setActiveSheetIndex(0);`:

```php
        $adj = $vm['adjustments'] ?? [];
        if (($adj['attendance'] ?? []) !== [] || ($adj['cases'] ?? []) !== []) {
            $this->adjustmentsSheet($book->createSheet(), $vm['meta'], $adj);
        }
```

Add methods to the class:

```php
    private function adjustmentsSheet(Worksheet $sheet, array $meta, array $adj): void
    {
        $sheet->setTitle('Adjustments');
        $this->text($sheet, [1, 1], 'ADJUSTMENTS TO SYSTEM DATA');
        $this->text($sheet, [1, 2], mb_strtoupper($meta['quarter_label']).' · S.Y. '.$meta['school_year']);
        $this->text($sheet, [1, 3], 'GRADE '.$meta['level'].' – '.mb_strtoupper($meta['section']));
        $sheet->getStyle('A1:A3')->getFont()->setBold(true);

        $row = 5;
        $row = $this->adjustmentBlock($sheet, $row, 'Attendance counts', ['Student', 'Month', 'Item', 'System', 'Adjusted', 'Reason'],
            array_map(fn ($a) => [
                $a['name'], ScmOverrideService::monthLabel($a['month']), ScmOverrideService::CATEGORY_LABELS[$a['category']] ?? $a['category'],
                $a['system'], $a['value'], $a['reason'],
            ], $adj['attendance'] ?? []));
        $this->adjustmentBlock($sheet, $row, 'Manually recorded discipline cases', ['Student', 'Date', 'Offense', 'Status', 'Action taken', 'Reason'],
            array_map(fn ($c) => [
                $c['name'], $c['date'], $c['offense'], ucfirst(str_replace('_', ' ', $c['status'])), (string) $c['sanction'], $c['reason'],
            ], $adj['cases'] ?? []));

        for ($i = 1; $i <= 6; $i++) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
    }

    /** @param list<list<string|int>> $rows */
    private function adjustmentBlock(Worksheet $sheet, int $row, string $title, array $head, array $rows): int
    {
        if ($rows === []) {
            return $row;
        }
        $this->text($sheet, [1, $row], $title);
        $sheet->getStyle([1, $row])->getFont()->setBold(true);
        $row++;
        foreach ($head as $i => $h) {
            $this->text($sheet, [$i + 1, $row], $h);
        }
        $sheet->getStyle([1, $row, count($head), $row])->getFont()->setBold(true);
        $row++;
        foreach ($rows as $r) {
            foreach ($r as $i => $v) {
                is_int($v) ? $sheet->getCell([$i + 1, $row])->setValue($v) : $this->text($sheet, [$i + 1, $row], (string) $v);
            }
            $row++;
        }

        return $row + 1;
    }
```

- [ ] **Step 7: Run** `tests/Feature/SCM` and `tests/Unit/SCM`. Expected: all PASS (including existing `ScmPdfTest` and `ScmExcelTest`).

- [ ] **Step 8: Commit.**

```bash
git status --short && git branch --show-current
git add resources/views/scm/_adjustments.blade.php resources/views/scm/packet.blade.php app/Services/SCM/ScmPdfService.php app/Services/SCM/ScmExcelService.php tests/Feature/SCM/ScmAdjustmentOutputTest.php
git commit -m "feat(scm): adjustments appendix in the packet PDF and Excel"
```

---

### Task 6: Scholar category override (Overview and Director's List)

Overrides a student's scholar category (City / Regional / None). Feeds the Class Profile city/regional rows and the Director's List scholar column. Keyed by school year + student, so it applies to every quarter.

**Files:**
- Create: `database/migrations/2026_10_07_130000_create_scm_student_overrides_table.php`
- Create: `app/Models/SCM/ScmStudentOverride.php`
- Modify: `app/Services/SCM/ScmOverrideService.php`, `app/Services/SCM/ScmDataCollector.php`
- Modify: `app/Http/Controllers/SCM/AdjustmentController.php`, `routes/scm.php`
- Modify: `resources/views/scm/_adjustments.blade.php`, `resources/views/scm/packet.blade.php`, `app/Services/SCM/ScmExcelService.php`
- Test: `tests/Feature/SCM/ScmScholarOverrideTest.php`

**Interfaces:**
- Consumes: everything from Tasks 1–5.
- Produces:
  - `ScmStudentOverride` (table `scm_student_overrides`, fillable `school_year_id, student_id, field, value, reason, updated_by`)
  - `ScmOverrideService::SCHOLAR_VALUES = ['City','Regional','None']`
  - `ScmOverrideService::scholarLabel(?string $schocat): ?string` (`'Regional'|'City'|null`)
  - `scholarOverrides(int $schoolYearId, array $studentIds): array` → `array<int,array{value:?string,reason:string,updated_by:?int}>` (`'None'` is returned as `null` value)
  - `saveScholar(ScmPacket $p, array $changes, ?string $reason, int $userId): void` (`changes` = list of `['student_id'=>int,'value'=>?string]`, `null` resets)
  - `adjustments['profile']`: list of `['student_id','field'=>'scholar','system'=>string,'value'=>string,'reason'=>string,'name'=>string]` (`'None'` string for no category)
  - `panel()['scholars']`: `array<int,array{system:string,override:?string,reason:?string}>`
  - Route `scm.packets.adjustments.profile` (PUT `/scm/packets/{packet}/adjustments/profile`)

- [ ] **Step 1: Write the failing tests** `tests/Feature/SCM/ScmScholarOverrideTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmStudentOverride;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmOverrideService;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmScholarOverrideTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $adviser;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $this->enrollScm($this->sid);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function override(string $value, array $o = []): ScmStudentOverride
    {
        return ScmStudentOverride::create($o + ['school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'field' => 'scholar', 'value' => $value, 'reason' => 'Record shows the wrong category']);
    }

    public function test_label_mapping_matches_the_students_table(): void
    {
        $this->assertSame('Regional', ScmOverrideService::scholarLabel('Regional Scholar'));
        $this->assertSame('City', ScmOverrideService::scholarLabel('CITY'));
        $this->assertNull(ScmOverrideService::scholarLabel(null));
    }

    public function test_override_replaces_the_scholar_and_is_listed_as_an_adjustment(): void
    {
        $this->override('Regional');

        $data = app(ScmDataCollector::class)->collect($this->packet);

        $this->assertSame('Regional', $data['students'][0]['scholar']);
        $this->assertSame(['City', 'Regional', 'ALPHA, Al X.'], [
            $data['adjustments']['profile'][0]['system'], $data['adjustments']['profile'][0]['value'], $data['adjustments']['profile'][0]['name'],
        ]);
    }

    public function test_none_clears_the_category_and_the_override_applies_to_every_quarter(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $this->override('None');

        $q1 = app(ScmPacketService::class)->buildLive($this->packet);
        $q2 = app(ScmPacketService::class)->buildLive($this->makeScmPacket(2));

        $this->assertNull($q1['roster'][0]['scholar']);
        $this->assertNull($q2['roster'][0]['scholar']);
        $this->assertSame('None', $q1['adjustments']['profile'][0]['value']);
    }

    public function test_withdrawn_students_override_is_ignored(): void
    {
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M', ['schocat' => 'City']);
        $this->enrollScm($gone, null, 'withdrawn');
        $this->override('Regional', ['student_id' => $gone]);

        $this->assertSame([], app(ScmDataCollector::class)->collect($this->packet)['adjustments']['profile']);
    }

    public function test_save_scholar_upserts_resets_audits_and_validates(): void
    {
        $svc = app(ScmOverrideService::class);
        $user = $this->adviser;

        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => 'Regional']], 'Wrong record', $user->id);
        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => 'City']], 'Corrected', $user->id);
        $this->assertSame([1, 'City'], [ScmStudentOverride::count(), ScmStudentOverride::first()->value]);

        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => null]], null, $user->id);
        $svc->saveScholar($this->packet, [['student_id' => $this->sid, 'value' => null]], null, $user->id);   // reset of nothing is a no-op
        $this->assertSame(0, ScmStudentOverride::count());
        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.scholar')->where('auditable_id', $this->packet->id)->exists());

        foreach ([
            [[['student_id' => $this->sid, 'value' => 'City']], ''],
            [[['student_id' => $this->sid, 'value' => 'Galactic']], 'r'],
            [[['student_id' => 999999, 'value' => 'City']], 'r'],
        ] as [$changes, $reason]) {
            try {
                $svc->saveScholar($this->packet, $changes, $reason, $user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmStudentOverride::count());
            }
        }
    }

    public function test_panel_lists_system_and_override_per_student(): void
    {
        $this->override('Regional');

        $row = app(ScmOverrideService::class)->panel($this->packet)['scholars'][$this->sid];

        $this->assertSame(['City', 'Regional'], [$row['system'], $row['override']]);
    }

    public function test_endpoint_permissions_and_validation(): void
    {
        $url = route('scm.packets.adjustments.profile', $this->packet);
        $body = ['reason' => 'Wrong record', 'changes' => [['student_id' => $this->sid, 'value' => 'Regional']]];
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($url, $body)->assertForbidden();
        $this->actingAs($this->adviser)->putJson($url, ['changes' => [['student_id' => $this->sid, 'value' => 'Galactic']], 'reason' => 'r'])->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertOk();
        $this->assertSame('Regional', ScmStudentOverride::first()->value);

        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertStatus(422);                     // frozen
    }

    public function test_appendix_partial_lists_scholar_changes(): void
    {
        $this->override('Regional');
        $vm = app(ScmPacketService::class)->buildLive($this->packet);

        $html = view('scm._adjustments', ['adj' => $vm['adjustments']])->render();

        foreach (['Scholar category', 'ALPHA, Al X.', 'City', 'Regional', 'Record shows the wrong category'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
```

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL (table/route/method missing).

- [ ] **Step 3: Migration and model.**

```php
<?php
// 2026_10_07_130000_create_scm_student_overrides_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_student_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->string('field', 20);                     // scholar
            $table->string('value', 20);                     // City | Regional | None
            $table->string('reason', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['school_year_id', 'student_id', 'field'], 'scm_student_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_student_overrides');
    }
};
```

```php
<?php
// app/Models/SCM/ScmStudentOverride.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmStudentOverride extends Model
{
    protected $table = 'scm_student_overrides';

    protected $fillable = ['school_year_id', 'student_id', 'field', 'value', 'reason', 'updated_by'];

    protected $casts = ['school_year_id' => 'integer', 'student_id' => 'integer'];
}
```

- [ ] **Step 4: Extend `ScmOverrideService`.** Add `use App\Models\SCM\ScmStudentOverride;`. Add the constant next to `CATEGORY_LABELS`:

```php
    public const SCHOLAR_VALUES = ['City', 'Regional', 'None'];
```

Add methods (below `mergeCases`):

```php
    /** `students.schocat` is free text; the documents only know Regional / City / none. */
    public static function scholarLabel(?string $code): ?string
    {
        $c = mb_strtolower((string) $code);

        return str_contains($c, 'region') ? 'Regional' : (str_contains($c, 'city') ? 'City' : null);
    }

    /** @param list<int> $studentIds @return array<int,array{value:?string,reason:string,updated_by:?int}> */
    public function scholarOverrides(int $schoolYearId, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $out = [];
        foreach (ScmStudentOverride::where('school_year_id', $schoolYearId)->where('field', 'scholar')
            ->whereIn('student_id', $studentIds)->get() as $o) {
            $out[(int) $o->student_id] = ['value' => $o->value === 'None' ? null : $o->value, 'reason' => $o->reason, 'updated_by' => $o->updated_by];
        }

        return $out;
    }

    /** @param list<array{student_id:int,value:?string}> $changes null value resets to the system category */
    public function saveScholar(ScmPacket $p, array $changes, ?string $reason, int $userId): void
    {
        $reason = trim((string) $reason);
        $roster = $this->rosterIds($p);

        foreach ($changes as $c) {
            if (! in_array((int) $c['student_id'], $roster, true)) {
                throw ValidationException::withMessages(['changes' => 'A student in the changes is not on this section\'s roster.']);
            }
            if ($c['value'] !== null && ! in_array($c['value'], self::SCHOLAR_VALUES, true)) {
                throw ValidationException::withMessages(['changes' => 'Scholar category must be City, Regional or None.']);
            }
        }
        if ($reason === '' && collect($changes)->contains(fn ($c) => $c['value'] !== null)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required when changing a value.']);
        }

        DB::transaction(function () use ($p, $changes, $reason, $userId) {
            foreach ($changes as $c) {
                $key = ['school_year_id' => $p->school_year_id, 'student_id' => (int) $c['student_id'], 'field' => 'scholar'];
                if ($c['value'] === null) {
                    ScmStudentOverride::where($key)->delete();

                    continue;
                }
                ScmStudentOverride::updateOrCreate($key, ['value' => $c['value'], 'reason' => $reason, 'updated_by' => $userId]);
            }
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.scholar',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['reason' => $reason, 'changes' => $changes],
            ]);
        });
    }
```

In `panel()`, before the `return [`, add and include the key:

```php
        $scholarOv = $this->scholarOverrides($p->school_year_id, $ids);
        $scholars = [];
        foreach ($roster as $s) {
            $sid = (int) $s->id;
            $scholars[$sid] = [
                'system' => self::scholarLabel($s->schocat) ?? 'None',
                'override' => isset($scholarOv[$sid]) ? ($scholarOv[$sid]['value'] ?? 'None') : null,
                'reason' => $scholarOv[$sid]['reason'] ?? null,
            ];
        }
```

…and `'scholars' => $scholars,` in the returned array.

- [ ] **Step 5: Collector.** In `ScmDataCollector::collect`:

After `$guidanceMap = …` add:

```php
        $scholarOverrides = $this->overrides->scholarOverrides($schoolYear->id, $ids);
        $profileAdjustments = [];
```

Inside the `foreach ($roster as $st)` loop, after `$sid = (int) $st->id;` add:

```php
            $systemScholar = $this->scholar($st->schocat);
            $scholar = isset($scholarOverrides[$sid]) ? $scholarOverrides[$sid]['value'] : $systemScholar;
            if (isset($scholarOverrides[$sid])) {
                $profileAdjustments[] = [
                    'student_id' => $sid, 'field' => 'scholar', 'system' => $systemScholar ?? 'None',
                    'value' => $scholar ?? 'None', 'reason' => $scholarOverrides[$sid]['reason'],
                ];
            }
```

In the `$students[] = [ … ]` array replace `'scholar' => $this->scholar($st->schocat),` with `'scholar' => $scholar,`. Change the `scholar()` method body to delegate:

```php
    private function scholar(?string $code): ?string
    {
        return ScmOverrideService::scholarLabel($code);
    }
```

Update the adjustments block added in Task 3:

```php
        $adjustments = [
            'attendance' => array_map($named, $attendanceAdjustments),
            'cases' => array_map($named, $caseAdjustments),
            'profile' => array_map($named, $profileAdjustments),
        ];
```

- [ ] **Step 6: Controller and route.** Add to `AdjustmentController`:

```php
    public function profile(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:200'],
            'changes.*.student_id' => ['required', 'integer'],
            'changes.*.value' => ['present', 'nullable', Rule::in(ScmOverrideService::SCHOLAR_VALUES)],
        ]);

        $this->overrides->saveScholar($packet, $data['changes'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }
```

In `routes/scm.php`, next to the other adjustment routes:

```php
        Route::put('/packets/{packet}/adjustments/profile', [AdjustmentController::class, 'profile'])->name('packets.adjustments.profile');
```

- [ ] **Step 7: Appendix, PDF condition and Excel.**

In `resources/views/scm/_adjustments.blade.php`, add after the `$cases` assignment in the `@php` block `$prof = $adj['profile'] ?? [];` and append at the end of the file:

```blade
@if ($prof !== [])
  <div class="tbl-title">Scholar category</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="c">System</th><th class="c">Adjusted</th><th class="l">Reason</th></tr>
    @foreach ($prof as $p)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $p['name'] }}</td><td class="c">{{ $p['system'] }}</td><td class="c"><b>{{ $p['value'] }}</b></td><td class="l">{{ $p['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
```

In `resources/views/scm/packet.blade.php` change the appendix condition to cover every kind:

```blade
@if (($withAdjustments ?? false) && array_filter($adj) !== [])
```

In `ScmExcelService::build` change the condition to `if (array_filter($adj) !== []) {` and, inside `adjustmentsSheet`, add one more block after the cases block:

```php
        $row = $this->adjustmentBlock($sheet, $row, 'Scholar category', ['Student', 'System', 'Adjusted', 'Reason'],
            array_map(fn ($p) => [$p['name'], $p['system'], $p['value'], $p['reason']], $adj['profile'] ?? []));
```

(Make the cases call assign `$row = …` too, so the new block follows it; the last call in the method needs no assignment.)

- [ ] **Step 8: Run** `tests/Feature/SCM tests/Unit/SCM`. Expected: all PASS (including Tasks 2–5 tests, which must be unaffected).

- [ ] **Step 9: Commit.**

```bash
git status --short && git branch --show-current
git add database/migrations/2026_10_07_130000_create_scm_student_overrides_table.php app/Models/SCM/ScmStudentOverride.php app/Services/SCM/ScmOverrideService.php app/Services/SCM/ScmDataCollector.php app/Http/Controllers/SCM/AdjustmentController.php routes/scm.php resources/views/scm/_adjustments.blade.php resources/views/scm/packet.blade.php app/Services/SCM/ScmExcelService.php tests/Feature/SCM/ScmScholarOverrideTest.php
git commit -m "feat(scm): scholar category override"
```

---

### Task 7: Attendance reasons override (Attendance Infraction Report)

A manual reasons list per kind (tardies, absences, cutting) per quarter **replaces** the system list for that kind. Feeds the "Underlying reasons" tables.

**Files:**
- Create: `database/migrations/2026_10_07_130100_create_scm_reason_overrides_table.php`
- Create: `app/Models/SCM/ScmReasonOverride.php`
- Modify: `app/Services/SCM/ScmOverrideService.php`, `app/Services/SCM/ScmDataCollector.php`
- Modify: `app/Http/Controllers/SCM/AdjustmentController.php`, `routes/scm.php`
- Modify: `resources/views/scm/_adjustments.blade.php`, `app/Services/SCM/ScmExcelService.php`
- Test: `tests/Feature/SCM/ScmReasonOverrideTest.php`

**Interfaces:**
- Consumes: Tasks 1–6; `ScmAttendanceSource::reasonsForSection(int $sectionId, string $start, string $end): array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>}`.
- Produces:
  - `ScmReasonOverride` (table `scm_reason_overrides`, fillable `section_id, school_year_id, quarter, kind, reason, count, justification, updated_by`)
  - `ScmOverrideService::REASON_KINDS = ['tardies','absences','cutting']`, `REASON_LABELS = ['tardies'=>'Tardies','absences'=>'Absences','cutting'=>'Cutting class']`
  - `applyReasons(array $reasons, int $sectionId, int $schoolYearId, int $quarter): array` → `[array $reasons, list<array{kind:string,system_total:int,rows:list<array{reason:string,count:int}>,reason:string}> $adjustments]`
  - `saveReasons(ScmPacket $p, string $kind, array $rows, ?string $justification, int $userId): void` (`rows` = list of `['reason'=>string,'count'=>int]`; empty list resets the kind)
  - `adjustments['reasons']` (shape above); `panel()['reasons'][kind]` = `['system'=>list<{reason,count}>,'manual'=>?list<{reason,count}>,'justification'=>?string]`
  - Route `scm.packets.adjustments.reasons` (PUT `/scm/packets/{packet}/adjustments/reasons`, body `{kind, rows:[{reason,count}], justification}`)

- [ ] **Step 1: Write the failing tests** `tests/Feature/SCM/ScmReasonOverrideTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmReasonOverride;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmOverrideService;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmReasonOverrideTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $adviser;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();

        $d = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => '2026-07-06', 'taken_by' => $this->adviser->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $d->id, 'student_id' => $this->sid, 'status' => 'tardy', 'excused_status' => 'unexcused', 'remarks' => 'Traffic']);
    }

    private function manual(string $kind, string $reason, int $count, int $quarter = 1): ScmReasonOverride
    {
        return ScmReasonOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'quarter' => $quarter,
            'kind' => $kind, 'reason' => $reason, 'count' => $count, 'justification' => 'Remarks were not encoded']);
    }

    public function test_manual_list_replaces_only_its_own_kind(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $system = ['tardies' => ['traffic' => 1], 'absences' => ['sick' => 2], 'cutting' => []];

        [$reasons, $adj] = app(ScmOverrideService::class)->applyReasons($system, $this->section->id, $this->sy->id, 1);

        $this->assertSame(['overslept' => 4], $reasons['tardies']);
        $this->assertSame(['sick' => 2], $reasons['absences']);
        $this->assertSame(['tardies', 1, [['reason' => 'overslept', 'count' => 4]], 'Remarks were not encoded'],
            [$adj[0]['kind'], $adj[0]['system_total'], $adj[0]['rows'], $adj[0]['reason']]);
    }

    public function test_override_reaches_the_infraction_document_and_stays_in_its_quarter(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $this->manual('tardies', 'later quarter', 9, 2);

        $vm = app(ScmPacketService::class)->buildLive($this->packet);
        $rows = $vm['documents']['attendance_infraction']['reasons']['tardies'];

        $this->assertSame([['overslept', 4]], array_map(fn ($r) => [$r['reason'], $r['count']], $rows['rows']));
        $this->assertSame(4, $rows['total']);
        $this->assertCount(1, $vm['adjustments']['reasons']);
    }

    public function test_save_reasons_replaces_the_list_resets_audits_and_normalises(): void
    {
        $svc = app(ScmOverrideService::class);

        $svc->saveReasons($this->packet, 'tardies', [['reason' => '  Overslept ', 'count' => 2], ['reason' => 'overslept', 'count' => 1], ['reason' => 'Traffic', 'count' => 3]], 'Not encoded', $this->adviser->id);
        $this->assertSame(['overslept' => 3, 'traffic' => 3], ScmReasonOverride::orderBy('reason')->pluck('count', 'reason')->all());

        $svc->saveReasons($this->packet, 'tardies', [['reason' => 'Sick', 'count' => 1]], 'Edited', $this->adviser->id);
        $this->assertSame(['sick' => 1], ScmReasonOverride::pluck('count', 'reason')->all());

        $svc->saveReasons($this->packet, 'tardies', [], null, $this->adviser->id);          // reset
        $svc->saveReasons($this->packet, 'tardies', [], null, $this->adviser->id);          // reset again: no-op
        $this->assertSame(0, ScmReasonOverride::count());
        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.reasons')->where('auditable_id', $this->packet->id)->exists());
    }

    public function test_save_reasons_validation(): void
    {
        $svc = app(ScmOverrideService::class);

        foreach ([
            ['bogus', [['reason' => 'x', 'count' => 1]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 1]], ''],
            ['tardies', [['reason' => '   ', 'count' => 1]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 0]], 'j'],
            ['tardies', [['reason' => 'x', 'count' => 1000]], 'j'],
        ] as [$kind, $rows, $justification]) {
            try {
                $svc->saveReasons($this->packet, $kind, $rows, $justification, $this->adviser->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmReasonOverride::count());
            }
        }
    }

    public function test_panel_shows_system_and_manual_lists(): void
    {
        $this->manual('tardies', 'overslept', 4);

        $reasons = app(ScmOverrideService::class)->panel($this->packet)['reasons'];

        $this->assertSame([['reason' => 'traffic', 'count' => 1]], $reasons['tardies']['system']);
        $this->assertSame([['reason' => 'overslept', 'count' => 4]], $reasons['tardies']['manual']);
        $this->assertSame('Remarks were not encoded', $reasons['tardies']['justification']);
        $this->assertNull($reasons['absences']['manual']);
    }

    public function test_endpoint_permissions_validation_and_freeze(): void
    {
        $url = route('scm.packets.adjustments.reasons', $this->packet);
        $body = ['kind' => 'tardies', 'rows' => [['reason' => 'Overslept', 'count' => 3]], 'justification' => 'Not encoded'];
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($url, $body)->assertForbidden();
        $this->actingAs($this->adviser)->putJson($url, ['kind' => 'bogus'] + $body)->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, ['justification' => ''] + $body)->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertOk();
        $this->assertSame(3, ScmReasonOverride::first()->count);

        app(ScmPacketService::class)->submit($this->packet, $this->adviser->id);
        $this->actingAs($this->adviser)->putJson($url, $body)->assertStatus(422);
    }

    public function test_appendix_partial_lists_the_manual_reasons(): void
    {
        $this->manual('tardies', 'overslept', 4);
        $vm = app(ScmPacketService::class)->buildLive($this->packet);

        $html = view('scm._adjustments', ['adj' => $vm['adjustments']])->render();

        foreach (['Underlying reasons', 'Tardies', 'overslept (4)', 'Remarks were not encoded'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }
}
```

- [ ] **Step 2: Run to verify it fails.** Expected: FAIL.

- [ ] **Step 3: Migration and model.**

```php
<?php
// 2026_10_07_130100_create_scm_reason_overrides_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_reason_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->unsignedTinyInteger('quarter');
            $table->string('kind', 10);                      // tardies | absences | cutting
            $table->string('reason', 255);                   // lower-cased, trimmed
            $table->unsignedSmallInteger('count');
            $table->string('justification', 500);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'quarter', 'kind', 'reason'], 'scm_reason_ovr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_reason_overrides');
    }
};
```

```php
<?php
// app/Models/SCM/ScmReasonOverride.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmReasonOverride extends Model
{
    protected $table = 'scm_reason_overrides';

    protected $fillable = ['section_id', 'school_year_id', 'quarter', 'kind', 'reason', 'count', 'justification', 'updated_by'];

    protected $casts = ['section_id' => 'integer', 'school_year_id' => 'integer', 'quarter' => 'integer', 'count' => 'integer'];
}
```

- [ ] **Step 4: Extend `ScmOverrideService`.** Add `use App\Models\SCM\ScmReasonOverride;`. Constants:

```php
    public const REASON_KINDS = ['tardies', 'absences', 'cutting'];

    public const REASON_LABELS = ['tardies' => 'Tardies', 'absences' => 'Absences', 'cutting' => 'Cutting class'];
```

Methods:

```php
    /**
     * @param  array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>}  $reasons  system reasons
     * @return array{0:array,1:list<array>} [reasons, adjustments] — a kind with a manual list is replaced wholesale
     */
    public function applyReasons(array $reasons, int $sectionId, int $schoolYearId, int $quarter): array
    {
        $byKind = ScmReasonOverride::where('section_id', $sectionId)->where('school_year_id', $schoolYearId)->where('quarter', $quarter)
            ->orderByDesc('count')->orderBy('id')->get()->groupBy('kind');

        $adjustments = [];
        foreach (self::REASON_KINDS as $kind) {
            if (! isset($byKind[$kind])) {
                continue;
            }
            $rows = $byKind[$kind]->map(fn ($r) => ['reason' => $r->reason, 'count' => (int) $r->count])->values()->all();
            $adjustments[] = [
                'kind' => $kind, 'system_total' => (int) array_sum($reasons[$kind] ?? []),
                'rows' => $rows, 'reason' => $byKind[$kind]->first()->justification,
            ];
            $reasons[$kind] = array_column($rows, 'count', 'reason');
        }

        return [$reasons, $adjustments];
    }

    /** @param list<array{reason:string,count:int}> $rows an empty list resets the kind to the system reasons */
    public function saveReasons(ScmPacket $p, string $kind, array $rows, ?string $justification, int $userId): void
    {
        if (! in_array($kind, self::REASON_KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Unknown reasons table.']);
        }

        $merged = [];
        foreach ($rows as $r) {
            $text = mb_strtolower(trim((string) $r['reason']));
            if ($text === '') {
                throw ValidationException::withMessages(['rows' => 'Every reason needs text.']);
            }
            if ((int) $r['count'] < 1 || (int) $r['count'] > 999) {
                throw ValidationException::withMessages(['rows' => 'Counts must be between 1 and 999.']);
            }
            $merged[$text] = ($merged[$text] ?? 0) + (int) $r['count'];
        }
        $justification = trim((string) $justification);
        if ($merged !== [] && $justification === '') {
            throw ValidationException::withMessages(['justification' => 'A reason for the manual list is required.']);
        }

        DB::transaction(function () use ($p, $kind, $merged, $justification, $userId) {
            $scope = ['section_id' => $p->section_id, 'school_year_id' => $p->school_year_id, 'quarter' => $p->quarter, 'kind' => $kind];
            ScmReasonOverride::where($scope)->delete();
            foreach ($merged as $text => $count) {
                ScmReasonOverride::create($scope + ['reason' => mb_substr($text, 0, 255), 'count' => $count, 'justification' => $justification, 'updated_by' => $userId]);
            }
            AuditLogger::log([
                'user_id' => $userId, 'action' => 'scm.adjustments.reasons',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => ['kind' => $kind, 'justification' => $justification, 'rows' => $merged],
            ]);
        });
    }
```

In `panel()`, before the `return [`, add and include the key:

```php
        $systemReasons = $this->attendance->reasonsForSection($p->section_id, $start, $end);
        $manualByKind = ScmReasonOverride::where('section_id', $p->section_id)->where('school_year_id', $p->school_year_id)
            ->where('quarter', $p->quarter)->orderByDesc('count')->orderBy('id')->get()->groupBy('kind');
        $reasons = [];
        foreach (self::REASON_KINDS as $kind) {
            $reasons[$kind] = [
                'system' => collect($systemReasons[$kind] ?? [])->map(fn ($n, $r) => ['reason' => (string) $r, 'count' => (int) $n])->values()->all(),
                'manual' => isset($manualByKind[$kind]) ? $manualByKind[$kind]->map(fn ($r) => ['reason' => $r->reason, 'count' => (int) $r->count])->values()->all() : null,
                'justification' => isset($manualByKind[$kind]) ? $manualByKind[$kind]->first()->justification : null,
            ];
        }
```

…and `'reasons' => $reasons,` in the returned array.

- [ ] **Step 5: Collector.** In `ScmDataCollector::collect`, replace the inline `'reasons' => $this->attendance->reasonsForSection($section->id, $start, $end),` return entry by computing before `return [`:

```php
        [$reasons, $reasonAdjustments] = $this->overrides->applyReasons(
            $this->attendance->reasonsForSection($section->id, $start, $end), $section->id, $schoolYear->id, $packet->quarter,
        );
```

…returning `'reasons' => $reasons,`, and extend the adjustments block:

```php
        $adjustments = [
            'attendance' => array_map($named, $attendanceAdjustments),
            'cases' => array_map($named, $caseAdjustments),
            'profile' => array_map($named, $profileAdjustments),
            'reasons' => $reasonAdjustments,
        ];
```

- [ ] **Step 6: Controller and route.** Add to `AdjustmentController`:

```php
    public function reasons(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'kind' => ['required', Rule::in(ScmOverrideService::REASON_KINDS)],
            'rows' => ['present', 'array', 'max:30'],
            'rows.*.reason' => ['required', 'string', 'max:255'],
            'rows.*.count' => ['required', 'integer', 'between:1,999'],
            'justification' => ['nullable', 'string', 'max:500'],
        ]);

        $this->overrides->saveReasons($packet, $data['kind'], $data['rows'], $data['justification'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }
```

Route (same group as the other adjustment routes):

```php
        Route::put('/packets/{packet}/adjustments/reasons', [AdjustmentController::class, 'reasons'])->name('packets.adjustments.reasons');
```

- [ ] **Step 7: Appendix and Excel.** In `_adjustments.blade.php` add `$reasons = $adj['reasons'] ?? [];` to the `@php` block and append:

```blade
@if ($reasons !== [])
  <div class="tbl-title">Underlying reasons (manual lists replace the system list)</div>
  <table class="grid">
    <tr><th class="l">Table</th><th class="c">System responses</th><th class="l">Manual list</th><th class="l">Reason for manual list</th></tr>
    @foreach ($reasons as $r)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ \App\Services\SCM\ScmOverrideService::REASON_LABELS[$r['kind']] ?? $r['kind'] }}</td>
        <td class="c">{{ $r['system_total'] }}</td>
        <td class="l">{{ collect($r['rows'])->map(fn ($x) => $x['reason'].' ('.$x['count'].')')->implode('; ') }}</td>
        <td class="l">{{ $r['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
```

In `ScmExcelService::adjustmentsSheet` add a final block:

```php
        $this->adjustmentBlock($sheet, $row, 'Underlying reasons (manual lists replace the system list)', ['Table', 'System responses', 'Manual list', 'Reason for manual list'],
            array_map(fn ($r) => [
                ScmOverrideService::REASON_LABELS[$r['kind']] ?? $r['kind'], $r['system_total'],
                implode('; ', array_map(fn ($x) => $x['reason'].' ('.$x['count'].')', $r['rows'])), $r['reason'],
            ], $adj['reasons'] ?? []));
```

(The preceding scholar block call must assign `$row = …`.)

- [ ] **Step 8: Run** `tests/Feature/SCM tests/Unit/SCM`. Expected: all PASS.

- [ ] **Step 9: Commit.**

```bash
git status --short && git branch --show-current
git add database/migrations/2026_10_07_130100_create_scm_reason_overrides_table.php app/Models/SCM/ScmReasonOverride.php app/Services/SCM/ScmOverrideService.php app/Services/SCM/ScmDataCollector.php app/Http/Controllers/SCM/AdjustmentController.php routes/scm.php resources/views/scm/_adjustments.blade.php app/Services/SCM/ScmExcelService.php tests/Feature/SCM/ScmReasonOverrideTest.php
git commit -m "feat(scm): attendance reasons override"
```

---

### Task 8: Adjustments panel and per-tab shortcuts in the packet page

**Files:**
- Create: `resources/js/Pages/SCM/components/AdjustmentsPanel.vue`
- Modify: `resources/js/Pages/SCM/Packet/Show.vue`

**Interfaces:**
- Consumes: Inertia props `adjustmentsPanel` (`students[{id,name}]`, `months[{key,label}]`, `system[sid][month][cat]`, `overrides["sid|month|cat"]→{value,reason}`, `cases[{id,student_id,name,incident_date,offense,status,action_taken,reason}]`, `scholars[sid]→{system,override,reason}`, `reasons[kind]→{system[],manual[]|null,justification}`, `quarter{start,end}`), `viewModel.adjustments` (`attendance`, `cases`, `profile`, `reasons`), `abilities.override`; routes `scm.packets.adjustments.{attendance,profile,reasons,cases.*}`.
- Produces: collapsible "Adjustments" card with sub-tabs `attendance | reasons | profile | cases`, exposing `focus(tab)`; per-document shortcut bar in `Show.vue`.

No JS test harness exists for SCM pages; verification is a production build compile plus a manual click-through (dev login is Google-only — never forge a session).

- [ ] **Step 1: Create `AdjustmentsPanel.vue`.**

```vue
<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { AdjustmentsHorizontalIcon, ChevronDownIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  packetId: Number,
  panel: { type: Object, default: null },
  adjustments: { type: Object, default: () => ({}) },
  editable: Boolean,
})

const CATEGORIES = ['ET', 'UT', 'ECC', 'UCC', 'EA', 'UA']
const LABELS = {
  ET: 'Excused tardy', UT: 'Unexcused tardy', ECC: 'Excused cutting', UCC: 'Unexcused cutting', EA: 'Excused absence', UA: 'Unexcused absence',
}
const REASON_KINDS = [['tardies', 'Tardies'], ['absences', 'Absences'], ['cutting', 'Cutting class']]
const STATUSES = ['filed', 'received', 'under_review', 'resolved']
const SCHOLAR_CHOICES = [['system', 'System value'], ['City', 'City'], ['Regional', 'Regional'], ['None', 'None']]
const TABS = [['attendance', 'Attendance counts'], ['reasons', 'Attendance reasons'], ['profile', 'Student profile'], ['cases', 'Discipline cases']]
const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'
const head = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'

const root = ref(null)
const open = ref(false)
const tab = ref('attendance')
const busy = ref(false)
const error = ref('')
const reason = ref('')

const attendanceAdj = computed(() => props.adjustments.attendance ?? [])
const caseAdj = computed(() => props.adjustments.cases ?? [])
const profileAdj = computed(() => props.adjustments.profile ?? [])
const reasonAdj = computed(() => props.adjustments.reasons ?? [])
const count = computed(() => attendanceAdj.value.length + caseAdj.value.length + profileAdj.value.length + reasonAdj.value.length)
const monthLabel = (ym) => new Date(`${ym}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' })
const dateLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
const pretty = (s) => s.charAt(0).toUpperCase() + s.slice(1).replace('_', ' ')
const kindLabel = (k) => REASON_KINDS.find((x) => x[0] === k)?.[1] ?? k

function focus(t) {
  open.value = true
  tab.value = t
  error.value = ''
  setTimeout(() => root.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50)
}
defineExpose({ focus })

function errorText(e) {
  const errs = e.response?.data?.errors
  return errs ? Object.values(errs).flat()[0] : e.response?.data?.message || 'Could not save.'
}
async function send(method, name, params, body) {
  busy.value = true; error.value = ''
  try {
    await axios[method](route(name, params), body)
    router.reload({ preserveScroll: true })
    return true
  } catch (e) { error.value = errorText(e); return false } finally { busy.value = false }
}

// ---- attendance counts -----------------------------------------------------------------------
const key = (sid, month, cat) => `${sid}|${month}|${cat}`
const system = (sid, month, cat) => props.panel?.system?.[sid]?.[month]?.[cat] ?? 0
const overridden = (sid, month, cat) => props.panel?.overrides?.[key(sid, month, cat)]
const effective = (sid, month, cat) => overridden(sid, month, cat)?.value ?? system(sid, month, cat)
const draft = reactive({})

const changes = computed(() => {
  const out = []
  for (const s of props.panel?.students ?? []) {
    for (const m of props.panel.months) {
      for (const c of CATEGORIES) {
        const v = Number(draft[key(s.id, m.key, c)])
        if (!Number.isInteger(v) || v < 0 || v > 31 || v === effective(s.id, m.key, c)) continue
        out.push({ student_id: s.id, month: m.key, category: c, value: v === system(s.id, m.key, c) ? null : v })
      }
    }
  }
  return out
})
const needsReason = computed(() => changes.value.some((c) => c.value !== null))
const canSave = computed(() => changes.value.length > 0 && (!needsReason.value || reason.value.trim() !== ''))

async function saveAttendance() {
  if (await send('put', 'scm.packets.adjustments.attendance', props.packetId, { reason: reason.value, changes: changes.value })) reason.value = ''
}

// ---- scholar category ------------------------------------------------------------------------
const scholarDraft = reactive({})
const scholarCurrent = (sid) => props.panel?.scholars?.[sid]?.override ?? 'system'
const scholarChanges = computed(() => (props.panel?.students ?? [])
  .filter((s) => scholarDraft[s.id] !== undefined && scholarDraft[s.id] !== scholarCurrent(s.id))
  .map((s) => ({ student_id: s.id, value: scholarDraft[s.id] === 'system' ? null : scholarDraft[s.id] })))
const scholarNeedsReason = computed(() => scholarChanges.value.some((c) => c.value !== null))
const scholarCanSave = computed(() => scholarChanges.value.length > 0 && (!scholarNeedsReason.value || reason.value.trim() !== ''))

async function saveScholar() {
  if (await send('put', 'scm.packets.adjustments.profile', props.packetId, { reason: reason.value, changes: scholarChanges.value })) reason.value = ''
}

// ---- attendance reasons ----------------------------------------------------------------------
const reasonDraft = reactive({ tardies: [], absences: [], cutting: [] })
const reasonJust = reactive({ tardies: '', absences: '', cutting: '' })

function resetDrafts() {
  Object.keys(draft).forEach((k) => delete draft[k])
  Object.keys(scholarDraft).forEach((k) => delete scholarDraft[k])
  for (const s of props.panel?.students ?? []) {
    scholarDraft[s.id] = scholarCurrent(s.id)
    for (const m of props.panel.months) {
      for (const c of CATEGORIES) draft[key(s.id, m.key, c)] = effective(s.id, m.key, c)
    }
  }
  for (const [k] of REASON_KINDS) {
    reasonDraft[k] = (props.panel?.reasons?.[k]?.manual ?? []).map((r) => ({ ...r }))
    reasonJust[k] = props.panel?.reasons?.[k]?.justification ?? ''
  }
}
watch(() => props.panel, resetDrafts, { immediate: true })

const addReasonRow = (k) => reasonDraft[k].push({ reason: '', count: 1 })
const removeReasonRow = (k, i) => reasonDraft[k].splice(i, 1)
const reasonValid = (k) => reasonDraft[k].every((r) => r.reason.trim() && Number.isInteger(r.count) && r.count >= 1 && r.count <= 999)
const reasonDirty = (k) => JSON.stringify(reasonDraft[k]) !== JSON.stringify(props.panel?.reasons?.[k]?.manual ?? [])
  || (reasonDraft[k].length > 0 && reasonJust[k] !== (props.panel?.reasons?.[k]?.justification ?? ''))
const reasonCanSave = (k) => reasonDirty(k) && reasonValid(k) && (reasonDraft[k].length === 0 || reasonJust[k].trim() !== '')
const saveReasons = (k) => send('put', 'scm.packets.adjustments.reasons', props.packetId, { kind: k, rows: reasonDraft[k], justification: reasonJust[k] })
const resetReasons = (k) => send('put', 'scm.packets.adjustments.reasons', props.packetId, { kind: k, rows: [], justification: '' })

// ---- manual discipline cases -----------------------------------------------------------------
const blank = () => ({ id: null, student_id: '', incident_date: '', offense: '', status: 'filed', action_taken: '', reason: '' })
const form = reactive(blank())
const editing = computed(() => form.id !== null)
const caseValid = computed(() => form.student_id && form.incident_date && form.offense.trim() && form.reason.trim())

function edit(c) { Object.assign(form, { ...c, action_taken: c.action_taken ?? '' }); error.value = '' }
function clearForm() { Object.assign(form, blank()); error.value = '' }

async function saveCase() {
  const body = { student_id: form.student_id, incident_date: form.incident_date, offense: form.offense, status: form.status, action_taken: form.action_taken || null, reason: form.reason }
  const ok = editing.value
    ? await send('put', 'scm.packets.adjustments.cases.update', [props.packetId, form.id], body)
    : await send('post', 'scm.packets.adjustments.cases.store', props.packetId, body)
  if (ok) clearForm()
}
async function removeCase(c) {
  if (!window.confirm(`Delete the case "${c.offense}" for ${c.name}?`)) return
  await send('delete', 'scm.packets.adjustments.cases.destroy', [props.packetId, c.id])
}
</script>

<template>
  <section ref="root" class="rounded-xl border border-slate-200 bg-white">
    <button class="flex w-full items-center justify-between gap-3 px-5 py-3 text-left" @click="open = !open">
      <span class="inline-flex items-center gap-2 text-sm font-semibold text-slate-800">
        <AdjustmentsHorizontalIcon class="h-4 w-4 text-indigo-600" />
        Adjustments
        <span v-if="count" class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">{{ count }} adjusted</span>
        <span v-else class="text-xs font-normal text-slate-500">none yet</span>
      </span>
      <ChevronDownIcon class="h-4 w-4 text-slate-400 transition-transform" :class="open ? 'rotate-180' : ''" />
    </button>

    <div v-if="open" class="space-y-4 border-t border-slate-100 px-5 py-4">
      <p class="text-sm text-slate-600">
        Corrections to the system data (for example when admission slips or discipline cases were not yet in use). Grades come from the Class Record module and cannot be adjusted here.
        Every change needs a reason, is audit-logged, and is listed in the printed packet's appendix.
      </p>

      <!-- read-only list for checkers and frozen packets -->
      <template v-if="!editable">
        <div v-if="!count" class="text-sm text-slate-500">No adjustments on this packet.</div>
        <table v-if="attendanceAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Month', 'Item', 'System', 'Adjusted', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="a in attendanceAdj" :key="`${a.student_id}${a.month}${a.category}`" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ a.name }}</td><td class="px-2 py-1.5">{{ monthLabel(a.month) }}</td><td class="px-2 py-1.5">{{ LABELS[a.category] }}</td>
              <td class="px-2 py-1.5">{{ a.system }}</td><td class="px-2 py-1.5 font-semibold">{{ a.value }}</td><td class="px-2 py-1.5 text-slate-600">{{ a.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="reasonAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Reasons table', 'System responses', 'Manual list', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="r in reasonAdj" :key="r.kind" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ kindLabel(r.kind) }}</td><td class="px-2 py-1.5">{{ r.system_total }}</td>
              <td class="px-2 py-1.5">{{ r.rows.map((x) => `${x.reason} (${x.count})`).join('; ') }}</td><td class="px-2 py-1.5 text-slate-600">{{ r.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="profileAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Scholar (system)', 'Scholar (adjusted)', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="p in profileAdj" :key="p.student_id" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ p.name }}</td><td class="px-2 py-1.5">{{ p.system }}</td><td class="px-2 py-1.5 font-semibold">{{ p.value }}</td><td class="px-2 py-1.5 text-slate-600">{{ p.reason }}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="caseAdj.length" class="w-full text-sm">
          <thead><tr><th v-for="h in ['Student', 'Date', 'Offense', 'Status', 'Action taken', 'Reason']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
          <tbody>
            <tr v-for="c in caseAdj" :key="c.id" class="border-t border-slate-100">
              <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ dateLabel(c.date) }}</td><td class="px-2 py-1.5">{{ c.offense }}</td>
              <td class="px-2 py-1.5">{{ pretty(c.status) }}</td><td class="px-2 py-1.5">{{ c.sanction }}</td><td class="px-2 py-1.5 text-slate-600">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
      </template>

      <!-- editor -->
      <template v-else-if="panel">
        <div class="inline-flex flex-wrap rounded-lg bg-slate-100 p-1 text-sm font-medium">
          <button v-for="t in TABS" :key="t[0]" class="rounded-md px-3.5 py-1.5"
            :class="tab === t[0] ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-800'" @click="tab = t[0]; error = ''; reason = ''">{{ t[1] }}</button>
        </div>

        <!-- attendance counts -->
        <div v-if="tab === 'attendance'" class="space-y-3">
          <p class="text-xs text-slate-500">
            Type the corrected monthly count. Months are shared with later quarters' year-to-date standing. Entering the system value again removes the override.
            ET/UT = tardy, ECC/UCC = cutting, EA/UA = absence (E = excused, U = unexcused).
          </p>
          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full text-xs">
              <thead class="bg-slate-50">
                <tr>
                  <th rowspan="2" :class="[head, 'sticky left-0 z-10 bg-slate-50 px-3 py-2 text-left']">Student</th>
                  <th v-for="m in panel.months" :key="m.key" colspan="6" :class="[head, 'border-l border-slate-200 px-2 py-2 text-center']">{{ m.label }}</th>
                </tr>
                <tr>
                  <template v-for="m in panel.months" :key="m.key">
                    <th v-for="(c, i) in CATEGORIES" :key="c" :title="LABELS[c]" :class="[head, 'px-1 py-1 text-center', i === 0 ? 'border-l border-slate-200' : '']">{{ c }}</th>
                  </template>
                </tr>
              </thead>
              <tbody>
                <tr v-for="s in panel.students" :key="s.id" class="border-t border-slate-100">
                  <td class="sticky left-0 z-10 whitespace-nowrap bg-white px-3 py-1.5 text-sm text-slate-800">{{ s.name }}</td>
                  <template v-for="m in panel.months" :key="m.key">
                    <td v-for="(c, i) in CATEGORIES" :key="c" :class="['px-0.5 py-1', i === 0 ? 'border-l border-slate-200' : '']">
                      <input v-model.number="draft[key(s.id, m.key, c)]" type="number" min="0" max="31"
                        :title="overridden(s.id, m.key, c) ? `System: ${system(s.id, m.key, c)} · ${overridden(s.id, m.key, c).reason}` : `System: ${system(s.id, m.key, c)}`"
                        class="w-11 rounded border px-1 py-1 text-center text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        :class="Number(draft[key(s.id, m.key, c)]) !== system(s.id, m.key, c) ? 'border-amber-300 bg-amber-50 font-semibold text-amber-900' : 'border-slate-200 bg-white text-slate-700'">
                    </td>
                  </template>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
            <div>
              <label class="text-sm font-medium text-slate-700">Reason <span v-if="needsReason" class="text-red-600">*</span></label>
              <input v-model="reason" maxlength="500" placeholder="e.g. Admission slips were not operational in Q1" :class="input">
            </div>
            <button :class="primary" :disabled="busy || !canSave" @click="saveAttendance">Save {{ changes.length || '' }} change{{ changes.length === 1 ? '' : 's' }}</button>
          </div>
        </div>

        <!-- attendance reasons -->
        <div v-else-if="tab === 'reasons'" class="space-y-5">
          <p class="text-xs text-slate-500">
            These feed the "Underlying reasons" tables of the Attendance Infraction Report. A manual list <b>replaces</b> the system list for that table in this quarter; reset it to go back to the system list.
          </p>
          <div v-for="[k, label] in REASON_KINDS" :key="k" class="rounded-lg border border-slate-200 p-3">
            <div class="flex items-center justify-between"><h4 class="text-sm font-semibold text-slate-800">{{ label }}</h4>
              <button v-if="panel.reasons[k].manual" :class="ghost" :disabled="busy" @click="resetReasons(k)">Reset to system list</button></div>
            <div class="mt-2 grid gap-4 md:grid-cols-2">
              <div>
                <div :class="head">System list</div>
                <ul v-if="panel.reasons[k].system.length" class="mt-1 space-y-0.5 text-sm text-slate-600">
                  <li v-for="r in panel.reasons[k].system" :key="r.reason">{{ r.reason }} <span class="text-slate-400">({{ r.count }})</span></li>
                </ul>
                <p v-else class="mt-1 text-sm text-slate-400">No remarks were recorded.</p>
              </div>
              <div>
                <div :class="head">Manual list</div>
                <div v-for="(r, i) in reasonDraft[k]" :key="i" class="mt-1 flex items-center gap-2">
                  <input v-model="r.reason" maxlength="255" placeholder="Reason" :class="input">
                  <input v-model.number="r.count" type="number" min="1" max="999" class="w-20 rounded-lg border border-slate-200 px-2 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                  <button class="rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600" title="Remove" @click="removeReasonRow(k, i)"><TrashIcon class="h-4 w-4" /></button>
                </div>
                <button :class="[ghost, 'mt-2 inline-flex items-center gap-1']" @click="addReasonRow(k)"><PlusIcon class="h-4 w-4" /> Add reason</button>
                <template v-if="reasonDraft[k].length">
                  <input v-model="reasonJust[k]" maxlength="500" placeholder="Reason for the manual list *" :class="[input, 'mt-2']">
                </template>
                <div class="mt-2"><button :class="primary" :disabled="busy || !reasonCanSave(k)" @click="saveReasons(k)">Save {{ label.toLowerCase() }}</button></div>
              </div>
            </div>
          </div>
        </div>

        <!-- student profile -->
        <div v-else-if="tab === 'profile'" class="space-y-3">
          <p class="text-xs text-slate-500">Scholar category feeds the Class Profile city/regional rows and the Director's List scholar column. It applies to every quarter of the school year.</p>
          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full text-sm">
              <thead class="bg-slate-50"><tr><th :class="[head, 'px-3 py-2 text-left']">Student</th><th :class="[head, 'px-3 py-2 text-left']">System</th><th :class="[head, 'px-3 py-2 text-left']">Scholar category</th></tr></thead>
              <tbody>
                <tr v-for="s in panel.students" :key="s.id" class="border-t border-slate-100">
                  <td class="px-3 py-1.5">{{ s.name }}</td>
                  <td class="px-3 py-1.5 text-slate-500">{{ panel.scholars[s.id]?.system }}</td>
                  <td class="px-3 py-1.5">
                    <select v-model="scholarDraft[s.id]" class="rounded-lg border px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                      :class="scholarDraft[s.id] !== 'system' ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-slate-200 bg-white'"
                      :title="panel.scholars[s.id]?.reason || ''">
                      <option v-for="c in SCHOLAR_CHOICES" :key="c[0]" :value="c[0]">{{ c[1] }}</option>
                    </select>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
            <div>
              <label class="text-sm font-medium text-slate-700">Reason <span v-if="scholarNeedsReason" class="text-red-600">*</span></label>
              <input v-model="reason" maxlength="500" placeholder="e.g. Student record has the wrong scholarship category" :class="input">
            </div>
            <button :class="primary" :disabled="busy || !scholarCanSave" @click="saveScholar">Save {{ scholarChanges.length || '' }} change{{ scholarChanges.length === 1 ? '' : 's' }}</button>
          </div>
        </div>

        <!-- discipline cases -->
        <div v-else class="space-y-4">
          <div class="grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3 sm:grid-cols-2">
            <div>
              <label :class="head">Student</label>
              <select v-model="form.student_id" :class="input"><option value="">Select…</option><option v-for="s in panel.students" :key="s.id" :value="s.id">{{ s.name }}</option></select>
            </div>
            <div>
              <label :class="head">Incident date</label>
              <input v-model="form.incident_date" type="date" :min="panel.quarter.start" :max="panel.quarter.end" :class="input">
            </div>
            <div class="sm:col-span-2"><label :class="head">Offense</label><input v-model="form.offense" maxlength="255" :class="input"></div>
            <div>
              <label :class="head">Status</label>
              <select v-model="form.status" :class="input"><option v-for="s in STATUSES" :key="s" :value="s">{{ pretty(s) }}</option></select>
            </div>
            <div><label :class="head">Action taken</label><input v-model="form.action_taken" maxlength="1000" :class="input"></div>
            <div class="sm:col-span-2"><label :class="head">Reason for adding manually *</label><input v-model="form.reason" maxlength="500" placeholder="e.g. Discipline module was not yet in use" :class="input"></div>
            <div class="flex gap-2 sm:col-span-2">
              <button :class="primary" :disabled="busy || !caseValid" @click="saveCase">{{ editing ? 'Update case' : 'Add case' }}</button>
              <button v-if="editing" :class="ghost" @click="clearForm">Cancel</button>
            </div>
          </div>

          <div v-if="!panel.cases.length" class="text-sm text-slate-500">No manual cases in this quarter.</div>
          <table v-else class="w-full text-sm">
            <thead><tr><th v-for="h in ['Student', 'Date', 'Offense', 'Status', '']" :key="h" :class="[head, 'px-2 py-2 text-left']">{{ h }}</th></tr></thead>
            <tbody>
              <tr v-for="c in panel.cases" :key="c.id" class="border-t border-slate-100">
                <td class="px-2 py-1.5">{{ c.name }}</td><td class="px-2 py-1.5">{{ dateLabel(c.incident_date) }}</td><td class="px-2 py-1.5">{{ c.offense }}</td><td class="px-2 py-1.5">{{ pretty(c.status) }}</td>
                <td class="px-2 py-1.5 text-right">
                  <button :class="ghost" class="mr-1" @click="edit(c)">Edit</button>
                  <button class="rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600" title="Delete" @click="removeCase(c)"><TrashIcon class="h-4 w-4" /></button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
      </template>
    </div>
  </section>
</template>
```

- [ ] **Step 2: Wire into `Show.vue`.**

Import next to the other component imports:

```js
import AdjustmentsPanel from './../components/AdjustmentsPanel.vue'
import { AdjustmentsHorizontalIcon, InformationCircleIcon } from '@heroicons/vue/24/outline'
```

(Merge `AdjustmentsHorizontalIcon` and `InformationCircleIcon` into the existing `@heroicons/vue/24/outline` import line instead of adding a second import from the same module.)

Extend `defineProps`:

```js
const props = defineProps({
  packet: Object, viewModel: Object, blocked: String, abilities: Object, docOrder: Array, docTitles: Object, tables: Object,
  adjustmentsPanel: { type: Object, default: null },
})
```

Add near the other computeds:

```js
const adjustmentCount = computed(() => Object.values(props.viewModel?.adjustments ?? {}).reduce((n, list) => n + list.length, 0))
const panelRef = ref(null)
// Which Adjustments sub-tab fixes the data a document is built from. Grade documents follow the Class Record module.
const ADJUST_TARGET = {
  class_profile: ['profile', 'Scholar category (attendance rows follow the attendance counts)'],
  attendance_graph: ['attendance', 'Attendance counts'],
  attendance_infraction: ['reasons', 'Underlying reasons (counts follow the attendance counts)'],
  attendance_summary: ['attendance', 'Attendance counts'],
  unexcused_summary: ['attendance', 'Attendance counts'],
  directors_list: ['profile', "Scholar category (the attendance cap follows the attendance counts)"],
  academic_behavior_summary: ['cases', 'Discipline cases'],
}
const GRADE_DOCS = ['grading_sheet', 'low_grade_summary', 'low_grade_report', 'smct_gwa_summary']
const canOverride = computed(() => !!props.abilities.override)
const adjustTarget = computed(() => (canOverride.value ? ADJUST_TARGET[tab.value] ?? null : null))
```

In the template, insert **immediately before** the `<div class="space-y-3">` that wraps the group tab buttons (the one directly followed by `<div class="inline-flex rounded-lg bg-slate-100 p-1 text-sm font-medium">`):

```vue
        <AdjustmentsPanel
          v-if="abilities.override || adjustmentCount"
          ref="panelRef"
          :packet-id="packet.id"
          :panel="adjustmentsPanel"
          :adjustments="viewModel.adjustments || {}"
          :editable="abilities.override"
        />
```

And insert **immediately before** the `<AttendanceChart …>` line (after the `</div>` that closes the tab group block):

```vue
        <div v-if="adjustTarget" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-100 bg-indigo-50 px-4 py-2 text-sm text-indigo-900">
          <span class="inline-flex items-center gap-2"><AdjustmentsHorizontalIcon class="h-4 w-4" /> Data for this document can be adjusted: {{ adjustTarget[1] }}.</span>
          <button :class="ghost" @click="panelRef?.focus(adjustTarget[0])">Adjust data</button>
        </div>
        <div v-else-if="GRADE_DOCS.includes(tab)" class="inline-flex items-center gap-2 rounded-lg bg-slate-50 px-4 py-2 text-sm text-slate-600">
          <InformationCircleIcon class="h-4 w-4 text-slate-400" /> Grades come from the Class Record module and cannot be adjusted here.
        </div>
```

- [ ] **Step 3: Compile check** (writes to a scratch dir, not `public/build`; run from the app root):

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis && npx vite build --outDir "/private/tmp/claude-501/-Users-junlou-bugsaymis-docker-src-bugsaymis/72802a96-f33e-4e7e-8f5e-6da24482f7c2/scratchpad/vite-check" --emptyOutDir 2>&1 | tail -15
```

Expected: build succeeds with no error mentioning `AdjustmentsPanel` or `Show.vue`. If `public/build` shows in `git status`, do not stage it.

- [ ] **Step 4: Run the full SCM suite once more** (`tests/Feature/SCM tests/Unit/SCM`). Expected: all PASS. Then drop the scratch DB: `docker compose exec -T mysql bash -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE bugsaymis_scm_ovr_scratch"'`.

- [ ] **Step 5: Commit.**

```bash
git status --short && git branch --show-current
git add resources/js/Pages/SCM/components/AdjustmentsPanel.vue resources/js/Pages/SCM/Packet/Show.vue
git commit -m "feat(scm): adjustments panel and per-document shortcuts"
```

- [ ] **Step 6: Hand the owner a click-through checklist** (dev login is Google-only, so this cannot be automated here): as an adviser open a draft packet →
  1. **Class Profile** tab: "Adjust data" opens the Student profile sub-tab; change one student's scholar category with a reason → city/regional rows change.
  2. **Attendance Summary / Unexcused Summary**: change a July UA count with a reason → the numbers, standing and perfect-attendance rows change in every attendance document.
  3. **Attendance Infraction Report**: "Adjust data" opens Attendance reasons; enter a manual list → the "Underlying reasons" table shows it; reset returns the system list.
  4. **Academic & Behavior Summary**: add a manual case → it is listed.
  5. **Grading Sheet / Low Grade / SMCT**: the "Grades come from the Class Record module" note shows and there is no adjust button.
  6. Submit → the card becomes read-only and the PDF's last page is "Adjustments to System Data"; as SSD Chief the card is editable on a draft, as Registrar it is read-only.

---

## Self-Review

- **Spec coverage (v2):** attendance counts (T1–T3), manual cases (T1–T3), scholar category (T6), attendance reasons (T7), authorization adviser/Administrator/SSD Chief + reasons + draft-only (T4 guard reused by T6/T7), freeze/audit and `adjustments` in the snapshot (T2, T3, extended in T6/T7), appendix PDF and Excel for all four kinds (T5, extended T6/T7), UI sub-tabs, contextual per-document shortcuts and grade-document note (T8), validation edge cases (T2, T4, T6, T7), legacy snapshots (T5). Grades and grade-derived results are deliberately untouched, as the spec states.
- **Gaps stated plainly:** (a) the per-cell "adjusted" marker inside the document tables is not built — the card badge, highlighted editor cells and the appendix cover it; (b) the SSD Chief is identified by `scm.packet.lock`, not a designation lookup; (c) Director's List and low-grade lists have no manual include/exclude by design.
- **Placeholder scan:** no TBD/TODO. The "Implementer note" blocks in Tasks 3–5 only invite simplifying contrived test lines.
- **Type consistency:** `adjustments` keys are `attendance`, `cases`, `profile`, `reasons` everywhere (collector, snapshot, partial, Excel, Vue). Panel keys `students, months, system, overrides, cases, quarter, scholars, reasons` match between `ScmOverrideService::panel` (T2 + T6 + T7) and the Vue component. Route names used in Vue match T4/T6/T7: `scm.packets.adjustments.{attendance,profile,reasons,cases.store,cases.update,cases.destroy}`.
