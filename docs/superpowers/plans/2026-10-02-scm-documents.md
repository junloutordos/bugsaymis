# SCM Documents Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Generate, review, freeze and print the quarterly Scholarship Committee Meeting (SCM) documents per section (Grade 7–12), with PDF + Excel export, from data already in BugSayMis plus adviser-authored narratives and character ratings.

**Architecture:** A per-section/per-quarter `ScmPacket` (draft → submitted → checked → locked). Pure computation lives in `ScmComputeService`; read-only source classes (`ScmGradeSource`, `ScmAttendanceSource`, `ScmDisciplineSource`, `ScmGuidanceSource` — metadata only) feed `ScmDataCollector`; three document-builder classes turn collected data into per-document view models; `ScmDocumentTables` turns those into ONE generic table spec that the workspace, the PDF (mPDF + Blade) and the Excel export (PhpSpreadsheet) all render, so they can never disagree. Submit freezes the view models into `scm_packets.snapshot`; submitted/checked/locked packets render only from the snapshot.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (`<script setup>`, plain JS), Tailwind 3, Heroicons 2, mPDF 8, PhpSpreadsheet, Chart.js, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-10-02-scm-documents-design.md`

**Deviations from the spec (decided while reading the code; all simplify):**
1. Roster comes from `student_enrollments` via `Homeroom RosterService::studentsForSection()` (the canonical source; the spec's `section_students` mention is superseded — see memory `project_section_students_mirror`).
2. One `scm_subject_groups` row per (school year, level, strand) holds all subjects as `scm_subject_group_items` with an `in_smct` flag and `patterns` (pipe-separated, case-insensitive `subject_name` contains-match, so a "Science Core" slot matches Biology/Chemistry/Physics per student). This replaces the spec's separate smct/gwa group kinds.
3. Tardy/cutting/absence deduction weights come from the existing `AttendanceSetting::deductionPoints()` (0.2 / 0.5 / 1.0) — not duplicated in `scm_standing_rules`.
4. `scm_signatories` is a flat role table (no effective dating); names are snapshotted into the packet at submit.
5. Guidance: `guidance_consultations.requestor_id` holds `students.id` for student-type consultations (`consultation_type` = `student` kiosk walk-ins or `referred` teacher referrals; the FK to users was dropped for exactly this). Session reports link through `guidance_session_reports.consultation_id`. The module reads **metadata only** (date, type, referral category, status, whether a session report exists) via `ScmGuidanceSource`, shown as context in the workspace behind the new `scm.guidance.context` permission. `concern`, `description`, `intervention`, `counselor_notes` and `difficulties_presented` are confidential and are NEVER read, snapshotted, or printed. Adviser-authored actions may cite a referral ("Referred to the Guidance Counselor on …") via an "Insert" helper.
6. Section scope uses `AdvisoryScheduleScopeService::sectionIds()` (Designations), not the legacy `Section::adviser` column.
7. **Director's List corrected:** the Grade 11 workbook's Director's List contains only students with GWA (truncated to 2 dp) of **1.50 or better** (1.45, 1.43, 1.50 … listed; 1.52 excluded), listed alphabetically per sex. The 2.25 cutoff belongs to "Meeting the Standard" and to "SMCT average and/or GWA lower than 2.25". Rules are therefore `directors_list_gwa=1.50`, `standard_gwa=2.25` (used for GWA and SMCT), `max_unexcused=7` (assumed to apply to both lists — confirm).

## Global Constraints

- Controllers return `Inertia::render('Path/Page', [...])`; never Blade for pages. Blade is allowed ONLY for PDF HTML (`resources/views/scm/*.blade.php`), matching `homeroom-attendance.monthly-report-pdf`.
- mPDF `tempDir` is `sys_get_temp_dir()`; never `storage_path()`. No purple/indigo in PDFs; formal black-on-white layout.
- Files go to `Storage::disk('s3')` only (this module stores none; exports stream). Never `FormData`/multipart.
- Migrations: additive only, `down()` required, format `YYYY_MM_DD_HHMMSS_description.php`.
- Soft-delete = status column; no `SoftDeletes`.
- Plain JS Vue; no TypeScript. Philippine locale for dates (`en-PH`).
- Stage files by name; never `git add -A`/`.`; never `--no-verify`; never force-push `main`. Do NOT push or deploy; commit locally on `devoct2026` only.
- Dev artisan: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan COMMAND"`. Run tests with `OTEL_SDK_DISABLED=true php artisan test --filter=...` inside the same wrapper. The shared `bugsaymis_test` DB must never be dropped; on lock contention poll `SHOW PROCESSLIST` and retry.
- Before every commit run `git status --short` (another session may share the working tree) and `git branch --show-current` (must be `devoct2026`).
- Grade scale: 1.0 best, 5.0 worst. TRUNC (floor), never round, for SMCT/GWA (3 dp; display 2 dp).
- Defaults (all admin-editable): Director's List = `trunc(GWA,2)` ≤ 1.50 and unexcused points ≤ 7; Meeting the Standard = GWA ≤ 2.25 and unexcused points ≤ 7; "lower than standard" = GWA or SMCT > 2.25; low grade = numeric grade > 2.75 (2.76 up to 5.0); Probationary at 8; Termination at 13.
- Guidance data is confidential: only metadata (never `concern`, `description`, `intervention`, `counselor_notes`, `difficulties_presented`) may enter the view model, snapshot, PDF or Excel.
- Template tardy/cutting/absence weights: 0.2 / 0.5 / 1.0 (from `AttendanceSetting`).

## Review Focus

1. A student with a missing subject grade (no class-record row / null score) must yield `null` SMCT/GWA, show "INC"/blank, never `0`, and never qualify for the Director's List.
2. Compliance-mode class records (`GradingOption::grading_mode === 'compliance'`, e.g. Values Ed.) must be excluded from SMCT/GWA and displayed as "Comp".
3. Withdrawn/transferred students (not `active()` in `student_enrollments`) must not appear on the roster; a packet refresh in draft must drop them without deleting their narratives (narratives are kept but not rendered).
4. An adviser must never read or write another section's packet (UI hides it, but the controller must 403 on direct URLs); a grade-wide coordinator/view-all user must be read-only.
5. After submit, changing class-record or attendance data must not alter the packet output; unlock by Administrator re-opens it as draft with live data.
6. `guidance_consultations.requestor_id` is overloaded (`students.id` for student/referred rows, `users.id` for employee rows): an employee consultation whose user id equals a student's id must never appear on that student, and no confidential guidance column may appear anywhere in the view model, snapshot, PDF or Excel.

---

## File Structure

**Migrations** (`database/migrations/`)
- `2026_10_02_100000_create_scm_config_tables.php` — subject groups/items, standing rules, signatories.
- `2026_10_02_100100_create_scm_packet_tables.php` — packets, character ratings, narratives.

**Models** (`app/Models/SCM/`): `ScmPacket`, `ScmSubjectGroup`, `ScmSubjectGroupItem`, `ScmStandingRule`, `ScmSignatory`, `ScmCharacterRating`, `ScmNarrative`.

**Services** (`app/Services/SCM/`)
- `ScmRules.php` — value object of thresholds for a school year. `ScmComputeService.php` — pure computation. `ScmAccess.php` — section scope + permission checks.
- `ScmGradeSource.php`, `ScmAttendanceSource.php`, `ScmDisciplineSource.php`, `ScmGuidanceSource.php` — read-only DB sources.
- `ScmDataCollector.php` — assembles the normalized `$data` array.
- `Documents/AttendanceDocuments.php`, `Documents/AcademicDocuments.php`, `Documents/BehaviorDocuments.php` — per-document view models.
- `ScmDocuments.php` (keys, order, titles, orientation, sheet names), `ScmDocumentTables.php` (generic table specs shared by screen/PDF/Excel), `ScmCompleteness.php`.
- `ScmPacketService.php` — generate/submit/check/lock/unlock/return + `viewModel()`. `ScmPdfService.php`, `ScmExcelService.php`.

**HTTP** (`app/Http/Controllers/SCM/`): `CommandCenterController`, `PacketController`, `NarrativeController`, `CharacterRatingController`, `SettingsController`, `ExportController`. Routes in `routes/scm.php` (required from `routes/web.php`).

**Seeders:** `database/seeders/SCMPermissionSeeder.php`, `SCMSettingsSeeder.php`.

**Views (PDF only):** `resources/views/scm/packet.blade.php`, `_header`, `_tables`, `_signatures`, plus `docs/attendance_graph.blade.php` and `docs/low_grade_report.blade.php` (the only two documents that need more than the generic table).

**Frontend** (`resources/js/Pages/SCM/`): `CommandCenter.vue`, `Packet/Show.vue`, `Settings.vue`; components under `components/`: `DocTable`, `StatusStepper`, `AttendanceChart`, `NarrativeEditor`, `NarrativeSection`, `CharacterGrid`. Sidebar entry in `resources/js/Layouts/navigation.js`.

**Tests:** `tests/Unit/SCM/*` (pure builders/compute, fixture `BuildsScmData`), `tests/Feature/SCM/*` (fixture `BuildsScmWorld`).

> **Execution order differs from the spec's four phases on purpose.** Tasks 1–10 build and test everything computed; after Task 12 every computed document is visible in the workspace (spec phases 1–2); Tasks 13–14 add authoring (phase 3); Tasks 15–16 add PDF/Excel; Task 17 is the review workflow (phase 4). Each task commits independently.

---

## Part A — Foundation and data (Tasks 1–6)

### Task 1: Migrations and models

**Files:**
- Create: `database/migrations/2026_10_02_100000_create_scm_config_tables.php`
- Create: `database/migrations/2026_10_02_100100_create_scm_packet_tables.php`
- Create: `app/Models/SCM/ScmPacket.php`, `ScmSubjectGroup.php`, `ScmSubjectGroupItem.php`, `ScmStandingRule.php`, `ScmSignatory.php`, `ScmCharacterRating.php`, `ScmNarrative.php`
- Test: `tests/Feature/SCM/ScmSchemaTest.php`

**Interfaces:**
- Produces: tables `scm_subject_groups(id, school_year_id, level_id, strand, label)`, `scm_subject_group_items(id, group_id, label, patterns, weight, in_smct, sort)`, `scm_standing_rules(id, school_year_id nullable, key, value)`, `scm_signatories(id, role_key unique, display_name, title, user_id nullable, sort)`, `scm_packets(id, section_id, school_year_id, quarter, status, snapshot, snapshot_at, submitted_by, submitted_at, checked_by, checked_at, locked_by, locked_at)`, `scm_character_ratings(id, packet_id, student_id, trait, indicator, rating)`, `scm_narratives(id, packet_id, student_id, kind, subject_key, fields, updated_by)`.
- Produces: `ScmPacket::STATUSES = ['draft','submitted','checked','locked']`, `isFrozen(): bool` (true unless draft), `student ids are legacy INT (no FK)`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScmSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_scm_tables_exist(): void
    {
        foreach (['scm_subject_groups', 'scm_subject_group_items', 'scm_standing_rules', 'scm_signatories',
            'scm_packets', 'scm_character_ratings', 'scm_narratives'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_packet_frozen_only_when_not_draft(): void
    {
        $this->assertFalse((new ScmPacket(['status' => 'draft']))->isFrozen());
        foreach (['submitted', 'checked', 'locked'] as $s) {
            $this->assertTrue((new ScmPacket(['status' => $s]))->isFrozen(), $s);
        }
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmSchemaTest`
Expected: FAIL (class `ScmPacket` not found / tables missing).

- [ ] **Step 3: Write migrations**

`2026_10_02_100000_create_scm_config_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_subject_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id')->index();
            $table->unsignedInteger('level_id');            // sections.levelid (7..12)
            $table->string('strand')->nullable();           // sections.strand, SHS only
            $table->string('label');
            $table->timestamps();
            $table->index(['school_year_id', 'level_id']);
        });

        Schema::create('scm_subject_group_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('scm_subject_groups')->cascadeOnDelete();
            $table->string('label');                        // column header, e.g. "MATH 5"
            $table->string('patterns');                     // pipe-separated subject_name contains-matches
            $table->decimal('weight', 5, 2)->default(1);    // units
            $table->boolean('in_smct')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('scm_standing_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_year_id')->nullable();   // null = global default
            $table->string('key', 60);
            $table->decimal('value', 8, 2);
            $table->timestamps();
            $table->unique(['school_year_id', 'key']);
        });

        Schema::create('scm_signatories', function (Blueprint $table) {
            $table->id();
            $table->string('role_key', 40)->unique();
            $table->string('display_name');
            $table->string('title');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_signatories');
        Schema::dropIfExists('scm_standing_rules');
        Schema::dropIfExists('scm_subject_group_items');
        Schema::dropIfExists('scm_subject_groups');
    }
};
```

`2026_10_02_100100_create_scm_packet_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scm_packets', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('section_id')->index();
            $table->unsignedBigInteger('school_year_id')->index();
            $table->unsignedTinyInteger('quarter');
            $table->string('status', 20)->default('draft')->index();
            $table->longText('snapshot')->nullable();
            $table->timestamp('snapshot_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['section_id', 'school_year_id', 'quarter'], 'scm_packets_section_sy_q_unique');
        });

        Schema::create('scm_character_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packet_id')->constrained('scm_packets')->cascadeOnDelete();
            $table->unsignedInteger('student_id');           // legacy INT pk; no FK
            $table->char('trait', 1);                        // A..G
            $table->unsignedTinyInteger('indicator');        // 1..7
            $table->string('rating', 2);                     // E | VG | NI
            $table->timestamps();
            $table->unique(['packet_id', 'student_id', 'trait', 'indicator'], 'scm_char_rating_unique');
        });

        Schema::create('scm_narratives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('packet_id')->constrained('scm_packets')->cascadeOnDelete();
            $table->unsignedInteger('student_id');
            $table->string('kind', 20);                      // low_grade | anecdotal | smct_gwa
            $table->string('subject_key', 80)->default('');  // '' when not subject-specific
            $table->json('fields');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['packet_id', 'student_id', 'kind', 'subject_key'], 'scm_narrative_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scm_narratives');
        Schema::dropIfExists('scm_character_ratings');
        Schema::dropIfExists('scm_packets');
    }
};
```

- [ ] **Step 4: Write models**

`app/Models/SCM/ScmPacket.php`:

```php
<?php

namespace App\Models\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScmPacket extends Model
{
    public const STATUSES = ['draft', 'submitted', 'checked', 'locked'];

    protected $table = 'scm_packets';

    protected $fillable = [
        'section_id', 'school_year_id', 'quarter', 'status', 'snapshot', 'snapshot_at',
        'submitted_by', 'submitted_at', 'checked_by', 'checked_at', 'locked_by', 'locked_at',
    ];

    protected $casts = [
        'section_id' => 'integer',
        'school_year_id' => 'integer',
        'quarter' => 'integer',
        'snapshot' => 'array',
        'snapshot_at' => 'datetime',
        'submitted_at' => 'datetime',
        'checked_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    public function isFrozen(): bool
    {
        return $this->status !== 'draft';
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function schoolYear(): BelongsTo
    {
        return $this->belongsTo(SchoolYear::class, 'school_year_id');
    }

    public function characterRatings(): HasMany
    {
        return $this->hasMany(ScmCharacterRating::class, 'packet_id');
    }

    public function narratives(): HasMany
    {
        return $this->hasMany(ScmNarrative::class, 'packet_id');
    }
}
```

Create the remaining six models, one file each under `app/Models/SCM/`:

```php
<?php
// ScmSubjectGroup.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScmSubjectGroup extends Model
{
    protected $table = 'scm_subject_groups';

    protected $fillable = ['school_year_id', 'level_id', 'strand', 'label'];

    protected $casts = ['school_year_id' => 'integer', 'level_id' => 'integer'];

    public function items(): HasMany
    {
        return $this->hasMany(ScmSubjectGroupItem::class, 'group_id')->orderBy('sort');
    }
}
```

```php
<?php
// ScmSubjectGroupItem.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmSubjectGroupItem extends Model
{
    protected $table = 'scm_subject_group_items';

    protected $fillable = ['group_id', 'label', 'patterns', 'weight', 'in_smct', 'sort'];

    protected $casts = ['weight' => 'float', 'in_smct' => 'boolean', 'sort' => 'integer'];

    /** @return list<string> the pipe-separated, case-insensitive subject-name fragments this slot matches */
    public function patternList(): array
    {
        return array_values(array_filter(array_map('trim', explode('|', (string) $this->patterns))));
    }
}
```

```php
<?php
// ScmStandingRule.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmStandingRule extends Model
{
    protected $table = 'scm_standing_rules';

    protected $fillable = ['school_year_id', 'key', 'value'];

    protected $casts = ['value' => 'float'];
}
```

```php
<?php
// ScmSignatory.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmSignatory extends Model
{
    protected $table = 'scm_signatories';

    protected $fillable = ['role_key', 'display_name', 'title', 'user_id', 'sort'];
}
```

```php
<?php
// ScmCharacterRating.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmCharacterRating extends Model
{
    protected $table = 'scm_character_ratings';

    protected $fillable = ['packet_id', 'student_id', 'trait', 'indicator', 'rating'];

    protected $casts = ['student_id' => 'integer', 'indicator' => 'integer'];
}
```

```php
<?php
// ScmNarrative.php  (Task 13 adds the FIELDS whitelist constant)
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmNarrative extends Model
{
    protected $table = 'scm_narratives';

    protected $fillable = ['packet_id', 'student_id', 'kind', 'subject_key', 'fields', 'updated_by'];

    protected $casts = ['student_id' => 'integer', 'fields' => 'array'];
}
```

- [ ] **Step 5: Run migrations in dev, then the test**

Run: `php artisan migrate --path=database/migrations/2026_10_02_100000_create_scm_config_tables.php` then `...100100_create_scm_packet_tables.php`, then `OTEL_SDK_DISABLED=true php artisan test --filter=ScmSchemaTest`
Expected: PASS (2 tests).

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add database/migrations/2026_10_02_100000_create_scm_config_tables.php database/migrations/2026_10_02_100100_create_scm_packet_tables.php app/Models/SCM tests/Feature/SCM/ScmSchemaTest.php
git commit -m "feat(scm): schema and models for SCM Documents"
```

---

### Task 2: ScmRules and ScmComputeService (pure computation)

**Files:**
- Create: `app/Services/SCM/ScmRules.php`
- Create: `app/Services/SCM/ScmComputeService.php`
- Test: `tests/Unit/SCM/ScmComputeServiceTest.php`

**Interfaces:**
- Produces:
  - `ScmRules::DEFAULTS` (array), `new ScmRules(array $values = [])`, `get(string $key): float`, `static forSchoolYear(int $syId): self` (global row overridden by SY row over defaults).
  - `ScmComputeService::trunc(float $v, int $decimals): float`
  - `weightedAverage(array $grades, array $weights): ?float` — both keyed by the same slot key; returns `null` if any weighted slot lacks a grade; result `trunc(Σg·w / Σw, 3)`.
  - `standing(float $unexcusedPoints, ScmRules $r): string` → `'Good Standing'|'Probationary'|'Termination'`.
  - `qualifiesDirectorsList(?float $gwa, float $unexcusedPoints, ScmRules $r): bool` — `trunc($gwa,2) <= directors_list_gwa` (1.50) AND points ≤ `max_unexcused`.
  - `meetsStandard(?float $gwa, float $unexcusedPoints, ScmRules $r): bool` — `$gwa <= standard_gwa` (2.25) AND points ≤ `max_unexcused`.
  - `isLowGrade(?float $grade, ScmRules $r): bool`; `isBelowStandard(?float $value, ScmRules $r): bool` (value > `standard_gwa`; used for BOTH GWA and SMCT).
  - `characterTraitSummary(array $ratings): array{E:int,VG:int,NI:int,mode:?string}` — mode ties resolve in order E, VG, NI (Excel `MATCH(MAX(),…,0)`); `null` mode when no ratings.
  - `characterOverall(array $traitModes): array` (same shape over the modes of traits A–G).
  - `percent(int $part, int $whole): float` (0 when `$whole === 0`).

Fixtures below come from the Grade 11 – Mercury workbook (`SoG G11`): student 1 grades Science 1.75, Res2 1.25, Math5 2.0, Elective 1.25, English 1.5, Filipino 1.5, SocSci 1.75 → SMCT 1.5, GWA 1.526 (display 1.52); student 2 → SMCT 1.539, GWA 1.553. The workbook's `DL` sheet lists GWAs 1.45, 1.43, 1.50, 1.38, … (all ≤ 1.50) and omits 1.52/1.55, which fixes the Director's List cutoff.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class ScmComputeServiceTest extends TestCase
{
    private ScmComputeService $c;
    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = new ScmComputeService();
        $this->rules = new ScmRules();
    }

    private function weights(): array
    {
        return ['sci' => 1.7, 'res2' => 2.0, 'math' => 1.0, 'elec' => 1.7, 'eng' => 1.0, 'fil' => 1.0, 'soc' => 1.0];
    }

    public function test_trunc_floors_not_rounds(): void
    {
        $this->assertSame(1.526, $this->c->trunc(1.526595, 3));
        $this->assertSame(1.52, $this->c->trunc(1.526, 2));
    }

    public function test_smct_and_gwa_match_g11_workbook_student_1(): void
    {
        $g = ['sci' => 1.75, 'res2' => 1.25, 'math' => 2.0, 'elec' => 1.25, 'eng' => 1.5, 'fil' => 1.5, 'soc' => 1.75];
        $w = $this->weights();
        $smctSlots = array_intersect_key($w, array_flip(['sci', 'res2', 'math', 'elec']));

        $this->assertSame(1.5, $this->c->weightedAverage(array_intersect_key($g, $smctSlots), $smctSlots));
        $this->assertSame(1.526, $this->c->weightedAverage($g, $w));
    }

    public function test_smct_and_gwa_match_g11_workbook_student_2(): void
    {
        $g = ['sci' => 1.5, 'res2' => 1.25, 'math' => 2.25, 'elec' => 1.5, 'eng' => 1.25, 'fil' => 1.75, 'soc' => 1.75];
        $w = $this->weights();
        $smctSlots = array_intersect_key($w, array_flip(['sci', 'res2', 'math', 'elec']));

        $this->assertSame(1.539, $this->c->weightedAverage(array_intersect_key($g, $smctSlots), $smctSlots));
        $this->assertSame(1.553, $this->c->weightedAverage($g, $w));
    }

    public function test_missing_grade_yields_null_not_zero(): void
    {
        $g = ['sci' => 1.5, 'res2' => null, 'math' => 2.0, 'elec' => 1.5, 'eng' => 1.0, 'fil' => 1.0, 'soc' => 1.0];
        $this->assertNull($this->c->weightedAverage($g, $this->weights()));
    }

    public function test_standing_thresholds(): void
    {
        $this->assertSame('Good Standing', $this->c->standing(0, $this->rules));
        $this->assertSame('Good Standing', $this->c->standing(7.9, $this->rules));
        $this->assertSame('Probationary', $this->c->standing(8, $this->rules));
        $this->assertSame('Probationary', $this->c->standing(12.9, $this->rules));
        $this->assertSame('Termination', $this->c->standing(13, $this->rules));
    }

    public function test_directors_list_uses_truncated_gwa_at_1_50(): void
    {
        $this->assertTrue($this->c->qualifiesDirectorsList(1.45, 0, $this->rules));
        $this->assertTrue($this->c->qualifiesDirectorsList(1.509, 7, $this->rules));   // trunc → 1.50
        $this->assertFalse($this->c->qualifiesDirectorsList(1.526, 0, $this->rules));  // workbook: 1.52 is NOT on the list
        $this->assertFalse($this->c->qualifiesDirectorsList(1.5, 7.2, $this->rules));  // too many unexcused points
        $this->assertFalse($this->c->qualifiesDirectorsList(null, 0, $this->rules));
    }

    public function test_meets_standard_is_2_25_with_attendance_cap(): void
    {
        $this->assertTrue($this->c->meetsStandard(2.25, 7, $this->rules));
        $this->assertFalse($this->c->meetsStandard(2.26, 0, $this->rules));
        $this->assertFalse($this->c->meetsStandard(2.0, 7.2, $this->rules));
        $this->assertFalse($this->c->meetsStandard(null, 0, $this->rules));
    }

    public function test_below_standard_applies_to_gwa_and_smct(): void
    {
        $this->assertTrue($this->c->isBelowStandard(2.3, $this->rules));
        $this->assertFalse($this->c->isBelowStandard(2.25, $this->rules));
        $this->assertFalse($this->c->isBelowStandard(null, $this->rules));
    }

    public function test_low_grade_is_strictly_worse_than_2_75(): void
    {
        $this->assertFalse($this->c->isLowGrade(2.75, $this->rules));              // "2.75 or below" means 2.76 up to 5.0 are low
        $this->assertTrue($this->c->isLowGrade(2.76, $this->rules));
        $this->assertTrue($this->c->isLowGrade(3.0, $this->rules));
        $this->assertFalse($this->c->isLowGrade(2.5, $this->rules));
        $this->assertFalse($this->c->isLowGrade(null, $this->rules));
    }

    public function test_character_trait_summary_matches_concha_row(): void
    {
        $s = $this->c->characterTraitSummary(['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG']);
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], $s);
    }

    public function test_character_mode_tie_prefers_e_then_vg_then_ni(): void
    {
        $this->assertSame('E', $this->c->characterTraitSummary(['E', 'E', 'E', 'VG', 'VG', 'VG', 'NI'])['mode']);
        // E=2, VG=2, NI=2 → first max in E, VG, NI order is E
        $this->assertSame('E', $this->c->characterTraitSummary(['VG', 'VG', 'NI', 'NI', 'E', 'E'])['mode']);
        $this->assertNull($this->c->characterTraitSummary([])['mode']);
    }

    public function test_percent_guards_zero_denominator(): void
    {
        $this->assertSame(0.0, $this->c->percent(3, 0));
        $this->assertEqualsWithDelta(0.4, $this->c->percent(12, 30), 0.0001);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmComputeServiceTest`
Expected: FAIL (class not found).

- [ ] **Step 3: Implement**

`app/Services/SCM/ScmRules.php`:

```php
<?php

namespace App\Services\SCM;

use App\Models\SCM\ScmStandingRule;

class ScmRules
{
    public const DEFAULTS = [
        'directors_list_gwa' => 1.50,
        'standard_gwa' => 2.25,
        'max_unexcused' => 7.0,
        'low_grade_threshold' => 2.75,
        'probation_at' => 8.0,
        'termination_at' => 13.0,
    ];

    /** @param array<string,float> $values */
    public function __construct(private array $values = [])
    {
        $this->values = array_merge(self::DEFAULTS, $values);
    }

    public function get(string $key): float
    {
        return (float) $this->values[$key];
    }

    public function all(): array
    {
        return $this->values;
    }

    public static function forSchoolYear(int $schoolYearId): self
    {
        $rows = ScmStandingRule::whereNull('school_year_id')->orWhere('school_year_id', $schoolYearId)
            ->orderByRaw('school_year_id IS NULL DESC') // global first, SY-specific overrides
            ->get();

        $values = [];
        foreach ($rows as $row) {
            $values[$row->key] = (float) $row->value;
        }

        return new self($values);
    }
}
```

`app/Services/SCM/ScmComputeService.php`:

```php
<?php

namespace App\Services\SCM;

/**
 * Pure computation for the SCM documents. No DB access: every formula here
 * mirrors a formula in the Excel templates and is unit-tested against them.
 */
class ScmComputeService
{
    private const RATING_ORDER = ['E', 'VG', 'NI'];

    public function trunc(float $value, int $decimals): float
    {
        $factor = 10 ** $decimals;

        // Guard binary float error (e.g. 1.526 stored as 1.52599999…).
        return floor(round($value * $factor, 6)) / $factor;
    }

    /**
     * @param  array<string,?float>  $grades   slot key => grade (null = missing)
     * @param  array<string,float>   $weights  slot key => units
     */
    public function weightedAverage(array $grades, array $weights): ?float
    {
        if ($weights === []) {
            return null;
        }

        $sum = 0.0;
        $weightSum = 0.0;
        foreach ($weights as $slot => $weight) {
            $grade = $grades[$slot] ?? null;
            if ($grade === null) {
                return null;
            }
            $sum += $grade * $weight;
            $weightSum += $weight;
        }

        return $this->trunc($sum / $weightSum, 3);
    }

    public function standing(float $unexcusedPoints, ScmRules $rules): string
    {
        if ($unexcusedPoints >= $rules->get('termination_at')) {
            return 'Termination';
        }

        return $unexcusedPoints >= $rules->get('probation_at') ? 'Probationary' : 'Good Standing';
    }

    public function qualifiesDirectorsList(?float $gwa, float $unexcusedPoints, ScmRules $rules): bool
    {
        return $gwa !== null
            && $this->trunc($gwa, 2) <= $rules->get('directors_list_gwa')   // the DL sheet shows R = TRUNC(GWA,2)
            && $unexcusedPoints <= $rules->get('max_unexcused');
    }

    public function meetsStandard(?float $gwa, float $unexcusedPoints, ScmRules $rules): bool
    {
        return $gwa !== null
            && $gwa <= $rules->get('standard_gwa')
            && $unexcusedPoints <= $rules->get('max_unexcused');
    }

    public function isLowGrade(?float $grade, ScmRules $rules): bool
    {
        return $grade !== null && $grade > $rules->get('low_grade_threshold');
    }

    /** "Lower than 2.25" on the 1.0-best scale = numerically greater; used for both GWA and SMCT. */
    public function isBelowStandard(?float $value, ScmRules $rules): bool
    {
        return $value !== null && $value > $rules->get('standard_gwa');
    }

    /** @param list<string> $ratings values E|VG|NI */
    public function characterTraitSummary(array $ratings): array
    {
        $counts = ['E' => 0, 'VG' => 0, 'NI' => 0];
        foreach ($ratings as $rating) {
            if (isset($counts[$rating])) {
                $counts[$rating]++;
            }
        }

        $mode = null;
        $max = max($counts);
        if ($max > 0) {
            foreach (self::RATING_ORDER as $candidate) { // first max wins, like MATCH(MAX(),…,0)
                if ($counts[$candidate] === $max) {
                    $mode = $candidate;
                    break;
                }
            }
        }

        return $counts + ['mode' => $mode];
    }

    /** @param list<?string> $traitModes the A–G trait modes */
    public function characterOverall(array $traitModes): array
    {
        return $this->characterTraitSummary(array_values(array_filter($traitModes)));
    }

    public function percent(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : $part / $whole;
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmComputeServiceTest`
Expected: PASS (12 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmRules.php app/Services/SCM/ScmComputeService.php tests/Unit/SCM/ScmComputeServiceTest.php
git commit -m "feat(scm): pure compute service with workbook-verified formulas"
```

---

### Task 3: Permissions, seeder and ScmAccess

**Files:**
- Create: `database/seeders/SCMPermissionSeeder.php`
- Create: `app/Services/SCM/ScmAccess.php`
- Create: `tests/Feature/SCM/BuildsScmWorld.php` (shared test fixtures used by every later SCM feature test)
- Test: `tests/Feature/SCM/ScmAccessTest.php`

**Interfaces:**
- Consumes: `RosterService::currentSchoolYear(): SchoolYear`, `::currentAcademicTerm(SchoolYear): AcademicTerm`, `::scopedSectionIds(User, int $termId): array` (adviser sections ∪ the sections of a grade-wide COORD-* coordinator's grade range); `AdvisoryScheduleScopeService::directAdvisorySectionIds(User, int $termId): array` (sections the user is literally the assigned adviser of); `User::hasPermission()`, `isSuperAdmin()`.
- Produces:
  - Permissions: `scm.packet.view`, `scm.packet.view-all`, `scm.packet.edit`, `scm.packet.submit`, `scm.packet.check`, `scm.packet.lock`, `scm.packet.unlock`, `scm.character.edit`, `scm.config.manage`, `scm.guidance.context`.
  - `ScmAccess::canViewSection(User $u, int $sectionId): bool` (view-all, or `scm.packet.view` AND section in `scopedSectionIds` — advisers see their section, a grade-wide coordinator sees their grade's sections).
  - `ScmAccess::canEditSection(User $u, int $sectionId): bool` (`scm.packet.edit` AND section in `directAdvisorySectionIds` — a coordinator or view-all user can NOT edit; super admin yes).
  - `ScmAccess::visibleSectionIds(User $u): ?array` (`null` = all).

- [ ] **Step 1: Create the shared fixtures trait and write the failing test**

`tests/Feature/SCM/BuildsScmWorld.php` (every later SCM feature test `use`s it and calls `$this->buildScmWorld()` in `setUp`; `Student` is read-only so students are inserted with `DB::table`, like `MyAdvisoryTest::makeStudent()`):

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordScore;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\SCM\ScmSubjectGroupItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BuildsScmWorld
{
    protected SchoolYear $sy;

    protected AcademicTerm $term;

    protected Section $section;

    protected ScmSubjectGroup $group;

    protected function buildScmWorld(int $level = 7): void
    {
        $this->sy = SchoolYear::create([
            'name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2026-06-01', 'end_date' => '2026-12-31', 'is_current' => true,
        ]);
        SchoolYearQuarter::create([
            'school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2026-07-01', 'end_date' => '2026-09-30',
        ]);
        $this->section = $this->makeScmSection($level);
        $this->group = ScmSubjectGroup::create([
            'school_year_id' => $this->sy->id, 'level_id' => $level, 'strand' => null, 'label' => "Grade {$level}",
        ]);
        $this->seedStanine();
    }

    protected function makeScmSection(int $level = 7, array $overrides = []): Section
    {
        return Section::create(array_merge([
            'levelid' => $level, 'sectionname' => 'Opal-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ], $overrides));
    }

    /** A simple monotone stanine table (39..100 → 4.5..1.0). Real values are irrelevant to SCM logic. */
    protected function seedStanine(): void
    {
        if (DB::table('stanine_lookup')->exists()) {
            return;
        }
        $rows = [];
        for ($pct = 100; $pct >= 39; $pct--) {
            $rows[] = [
                'percentage' => $pct, 'grade_equivalent' => round(1 + (100 - $pct) * (3.51 / 61), 3),
                'adjectival_equivalent' => $pct >= 75 ? 'Passed' : 'Failed', 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('stanine_lookup')->insert($rows);
    }

    protected function addSubjectItem(string $label, string $patterns, float $weight = 1.0, bool $smct = false, int $sort = 0): ScmSubjectGroupItem
    {
        return ScmSubjectGroupItem::create([
            'group_id' => $this->group->id, 'label' => $label, 'patterns' => $patterns,
            'weight' => $weight, 'in_smct' => $smct, 'sort' => $sort,
        ]);
    }

    /** @return int the new students.id */
    protected function makeScmStudent(string $last, string $first, string $sex = 'M', array $extra = []): int
    {
        return DB::table('students')->insertGetId(array_merge([
            'lastname' => $last, 'firstname' => $first, 'middlename' => 'X', 'sex' => $sex, 'batch' => '2026',
        ], $extra));
    }

    protected function enrollScm(int $studentId, ?Section $section = null, string $status = 'enrolled'): StudentEnrollment
    {
        $section ??= $this->section;

        return StudentEnrollment::create([
            'student_id' => $studentId, 'section_id' => $section->id, 'school_year_id' => $this->sy->id,
            'status' => $status, 'grade_level' => $section->levelid, 'enrollment_date' => '2026-06-15',
        ]);
    }

    /**
     * One class record with one numeric (or compliance) option, one category "Written Work" (weight 1.0), one
     * assessment (max $max) in quarter $quarterNo, and one score per student. Pass $existing to add another
     * quarter to an existing record (same option/category).
     *
     * @param  array<int,float|null>  $scoreByStudent  students.id => raw score (null = no score row)
     */
    protected function makeScmClassRecord(
        string $subjectName,
        array $scoreByStudent,
        bool $compliance = false,
        float $max = 100,
        int $quarterNo = 1,
        ?ClassRecord $existing = null,
    ): ClassRecord {
        if ($existing) {
            $record = $existing->loadMissing('gradingOption.categories');
            $option = $record->gradingOption;
            $category = $option->categories->first();
        } else {
            $subject = Subject::create([
                'school_year_id' => $this->sy->id, 'code' => 'S-'.uniqid(), 'name' => $subjectName,
                'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
                'grade_level' => $this->section->levelid, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
            ]);
            $option = GradingOption::create([
                'name' => 'Opt-'.uniqid(), 'is_active' => true, 'grading_mode' => $compliance ? 'compliance' : 'numeric',
            ]);
            $category = GradingCategory::create([
                'grading_option_id' => $option->id, 'name' => 'Written Work', 'code' => 'WW',
                'weight' => 1.0, 'max_assessments' => 5, 'sort_order' => 1,
            ]);
            $record = ClassRecord::create([
                'subject_id' => $subject->id, 'section_id' => $this->section->id, 'grading_option_id' => $option->id,
                'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => $subjectName,
                'year_level_section' => "G-{$this->section->levelid} {$this->section->sectionname}",
                'teacher_id' => User::factory()->create()->id, 'status' => 'draft',
            ]);
        }

        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => $quarterNo, 'is_locked' => false,
        ]);
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Quiz 1', 'max_score' => $max, 'sort_order' => 1,
        ]);
        $seq = 1;
        foreach ($scoreByStudent as $studentId => $score) {
            $crs = ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $studentId,
                'family_name' => 'F', 'given_name' => 'G', 'sequence_number' => $seq++, 'is_active' => true,
            ]);
            if ($score !== null) {
                ClassRecordScore::create([
                    'class_record_student_id' => $crs->id, 'class_record_assessment_id' => $assessment->id, 'score' => $score,
                ]);
            }
        }

        return $record;
    }

    protected function makeScmPacket(int $quarter = 1, ?Section $section = null): ScmPacket
    {
        return ScmPacket::create([
            'section_id' => ($section ?? $this->section)->id, 'school_year_id' => $this->sy->id,
            'quarter' => $quarter, 'status' => 'draft',
        ]);
    }

    protected function assignAdviser(User $user, Section $section, string $categoryCode = 'HR_ADV'): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(['code' => $categoryCode], ['name' => $categoryCode, 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);
    }

    protected function assignGradeWideCoordinator(User $user, string $code): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(['code' => 'COORD'], ['name' => 'COORD', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => null,
            'code' => $code, 'name' => 'HR Coordinator', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);

        return LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => null, 'load_units' => 3,
            'description' => 'HR Coordinator', 'designation_id' => $designation->id,
        ]);
    }

    /** @param list<string> $permissions */
    protected function grant(User $user, array $permissions): User
    {
        $role = Role::create(['name' => 'ScmRole_'.uniqid()]);
        foreach ($permissions as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['module' => 'SCM', 'description' => $name]);
            $role->permissions()->attach($permission->id);
        }
        $user->roles()->attach($role->id);

        return $user;
    }
}
```

`tests/Feature/SCM/ScmAccessTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\User;
use App\Services\SCM\ScmAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAccessTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(8);
    }

    public function test_adviser_edits_and_views_only_own_section(): void
    {
        $adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $other = $this->makeScmSection(8);
        $this->assignAdviser($adviser, $this->section);

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canEditSection($adviser, $this->section->id));
        $this->assertTrue($access->canViewSection($adviser, $this->section->id));
        $this->assertFalse($access->canEditSection($adviser, $other->id));
        $this->assertFalse($access->canViewSection($adviser, $other->id));
        $this->assertSame([$this->section->id], $access->visibleSectionIds($adviser));
    }

    public function test_grade_wide_coordinator_views_grade_but_cannot_edit(): void
    {
        $coordinator = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $second = $this->makeScmSection(8);
        $this->assignGradeWideCoordinator($coordinator, 'COORD-HRG8');

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canViewSection($coordinator, $this->section->id));
        $this->assertTrue($access->canViewSection($coordinator, $second->id));
        $this->assertFalse($access->canEditSection($coordinator, $this->section->id));
    }

    public function test_view_all_reviewer_is_read_only(): void
    {
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        $access = app(ScmAccess::class);
        $this->assertTrue($access->canViewSection($reviewer, $this->section->id));
        $this->assertFalse($access->canEditSection($reviewer, $this->section->id));
        $this->assertNull($access->visibleSectionIds($reviewer));
    }

    public function test_user_without_permissions_sees_nothing(): void
    {
        $nobody = User::factory()->create();

        $access = app(ScmAccess::class);
        $this->assertFalse($access->canViewSection($nobody, $this->section->id));
        $this->assertSame([], $access->visibleSectionIds($nobody));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmAccessTest` — Expected: FAIL (class not found).

- [ ] **Step 3: Implement**

`SCMPermissionSeeder.php` (same shape as `AttendanceMonitoringPermissionSeeder`):

```php
<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * SCM Documents permissions. Prod never auto-seeds: run manually via ECS exec after deploy.
 * Advisers are scoped by section server-side (ScmAccess), so granting scm.packet.edit to the
 * Faculty role is safe. Missing roles are skipped; assign extra roles from the Roles UI.
 */
class SCMPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'scm.packet.view' => 'View own-section SCM packets',
        'scm.packet.view-all' => 'View every section\'s SCM packets (read-only review)',
        'scm.packet.edit' => 'Edit narratives of own-section SCM packets',
        'scm.packet.submit' => 'Submit own-section SCM packets',
        'scm.packet.check' => 'Check (coordinator review) submitted SCM packets',
        'scm.packet.lock' => 'Lock checked SCM packets',
        'scm.packet.unlock' => 'Unlock locked SCM packets (Administrator)',
        'scm.character.edit' => 'Enter character ratings for own section',
        'scm.config.manage' => 'Manage SCM subject groups, rules and signatories',
        'scm.guidance.context' => 'See guidance referral metadata (dates/status only, never contents) inside an SCM packet',
    ];

    private const ROLE_MAP = [
        'Faculty' => ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit', 'scm.guidance.context'],
        'Registrar' => ['scm.packet.view-all'],
        'CID Chief' => ['scm.packet.view-all'],
        'Administrator' => ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock', 'scm.config.manage', 'scm.guidance.context'],
    ];

    public function run(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $name => $description) {
            $ids[$name] = Permission::updateOrCreate(
                ['name' => $name],
                ['module' => 'SCM', 'description' => $description],
            )->id;
        }

        foreach (self::ROLE_MAP as $roleName => $perms) {
            Role::where('name', $roleName)->first()
                ?->permissions()->syncWithoutDetaching(array_map(fn ($p) => $ids[$p], $perms));
        }
    }
}
```

`ScmAccess.php`:

```php
<?php

namespace App\Services\SCM;

use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;

class ScmAccess
{
    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
    ) {
    }

    public function visibleSectionIds(User $user): ?array
    {
        if ($user->isSuperAdmin() || $user->hasPermission('scm.packet.view-all')) {
            return null;
        }
        if (! $user->hasPermission('scm.packet.view')) {
            return [];
        }

        return $this->scopedSectionIds($user);
    }

    public function canViewSection(User $user, int $sectionId): bool
    {
        $ids = $this->visibleSectionIds($user);

        return $ids === null || in_array($sectionId, $ids, true);
    }

    /** Sections the user can see through their advisory assignments (adviser + grade-wide coordinator range). */
    private function scopedSectionIds(User $user): array
    {
        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        return array_map('intval', $this->roster->scopedSectionIds($user, $term->id));
    }

    public function canEditSection(User $user, int $sectionId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->hasPermission('scm.packet.edit')) {
            return false;
        }

        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        return in_array($sectionId, $this->scope->directAdvisorySectionIds($user, $term->id), true);
    }
}
```

- [ ] **Step 4: Run seeder in dev and the test**

Run: `php artisan db:seed --class=SCMPermissionSeeder`, then `OTEL_SDK_DISABLED=true php artisan test --filter=ScmAccessTest` — Expected: PASS.

- [ ] **Step 5: Commit** — `git add database/seeders/SCMPermissionSeeder.php app/Services/SCM/ScmAccess.php tests/Feature/SCM/BuildsScmWorld.php tests/Feature/SCM/ScmAccessTest.php && git commit -m "feat(scm): permissions seeder and section-scoped access service"`

---

### Task 4: Data sources — grades, attendance, discipline, guidance

**Files:**
- Create: `app/Services/SCM/ScmGradeSource.php`, `ScmAttendanceSource.php`, `ScmDisciplineSource.php`, `ScmGuidanceSource.php`
- Test: `tests/Feature/SCM/ScmAttendanceSourceTest.php`, `tests/Feature/SCM/ScmGradeSourceTest.php`, `tests/Feature/SCM/ScmDisciplineSourceTest.php`, `tests/Feature/SCM/ScmGuidanceSourceTest.php`

**Interfaces:**
- Consumes: `GradeComputationService::computeFullClassRecord()`, `StanineLookup`, `ClassRecord`, `ClassRecordQuarter`, `AttendanceSetting::deductionPoints()`, `AttendanceRecord`/`AttendanceDate`, `DisciplineCase`, `Consultation`.
- Produces:
  - `ScmGradeSource::forSection(int $sectionId, int $schoolYearId, int $quarter, array $items): array` where `$items` is the list of `ScmSubjectGroupItem` rows → returns `array<int $studentId, array<string $itemLabel, array{grade:?float, subject:string, compliance:bool, class_record_id:int}>>`. Also `lowGradeDetails(int $classRecordId, int $studentId, int $quarter): array{previous:?float, breakdown:list<array{label:string,score:string,weighted:float}>}`. Quarter grade = the **running grade** (same rolling formula as the report card: Q1 = GE; Qn = floor3(GE·2/3 + prev·1/3)); compliance-mode records yield `compliance:true, grade:null`.
  - `ScmAttendanceSource::forSection(int $sectionId, array $studentIds, string $start, string $end): array` → `array<int $studentId, array<string 'Y-m', array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int,points:float}>>`. `points = UT·tardy + UCC·cutting + UA·absence` using `AttendanceSetting::deductionPoints()`. Absent+`n_a` counts as unexcused (same as `MonthlyReportService`). Cutting = `class_record_attendance_records.status='cut_class'` split by `excused_status`, plus the "suspected" absent-while-present-in-homeroom rows (always unexcused), de-duplicated by record id.
  - `ScmGuidanceSource::forStudents(array $studentIds, string $start, string $end): array` → `array<int $studentId, list<array{id:int, date:'Y-m-d', type:'student'|'referred', categories:?string, status:string, session_report:bool}>>`. Metadata only. Includes a row only when `consultation_type IN ('student','referred')` (so an employee consultation whose `requestor_id` collides with a student id is never attributed), dated by `COALESCE(date_time_assigned, date_time_preferred, created_at)` inside `[start, end]`.
  - `ScmAttendanceSource::reasonsForSection(int $sectionId, string $start, string $end): array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>}` — unexcused remarks, lowercased/trimmed, by frequency.
  - `ScmDisciplineSource::casesFor(array $studentIds, string $start, string $end): array` → `array<int $studentId, list<array{case_no,offense,date,status,sanction,resolution,interventions}>>`; `contextCounts(array $studentIds, string $start, string $end): array<int, array{discipline:int, clinic:int}>`.

- [ ] **Step 1: Write the failing attendance test**

`tests/Feature/SCM/ScmAttendanceSourceTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\User;
use App\Services\SCM\ScmAttendanceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmAttendanceSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->teacher = User::factory()->create();
        $this->sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($this->sid);
    }

    private function homeroom(string $date, string $status, string $excused = 'n_a', ?string $remarks = null, bool $incUniform = false): void
    {
        $day = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $this->teacher->id],
        );
        AttendanceRecord::create([
            'homeroom_attendance_date_id' => $day->id, 'student_id' => $this->sid, 'status' => $status,
            'excused_status' => $excused, 'remarks' => $remarks, 'incomplete_uniform' => $incUniform,
        ]);
    }

    /** A subject-level (class record) attendance row for the student; needs a class record from makeScmClassRecord(). */
    private function subjectRow(string $date, string $status, string $excused): void
    {
        $crs = ClassRecordStudent::where('student_id', $this->sid)->firstOrFail();
        $cad = ClassRecordAttendanceDate::firstOrCreate(
            ['class_record_quarter_id' => $crs->class_record_quarter_id, 'date' => $date], ['sort_order' => 1],
        );
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $cad->id, 'class_record_student_id' => $crs->id,
            'status' => $status, 'excused_status' => $excused,
        ]);
    }

    private function forQuarter(): array
    {
        return app(ScmAttendanceSource::class)->forSection($this->section->id, [$this->sid], '2026-07-01', '2026-09-30');
    }

    public function test_tardies_and_absences_are_split_by_excused_status_with_points(): void
    {
        $this->homeroom('2026-07-06', 'tardy', 'excused');
        $this->homeroom('2026-07-07', 'tardy', 'unexcused');
        $this->homeroom('2026-07-08', 'tardy', 'n_a');                     // n_a counts as unexcused until a slip resolves it
        $this->homeroom('2026-07-09', 'absent', 'unexcused');
        $this->homeroom('2026-07-10', 'absent', 'excused');
        $this->homeroom('2026-07-13', 'present', 'n_a', null, true);       // incomplete uniform

        $this->assertSame(
            ['ET' => 1, 'UT' => 2, 'ECC' => 0, 'UCC' => 0, 'EA' => 1, 'UA' => 1, 'inc_uniform' => 1, 'points' => 1.4],   // 2×0.2 + 1×1.0
            $this->forQuarter()[$this->sid]['2026-07'],
        );
    }

    public function test_cutting_is_split_by_excused_and_a_suspected_mismatch_counts_once_as_unexcused(): void
    {
        $this->makeScmClassRecord('Math 1', [$this->sid => 90]);
        $this->subjectRow('2026-08-03', 'cut_class', 'excused');           // ECC
        $this->subjectRow('2026-08-04', 'cut_class', 'n_a');               // UCC
        $this->subjectRow('2026-08-05', 'absent', 'n_a');                  // subject says absent…
        $this->homeroom('2026-08-05', 'present');                          // …but homeroom says present → suspected cutting (UCC)
        $this->subjectRow('2026-08-06', 'absent', 'n_a');                  // genuine absence: homeroom also absent
        $this->homeroom('2026-08-06', 'absent', 'unexcused');

        $m = $this->forQuarter()[$this->sid]['2026-08'];

        $this->assertSame(1, $m['ECC']);
        $this->assertSame(2, $m['UCC']);
        $this->assertSame(1, $m['UA']);
        $this->assertSame(2.0, $m['points']);                              // 2×0.5 + 1×1.0
    }

    public function test_records_outside_the_quarter_and_students_without_records_are_ignored(): void
    {
        $this->homeroom('2026-11-02', 'absent', 'unexcused');

        $this->assertSame([], $this->forQuarter()[$this->sid] ?? []);
    }

    public function test_reasons_tally_unexcused_remarks_case_insensitively(): void
    {
        $this->homeroom('2026-07-06', 'tardy', 'unexcused', 'Overslept');
        $this->homeroom('2026-07-07', 'tardy', 'unexcused', 'overslept ');
        $this->homeroom('2026-07-08', 'tardy', 'excused', 'traffic');      // excused: ignored
        $this->homeroom('2026-07-09', 'absent', 'unexcused', 'Sick');

        $this->assertSame(
            ['tardies' => ['overslept' => 2], 'absences' => ['sick' => 1], 'cutting' => []],
            app(ScmAttendanceSource::class)->reasonsForSection($this->section->id, '2026-07-01', '2026-09-30'),
        );
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmAttendanceSourceTest` → FAIL (class not found).

- [ ] **Step 3: Implement `ScmAttendanceSource`**

```php
<?php

namespace App\Services\SCM;

use App\Models\HomeroomAttendance\AttendanceSetting;
use Illuminate\Support\Facades\DB;

class ScmAttendanceSource
{
    /** @param list<int> $studentIds */
    public function forSection(int $sectionId, array $studentIds, string $start, string $end): array
    {
        $weights = AttendanceSetting::deductionPoints();
        $out = [];
        $bump = function (int $sid, string $month, string $key, int $n = 1) use (&$out): void {
            $out[$sid][$month] ??= ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0];
            $out[$sid][$month][$key] += $n;
        };

        $rows = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->where('had.section_id', $sectionId)
            ->whereBetween('had.date', [$start, $end])
            ->whereIn('har.student_id', $studentIds)
            ->select('har.student_id', 'had.date', 'har.status', 'har.excused_status', 'har.incomplete_uniform')
            ->get();

        foreach ($rows as $r) {
            $month = substr((string) $r->date, 0, 7);
            $excused = $r->excused_status === 'excused';
            if ($r->status === 'tardy') {
                $bump($r->student_id, $month, $excused ? 'ET' : 'UT');
            } elseif ($r->status === 'absent') {
                $bump($r->student_id, $month, $excused ? 'EA' : 'UA');
            }
            if ($r->incomplete_uniform) {
                $bump($r->student_id, $month, 'inc_uniform');
            }
        }

        foreach ($this->cuttingRows($sectionId, $studentIds, $start, $end) as $r) {
            $bump($r->student_id, substr((string) $r->date, 0, 7), $r->excused ? 'ECC' : 'UCC');
        }

        foreach ($out as $sid => $months) {
            foreach ($months as $month => $c) {
                $out[$sid][$month]['points'] = round(
                    $c['UT'] * $weights['tardy'] + $c['UCC'] * $weights['cutting'] + $c['UA'] * $weights['absence'],
                    2,
                );
            }
        }

        return $out;
    }

    /** Asserted cut_class rows (excused or not) ∪ suspected absent-but-present-in-homeroom rows (unexcused). */
    private function cuttingRows(int $sectionId, array $studentIds, string $start, string $end)
    {
        $asserted = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->whereIn('crs.student_id', $studentIds)
            ->whereBetween('cad.date', [$start, $end])
            ->selectRaw("car.id as car_id, crs.student_id, cad.date, (car.excused_status = 'excused') as excused");

        $suspected = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('homeroom_attendance_dates as had', function ($j) use ($sectionId) {
                $j->on('had.date', '=', 'cad.date')->where('had.section_id', '=', $sectionId);
            })
            ->join('homeroom_attendance_records as har', function ($j) {
                $j->on('har.homeroom_attendance_date_id', '=', 'had.id')->on('har.student_id', '=', 'crs.student_id');
            })
            ->where('car.status', 'absent')
            ->where('car.excused_status', '!=', 'excused')
            ->whereIn('har.status', ['present', 'tardy'])
            ->whereIn('crs.student_id', $studentIds)
            ->whereBetween('cad.date', [$start, $end])
            ->selectRaw('car.id as car_id, crs.student_id, cad.date, 0 as excused');

        return DB::query()->fromSub($asserted->union($suspected), 'cut_rows')
            ->groupBy('car_id', 'student_id', 'date', 'excused')
            ->select('car_id', 'student_id', 'date', 'excused')
            ->get();
    }

    /** @return array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>} unexcused remarks, lowercased/trimmed, by frequency */
    public function reasonsForSection(int $sectionId, string $start, string $end): array
    {
        $out = ['tardies' => [], 'absences' => [], 'cutting' => []];
        $tally = function (string $kind, ?string $remark) use (&$out): void {
            $key = mb_strtolower(trim((string) $remark));
            if ($key !== '') {
                $out[$kind][$key] = ($out[$kind][$key] ?? 0) + 1;
            }
        };

        $rows = DB::table('homeroom_attendance_records as har')
            ->join('homeroom_attendance_dates as had', 'had.id', '=', 'har.homeroom_attendance_date_id')
            ->where('had.section_id', $sectionId)
            ->whereBetween('had.date', [$start, $end])
            ->whereIn('har.status', ['tardy', 'absent'])
            ->where('har.excused_status', '!=', 'excused')
            ->select('har.status', 'har.remarks')
            ->get();
        foreach ($rows as $r) {
            $tally($r->status === 'tardy' ? 'tardies' : 'absences', $r->remarks);
        }

        $cuts = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', '!=', 'excused')
            ->whereBetween('cad.date', [$start, $end])
            ->pluck('car.remarks');
        foreach ($cuts as $remark) {
            $tally('cutting', $remark);
        }

        return $out;
    }
}
```

- [ ] **Step 4: Run attendance test to verify it passes** — PASS.

- [ ] **Step 5: Grade source — failing test, then implement `ScmGradeSource`**

`tests/Feature/SCM/ScmGradeSourceTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\StanineLookup;
use App\Services\ClassRecord\GradeComputationService;
use App\Services\SCM\ScmGradeSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmGradeSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    private function ge(float $pct): float
    {
        return app(GradeComputationService::class)
            ->lookupGradeEquivalent($pct, StanineLookup::orderByDesc('percentage')->get())['gradeEquivalent'];
    }

    public function test_quarter_grade_matches_the_grader_for_the_score_percentage(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame($this->ge(90.0), $out[$sid]['MATH 1']['grade']);
        $this->assertSame('Math 1', $out[$sid]['MATH 1']['subject']);
        $this->assertFalse($out[$sid]['MATH 1']['compliance']);
    }

    public function test_student_with_no_scores_gets_null_not_a_failing_grade(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Math 1', [$sid => null]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertArrayHasKey('MATH 1', $out[$sid]);
        $this->assertNull($out[$sid]['MATH 1']['grade']);
    }

    public function test_compliance_option_is_flagged_and_has_no_numeric_grade(): void
    {
        $item = $this->addSubjectItem('VAL ED 1', 'val ed');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Val Ed 1', [$sid => 80], true);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertTrue($out[$sid]['VAL ED 1']['compliance']);
        $this->assertNull($out[$sid]['VAL ED 1']['grade']);
    }

    public function test_multi_pattern_slot_matches_whichever_subject_the_student_took(): void
    {
        $item = $this->addSubjectItem('SCIENCE CORE', 'biology|chemistry|physics');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $this->makeScmClassRecord('Chemistry 3', [$sid => 88]);

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 1, [$item]);

        $this->assertSame('Chemistry 3', $out[$sid]['SCIENCE CORE']['subject']);
    }

    public function test_rolling_running_grade_and_previous_quarter_in_details(): void
    {
        $item = $this->addSubjectItem('MATH 1', 'math 1');
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $record = $this->makeScmClassRecord('Math 1', [$sid => 90]);
        $this->makeScmClassRecord('Math 1', [$sid => 60], false, 100, 2, $record);

        $g1 = $this->ge(90.0);
        $g2 = $this->ge(60.0);
        $running2 = floor((($g2 * 2 / 3) + ($g1 / 3)) * 1000) / 1000;

        $out = app(ScmGradeSource::class)->forSection($this->section->id, $this->sy->id, 2, [$item]);
        $this->assertSame($running2, $out[$sid]['MATH 1']['grade']);
        $this->assertSame($record->id, $out[$sid]['MATH 1']['class_record_id']);

        $details = app(ScmGradeSource::class)->lowGradeDetails($record->id, $sid, 2);
        $this->assertSame($g1, $details['previous']);
        $this->assertSame('Written Work (100%)', $details['breakdown'][0]['label']);
        $this->assertSame('60/100', $details['breakdown'][0]['score']);
        $this->assertEqualsWithDelta(0.6, $details['breakdown'][0]['weighted'], 0.0001);
    }
}
```

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmGradeSourceTest` → FAIL (class not found). Then implement `app/Services/SCM/ScmGradeSource.php` (the quarter-GE and rolling logic deliberately mirror `StudentTranscriptService::computeSingleQuarterGE` / `computeGradeForRecord`, which feed the report card):

```php
<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\StanineLookup;
use App\Models\SCM\ScmSubjectGroupItem;
use App\Services\ClassRecord\GradeComputationService;

class ScmGradeSource
{
    public function __construct(private GradeComputationService $grader)
    {
    }

    /**
     * @param  iterable<ScmSubjectGroupItem>  $items
     * @return array<int, array<string, array{grade:?float, subject:string, compliance:bool, class_record_id:int}>>
     *         students.id => item label => entry. A label is absent when the student has no matching class record row.
     */
    public function forSection(int $sectionId, int $schoolYearId, int $quarter, iterable $items): array
    {
        $items = collect($items);
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
        $records = ClassRecord::with('gradingOption.categories')
            ->where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
            ->whereNull('archived_at')->orderBy('id')->get();

        $out = [];
        foreach ($records as $record) {
            $item = $this->matchItem($items, (string) $record->subject_name);
            if (! $item || ! $record->gradingOption) {
                continue;
            }
            $compliance = $record->gradingOption->grading_mode === 'compliance';
            foreach ($this->runningByQuarter($record, $quarter, $stanine) as $studentId => $byQuarter) {
                // First matching record wins when several fit a multi-pattern slot (documented limitation).
                $out[$studentId][$item->label] ??= [
                    'grade' => $compliance ? null : ($byQuarter[$quarter] ?? null),
                    'subject' => (string) $record->subject_name,
                    'compliance' => $compliance,
                    'class_record_id' => $record->id,
                ];
            }
        }

        return $out;
    }

    /**
     * Previous-quarter running grade and the current quarter's category breakdown, for the Low Grade Report.
     *
     * @return array{previous:?float, breakdown:list<array{label:string,score:string,weighted:float}>}
     */
    public function lowGradeDetails(int $classRecordId, int $studentId, int $quarter): array
    {
        $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
        $record = ClassRecord::with('gradingOption.categories')->findOrFail($classRecordId);
        $running = $this->runningByQuarter($record, $quarter, $stanine, $studentId)[$studentId] ?? [];
        $previous = $quarter > 1 ? ($running[$quarter - 1] ?? null) : null;

        $breakdown = [];
        $qModel = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->with(['assessments', 'students.scores'])->first();
        $row = $qModel?->students->firstWhere('student_id', $studentId);
        if ($qModel && $row && $record->gradingOption) {
            $scores = $row->scores->mapWithKeys(fn ($s) => [$s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null]);
            foreach ($record->gradingOption->categories as $category) {
                $assessments = $qModel->assessments->where('grading_category_id', $category->id);
                if ($assessments->isEmpty()) {
                    continue;
                }
                $total = (float) $assessments->sum(fn ($a) => (float) ($scores[$a->id] ?? 0));
                $max = (float) $assessments->sum(fn ($a) => (float) $a->max_score);
                $weight = (float) $category->weight;
                $breakdown[] = [
                    'label' => sprintf('%s (%s%%)', $category->name, $this->num($weight * 100)),
                    'score' => $this->num($total).'/'.$this->num($max),
                    'weighted' => $max > 0 ? round($total / $max * $weight, 4) : 0.0,
                ];
            }
        }

        return ['previous' => $previous, 'breakdown' => $breakdown];
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    private function matchItem($items, string $subjectName): ?ScmSubjectGroupItem
    {
        $haystack = mb_strtolower($subjectName);

        return $items->first(function (ScmSubjectGroupItem $item) use ($haystack) {
            foreach ($item->patternList() as $pattern) {
                if ($pattern !== '' && str_contains($haystack, mb_strtolower($pattern))) {
                    return true;
                }
            }

            return false;
        });
    }

    /** @return array<int, array<int, ?float>> students.id => quarter => running grade (null = no scores entered) */
    private function runningByQuarter(ClassRecord $record, int $upTo, array $stanine, ?int $onlyStudentId = null): array
    {
        $result = [];
        for ($q = 1; $q <= $upTo; $q++) {
            $quarter = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $q)
                ->with(['assessments', 'students.scores'])->first();
            if (! $quarter) {
                continue;
            }
            foreach ($quarter->students as $row) {
                if (! $row->is_active || ($onlyStudentId !== null && (int) $row->student_id !== $onlyStudentId)) {
                    continue;
                }
                $ge = $this->quarterGE($record, $quarter, $row, $stanine);
                $prev = $result[$row->student_id][$q - 1] ?? null;
                $result[$row->student_id][$q] = match (true) {
                    $ge === null => null,
                    $q === 1 || $prev === null => $ge,
                    default => floor((($ge * 2 / 3) + ($prev / 3)) * 1000) / 1000,   // same floor3 as the report card
                };
            }
        }

        return $result;
    }

    private function quarterGE(ClassRecord $record, ClassRecordQuarter $quarter, $studentRow, array $stanine): ?float
    {
        if ($studentRow->scores->whereNotNull('score')->isEmpty()) {
            return null;                                                  // nothing entered: INC, never a failing 5.0
        }

        $categories = $record->gradingOption->categories->map(fn ($cat) => [
            'id' => $cat->id, 'code' => $cat->code, 'weight' => (float) $cat->weight,
            'assessments' => $quarter->assessments->where('grading_category_id', $cat->id)->sortBy('sort_order')
                ->map(fn ($a) => ['id' => $a->id, 'maxScore' => (float) $a->max_score])->values()->toArray(),
        ])->toArray();

        $result = $this->grader->computeFullClassRecord([
            'quarter' => 1,                                               // standalone quarter: rolling is applied by the caller
            'gradingOption' => ['categories' => $categories],
            'students' => [[
                'id' => $studentRow->id,
                'scores' => $studentRow->scores->mapWithKeys(fn ($s) => [
                    $s->class_record_assessment_id => $s->score !== null ? (float) $s->score : null,
                ])->toArray(),
            ]],
            'stanineLookup' => $stanine,
            'previousQuarterGrades' => [],
        ]);

        $ge = $result['students'][0]['runningGrade'] ?? null;

        return $ge === null ? null : (float) $ge;
    }
}
```

Re-run the test → PASS. (Implementers: if a real class record in dev disagrees with the report card, compare against `StudentTranscriptService::computeGradeForRecord` before changing anything — the report card is the reference.)

- [ ] **Step 6: Discipline and clinic source — failing test, then implement**

`tests/Feature/SCM/ScmDisciplineSourceTest.php`:

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\User;
use App\Services\SCM\ScmDisciplineSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmDisciplineSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    public function test_returns_in_range_cases_and_context_counts(): void
    {
        $this->buildScmWorld(7);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $filer = User::factory()->create();
        $offenseId = DB::table('discipline_offenses')->insertGetId([
            'title' => 'Tardiness', 'level' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $case = fn (string $no, string $date) => DB::table('discipline_cases')->insert([
            'case_no' => $no, 'student_id' => $sid, 'filer_id' => $filer->id, 'offense_id' => $offenseId,
            'incident_date' => $date, 'date_filed' => $date, 'status' => 'resolved', 'sanction' => 'Warning',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $case('DISC-2026-08-001', '2026-08-10');
        $case('DISC-2026-11-001', '2026-11-10');                          // outside the quarter
        DB::table('consultations')->insert([
            'student_id' => $sid, 'reason' => 'Headache', 'status' => 'Done', 'date_attended' => '2026-08-12',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $src = app(ScmDisciplineSource::class);
        $cases = $src->casesFor([$sid], '2026-07-01', '2026-09-30');

        $this->assertCount(1, $cases[$sid]);
        $this->assertSame('Tardiness', $cases[$sid][0]['offense']);
        $this->assertSame('2026-08-10', $cases[$sid][0]['date']);
        $this->assertSame('Warning', $cases[$sid][0]['sanction']);
        $this->assertSame([$sid => ['discipline' => 1, 'clinic' => 1]], $src->contextCounts([$sid], '2026-07-01', '2026-09-30'));
        $this->assertSame([], $src->casesFor([], '2026-07-01', '2026-09-30'));
    }
}
```

(If the `consultations` or `discipline_cases` insert complains about another NOT NULL column, add that column to the test insert — the production schema is the authority.)

Run → FAIL. Implement `app/Services/SCM/ScmDisciplineSource.php`:

```php
<?php

namespace App\Services\SCM;

use Illuminate\Support\Facades\DB;

class ScmDisciplineSource
{
    /**
     * @param  list<int>  $studentIds
     * @return array<int, list<array{case_no:string,offense:string,date:string,status:string,sanction:?string,resolution:?string,interventions:?string}>>
     */
    public function casesFor(array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = DB::table('discipline_cases as dc')
            ->leftJoin('discipline_offenses as dof', 'dof.id', '=', 'dc.offense_id')
            ->whereIn('dc.student_id', $studentIds)
            ->whereRaw('COALESCE(dc.incident_date, dc.date_filed) BETWEEN ? AND ?', [$start, $end])
            ->orderByRaw('COALESCE(dc.incident_date, dc.date_filed)')
            ->select('dc.student_id', 'dc.case_no', 'dc.nature_of_offense', 'dc.incident_date', 'dc.date_filed',
                'dc.status', 'dc.sanction', 'dc.resolution', 'dc.interventions_done', 'dof.title as offense_title')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->student_id][] = [
                'case_no' => (string) $r->case_no,
                'offense' => $r->offense_title ?: ($r->nature_of_offense ?: 'Unspecified'),
                'date' => substr((string) ($r->incident_date ?: $r->date_filed), 0, 10),
                'status' => (string) $r->status,
                'sanction' => $r->sanction,
                'resolution' => $r->resolution,
                'interventions' => $r->interventions_done,
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $studentIds
     * @return array<int, array{discipline:int, clinic:int}>
     */
    public function contextCounts(array $studentIds, string $start, string $end): array
    {
        $out = [];
        foreach ($studentIds as $id) {
            $out[(int) $id] = ['discipline' => 0, 'clinic' => 0];
        }
        if ($studentIds === []) {
            return $out;
        }

        $discipline = DB::table('discipline_cases')->whereIn('student_id', $studentIds)
            ->whereRaw('COALESCE(incident_date, date_filed) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('student_id')->selectRaw('student_id, COUNT(*) as c')->pluck('c', 'student_id');
        $clinic = DB::table('consultations')->whereIn('student_id', $studentIds)
            ->whereRaw('DATE(COALESCE(date_attended, scheduled_at, created_at)) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('student_id')->selectRaw('student_id, COUNT(*) as c')->pluck('c', 'student_id');

        foreach ($discipline as $sid => $c) {
            $out[(int) $sid]['discipline'] = (int) $c;
        }
        foreach ($clinic as $sid => $c) {
            $out[(int) $sid]['clinic'] = (int) $c;
        }

        return $out;
    }
}
```

Re-run → PASS.

- [ ] **Step 6b: Guidance source — failing test, then implement**

```php
<?php
// tests/Feature/SCM/ScmGuidanceSourceTest.php
namespace Tests\Feature\SCM;

use App\Models\GuidanceConsultation;
use App\Models\GuidanceSessionReport;
use App\Services\SCM\ScmGuidanceSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmGuidanceSourceTest extends TestCase
{
    use RefreshDatabase;

    private function consult(int $requestorId, string $type, string $when, string $status = 'Done Intervention'): GuidanceConsultation
    {
        return GuidanceConsultation::create([
            'requestor_id' => $requestorId,
            'concern' => 'SECRET CONCERN',
            'description' => 'SECRET DESCRIPTION',
            'intervention' => 'SECRET INTERVENTION',
            'status' => $status,
            'consultation_type' => $type,
            'referral_category' => 'Academic, Behavior',
            'date_time_assigned' => $when,
        ]);
    }

    public function test_returns_only_in_range_student_and_referred_metadata(): void
    {
        $student = (object) ['id' => DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ])];
        $inRange = $this->consult($student->id, 'referred', '2026-08-12 10:00:00');
        $this->consult($student->id, 'student', '2026-11-30 10:00:00');          // outside the quarter
        $this->consult($student->id, 'employee', '2026-08-13 10:00:00');         // wrong type: requestor_id is a users.id
        GuidanceSessionReport::create([
            'consultation_id' => $inRange->id, 'cs_no' => 'CS-1', 'date_filed' => '2026-08-12', 'school_year' => '2026-2027',
            'client_name' => 'X', 'referral_strategies' => ['Referral'], 'concern' => 'c', 'accomplished_by' => 1,
        ]);

        $out = app(ScmGuidanceSource::class)->forStudents([$student->id], '2026-07-01', '2026-10-02');

        $this->assertCount(1, $out[$student->id]);
        $row = $out[$student->id][0];
        $this->assertSame(['id', 'date', 'type', 'categories', 'status', 'session_report'], array_keys($row));
        $this->assertSame('2026-08-12', $row['date']);
        $this->assertSame('referred', $row['type']);
        $this->assertTrue($row['session_report']);
        $this->assertStringNotContainsString('SECRET', json_encode($out));
    }

    public function test_empty_input_returns_empty(): void
    {
        $this->assertSame([], app(ScmGuidanceSource::class)->forStudents([], '2026-07-01', '2026-10-02'));
    }
}
```

> There is no `Student` factory; students are created with `DB::table('students')->insertGetId([...])` exactly as `tests/Feature/HomeroomAttendance/MyAdvisoryTest.php::makeStudent()` does. Use that helper pattern in every SCM test.

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmGuidanceSourceTest` → FAIL (class not found). Then implement:

```php
<?php

namespace App\Services\SCM;

use Illuminate\Support\Facades\DB;

/**
 * Guidance referral METADATA ONLY. concern/description/intervention/counselor_notes/difficulties_presented
 * are confidential and must never be selected here.
 */
class ScmGuidanceSource
{
    /** @param list<int> $studentIds */
    public function forStudents(array $studentIds, string $start, string $end): array
    {
        if ($studentIds === []) {
            return [];
        }

        $when = 'COALESCE(gc.date_time_assigned, gc.date_time_preferred, gc.created_at)';

        $rows = DB::table('guidance_consultations as gc')
            ->leftJoin('guidance_session_reports as gsr', 'gsr.consultation_id', '=', 'gc.id')
            ->whereIn('gc.requestor_id', $studentIds)
            ->whereIn('gc.consultation_type', ['student', 'referred'])
            ->whereRaw("DATE({$when}) BETWEEN ? AND ?", [$start, $end])
            ->groupBy('gc.id')
            ->orderByRaw($when)
            ->selectRaw("gc.id, gc.requestor_id, gc.consultation_type, gc.referral_category, gc.status, DATE({$when}) as occurred_on, COUNT(gsr.id) as session_reports")
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->requestor_id][] = [
                'id' => (int) $r->id,
                'date' => (string) $r->occurred_on,
                'type' => (string) $r->consultation_type,
                'categories' => $r->referral_category,
                'status' => (string) $r->status,
                'session_report' => (int) $r->session_reports > 0,
            ];
        }

        return $out;
    }
}
```

Re-run the test → PASS.

- [ ] **Step 7: Run all four source tests** — `OTEL_SDK_DISABLED=true php artisan test --filter="ScmAttendanceSourceTest|ScmGradeSourceTest|ScmDisciplineSourceTest|ScmGuidanceSourceTest"` — Expected: PASS.

- [ ] **Step 8: Commit** — `git add app/Services/SCM/ScmGradeSource.php app/Services/SCM/ScmAttendanceSource.php app/Services/SCM/ScmDisciplineSource.php app/Services/SCM/ScmGuidanceSource.php tests/Feature/SCM/ScmAttendanceSourceTest.php tests/Feature/SCM/ScmGradeSourceTest.php tests/Feature/SCM/ScmDisciplineSourceTest.php tests/Feature/SCM/ScmGuidanceSourceTest.php && git commit -m "feat(scm): grade, attendance, discipline and guidance-metadata data sources"`

---

### Task 5: ScmDataCollector

**Files:**
- Create: `app/Services/SCM/ScmDataCollector.php`
- Test: `tests/Feature/SCM/ScmDataCollectorTest.php`

**Interfaces:**
- Consumes: `RosterService::studentsForSection(int $sectionId, int $schoolYearId): Collection<Student>` and `::currentAcademicTerm(SchoolYear): AcademicTerm`; `AdvisoryScheduleScopeService::adviserUserIdsBySection(int $termId, array $sectionIds): Collection` (keyed by section id → adviser user id); `PersonNameFormatter::formal(User): string`; Task 2 `ScmComputeService`, `ScmRules`; Task 4 sources (`ScmGradeSource::forSection/lowGradeDetails`, `ScmAttendanceSource::forSection/reasonsForSection`, `ScmDisciplineSource::casesFor/contextCounts`, `ScmGuidanceSource::forStudents`); `AttendanceDocuments::totals()` (Task 6).
- Produces: `ScmDataCollector::collect(ScmPacket $packet): array` — the contract every document builder consumes:

```php
[
  'meta' => ['section_id'=>int,'section'=>string,'level'=>int,'school_year'=>string,'quarter'=>int,
             'quarter_label'=>string,'quarter_start'=>'Y-m-d','quarter_end'=>'Y-m-d',
             'months'=>list<array{key:'Y-m',label:string}>,'adviser'=>?string],
  'rules' => array<string,float>,
  'subjects' => list<array{label:string,weight:float,in_smct:bool,compliance:bool}>,
  'students' => list<array{
      id:int, name:string, last:string, first:string, mi:string, sex:'M'|'F',
      scholar:?string,                     // 'City'|'Regional'|null
      dormer:bool,
      grades: array<string,array{grade:?float,subject:?string,compliance:bool,class_record_id:?int}>,
      smct:?float, gwa:?float, gwa_display:?float,    // gwa_display = trunc(gwa, 2)
      months: array<string,array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int,points:float}>,
      unexcused_points:float, perfect:bool, standing:string,
      cases: list<array>, context: array{discipline:int,clinic:int},
      guidance: list<array{id:int,date:string,type:string,categories:?string,status:string,session_report:bool}>,
      low_details: array<string,array{previous:?float,breakdown:list<array{label:string,score:string,weighted:float}>}>
  }>,                                      // ordered: males first, then females; alphabetical within sex
  'reasons' => array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>},
]
```
- A subject slot is "compliance" for the whole section when ANY student's class record for it uses compliance grading (e.g. Values Ed.): such slots are shown as "Comp" and excluded from SMCT/GWA for everyone. A non-compliance slot with a missing grade makes that student's SMCT/GWA `null` (never 0).
- `perfect` ignores incomplete-uniform marks (T/CC/A only), matching the SAPRep sheet.
- Throws `DomainException` (controllers turn it into a 422 that points at Settings) when the quarter has no start/end dates or no subject group with items exists for the section's grade level (+ strand).

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmDataCollectorTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
    }

    private function collect(): array
    {
        return app(ScmDataCollector::class)->collect($this->makeScmPacket());
    }

    public function test_collects_ordered_roster_grades_attendance_and_meta(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true, 1);
        $this->addSubjectItem('ENGLISH 1', 'english 1', 1.0, false, 2);
        $girl = $this->makeScmStudent('ZETA', 'Zed', 'F', ['schocat' => 'Regional', 'dormer' => 'Intern']);
        $boy = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        foreach ([$girl, $boy] as $id) {
            $this->enrollScm($id);
        }
        $this->enrollScm($gone, null, 'withdrawn');
        $this->makeScmClassRecord('Math 1', [$boy => 90, $girl => null]);      // the girl has no math scores
        $this->makeScmClassRecord('English 1', [$boy => 80, $girl => 85]);

        $teacher = User::factory()->create();
        $date = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => '2026-07-06', 'taken_by' => $teacher->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $date->id, 'student_id' => $boy, 'status' => 'tardy', 'excused_status' => 'unexcused']);

        $data = $this->collect();

        $this->assertSame([$boy, $girl], array_column($data['students'], 'id'));      // boys first; withdrawn student excluded
        [$b, $g] = $data['students'];
        $this->assertSame(['M', 'City', false], [$b['sex'], $b['scholar'], $b['dormer']]);
        $this->assertSame(['F', 'Regional', true], [$g['sex'], $g['scholar'], $g['dormer']]);
        $this->assertNotNull($b['gwa']);
        $this->assertNotNull($b['smct']);
        $this->assertSame(floor($b['gwa'] * 100) / 100, $b['gwa_display']);
        $this->assertNull($g['gwa']);                                                  // missing MATH 1 → null, never 0
        $this->assertSame(0.2, $b['unexcused_points']);
        $this->assertFalse($b['perfect']);
        $this->assertTrue($g['perfect']);
        $this->assertSame('Good Standing', $b['standing']);
        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($data['meta']['months'], 'key'));
        $this->assertSame('First Quarter', $data['meta']['quarter_label']);
        $this->assertSame('2026-2027', $data['meta']['school_year']);
        $this->assertSame(['MATH 1', 'ENGLISH 1'], array_column($data['subjects'], 'label'));
    }

    public function test_compliance_slot_is_excluded_from_gwa_for_everyone(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true, 1);
        $this->addSubjectItem('VAL ED 1', 'val ed', 1.0, false, 2);
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 90, $b => 85]);
        $this->makeScmClassRecord('Val Ed 1', [$a => 80], true);                       // $b has no Val Ed row at all

        $data = $this->collect();

        $this->assertTrue($data['students'][0]['grades']['VAL ED 1']['compliance']);
        $this->assertNotNull($data['students'][0]['gwa']);
        $this->assertNotNull($data['students'][1]['gwa']);                             // not penalised for the compliance slot
        $this->assertTrue(collect($data['subjects'])->firstWhere('label', 'VAL ED 1')['compliance']);
    }

    public function test_low_grade_details_are_attached_for_low_grades_only(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($a);
        $this->makeScmClassRecord('Math 1', [$a => 45]);                              // 45% → a failing GE (> 2.75, so a low grade)

        $s = $this->collect()['students'][0];

        $this->assertArrayHasKey('MATH 1', $s['low_details']);
        $this->assertNull($s['low_details']['MATH 1']['previous']);                    // quarter 1
        $this->assertSame('45/100', $s['low_details']['MATH 1']['breakdown'][0]['score']);
    }

    public function test_missing_subject_group_items_throws_a_domain_exception(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('SCM Settings');
        $this->collect();
    }

    public function test_quarter_without_dates_throws(): void
    {
        $this->addSubjectItem('MATH 1', 'math 1');
        \App\Models\ClassRecord\SchoolYearQuarter::where('quarter', 1)->update(['start_date' => null]);

        $this->expectException(DomainException::class);
        $this->collect();
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmDataCollectorTest`
Expected: FAIL (class `ScmDataCollector` not found).

- [ ] **Step 3: Implement `app/Services/SCM/ScmDataCollector.php`**

```php
<?php

namespace App\Services\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\PersonNameFormatter;
use App\Services\SCM\Documents\AttendanceDocuments;
use Carbon\CarbonPeriod;
use DomainException;

class ScmDataCollector
{
    private const QUARTER_LABELS = [1 => 'First Quarter', 2 => 'Second Quarter', 3 => 'Third Quarter', 4 => 'Fourth Quarter'];

    public function __construct(
        private RosterService $roster,
        private AdvisoryScheduleScopeService $scope,
        private PersonNameFormatter $names,
        private ScmGradeSource $grades,
        private ScmAttendanceSource $attendance,
        private ScmDisciplineSource $discipline,
        private ScmGuidanceSource $guidance,
        private ScmComputeService $compute,
    ) {
    }

    public function collect(ScmPacket $packet): array
    {
        $section = Section::findOrFail($packet->section_id);
        $schoolYear = SchoolYear::findOrFail($packet->school_year_id);
        $window = SchoolYearQuarter::where('school_year_id', $schoolYear->id)->where('quarter', $packet->quarter)->first();
        if (! $window || ! $window->start_date || ! $window->end_date) {
            throw new DomainException("Quarter {$packet->quarter} of {$schoolYear->name} has no start/end dates. Set them in the quarter calendar first.");
        }
        $start = $window->start_date->toDateString();
        $end = $window->end_date->toDateString();

        $group = $this->resolveGroup($section, $schoolYear->id);
        $items = $group->items;
        $rules = ScmRules::forSchoolYear($schoolYear->id);

        $months = [];
        foreach (CarbonPeriod::create($window->start_date->copy()->startOfMonth(), '1 month', $window->end_date) as $m) {
            $months[] = ['key' => $m->format('Y-m'), 'label' => strtoupper($m->format('F'))];
        }

        $roster = $this->roster->studentsForSection($section->id, $schoolYear->id);
        $ids = $roster->pluck('id')->map(fn ($i) => (int) $i)->all();
        $gradeMap = $this->grades->forSection($section->id, $schoolYear->id, $packet->quarter, $items);
        $attendanceMap = $this->attendance->forSection($section->id, $ids, $start, $end);
        $caseMap = $this->discipline->casesFor($ids, $start, $end);
        $contextMap = $this->discipline->contextCounts($ids, $start, $end);
        $guidanceMap = $this->guidance->forStudents($ids, $start, $end);

        // A slot is "compliance" for the whole section when any student's record for it is compliance-graded.
        $complianceLabels = [];
        foreach ($gradeMap as $byLabel) {
            foreach ($byLabel as $label => $entry) {
                $entry['compliance'] && $complianceLabels[$label] = true;
            }
        }

        $students = [];
        foreach ($roster as $st) {
            $sid = (int) $st->id;
            $grades = [];
            $gwaGrades = $gwaWeights = $smctGrades = $smctWeights = [];
            foreach ($items as $item) {
                $isCompliance = isset($complianceLabels[$item->label]);
                $entry = $gradeMap[$sid][$item->label] ?? ['grade' => null, 'subject' => null, 'compliance' => $isCompliance, 'class_record_id' => null];
                $entry['compliance'] = $isCompliance;
                $grades[$item->label] = $entry;
                if ($isCompliance) {
                    continue;
                }
                $gwaWeights[$item->label] = (float) $item->weight;
                $gwaGrades[$item->label] = $entry['grade'];
                if ($item->in_smct) {
                    $smctWeights[$item->label] = (float) $item->weight;
                    $smctGrades[$item->label] = $entry['grade'];
                }
            }
            $gwa = $this->compute->weightedAverage($gwaGrades, $gwaWeights);
            $smct = $smctWeights === [] ? null : $this->compute->weightedAverage($smctGrades, $smctWeights);

            $lowDetails = [];
            foreach ($grades as $label => $entry) {
                if (! $entry['compliance'] && $entry['class_record_id'] && $this->compute->isLowGrade($entry['grade'], $rules)) {
                    $lowDetails[$label] = $this->grades->lowGradeDetails($entry['class_record_id'], $sid, $packet->quarter);
                }
            }

            $months_ = $attendanceMap[$sid] ?? [];
            $totals = AttendanceDocuments::totals(['months' => $months_]);
            $points = round(array_sum(array_map(fn ($m) => $m['points'], $months_)), 2);
            $mi = mb_substr(trim((string) $st->middlename), 0, 1);
            $last = mb_strtoupper(trim((string) $st->lastname));
            $first = trim((string) $st->firstname);

            $students[] = [
                'id' => $sid,
                'name' => trim("{$last}, {$first}".($mi !== '' ? " {$mi}." : '')),
                'last' => $last, 'first' => $first, 'mi' => $mi,
                'sex' => strtoupper(substr((string) $st->sex, 0, 1)) === 'M' ? 'M' : 'F',
                'scholar' => $this->scholar($st->schocat),
                'dormer' => $this->isDormer($st->dormer, $st->dormer1 ?? null),
                'grades' => $grades,
                'smct' => $smct, 'gwa' => $gwa,
                'gwa_display' => $gwa === null ? null : $this->compute->trunc($gwa, 2),
                'months' => $months_,
                'unexcused_points' => $points,
                'perfect' => ($totals['ET'] + $totals['UT'] + $totals['ECC'] + $totals['UCC'] + $totals['EA'] + $totals['UA']) === 0,
                'standing' => $this->compute->standing($points, $rules),
                'cases' => $caseMap[$sid] ?? [],
                'context' => $contextMap[$sid] ?? ['discipline' => 0, 'clinic' => 0],
                'guidance' => $guidanceMap[$sid] ?? [],
                'low_details' => $lowDetails,
            ];
        }

        // The roster service ranks sex with a strict 'M' test; normalise here so boys always come first.
        usort($students, fn ($a, $b) => [$a['sex'] === 'M' ? 0 : 1, $a['last'], $a['first']] <=> [$b['sex'] === 'M' ? 0 : 1, $b['last'], $b['first']]);

        return [
            'meta' => [
                'section_id' => $section->id, 'section' => (string) $section->sectionname, 'level' => (int) $section->levelid,
                'school_year' => $schoolYear->name, 'quarter' => $packet->quarter,
                'quarter_label' => self::QUARTER_LABELS[$packet->quarter] ?? "Quarter {$packet->quarter}",
                'quarter_start' => $start, 'quarter_end' => $end, 'months' => $months,
                'adviser' => $this->adviserName($section, $schoolYear),
            ],
            'rules' => $rules->all(),
            'subjects' => $items->map(fn ($i) => [
                'label' => $i->label, 'weight' => (float) $i->weight, 'in_smct' => (bool) $i->in_smct,
                'compliance' => isset($complianceLabels[$i->label]),
            ])->values()->all(),
            'students' => $students,
            'reasons' => $this->attendance->reasonsForSection($section->id, $start, $end),
        ];
    }

    private function resolveGroup(Section $section, int $schoolYearId): ScmSubjectGroup
    {
        $group = ScmSubjectGroup::with('items')
            ->where('school_year_id', $schoolYearId)->where('level_id', $section->levelid)
            ->where(fn ($q) => $q->where('strand', $section->strand)->orWhereNull('strand'))
            ->orderByRaw('strand IS NULL')      // an exact strand match beats the strand-less default
            ->first();

        if (! $group || $group->items->isEmpty()) {
            throw new DomainException("No SCM subject group is configured for Grade {$section->levelid} in this school year. Add one in SCM Settings.");
        }

        return $group;
    }

    /** `students.dormer` is free text from the intake form ("Intern"/"Extern"); `dormer1` is the normalised "Dormer"/"Non-dormer". */
    private function isDormer(?string $dormer, ?string $dormer1): bool
    {
        return str_contains(mb_strtolower((string) $dormer), 'intern') || mb_strtolower((string) $dormer1) === 'dormer';
    }

    private function scholar(?string $code): ?string
    {
        $c = mb_strtolower((string) $code);

        return str_contains($c, 'region') ? 'Regional' : (str_contains($c, 'city') ? 'City' : null);
    }

    private function adviserName(Section $section, SchoolYear $schoolYear): ?string
    {
        $term = $this->roster->currentAcademicTerm($schoolYear);
        $userId = $this->scope->adviserUserIdsBySection($term->id, [$section->id])->get($section->id);
        $user = $userId ? User::find($userId) : null;

        return $user ? $this->names->formal($user) : null;
    }
}
```

> `ScmSubjectGroup::items()` must be `hasMany(ScmSubjectGroupItem::class, 'group_id')->orderBy('sort')` (Task 1 model, shown in full above).

- [ ] **Step 4: Run to verify it passes**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmDataCollectorTest`
Expected: PASS (5 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmDataCollector.php tests/Feature/SCM/ScmDataCollectorTest.php
git commit -m "feat(scm): data collector assembling per-section quarter data"
```

---

### Task 6: Attendance document view models

**Files:**
- Create: `app/Services/SCM/Documents/AttendanceDocuments.php`
- Create: `tests/Unit/SCM/BuildsScmData.php` (pure-array fixture shared by the Task 6, 7, 8 and 9 unit tests)
- Test: `tests/Unit/SCM/AttendanceDocumentsTest.php`

**Interfaces:**
- Consumes: the collector array from Task 5; `ScmComputeService`; `ScmRules`.
- Produces `AttendanceDocuments` (constructor `ScmComputeService $c`), all pure:
  - `static totals(array $student): array{ET,UT,ECC,UCC,EA,UA,inc_uniform}` — sums a student's months.
  - `classProfile(array $data, ScmRules $rules): array{total:int,male_total:int,female_total:int,rows:list<row>}` where a row is `['kind'=>'heading','label'=>string]` or `['kind'=>'row','key'=>string,'label'=>string,'level'=>0|1,'note'=>?string,'male'=>int,'female'=>int,'total'=>int,'pct'=>float]`. Row keys: `dl, dl_city, dl_regional, standard, below, below_city, below_regional, low_grades, perfect, tardy_excused, tardy_unexcused, cutting_excused, cutting_unexcused, absent_excused, absent_unexcused, exceeded`.
  - `attendanceGraph(array $data): array{months:list<string>,series:array<string,list<int>>}` (series keys `Perfect Attendance`, `Tardies`, `Cutting Class`, `Absences`).
  - `attendanceInfraction(array $data): array{summary:list<array{label,students,pct}>,reasons:array{tardies,absences,cutting: array{rows:list<array{reason,count,pct}>,total:int}}}`.
  - `attendanceSummary(array $data): array{months:list<array{key,label}>,males:list<row>,females:list<row>,summary:array<'M'|'F',array<string,array<string,int>>>}` where a student row is `['no'=>int,'name'=>string,'months'=>array<key,array{T,CC,A,perfect}>,'totals'=>array{T,CC,A},'perfect'=>bool]`.
  - `unexcusedSummary(array $data, ScmRules $rules): array{months:list<array{key,label}>,males:list<row>,females:list<row>,legend:list<array{range,remark}>}` where a row is `['no','name','months'=>array<key,?float>,'total'=>float,'remark'=>string]`.
- Collector contract used here (Task 5): `$data['meta']['months']`, `$data['students'][*]` (`sex` `M|F`, `grades`, `gwa`, `smct`, `months`, `unexcused_points`, `perfect`, `standing`, `scholar`), `$data['reasons']`.

- [ ] **Step 1: Create the shared fixture and write the failing tests**

`tests/Unit/SCM/BuildsScmData.php`:

```php
<?php

namespace Tests\Unit\SCM;

/**
 * Hand-built collector output (no DB) used by the document-builder unit tests.
 * s1 M City     MATH 1.25 / ENGLISH 1.25 → SMCT 1.25, GWA 1.25; one unexcused tardy in July (0.2 pts)
 * s2 M Regional MATH 2.0  / ENGLISH 2.5  → SMCT 2.0,  GWA 2.25; perfect attendance
 * s3 F City     MATH 3.0  / ENGLISH 2.0  → SMCT 3.0,  GWA 2.5;  Aug: 1 excused cutting + 8 unexcused absences (8 pts → Probationary); low grade in MATH
 * s4 F Regional MATH missing / ENGLISH 1.0 → SMCT null, GWA null; perfect attendance
 */
trait BuildsScmData
{
    protected function blankMonth(array $override = []): array
    {
        return array_merge(['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0, 'points' => 0.0], $override);
    }

    protected function scmData(): array
    {
        $g = fn (?float $grade, string $subject) => ['grade' => $grade, 'subject' => $subject, 'compliance' => false, 'class_record_id' => 1];
        $student = fn (int $id, string $last, string $first, string $sex, ?string $scholar, array $grades, ?float $smct, ?float $gwa, array $months, float $points, bool $perfect, string $standing) => [
            'id' => $id, 'name' => "{$last}, {$first} X.", 'last' => $last, 'first' => $first, 'mi' => 'X', 'sex' => $sex,
            'scholar' => $scholar, 'dormer' => $scholar === 'Regional', 'grades' => $grades, 'smct' => $smct, 'gwa' => $gwa,
            'gwa_display' => $gwa === null ? null : floor($gwa * 100) / 100, 'months' => $months,
            'unexcused_points' => $points, 'perfect' => $perfect, 'standing' => $standing,
            'cases' => [], 'context' => ['discipline' => 0, 'clinic' => 0], 'guidance' => [], 'low_details' => [],
        ];

        return [
            'meta' => [
                'section_id' => 1, 'section' => 'Opal', 'level' => 7, 'school_year' => '2026-2027', 'quarter' => 1,
                'quarter_label' => 'First Quarter', 'quarter_start' => '2026-07-01', 'quarter_end' => '2026-09-30',
                'months' => [['key' => '2026-07', 'label' => 'JULY'], ['key' => '2026-08', 'label' => 'AUGUST'], ['key' => '2026-09', 'label' => 'SEPTEMBER']],
                'adviser' => 'DOE, JANE',
            ],
            'rules' => [],
            'subjects' => [
                ['label' => 'MATH 1', 'weight' => 1.0, 'in_smct' => true],
                ['label' => 'ENGLISH 1', 'weight' => 1.0, 'in_smct' => false],
            ],
            'students' => [
                $student(1, 'ALPHA', 'Al', 'M', 'City', ['MATH 1' => $g(1.25, 'Math 1'), 'ENGLISH 1' => $g(1.25, 'English 1')], 1.25, 1.25,
                    ['2026-07' => $this->blankMonth(['UT' => 1, 'points' => 0.2])], 0.2, false, 'Good Standing'),
                $student(2, 'BRAVO', 'Bo', 'M', 'Regional', ['MATH 1' => $g(2.0, 'Math 1'), 'ENGLISH 1' => $g(2.5, 'English 1')], 2.0, 2.25,
                    [], 0.0, true, 'Good Standing'),
                $student(3, 'CHARLIE', 'Cy', 'F', 'City', ['MATH 1' => $g(3.0, 'Math 1'), 'ENGLISH 1' => $g(2.0, 'English 1')], 3.0, 2.5,
                    ['2026-08' => $this->blankMonth(['ECC' => 1, 'UA' => 8, 'points' => 8.0])], 8.0, false, 'Probationary'),
                $student(4, 'DELTA', 'Di', 'F', 'Regional', ['ENGLISH 1' => $g(1.0, 'English 1')], null, null,
                    [], 0.0, true, 'Good Standing'),
            ],
            'reasons' => ['tardies' => ['overslept' => 2, 'traffic' => 1], 'absences' => [], 'cutting' => []],
        ];
    }
}
```

`tests/Unit/SCM/AttendanceDocumentsTest.php`:

```php
<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class AttendanceDocumentsTest extends TestCase
{
    use BuildsScmData;

    private AttendanceDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new AttendanceDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    private function row(array $profile, string $key): array
    {
        foreach ($profile['rows'] as $r) {
            if (($r['key'] ?? null) === $key) {
                return $r;
            }
        }
        $this->fail("row {$key} missing");
    }

    public function test_class_profile_counts_by_sex_with_percentages(): void
    {
        $p = $this->docs->classProfile($this->scmData(), $this->rules);

        $this->assertSame(4, $p['total']);
        $dl = $this->row($p, 'dl');
        $this->assertSame([1, 0, 1], [$dl['male'], $dl['female'], $dl['total']]);   // only s1 (GWA 1.25) is on the Director's List
        $this->assertEqualsWithDelta(0.25, $dl['pct'], 0.0001);
        $this->assertSame(1, $this->row($p, 'dl_city')['total']);
        $this->assertSame(0, $this->row($p, 'dl_regional')['total']);

        $std = $this->row($p, 'standard');
        $this->assertSame([2, 0], [$std['male'], $std['female']]);                   // s1 and s2 (2.25 ≤ 2.25); s3 has 8 pts; s4 has no GWA

        $below = $this->row($p, 'below');
        $this->assertSame([0, 1], [$below['male'], $below['female']]);               // s3 GWA 2.5; s4 (null) is neither meeting nor below
        $this->assertSame(1, $this->row($p, 'below_city')['total']);

        $this->assertSame(1, $this->row($p, 'low_grades')['total']);                 // s3 MATH 3.0 > 2.75
        $this->assertSame([1, 1], [$this->row($p, 'perfect')['male'], $this->row($p, 'perfect')['female']]);
        $this->assertSame(1, $this->row($p, 'tardy_unexcused')['male']);
        $this->assertSame(0, $this->row($p, 'tardy_excused')['total']);
        $this->assertSame(1, $this->row($p, 'cutting_excused')['female']);
        $this->assertSame(1, $this->row($p, 'absent_unexcused')['female']);
        $this->assertSame(0, $this->row($p, 'exceeded')['total']);                   // Probationary is not Termination
    }

    public function test_attendance_graph_counts_students_per_month(): void
    {
        $g = $this->docs->attendanceGraph($this->scmData());

        $this->assertSame(['JULY', 'AUGUST', 'SEPTEMBER'], $g['months']);
        $this->assertSame([3, 3, 4], $g['series']['Perfect Attendance']);
        $this->assertSame([1, 0, 0], $g['series']['Tardies']);
        $this->assertSame([0, 1, 0], $g['series']['Cutting Class']);
        $this->assertSame([0, 1, 0], $g['series']['Absences']);
    }

    public function test_infraction_counts_unexcused_students_and_reason_percentages(): void
    {
        $i = $this->docs->attendanceInfraction($this->scmData());

        $this->assertSame(['Unexcused Tardies', 1, 0.25], [$i['summary'][0]['label'], $i['summary'][0]['students'], $i['summary'][0]['pct']]);
        $this->assertSame(1, $i['summary'][1]['students']);                          // Unexcused Absences (s3)
        $this->assertSame(0, $i['summary'][2]['students']);                          // Unexcused Cutting Class (s3's cutting was excused)
        $this->assertSame(3, $i['reasons']['tardies']['total']);
        $this->assertSame('overslept', $i['reasons']['tardies']['rows'][0]['reason']);
        $this->assertEqualsWithDelta(2 / 3, $i['reasons']['tardies']['rows'][0]['pct'], 0.0001);
        $this->assertSame([], $i['reasons']['absences']['rows']);
    }

    public function test_attendance_summary_rows_and_sex_summary(): void
    {
        $s = $this->docs->attendanceSummary($this->scmData());

        $this->assertCount(2, $s['males']);
        $this->assertCount(2, $s['females']);
        $this->assertSame(['T' => 1, 'CC' => 0, 'A' => 0, 'perfect' => false], $s['males'][0]['months']['2026-07']);
        $this->assertSame(1, $s['males'][0]['no']);
        $this->assertSame(1, $s['females'][0]['no']);                                // numbering restarts for females
        $this->assertSame(1, $s['summary']['M']['UT']['2026-07']);
        $this->assertSame(1, $s['summary']['M']['UT']['Q']);
        $this->assertSame(1, $s['summary']['F']['ECC']['2026-08']);
        $this->assertSame(1, $s['summary']['M']['perfect']['Q']);                    // s2
    }

    public function test_unexcused_summary_shows_monthly_points_total_and_standing(): void
    {
        $u = $this->docs->unexcusedSummary($this->scmData(), $this->rules);

        $this->assertSame(0.2, $u['males'][0]['months']['2026-07']);
        $this->assertNull($u['males'][0]['months']['2026-08']);
        $this->assertSame('Good Standing', $u['males'][0]['remark']);
        $this->assertSame(8.0, $u['females'][0]['total']);
        $this->assertSame('Probationary', $u['females'][0]['remark']);
        $this->assertSame(['0 – 7.99', 'Good Standing'], [$u['legend'][0]['range'], $u['legend'][0]['remark']]);
        $this->assertSame('13 and above', $u['legend'][2]['range']);
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=AttendanceDocumentsTest`
Expected: FAIL (`AttendanceDocuments` not found).

- [ ] **Step 3: Implement `AttendanceDocuments`**

```php
<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class AttendanceDocuments
{
    private const CODES = [
        'T' => ['ET', 'UT'], 'ET' => ['ET'], 'UT' => ['UT'],
        'CC' => ['ECC', 'UCC'], 'ECC' => ['ECC'], 'UCC' => ['UCC'],
        'A' => ['EA', 'UA'], 'EA' => ['EA'], 'UA' => ['UA'],
    ];

    public function __construct(private ScmComputeService $c)
    {
    }

    /** @return array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int} */
    public static function totals(array $student): array
    {
        $t = ['ET' => 0, 'UT' => 0, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 0];
        foreach ($student['months'] as $month) {
            foreach ($t as $k => $_) {
                $t[$k] += (int) ($month[$k] ?? 0);
            }
        }

        return $t;
    }

    private static function sum(array $month, array $keys): int
    {
        return array_sum(array_map(fn ($k) => (int) ($month[$k] ?? 0), $keys));
    }

    public function classProfile(array $data, ScmRules $rules): array
    {
        $students = $data['students'];
        $total = count($students);
        $count = function (callable $pred) use ($students, $total): array {
            $m = $f = 0;
            foreach ($students as $s) {
                if ($pred($s)) {
                    $s['sex'] === 'M' ? $m++ : $f++;
                }
            }

            return ['male' => $m, 'female' => $f, 'total' => $m + $f, 'pct' => $this->c->percent($m + $f, $total)];
        };

        $dl = fn ($s) => $this->c->qualifiesDirectorsList($s['gwa'], $s['unexcused_points'], $rules);
        $std = fn ($s) => $this->c->meetsStandard($s['gwa'], $s['unexcused_points'], $rules);
        $below = fn ($s) => $this->c->isBelowStandard($s['gwa'], $rules);
        $low = fn ($s) => collect($s['grades'])->contains(fn ($g) => $this->c->isLowGrade($g['grade'], $rules));
        $any = fn (string $k) => fn ($s) => self::totals($s)[$k] > 0;
        $standard = number_format($rules->get('standard_gwa'), 2);

        $row = fn (string $key, string $label, int $level, array $counts, ?string $note = null) => ['kind' => 'row', 'key' => $key, 'label' => $label, 'level' => $level, 'note' => $note] + $counts;
        $heading = fn (string $label) => ['kind' => 'heading', 'label' => $label];

        $rows = [
            $heading('ACADEMIC'),
            $row('dl', "STUDENTS IN THE DIRECTOR'S LIST", 0, $count($dl)),
            $row('dl_city', 'City Scholar (Extern)', 1, $count(fn ($s) => $dl($s) && $s['scholar'] === 'City'), '*Externs = Non-Dormers'),
            $row('dl_regional', 'Regional Scholar (Intern)', 1, $count(fn ($s) => $dl($s) && $s['scholar'] === 'Regional'), '*Interns = Dormers'),
            $row('standard', 'STUDENTS MEETING THE STANDARD', 0, $count($std),
                "*No. of students with GWA {$standard} or better, with at most ".(int) $rules->get('max_unexcused').' unexcused absences'),
            $row('below', "STUDENTS WITH GWA LOWER THAN {$standard}", 0, $count($below)),
            $row('below_city', 'City Scholar (Extern)', 1, $count(fn ($s) => $below($s) && $s['scholar'] === 'City')),
            $row('below_regional', 'Regional Scholar (Intern)', 1, $count(fn ($s) => $below($s) && $s['scholar'] === 'Regional')),
            $row('low_grades', 'NO. OF STUDENTS WITH LOW GRADES ('.number_format($rules->get('low_grade_threshold'), 2).' or below)', 0, $count($low)),
            $heading('ATTENDANCE'),
            $row('perfect', 'STUDENTS WITH PERFECT ATTENDANCE', 0, $count(fn ($s) => $s['perfect'])),
            $heading('TARDIES'),
            $row('tardy_excused', 'Excused', 1, $count($any('ET'))),
            $row('tardy_unexcused', 'Unexcused', 1, $count($any('UT'))),
            $heading('CUTTING CLASS'),
            $row('cutting_excused', 'Excused', 1, $count($any('ECC'))),
            $row('cutting_unexcused', 'Unexcused', 1, $count($any('UCC'))),
            $heading('ABSENCES'),
            $row('absent_excused', 'Excused', 1, $count($any('EA'))),
            $row('absent_unexcused', 'Unexcused', 1, $count($any('UA'))),
            $row('exceeded', 'STUDENTS WHO HAVE EXCEEDED THE ALLOWABLE NO. OF ABSENCES', 0, $count(fn ($s) => $s['standing'] === 'Termination'),
                '*Students with '.(int) $rules->get('termination_at').' or more unexcused absences throughout the school year'),
        ];

        $male = count(array_filter($students, fn ($s) => $s['sex'] === 'M'));

        return ['total' => $total, 'male_total' => $male, 'female_total' => $total - $male, 'rows' => $rows];
    }

    public function attendanceGraph(array $data): array
    {
        $series = ['Perfect Attendance' => [], 'Tardies' => [], 'Cutting Class' => [], 'Absences' => []];
        foreach ($data['meta']['months'] as $m) {
            $perfect = $tardy = $cut = $abs = 0;
            foreach ($data['students'] as $s) {
                $month = $s['months'][$m['key']] ?? [];
                $t = self::sum($month, ['ET', 'UT']);
                $c = self::sum($month, ['ECC', 'UCC']);
                $a = self::sum($month, ['EA', 'UA']);
                $perfect += ($t + $c + $a) === 0 ? 1 : 0;
                $tardy += $t > 0 ? 1 : 0;
                $cut += $c > 0 ? 1 : 0;
                $abs += $a > 0 ? 1 : 0;
            }
            $series['Perfect Attendance'][] = $perfect;
            $series['Tardies'][] = $tardy;
            $series['Cutting Class'][] = $cut;
            $series['Absences'][] = $abs;
        }

        return ['months' => array_column($data['meta']['months'], 'label'), 'series' => $series];
    }

    public function attendanceInfraction(array $data): array
    {
        $total = count($data['students']);
        $students = fn (string $k) => count(array_filter($data['students'], fn ($s) => self::totals($s)[$k] > 0));
        $summary = [
            ['label' => 'Unexcused Tardies', 'students' => $students('UT')],
            ['label' => 'Unexcused Absences', 'students' => $students('UA')],
            ['label' => 'Unexcused Cutting Class', 'students' => $students('UCC')],
        ];
        $summary = array_map(fn ($r) => $r + ['pct' => $this->c->percent($r['students'], $total)], $summary);

        $reasons = [];
        foreach (['tardies', 'absences', 'cutting'] as $kind) {
            $map = $data['reasons'][$kind] ?? [];
            arsort($map);
            $sum = array_sum($map);
            $rows = [];
            foreach ($map as $reason => $count) {
                $rows[] = ['reason' => (string) $reason, 'count' => $count, 'pct' => $this->c->percent($count, $sum)];
            }
            $reasons[$kind] = ['rows' => $rows, 'total' => $sum];
        }

        return ['summary' => $summary, 'reasons' => $reasons];
    }

    public function attendanceSummary(array $data): array
    {
        $months = $data['meta']['months'];
        $blank = fn () => array_fill_keys(array_column($months, 'key'), 0) + ['Q' => 0];
        $summary = ['M' => [], 'F' => []];
        foreach (['M', 'F'] as $sex) {
            foreach ([...array_keys(self::CODES), 'perfect'] as $code) {
                $summary[$sex][$code] = $blank();
            }
        }

        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $sex = $s['sex'];
            $monthRows = [];
            $quarterAny = array_fill_keys(array_keys(self::CODES), false);
            foreach ($months as $m) {
                $mm = $s['months'][$m['key']] ?? [];
                $t = self::sum($mm, self::CODES['T']);
                $cc = self::sum($mm, self::CODES['CC']);
                $a = self::sum($mm, self::CODES['A']);
                $perfectMonth = ($t + $cc + $a) === 0;
                $monthRows[$m['key']] = ['T' => $t, 'CC' => $cc, 'A' => $a, 'perfect' => $perfectMonth];
                foreach (self::CODES as $code => $keys) {
                    if (self::sum($mm, $keys) > 0) {
                        $summary[$sex][$code][$m['key']]++;
                        $quarterAny[$code] = true;
                    }
                }
                $perfectMonth && $summary[$sex]['perfect'][$m['key']]++;
            }
            foreach ($quarterAny as $code => $any) {
                $any && $summary[$sex][$code]['Q']++;
            }
            $s['perfect'] && $summary[$sex]['perfect']['Q']++;

            $totals = self::totals($s);
            $rows[$sex][] = [
                'no' => count($rows[$sex]) + 1, 'name' => $s['name'], 'months' => $monthRows,
                'totals' => ['T' => $totals['ET'] + $totals['UT'], 'CC' => $totals['ECC'] + $totals['UCC'], 'A' => $totals['EA'] + $totals['UA']],
                'perfect' => $s['perfect'],
            ];
        }

        return ['months' => $months, 'males' => $rows['M'], 'females' => $rows['F'], 'summary' => $summary];
    }

    public function unexcusedSummary(array $data, ScmRules $rules): array
    {
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $byMonth = [];
            foreach ($data['meta']['months'] as $m) {
                $points = (float) ($s['months'][$m['key']]['points'] ?? 0);
                $byMonth[$m['key']] = $points > 0 ? $points : null;
            }
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'], 'months' => $byMonth,
                'total' => round((float) $s['unexcused_points'], 2), 'remark' => $s['standing'],
            ];
        }

        $label = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $probation = $rules->get('probation_at');
        $termination = $rules->get('termination_at');

        return [
            'months' => $data['meta']['months'], 'males' => $rows['M'], 'females' => $rows['F'],
            'legend' => [
                ['range' => '0 – '.$label($probation - 0.01), 'remark' => 'Good Standing'],
                ['range' => $label($probation).' – '.$label($termination - 0.01), 'remark' => 'Probationary'],
                ['range' => $label($termination).' and above', 'remark' => 'Termination'],
            ],
        ];
    }
}
```

`ScmAttendanceSource::reasonsForSection()` (the unexcused-remark tally used by the Attendance Infraction Report) was added in Task 4 together with its test.

- [ ] **Step 4: Run to verify they pass**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=AttendanceDocumentsTest` — Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/Documents/AttendanceDocuments.php tests/Unit/SCM/BuildsScmData.php tests/Unit/SCM/AttendanceDocumentsTest.php
git commit -m "feat(scm): attendance document view models"
```

---

## Part B — Documents (Tasks 7–10)

### Task 7: Academic document view models

**Files:**
- Create: `app/Services/SCM/Documents/AcademicDocuments.php`
- Test: `tests/Unit/SCM/AcademicDocumentsTest.php` (uses `tests/Unit/SCM/BuildsScmData.php` from Task 6)

**Interfaces:**
- Consumes: the Task 5 collector array; `ScmComputeService`; `ScmRules`. `$narratives` is the map built by the packet service: `"{studentId}|{kind}|{subjectKey}" => array<string,string>` (kinds `low_grade|smct_gwa|anecdotal`; `subjectKey` = the subject-group item label for `low_grade`, `''` otherwise).
- Produces `AcademicDocuments` (constructor `ScmComputeService $c`), all pure:
  - `gradingSheet(array $data): array{columns:list<string>,smct_labels:list<string>,males:list<row>,females:list<row>}` — row `['no','name','cells'=>array<label,array{grade:?float,compliance:bool,subject:?string}>,'smct'=>?float,'gwa'=>?float,'trunc'=>?float]`.
  - `directorsList(array $data, ScmRules $r): array{males:list<array{no,name,scholar,average}>,females:list<…>,count:array{male:int,female:int},footer:string}` — alphabetical per sex (the G11 workbook lists Babael, Mambatac, Mijares), numbering restarts per sex, `average = gwa_display`, footer `"(Male - 3 , Female - 7)"`.
  - `lowGradeSummary(array $data, ScmRules $r): array{rows:list<array{name,sex,subject,units,grade,smct,gwa,total_units}>,count:array{male,female},none:bool,footer:string}` — one row per low subject; `total_units` = the student's low-subject units; footer counts DISTINCT students per sex.
  - `smctGwaSummary(array $data, ScmRules $r, array $narratives): array{rows:list<array{student_id,name,sex,subjects:list<array{subject,units,grade}>,smct,gwa,problem,actions_adviser,actions_teacher,needs_narrative:bool}>,none:bool,footer:string}` — a student is listed when SMCT or GWA is "lower than standard" (> `standard_gwa`, i.e. worse than 2.25); `needs_narrative` is true when `problem` is blank.
  - `lowGradeReport(array $data, ScmRules $r, array $narratives): array{entries:list<array{student_id,subject_key,name,subject,present_grade,previous_grade,breakdown,observable:array{academic,behavioral,attendance},reasons,actions:array{student,teacher,adviser,life_coach,dorm_manager},needs_narrative:bool}>,none:bool}` — one entry per student × low subject; `previous_grade`/`breakdown` come from the student's `low_details`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class AcademicDocumentsTest extends TestCase
{
    use BuildsScmData;

    private AcademicDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new AcademicDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    public function test_grading_sheet_lists_cells_and_truncated_gwa(): void
    {
        $d = $this->docs->gradingSheet($this->scmData());

        $this->assertSame(['MATH 1', 'ENGLISH 1'], $d['columns']);
        $this->assertSame(['MATH 1'], $d['smct_labels']);
        $this->assertSame(1.25, $d['males'][0]['cells']['MATH 1']['grade']);
        $this->assertSame(1.25, $d['males'][0]['trunc']);
        $this->assertSame(1, $d['males'][0]['no']);
        $this->assertSame(1, $d['females'][0]['no']);                               // numbering restarts for females
        $this->assertNull($d['females'][1]['cells']['MATH 1']['grade']);            // DELTA has no MATH 1 row
        $this->assertNull($d['females'][1]['gwa']);
    }

    public function test_directors_list_is_alphabetical_with_scholar_labels_and_footer(): void
    {
        $data = $this->scmData();
        $data['students'][1]['gwa'] = 1.45;                                          // BRAVO now qualifies too…
        $data['students'][1]['gwa_display'] = 1.45;
        $d = $this->docs->directorsList($data, $this->rules);

        $this->assertSame(['ALPHA, Al X.', 'BRAVO, Bo X.'], array_column($d['males'], 'name'));
        $this->assertSame('City Scholar', $d['males'][0]['scholar']);
        $this->assertSame('Regional Scholar', $d['males'][1]['scholar']);
        $this->assertSame(1.25, $d['males'][0]['average']);
        $this->assertSame([], $d['females']);
        $this->assertSame('(Male - 2 , Female - 0)', $d['footer']);
    }

    public function test_directors_list_excludes_students_over_the_attendance_cap_or_without_a_gwa(): void
    {
        $data = $this->scmData();
        $data['students'][0]['unexcused_points'] = 7.2;                              // ALPHA: great GWA but too many points
        $d = $this->docs->directorsList($data, $this->rules);

        $this->assertSame([], $d['males']);
        $this->assertSame([], $d['females']);                                        // DELTA has no GWA
    }

    public function test_low_grade_summary_counts_distinct_students(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['ENGLISH 1']['grade'] = 2.9;                  // CHARLIE now has two low subjects

        $d = $this->docs->lowGradeSummary($data, $this->rules);

        $this->assertCount(2, $d['rows']);
        $this->assertSame(['MATH 1', 'ENGLISH 1'], array_map(fn ($r) => $r['subject'] === 'Math 1' ? 'MATH 1' : 'ENGLISH 1', $d['rows']));
        $this->assertSame(2.0, $d['rows'][0]['total_units']);                        // two 1.0-unit subjects
        $this->assertSame(['male' => 0, 'female' => 1], $d['count']);                // one student, not two
        $this->assertSame('(MALE - 0 , FEMALE - 1 )', $d['footer']);
        $this->assertFalse($d['none']);
    }

    public function test_low_grade_summary_none_when_nobody_is_low(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['MATH 1']['grade'] = 2.0;

        $this->assertTrue($this->docs->lowGradeSummary($data, $this->rules)['none']);
    }

    public function test_smct_gwa_summary_flags_below_standard_and_merges_the_narrative(): void
    {
        $data = $this->scmData();

        $without = $this->docs->smctGwaSummary($data, $this->rules, []);
        $this->assertCount(1, $without['rows']);                                     // only CHARLIE: SMCT 3.0 / GWA 2.5; BRAVO is exactly 2.25
        $this->assertSame('CHARLIE, Cy X.', $without['rows'][0]['name']);
        $this->assertSame([['subject' => 'Math 1', 'units' => 1.0, 'grade' => 3.0]], $without['rows'][0]['subjects']);
        $this->assertTrue($without['rows'][0]['needs_narrative']);

        $with = $this->docs->smctGwaSummary($data, $this->rules, [
            '3|smct_gwa|' => ['problem' => 'Struggles with fractions', 'actions_adviser' => 'Peer tutoring', 'actions_teacher' => 'Remedial quiz'],
        ]);
        $this->assertSame('Struggles with fractions', $with['rows'][0]['problem']);
        $this->assertSame('Peer tutoring', $with['rows'][0]['actions_adviser']);
        $this->assertFalse($with['rows'][0]['needs_narrative']);
        $this->assertSame('(MALE - 0 , FEMALE - 1 )', $with['footer']);
    }

    public function test_low_grade_report_entry_has_breakdown_previous_grade_and_actions(): void
    {
        $data = $this->scmData();
        $data['students'][2]['low_details']['MATH 1'] = [
            'previous' => 2.5,
            'breakdown' => [['label' => 'Written Work (100%)', 'score' => '60/100', 'weighted' => 0.6]],
        ];

        $d = $this->docs->lowGradeReport($data, $this->rules, [
            '3|low_grade|MATH 1' => ['reasons' => 'Overslept', 'actions_adviser' => 'Parent conference', 'observable_academic' => 'Late submissions'],
        ]);

        $this->assertCount(1, $d['entries']);
        $e = $d['entries'][0];
        $this->assertSame([3, 'MATH 1', 'CHARLIE, Cy X.', 'Math 1', 3.0, 2.5], [$e['student_id'], $e['subject_key'], $e['name'], $e['subject'], $e['present_grade'], $e['previous_grade']]);
        $this->assertSame('60/100', $e['breakdown'][0]['score']);
        $this->assertSame('Overslept', $e['reasons']);
        $this->assertSame('Parent conference', $e['actions']['adviser']);
        $this->assertSame('', $e['actions']['dorm_manager']);
        $this->assertSame('Late submissions', $e['observable']['academic']);
        $this->assertFalse($e['needs_narrative']);
        $this->assertFalse($d['none']);
    }

    public function test_compliance_subjects_are_never_low_grades(): void
    {
        $data = $this->scmData();
        $data['students'][2]['grades']['MATH 1'] = ['grade' => null, 'subject' => 'Math 1', 'compliance' => true, 'class_record_id' => 1];

        $this->assertTrue($this->docs->lowGradeSummary($data, $this->rules)['none']);
        $this->assertTrue($this->docs->lowGradeReport($data, $this->rules, [])['none']);
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=AcademicDocumentsTest` — Expected: FAIL (class not found).

- [ ] **Step 3: Implement `AcademicDocuments`**

```php
<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class AcademicDocuments
{
    public function __construct(private ScmComputeService $c)
    {
    }

    public function gradingSheet(array $data): array
    {
        $columns = array_column($data['subjects'], 'label');
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $cells = [];
            foreach ($columns as $label) {
                $g = $s['grades'][$label] ?? ['grade' => null, 'compliance' => false, 'subject' => null];
                $cells[$label] = ['grade' => $g['grade'], 'compliance' => (bool) $g['compliance'], 'subject' => $g['subject'] ?? null];
            }
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'], 'cells' => $cells,
                'smct' => $s['smct'], 'gwa' => $s['gwa'], 'trunc' => $s['gwa_display'],
            ];
        }

        return [
            'columns' => $columns,
            'smct_labels' => array_values(array_column(array_filter($data['subjects'], fn ($x) => $x['in_smct']), 'label')),
            'males' => $rows['M'], 'females' => $rows['F'],
        ];
    }

    public function directorsList(array $data, ScmRules $rules): array
    {
        $qualified = array_values(array_filter(
            $data['students'],
            fn ($s) => $this->c->qualifiesDirectorsList($s['gwa'], $s['unexcused_points'], $rules),
        ));
        usort($qualified, fn ($a, $b) => [$a['last'], $a['first']] <=> [$b['last'], $b['first']]);

        $rows = ['M' => [], 'F' => []];
        foreach ($qualified as $s) {
            $rows[$s['sex']][] = [
                'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'],
                'scholar' => match ($s['scholar']) { 'City' => 'City Scholar', 'Regional' => 'Regional Scholar', default => '' },
                'average' => $s['gwa_display'],
            ];
        }
        $m = count($rows['M']);
        $f = count($rows['F']);

        return ['males' => $rows['M'], 'females' => $rows['F'], 'count' => ['male' => $m, 'female' => $f], 'footer' => "(Male - {$m} , Female - {$f})"];
    }

    public function lowGradeSummary(array $data, ScmRules $rules): array
    {
        $units = array_column($data['subjects'], 'weight', 'label');
        $rows = [];
        $seen = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $lows = $this->lowGrades($s, $rules);
            if ($lows === []) {
                continue;
            }
            $total = (float) array_sum(array_map(fn ($label) => $units[$label] ?? 0, array_keys($lows)));
            foreach ($lows as $label => $g) {
                $rows[] = [
                    'name' => $s['name'], 'sex' => $s['sex'], 'subject' => $g['subject'] ?? $label,
                    'units' => (float) ($units[$label] ?? 0), 'grade' => $g['grade'],
                    'smct' => $s['smct'], 'gwa' => $s['gwa'], 'total_units' => $total,
                ];
            }
            $seen[$s['sex']][$s['id']] = true;
        }
        $m = count($seen['M']);
        $f = count($seen['F']);

        return ['rows' => $rows, 'count' => ['male' => $m, 'female' => $f], 'none' => $rows === [], 'footer' => "(MALE - {$m} , FEMALE - {$f} )"];
    }

    public function smctGwaSummary(array $data, ScmRules $rules, array $narratives): array
    {
        $units = array_column($data['subjects'], 'weight', 'label');
        $rows = [];
        $count = ['M' => 0, 'F' => 0];
        foreach ($data['students'] as $s) {
            if (! ($this->c->isBelowStandard($s['smct'], $rules) || $this->c->isBelowStandard($s['gwa'], $rules))) {
                continue;
            }
            $n = $narratives["{$s['id']}|smct_gwa|"] ?? [];
            $rows[] = [
                'student_id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'],
                'subjects' => array_values(array_map(
                    fn ($label, $g) => ['subject' => $g['subject'] ?? $label, 'units' => (float) ($units[$label] ?? 0), 'grade' => $g['grade']],
                    array_keys($this->lowGrades($s, $rules)), $this->lowGrades($s, $rules),
                )),
                'smct' => $s['smct'], 'gwa' => $s['gwa'],
                'problem' => $n['problem'] ?? '', 'actions_adviser' => $n['actions_adviser'] ?? '', 'actions_teacher' => $n['actions_teacher'] ?? '',
                'needs_narrative' => trim((string) ($n['problem'] ?? '')) === '',
            ];
            $count[$s['sex']]++;
        }

        return ['rows' => $rows, 'none' => $rows === [], 'footer' => "(MALE - {$count['M']} , FEMALE - {$count['F']} )"];
    }

    public function lowGradeReport(array $data, ScmRules $rules, array $narratives): array
    {
        $entries = [];
        foreach ($data['students'] as $s) {
            foreach ($this->lowGrades($s, $rules) as $label => $g) {
                $n = $narratives["{$s['id']}|low_grade|{$label}"] ?? [];
                $detail = $s['low_details'][$label] ?? ['previous' => null, 'breakdown' => []];
                $field = fn (string $k) => (string) ($n[$k] ?? '');
                $entries[] = [
                    'student_id' => $s['id'], 'subject_key' => $label, 'name' => $s['name'],
                    'subject' => $g['subject'] ?? $label,
                    'present_grade' => $g['grade'], 'previous_grade' => $detail['previous'], 'breakdown' => $detail['breakdown'],
                    'observable' => [
                        'academic' => $field('observable_academic'), 'behavioral' => $field('observable_behavioral'), 'attendance' => $field('observable_attendance'),
                    ],
                    'reasons' => $field('reasons'),
                    'actions' => [
                        'student' => $field('actions_student'), 'teacher' => $field('actions_teacher'), 'adviser' => $field('actions_adviser'),
                        'life_coach' => $field('actions_life_coach'), 'dorm_manager' => $field('actions_dorm_manager'),
                    ],
                    'needs_narrative' => trim($field('reasons').$field('actions_adviser').$field('actions_teacher')) === '',
                ];
            }
        }

        return ['entries' => $entries, 'none' => $entries === []];
    }

    /** @return array<string,array> label => grade entry, for numeric (non-compliance) subjects strictly worse than the low-grade threshold (2.75) */
    private function lowGrades(array $student, ScmRules $rules): array
    {
        return array_filter(
            $student['grades'],
            fn ($g) => ! $g['compliance'] && $this->c->isLowGrade($g['grade'], $rules),
        );
    }
}
```

- [ ] **Step 4: Run to verify they pass**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=AcademicDocumentsTest` — Expected: PASS (8 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/Documents/AcademicDocuments.php tests/Unit/SCM/AcademicDocumentsTest.php
git commit -m "feat(scm): academic document view models"
```

---

### Task 8: Behavior document view models (anecdotal, academic & behavior, character rating)

**Files:**
- Create: `app/Services/SCM/Documents/BehaviorDocuments.php`
- Test: `tests/Unit/SCM/BehaviorDocumentsTest.php`

**Interfaces:**
- Consumes: collector array (`students[*].cases` from `ScmDisciplineSource::casesFor`), `ScmComputeService::characterTraitSummary/characterOverall/isBelowStandard`.
- Produces `BehaviorDocuments` (constructor `ScmComputeService $c`):
  - `const TRAITS` — 7 entries `['code'=>'A'..'G','name'=>string]`: A Integrity, B Industry and Resourcefulness, C School Rules and Regulations, D Cooperation, E Responsibility, F Respect for Others and Property, G Physical Well-being, Health Consciousness and Grooming.
  - `anecdotalReport(array $data, ScmRules $r, array $narratives): array{rows:list<array{student_id,name,sex,smct,gwa,narrative,status,needs_narrative:bool}>,none:bool}` — same flagging rule as `smctGwaSummary` (SMCT or GWA worse than 2.25); narrative kind `anecdotal` (`narrative`, `status`).
  - `academicBehaviorSummary(array $data): array{rows:list<array{name,sex,nature,frequency:int,actions,status}>,footer:string,note:string}` — students with ≥ 1 discipline case in the quarter; `nature` = distinct offense titles joined with `; `; `actions` = distinct non-empty sanctions (else interventions) joined with `; `; `status` = the most unresolved case (`filed` < `received` < `under_review` < `resolved`), shown as `Filed|Received|Under review|Resolved`; `note` = `**Please refer to the SDO for this part`.
  - `characterRating(array $data, array $ratings): array{traits:list<array{code,name}>,males:list<row>,females:list<row>}` where `$ratings` is `array<int studentId,array<'A'..'G',list<?string>/*7*/>>` and a row is `['student_id','no','name','traits'=>array<code,array{ratings:list<?string>,E:int,VG:int,NI:int,mode:?string}>,'summary'=>array{E,VG,NI,mode},'complete'=>bool]`; `complete` is true only when all 49 cells are set; a student with no ratings has `mode === null` everywhere (never defaults to VG).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\BehaviorDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class BehaviorDocumentsTest extends TestCase
{
    use BuildsScmData;

    private BehaviorDocuments $docs;

    private ScmRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docs = new BehaviorDocuments(new ScmComputeService());
        $this->rules = new ScmRules();
    }

    public function test_anecdotal_report_lists_below_standard_students_with_their_narrative(): void
    {
        $d = $this->docs->anecdotalReport($this->scmData(), $this->rules, ['3|anecdotal|' => ['narrative' => 'Often sleepy in class.', 'status' => 'For monitoring']]);

        $this->assertCount(1, $d['rows']);
        $this->assertSame('CHARLIE, Cy X.', $d['rows'][0]['name']);
        $this->assertSame('Often sleepy in class.', $d['rows'][0]['narrative']);
        $this->assertFalse($d['rows'][0]['needs_narrative']);
        $this->assertFalse($d['none']);
    }

    public function test_anecdotal_report_none_and_needs_narrative(): void
    {
        $data = $this->scmData();
        $this->assertTrue($this->docs->anecdotalReport($data, $this->rules, [])['rows'][0]['needs_narrative']);

        $data['students'][2]['smct'] = 1.5;
        $data['students'][2]['gwa'] = 1.5;
        $this->assertTrue($this->docs->anecdotalReport($data, $this->rules, [])['none']);
    }

    public function test_academic_behavior_summary_groups_cases_per_student(): void
    {
        $data = $this->scmData();
        $data['students'][0]['cases'] = [
            ['case_no' => 'D-1', 'offense' => 'Tardiness', 'date' => '2026-07-08', 'status' => 'resolved', 'sanction' => 'Warning', 'resolution' => null, 'interventions' => null],
            ['case_no' => 'D-2', 'offense' => 'Tardiness', 'date' => '2026-08-02', 'status' => 'filed', 'sanction' => null, 'resolution' => null, 'interventions' => 'Counseling'],
            ['case_no' => 'D-3', 'offense' => 'Cheating', 'date' => '2026-08-20', 'status' => 'under_review', 'sanction' => 'Warning', 'resolution' => null, 'interventions' => null],
        ];

        $d = $this->docs->academicBehaviorSummary($data);

        $this->assertCount(1, $d['rows']);
        $r = $d['rows'][0];
        $this->assertSame(['ALPHA, Al X.', 'M', 'Tardiness; Cheating', 3, 'Warning; Counseling', 'Filed'], [$r['name'], $r['sex'], $r['nature'], $r['frequency'], $r['actions'], $r['status']]);
        $this->assertSame('(MALE - 1 , FEMALE - 0 )', $d['footer']);
        $this->assertSame('**Please refer to the SDO for this part', $d['note']);
    }

    public function test_character_rating_matches_the_concha_row(): void
    {
        $ratings = [1 => array_fill_keys(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_fill(0, 7, 'VG'))];
        $ratings[1]['A'] = ['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG'];

        $d = $this->docs->characterRating($this->scmData(), $ratings);

        $a = $d['males'][0]['traits']['A'];
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], array_intersect_key($a, array_flip(['E', 'VG', 'NI', 'mode'])));
        $this->assertSame('VG', $d['males'][0]['summary']['mode']);
        $this->assertTrue($d['males'][0]['complete']);
        $this->assertSame(7, count($d['traits']));
        $this->assertSame('Integrity', $d['traits'][0]['name']);
    }

    public function test_student_without_ratings_has_null_modes_and_is_incomplete(): void
    {
        $d = $this->docs->characterRating($this->scmData(), []);

        $row = $d['males'][1];                                                       // BRAVO
        $this->assertNull($row['summary']['mode']);
        $this->assertNull($row['traits']['A']['mode']);
        $this->assertFalse($row['complete']);
        $this->assertSame(array_fill(0, 7, null), $row['traits']['A']['ratings']);
    }

    public function test_overall_mode_tie_prefers_e(): void
    {
        $ratings = [1 => [
            'A' => array_fill(0, 7, 'E'), 'B' => array_fill(0, 7, 'E'), 'C' => array_fill(0, 7, 'E'),
            'D' => array_fill(0, 7, 'VG'), 'E' => array_fill(0, 7, 'VG'), 'F' => array_fill(0, 7, 'VG'),
            'G' => array_fill(0, 7, 'NI'),
        ]];

        $this->assertSame('E', $this->docs->characterRating($this->scmData(), $ratings)['males'][0]['summary']['mode']);
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=BehaviorDocumentsTest` → FAIL.

- [ ] **Step 3: Implement `BehaviorDocuments`**

```php
<?php

namespace App\Services\SCM\Documents;

use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmRules;

class BehaviorDocuments
{
    public const TRAITS = [
        ['code' => 'A', 'name' => 'Integrity'],
        ['code' => 'B', 'name' => 'Industry and Resourcefulness'],
        ['code' => 'C', 'name' => 'School Rules and Regulations'],
        ['code' => 'D', 'name' => 'Cooperation'],
        ['code' => 'E', 'name' => 'Responsibility'],
        ['code' => 'F', 'name' => 'Respect for Others and Property'],
        ['code' => 'G', 'name' => 'Physical Well-being, Health Consciousness and Grooming'],
    ];

    private const CASE_RANK = ['filed' => 0, 'received' => 1, 'under_review' => 2, 'resolved' => 3];

    public function __construct(private ScmComputeService $c)
    {
    }

    public function anecdotalReport(array $data, ScmRules $rules, array $narratives): array
    {
        $rows = [];
        foreach ($data['students'] as $s) {
            if (! ($this->c->isBelowStandard($s['smct'], $rules) || $this->c->isBelowStandard($s['gwa'], $rules))) {
                continue;
            }
            $n = $narratives["{$s['id']}|anecdotal|"] ?? [];
            $rows[] = [
                'student_id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'], 'smct' => $s['smct'], 'gwa' => $s['gwa'],
                'narrative' => (string) ($n['narrative'] ?? ''), 'status' => (string) ($n['status'] ?? ''),
                'needs_narrative' => trim((string) ($n['narrative'] ?? '')) === '',
            ];
        }

        return ['rows' => $rows, 'none' => $rows === []];
    }

    public function academicBehaviorSummary(array $data): array
    {
        $rows = [];
        $count = ['M' => 0, 'F' => 0];
        foreach ($data['students'] as $s) {
            $cases = $s['cases'];
            if ($cases === []) {
                continue;
            }
            $unresolved = $cases;
            usort($unresolved, fn ($a, $b) => (self::CASE_RANK[$a['status']] ?? 9) <=> (self::CASE_RANK[$b['status']] ?? 9));
            $actions = array_values(array_unique(array_filter(array_map(
                fn ($c) => trim((string) ($c['sanction'] ?: $c['interventions'])),
                $cases,
            ))));

            $rows[] = [
                'name' => $s['name'], 'sex' => $s['sex'],
                'nature' => implode('; ', array_values(array_unique(array_column($cases, 'offense')))),
                'frequency' => count($cases),
                'actions' => implode('; ', $actions),
                'status' => ucfirst(str_replace('_', ' ', $unresolved[0]['status'])),
            ];
            $count[$s['sex']]++;
        }

        return [
            'rows' => $rows,
            'footer' => "(MALE - {$count['M']} , FEMALE - {$count['F']} )",
            'note' => '**Please refer to the SDO for this part',
        ];
    }

    /** @param array<int,array<string,list<?string>>> $ratings */
    public function characterRating(array $data, array $ratings): array
    {
        $rows = ['M' => [], 'F' => []];
        foreach ($data['students'] as $s) {
            $byTrait = [];
            $modes = [];
            $filled = 0;
            foreach (self::TRAITS as $t) {
                $cells = array_pad(array_slice($ratings[$s['id']][$t['code']] ?? [], 0, 7), 7, null);
                $summary = $this->c->characterTraitSummary(array_values(array_filter($cells)));
                $byTrait[$t['code']] = ['ratings' => $cells] + $summary;
                $modes[] = $summary['mode'];
                $filled += count(array_filter($cells));
            }
            $rows[$s['sex']][] = [
                'student_id' => $s['id'], 'no' => count($rows[$s['sex']]) + 1, 'name' => $s['name'],
                'traits' => $byTrait, 'summary' => $this->c->characterOverall($modes), 'complete' => $filled === 49,
            ];
        }

        return ['traits' => self::TRAITS, 'males' => $rows['M'], 'females' => $rows['F']];
    }
}
```

- [ ] **Step 4: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=BehaviorDocumentsTest` → PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/Documents/BehaviorDocuments.php tests/Unit/SCM/BehaviorDocumentsTest.php
git commit -m "feat(scm): behavior and character-rating view models"
```

---

### Task 9: ScmDocumentTables — one table spec for screen, PDF and Excel

The workspace, the PDF and the Excel export all render the SAME generic table specs built here, so a column can never differ between what the committee sees on screen, on paper and in Excel.

**Files:**
- Create: `app/Services/SCM/ScmDocuments.php` (document keys, order, titles, orientation), `app/Services/SCM/ScmDocumentTables.php`
- Test: `tests/Unit/SCM/ScmDocumentTablesTest.php`

**Interfaces:**
- Consumes: the view-model `documents` + `meta` produced by Tasks 6–8 builders.
- Produces:
  - `ScmDocumentTables::forViewModel(array $vm): array<string,list<table>>` — `docKey => list of tables`, only for keys present in `$vm['documents']`.
  - `ScmDocumentTables::build(string $key, array $doc, array $meta): list<table>`.
  - `ScmDocumentTables::format(string $type, mixed $value): string` (used by Blade/Vue-parity; Excel uses raw values + number formats).
  - A **table** is `['title'=>?string,'columns'=>list<['key'=>string,'label'=>string,'type'=>'text'|'int'|'g2'|'g3'|'pts'|'pct','align'=>'left'|'right'|'center']>,'rows'=>list<array>,'notes'=>list<string>,'dense'=>bool]`; a row is either `['_heading'=>string]` or `array<columnKey,mixed>` holding RAW values (floats, ints, strings, bools, null).
- Column types: `int` integer, `g2` 2-dp grade, `g3` 3-dp grade, `pts` 2-dp unexcused points, `pct` fraction shown as `0.0%`, `text` string. A string value in a numeric column (e.g. `"Comp"`) prints as-is.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Unit\SCM;

use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\Documents\BehaviorDocuments;
use App\Services\SCM\ScmComputeService;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmRules;
use PHPUnit\Framework\TestCase;

class ScmDocumentTablesTest extends TestCase
{
    use BuildsScmData;

    private function viewModel(): array
    {
        $c = new ScmComputeService();
        $data = $this->scmData();
        $rules = new ScmRules();
        $att = new AttendanceDocuments($c);
        $acad = new AcademicDocuments($c);
        $beh = new BehaviorDocuments($c);

        return [
            'meta' => $data['meta'],
            'documents' => [
                'class_profile' => $att->classProfile($data, $rules),
                'attendance_graph' => $att->attendanceGraph($data),
                'attendance_infraction' => $att->attendanceInfraction($data),
                'attendance_summary' => $att->attendanceSummary($data),
                'unexcused_summary' => $att->unexcusedSummary($data, $rules),
                'grading_sheet' => $acad->gradingSheet($data),
                'directors_list' => $acad->directorsList($data, $rules),
                'low_grade_summary' => $acad->lowGradeSummary($data, $rules),
                'low_grade_report' => $acad->lowGradeReport($data, $rules, []),
                'smct_gwa_summary' => $acad->smctGwaSummary($data, $rules, []),
                'anecdotal_report' => $beh->anecdotalReport($data, $rules, []),
                'academic_behavior_summary' => $beh->academicBehaviorSummary($data),
                'character_rating' => $beh->characterRating($data, []),
            ],
        ];
    }

    public function test_every_document_yields_tables_whose_rows_cover_all_column_keys(): void
    {
        $tables = ScmDocumentTables::forViewModel($this->viewModel());

        $this->assertSame(13, count($tables));
        foreach ($tables as $key => $list) {
            foreach ($list as $t) {
                $this->assertNotEmpty($t['columns'], "{$key} has columns");
                $keys = array_column($t['columns'], 'key');
                $this->assertSame(count($keys), count(array_unique($keys)), "{$key} column keys are unique");
                foreach ($t['rows'] as $row) {
                    if (isset($row['_heading'])) {
                        continue;
                    }
                    $this->assertSame([], array_diff($keys, array_keys($row)), "{$key} row is missing a column key");
                }
            }
        }
    }

    public function test_class_profile_table(): void
    {
        $t = ScmDocumentTables::forViewModel($this->viewModel())['class_profile'][0];

        $this->assertSame(['label', 'male', 'female', 'total', 'pct'], array_column($t['columns'], 'key'));
        $this->assertSame('ACADEMIC', $t['rows'][0]['_heading']);
        $this->assertStringContainsString('No. of students in class: 4 (2 male, 2 female)', $t['notes'][0]);
    }

    public function test_attendance_summary_has_a_student_table_and_a_sex_summary_table(): void
    {
        $tables = ScmDocumentTables::forViewModel($this->viewModel())['attendance_summary'];

        $this->assertCount(2, $tables);
        $this->assertContains('m_2026-07', array_column($tables[0]['columns'], 'key'));
        $this->assertSame('T', $tables[1]['rows'][0]['code']);
    }

    public function test_character_rating_is_the_full_dense_grid(): void
    {
        $t = ScmDocumentTables::forViewModel($this->viewModel())['character_rating'][0];

        $this->assertTrue($t['dense']);
        $this->assertCount(2 + 7 * 8 + 4, $t['columns']);                            // no, name, 7 × (7 indicators + mode), E/VG/NI/overall
        $this->assertSame('A1', $t['columns'][2]['label']);
        $this->assertSame('A', $t['columns'][9]['label']);                           // trait A's mode column
    }

    public function test_low_grade_report_yields_one_table_per_entry(): void
    {
        $data = $this->viewModel();

        $this->assertCount(1, ScmDocumentTables::forViewModel($data)['low_grade_report']);   // CHARLIE / MATH 1
        $this->assertStringContainsString('CHARLIE', ScmDocumentTables::forViewModel($data)['low_grade_report'][0]['title']);
    }

    public function test_format(): void
    {
        $this->assertSame('1.500', ScmDocumentTables::format('g3', 1.5));
        $this->assertSame('1.52', ScmDocumentTables::format('g2', 1.52));
        $this->assertSame('25.0%', ScmDocumentTables::format('pct', 0.25));
        $this->assertSame('Comp', ScmDocumentTables::format('g3', 'Comp'));
        $this->assertSame('', ScmDocumentTables::format('g3', null));
        $this->assertSame('✓', ScmDocumentTables::format('text', true));
        $this->assertSame('', ScmDocumentTables::format('text', false));
        $this->assertSame('7', ScmDocumentTables::format('int', 7));
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmDocumentTablesTest` → FAIL.

- [ ] **Step 3: Implement `app/Services/SCM/ScmDocuments.php` and `app/Services/SCM/ScmDocumentTables.php`**

```php
<?php

namespace App\Services\SCM;

/** The 13 SCM documents: canonical order, titles, print orientation and the Excel sheet names used by the templates. */
final class ScmDocuments
{
    public const ORDER = [
        'class_profile', 'attendance_graph', 'attendance_infraction', 'attendance_summary', 'unexcused_summary',
        'grading_sheet', 'directors_list', 'low_grade_summary', 'low_grade_report', 'smct_gwa_summary',
        'anecdotal_report', 'academic_behavior_summary', 'character_rating',
    ];

    public const TITLES = [
        'class_profile' => 'Class Profile',
        'attendance_graph' => 'Attendance Graph',
        'attendance_infraction' => 'Attendance Infraction Report',
        'attendance_summary' => 'Attendance & Punctuality',
        'unexcused_summary' => 'Unexcused Absences, Cutting & Tardies',
        'grading_sheet' => 'Summary Grading Sheet',
        'directors_list' => "Director's List",
        'low_grade_summary' => 'Students with Low Grades',
        'low_grade_report' => 'Report on Low Grade',
        'smct_gwa_summary' => 'SMCT / GWA Below Standard',
        'anecdotal_report' => 'Anecdotal Report',
        'academic_behavior_summary' => 'Academic & Behavioral Problems',
        'character_rating' => 'Character Rating',
    ];

    /** Documents printed in landscape; the rest are portrait. */
    public const LANDSCAPE = [
        'attendance_summary', 'unexcused_summary', 'grading_sheet', 'low_grade_report', 'smct_gwa_summary',
        'academic_behavior_summary', 'character_rating',
    ];

    /** Sheet names of the original workbooks (≤ 31 chars, no : \ / ? * [ ]). */
    public const SHEET_NAMES = [
        'class_profile' => 'ClassPro', 'attendance_graph' => 'AtGraph', 'attendance_infraction' => 'AtInfra',
        'attendance_summary' => 'SAPRep', 'unexcused_summary' => 'SoUACT', 'grading_sheet' => 'SoG',
        'directors_list' => 'DL', 'low_grade_summary' => 'SoLG', 'low_grade_report' => 'LGReports',
        'smct_gwa_summary' => 'SoS(SMCT & GWA)', 'anecdotal_report' => 'AnecRep',
        'academic_behavior_summary' => 'SoS(Academic&Behavior)', 'character_rating' => 'Concha',
    ];
}
```

```php
<?php

namespace App\Services\SCM;

class ScmDocumentTables
{
    public static function forViewModel(array $vm): array
    {
        $out = [];
        foreach (ScmDocuments::ORDER as $key) {
            if (isset($vm['documents'][$key])) {
                $out[$key] = self::build($key, $vm['documents'][$key], $vm['meta']);
            }
        }

        return $out;
    }

    public static function build(string $key, array $doc, array $meta): array
    {
        return match ($key) {
            'class_profile' => self::classProfile($doc),
            'attendance_graph' => self::attendanceGraph($doc),
            'attendance_infraction' => self::attendanceInfraction($doc),
            'attendance_summary' => self::attendanceSummary($doc),
            'unexcused_summary' => self::unexcusedSummary($doc),
            'grading_sheet' => self::gradingSheet($doc),
            'directors_list' => self::directorsList($doc),
            'low_grade_summary' => self::lowGradeSummary($doc),
            'low_grade_report' => self::lowGradeReport($doc),
            'smct_gwa_summary' => self::smctGwaSummary($doc),
            'anecdotal_report' => self::anecdotalReport($doc),
            'academic_behavior_summary' => self::academicBehaviorSummary($doc),
            'character_rating' => self::characterRating($doc),
            default => [],
        };
    }

    public static function format(string $type, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '✓' : '';
        }
        if (is_string($value)) {
            return $value;
        }

        return match ($type) {
            'g3' => number_format($value, 3, '.', ''),
            'g2', 'pts' => number_format($value, 2, '.', ''),
            'pct' => number_format($value * 100, 1, '.', '').'%',
            default => (string) $value,
        };
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private static function col(string $key, string $label, string $type = 'text', ?string $align = null): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'align' => $align ?? ($type === 'text' ? 'left' : 'right')];
    }

    private static function table(array $columns, array $rows, ?string $title = null, array $notes = [], bool $dense = false): array
    {
        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'notes' => $notes, 'dense' => $dense];
    }

    /** @param callable(array):array $map */
    private static function sexRows(array $males, array $females, callable $map): array
    {
        return [
            ...($males ? [['_heading' => 'MALE']] : []), ...array_map($map, $males),
            ...($females ? [['_heading' => 'FEMALE']] : []), ...array_map($map, $females),
        ];
    }

    // ── per document ────────────────────────────────────────────────────────

    private static function classProfile(array $doc): array
    {
        $rows = array_map(fn ($r) => $r['kind'] === 'heading'
            ? ['_heading' => $r['label']]
            : ['label' => str_repeat("\u{00A0}", $r['level'] * 3).$r['label'], 'male' => $r['male'], 'female' => $r['female'], 'total' => $r['total'], 'pct' => $r['pct']],
            $doc['rows']);
        $notes = array_values(array_filter(array_map(fn ($r) => $r['kind'] === 'row' ? ($r['note'] ?? null) : null, $doc['rows'])));

        return [self::table(
            [self::col('label', 'Area'), self::col('male', 'Male', 'int'), self::col('female', 'Female', 'int'), self::col('total', 'Total', 'int'), self::col('pct', '%', 'pct')],
            $rows, null,
            array_merge(["No. of students in class: {$doc['total']} ({$doc['male_total']} male, {$doc['female_total']} female)"], $notes),
        )];
    }

    private static function attendanceGraph(array $doc): array
    {
        $cols = [self::col('month', 'Month'), ...array_map(fn ($s) => self::col($s, $s, 'int'), array_keys($doc['series']))];
        $rows = [];
        foreach ($doc['months'] as $i => $month) {
            $row = ['month' => $month];
            foreach ($doc['series'] as $name => $values) {
                $row[$name] = $values[$i] ?? 0;
            }
            $rows[] = $row;
        }

        return [self::table($cols, $rows, null, [
            'Perfect Attendance = number of students with perfect attendance',
            'Tardies / Cutting Class / Absences = number of students with at least one such incident that month',
        ])];
    }

    private static function attendanceInfraction(array $doc): array
    {
        $tables = [self::table(
            [self::col('label', 'Infraction'), self::col('students', 'No. of students', 'int'), self::col('pct', 'Percentage', 'pct')],
            array_map(fn ($s) => ['label' => $s['label'], 'students' => $s['students'], 'pct' => $s['pct']], $doc['summary']),
            'Attendance infractions',
        )];
        foreach (['tardies' => 'Unexcused tardies', 'absences' => 'Unexcused absences', 'cutting' => 'Unexcused cutting class'] as $k => $title) {
            $tables[] = self::table(
                [self::col('reason', 'Reason'), self::col('count', 'No. of responses / frequency', 'int'), self::col('pct', 'Percentage', 'pct')],
                array_map(fn ($r) => ['reason' => $r['reason'], 'count' => $r['count'], 'pct' => $r['pct']], $doc['reasons'][$k]['rows']),
                "Underlying reasons — {$title}", ["Total responses: {$doc['reasons'][$k]['total']}"],
            );
        }

        return $tables;
    }

    private static function attendanceSummary(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['months'] as $m) {
            $cols[] = self::col("m_{$m['key']}", $m['label'], 'text', 'center');
        }
        array_push($cols, self::col('T', 'T', 'int'), self::col('CC', 'CC', 'int'), self::col('A', 'A', 'int'), self::col('perfect', 'Perfect', 'text', 'center'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'T' => $r['totals']['T'], 'CC' => $r['totals']['CC'], 'A' => $r['totals']['A'], 'perfect' => $r['perfect']];
            foreach ($doc['months'] as $m) {
                $c = $r['months'][$m['key']];
                $row["m_{$m['key']}"] = $c['perfect'] ? '✓' : trim(implode(' ', array_filter([$c['T'] ? "T{$c['T']}" : '', $c['CC'] ? "CC{$c['CC']}" : '', $c['A'] ? "A{$c['A']}" : ''])));
            }

            return $row;
        };

        $sumCols = [self::col('code', 'Code', 'text')];
        foreach (['M' => 'Male', 'F' => 'Female'] as $sex => $label) {
            foreach ($doc['months'] as $m) {
                $sumCols[] = self::col("{$sex}_{$m['key']}", "{$label} {$m['label']}", 'int');
            }
            $sumCols[] = self::col("{$sex}_Q", "{$label} Quarter", 'int');
        }
        $sumRows = [];
        foreach (['T', 'ET', 'UT', 'CC', 'ECC', 'UCC', 'A', 'EA', 'UA', 'perfect'] as $code) {
            $row = ['code' => $code === 'perfect' ? 'Perfect attendance' : $code];
            foreach (['M', 'F'] as $sex) {
                foreach ($doc['months'] as $m) {
                    $row["{$sex}_{$m['key']}"] = $doc['summary'][$sex][$code][$m['key']];
                }
                $row["{$sex}_Q"] = $doc['summary'][$sex][$code]['Q'];
            }
            $sumRows[] = $row;
        }

        return [
            self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), 'Summary of attendance and punctuality',
                ['T = tardy, CC = cutting class, A = absence. A check mark means no incident that month.']),
            self::table($sumCols, $sumRows, 'Number of students with T / CC / A',
                ['E = excused, U = unexcused (ET, UT, ECC, UCC, EA, UA). Counts are students, not incidents.']),
        ];
    }

    private static function unexcusedSummary(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['months'] as $m) {
            $cols[] = self::col("m_{$m['key']}", $m['label'], 'pts');
        }
        array_push($cols, self::col('total', 'Total', 'pts'), self::col('remark', 'Remarks'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'total' => $r['total'], 'remark' => $r['remark']];
            foreach ($doc['months'] as $m) {
                $row["m_{$m['key']}"] = $r['months'][$m['key']];
            }

            return $row;
        };

        return [self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), null,
            array_map(fn ($l) => "{$l['range']}: {$l['remark']}", $doc['legend']))];
    }

    private static function gradingSheet(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['columns'] as $i => $label) {
            $cols[] = self::col("s{$i}", $label, 'g3');
        }
        array_push($cols, self::col('smct', 'SMCT average', 'g3'), self::col('gwa', 'GWA', 'g3'), self::col('trunc', 'TRUNC', 'g2'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'smct' => $r['smct'], 'gwa' => $r['gwa'], 'trunc' => $r['trunc']];
            foreach ($doc['columns'] as $i => $label) {
                $cell = $r['cells'][$label];
                $row["s{$i}"] = $cell['compliance'] ? 'Comp' : $cell['grade'];
            }

            return $row;
        };

        return [self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), null,
            ['SMCT subjects: '.implode(', ', $doc['smct_labels']).'. Blank = grade not yet available (INC). Comp = compliance-graded subject, excluded from SMCT and GWA.'])];
    }

    private static function directorsList(array $doc): array
    {
        $map = fn (array $r) => ['no' => $r['no'], 'name' => $r['name'], 'scholar' => $r['scholar'], 'average' => $r['average']];

        return [self::table(
            [self::col('no', '#', 'int', 'center'), self::col('name', 'Name of students'), self::col('scholar', 'Regional / City'), self::col('average', 'Average', 'g2')],
            self::sexRows($doc['males'], $doc['females'], $map), null, [$doc['footer']],
        )];
    }

    private static function lowGradeSummary(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('subject', 'Subject'), self::col('units', 'Units', 'g2'),
                self::col('grade', 'Grade', 'g3'), self::col('smct', 'SMCT ave', 'g3'), self::col('gwa', 'GWA', 'g3'), self::col('total_units', 'Total units', 'g2')],
            $doc['rows'], null, [$doc['none'] ? 'None' : $doc['footer']],
        )];
    }

    private static function smctGwaSummary(array $doc): array
    {
        $rows = array_map(fn ($r) => [
            'name' => $r['name'], 'sex' => $r['sex'],
            'subjects' => implode('; ', array_map(fn ($s) => "{$s['subject']} ({$s['units']}u) ".number_format($s['grade'], 2), $r['subjects'])),
            'smct' => $r['smct'], 'gwa' => $r['gwa'], 'problem' => $r['problem'],
            'actions_adviser' => $r['actions_adviser'], 'actions_teacher' => $r['actions_teacher'],
        ], $doc['rows']);

        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('subjects', 'Subject / units / grade'), self::col('smct', 'SMCT ave', 'g3'),
                self::col('gwa', 'GWA', 'g3'), self::col('problem', 'Problem'), self::col('actions_adviser', 'Actions by the adviser'), self::col('actions_teacher', 'Actions by the subject teacher')],
            $rows, null, [$doc['none'] ? 'None' : $doc['footer']],
        )];
    }

    private static function lowGradeReport(array $doc): array
    {
        $tables = [];
        foreach ($doc['entries'] as $e) {
            $prev = $e['previous_grade'] === null ? '' : ', previous '.number_format($e['previous_grade'], 3);
            $tables[] = self::table(
                [self::col('label', 'Grade breakdown'), self::col('score', 'Score', 'text'), self::col('weighted', 'Weighted', 'g3')],
                array_map(fn ($b) => ['label' => $b['label'], 'score' => $b['score'], 'weighted' => $b['weighted']], $e['breakdown']),
                "{$e['name']} — {$e['subject']} (present ".number_format((float) $e['present_grade'], 3)."{$prev})",
            );
        }

        return $tables;
    }

    private static function anecdotalReport(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('smct', 'SMCT ave', 'g3'), self::col('gwa', 'GWA', 'g3'), self::col('narrative', 'Narrative'), self::col('status', 'Status')],
            array_map(fn ($r) => ['name' => $r['name'], 'smct' => $r['smct'], 'gwa' => $r['gwa'], 'narrative' => $r['narrative'], 'status' => $r['status']], $doc['rows']),
            null, $doc['none'] ? ['NONE'] : [],
        )];
    }

    private static function academicBehaviorSummary(array $doc): array
    {
        return [self::table(
            [self::col('name', 'Name'), self::col('sex', 'Sex', 'text', 'center'), self::col('nature', 'Nature of offense'), self::col('frequency', 'Frequency', 'int'),
                self::col('actions', 'Action(s) taken'), self::col('status', 'Status')],
            $doc['rows'], null, [$doc['footer'], $doc['note']],
        )];
    }

    private static function characterRating(array $doc): array
    {
        $cols = [self::col('no', '#', 'int', 'center'), self::col('name', 'Name')];
        foreach ($doc['traits'] as $t) {
            for ($i = 1; $i <= 7; $i++) {
                $cols[] = self::col("{$t['code']}{$i}", "{$t['code']}{$i}", 'text', 'center');
            }
            $cols[] = self::col("{$t['code']}_mode", $t['code'], 'text', 'center');
        }
        array_push($cols, self::col('E', 'E', 'int'), self::col('VG', 'VG', 'int'), self::col('NI', 'NI', 'int'), self::col('overall', 'Overall', 'text', 'center'));

        $map = function (array $r) use ($doc): array {
            $row = ['no' => $r['no'], 'name' => $r['name'], 'E' => $r['summary']['E'], 'VG' => $r['summary']['VG'], 'NI' => $r['summary']['NI'], 'overall' => $r['summary']['mode']];
            foreach ($doc['traits'] as $t) {
                foreach ($r['traits'][$t['code']]['ratings'] as $i => $rating) {
                    $row[$t['code'].($i + 1)] = $rating;
                }
                $row["{$t['code']}_mode"] = $r['traits'][$t['code']]['mode'];
            }

            return $row;
        };

        return [self::table($cols, self::sexRows($doc['males'], $doc['females'], $map), null,
            array_map(fn ($t) => "{$t['code']} — {$t['name']}", $doc['traits']), true)];
    }
}
```

- [ ] **Step 4: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmDocumentTablesTest` → PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmDocuments.php app/Services/SCM/ScmDocumentTables.php tests/Unit/SCM/ScmDocumentTablesTest.php
git commit -m "feat(scm): single generic table spec shared by screen, PDF and Excel"
```

---
### Task 10: ScmPacketService (generate, view model, snapshot workflow)

**Files:**
- Create: `app/Services/SCM/ScmPacketService.php`
- Test: `tests/Feature/SCM/ScmPacketServiceTest.php`

**Interfaces:**
- Consumes: `ScmDataCollector::collect(ScmPacket): array` (Task 5); `AttendanceDocuments` (Task 6), `AcademicDocuments` (Task 7), `BehaviorDocuments` (Task 8); `ScmRules::forSchoolYear`; `ScmSignatory`; `AuditLogger::log(array)` (`user_id, action, auditable_type, auditable_id, new_values`).
- Produces:
  - (document keys, order and titles live in `ScmDocuments`, Task 9 — this service does not redefine them.)
  - `generate(int $sectionId, int $schoolYearId, int $quarter): ScmPacket` (idempotent).
  - `buildLive(ScmPacket $p): array` — always from live data.
  - `viewModel(ScmPacket $p): array` — the stored snapshot when the packet is frozen, else `buildLive`.
  - `submit(ScmPacket, int $userId)`, `check(...)`, `lock(...)`, `unlock(ScmPacket, int $userId, string $reason)`, `returnToDraft(ScmPacket, int $userId, string $reason)`; each aborts 422 on an illegal transition and writes an audit log row.
- View model shape (the contract for the controller, Vue, PDF and Excel):

```php
[
  'meta' => [...collector meta..., 'rules' => array<string,float>],
  'roster' => list<array{id:int,name:string,sex:'M'|'F',scholar:?string}>,
  'documents' => array<docKey, array>,                       // only implemented keys
  'signatories' => list<array{role_key:string,name:string,title:string}>,
  'narratives' => array<"{studentId}|{kind}|{subjectKey}", array>,   // roster students only
  'ratings' => array<int studentId, array<'A'..'G', list<?string> /*7*/>>,
  'context' => array<int studentId, array{discipline:int,clinic:int,guidance:list<array>}>,
]
```

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ScmPacketServiceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ScmPacketService $svc;

    private int $studentA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->svc = app(ScmPacketService::class);

        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->studentA = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $this->enrollScm($this->studentA);
        $this->makeScmClassRecord('Math 1', [$this->studentA => 90]);
        ScmSignatory::create(['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'sort' => 1]);
    }

    public function test_generate_is_idempotent(): void
    {
        $a = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $b = $this->svc->generate($this->section->id, $this->sy->id, 1);

        $this->assertSame($a->id, $b->id);
        $this->assertSame('draft', $a->status);
    }

    public function test_view_model_has_documents_roster_and_signatories(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $vm = $this->svc->viewModel($packet);

        $this->assertSame([$this->studentA], array_column($vm['roster'], 'id'));
        $this->assertArrayHasKey('class_profile', $vm['documents']);
        $this->assertSame('MARIFE D. MALLONGA', $vm['signatories'][0]['name']);
        $this->assertSame(1, $vm['documents']['class_profile']['total']);
    }

    public function test_submit_freezes_the_output_even_if_source_data_changes(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $this->svc->submit($packet, User::factory()->create()->id);
        $before = json_encode($this->svc->viewModel($packet->fresh()));

        \DB::table('class_record_scores')->update(['score' => 10]);                 // wreck the grades
        ScmSignatory::where('role_key', 'registrar')->update(['display_name' => 'SOMEONE ELSE']);

        $this->assertSame($before, json_encode($this->svc->viewModel($packet->fresh())));
        $this->assertStringContainsString('MARIFE D. MALLONGA', $before);
    }

    public function test_illegal_transitions_are_rejected(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);

        try {
            $this->svc->check($packet, User::factory()->create()->id);               // draft → checked is illegal
            $this->fail('Expected a 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_full_workflow_unlock_and_audit_trail(): void
    {
        [$u1, $u2, $u3, $u4] = User::factory()->count(4)->create()->pluck('id')->all();
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $this->svc->submit($packet, $u1);
        $this->svc->check($packet->fresh(), $u2);
        $this->svc->lock($packet->fresh(), $u3);
        $this->assertSame('locked', $packet->fresh()->status);

        $this->svc->unlock($packet->fresh(), $u4, 'Wrong section data');
        $fresh = $packet->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->snapshot);
        $this->assertNull($fresh->locked_at);

        $actions = AuditLog::where('auditable_type', \App\Models\SCM\ScmPacket::class)->where('action', 'like', 'scm.packet.%')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['scm.packet.submit', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock'], $actions);
    }

    public function test_narratives_of_withdrawn_students_are_kept_but_not_rendered(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        $this->enrollScm($gone, null, 'withdrawn');
        ScmNarrative::create(['packet_id' => $packet->id, 'student_id' => $gone, 'kind' => 'anecdotal', 'subject_key' => '', 'fields' => ['narrative' => 'x']]);

        $vm = $this->svc->viewModel($packet);

        $this->assertArrayNotHasKey("{$gone}|anecdotal|", $vm['narratives']);
        $this->assertSame(1, ScmNarrative::where('student_id', $gone)->count());
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPacketServiceTest` — Expected: FAIL (class not found).

- [ ] **Step 3: Implement**

```php
<?php

namespace App\Services\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Services\AuditLogger;
use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\Documents\BehaviorDocuments;
use Illuminate\Support\Facades\DB;

class ScmPacketService
{
    public function __construct(
        private ScmDataCollector $collector,
        private AttendanceDocuments $attendance,
        private AcademicDocuments $academic,
        private BehaviorDocuments $behavior,
    ) {
    }

    public function generate(int $sectionId, int $schoolYearId, int $quarter): ScmPacket
    {
        return ScmPacket::firstOrCreate(
            ['section_id' => $sectionId, 'school_year_id' => $schoolYearId, 'quarter' => $quarter],
            ['status' => 'draft'],
        );
    }

    public function viewModel(ScmPacket $packet): array
    {
        if ($packet->isFrozen() && is_array($packet->snapshot)) {
            return $packet->snapshot;
        }

        return $this->buildLive($packet);
    }

    public function buildLive(ScmPacket $packet): array
    {
        $data = $this->collector->collect($packet);
        $rules = ScmRules::forSchoolYear($packet->school_year_id);
        $rosterIds = array_column($data['students'], 'id');

        $narratives = [];
        foreach ($packet->narratives()->whereIn('student_id', $rosterIds)->get() as $n) {
            $narratives["{$n->student_id}|{$n->kind}|{$n->subject_key}"] = $n->fields;
        }

        $ratings = [];
        foreach ($packet->characterRatings()->whereIn('student_id', $rosterIds)->get() as $r) {
            $ratings[$r->student_id][$r->trait] ??= array_fill(0, 7, null);
            $ratings[$r->student_id][$r->trait][$r->indicator - 1] = $r->rating;
        }

        $documents = [
            'class_profile' => $this->attendance->classProfile($data, $rules),
            'attendance_graph' => $this->attendance->attendanceGraph($data),
            'attendance_infraction' => $this->attendance->attendanceInfraction($data),
            'attendance_summary' => $this->attendance->attendanceSummary($data),
            'unexcused_summary' => $this->attendance->unexcusedSummary($data, $rules),
            'grading_sheet' => $this->academic->gradingSheet($data),
            'directors_list' => $this->academic->directorsList($data, $rules),
            'low_grade_summary' => $this->academic->lowGradeSummary($data, $rules),
            'low_grade_report' => $this->academic->lowGradeReport($data, $rules, $narratives),
            'smct_gwa_summary' => $this->academic->smctGwaSummary($data, $rules, $narratives),
            'anecdotal_report' => $this->behavior->anecdotalReport($data, $rules, $narratives),
            'academic_behavior_summary' => $this->behavior->academicBehaviorSummary($data),
            'character_rating' => $this->behavior->characterRating($data, $ratings),
        ];

        return [
            'meta' => $data['meta'] + ['rules' => $rules->all()],
            'roster' => array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'], 'scholar' => $s['scholar']], $data['students']),
            'documents' => $documents,
            'signatories' => ScmSignatory::orderBy('sort')->get()
                ->map(fn ($s) => ['role_key' => $s->role_key, 'name' => $s->display_name, 'title' => $s->title])->all(),
            'narratives' => $narratives,
            'ratings' => $ratings,
            'context' => collect($data['students'])->mapWithKeys(fn ($s) => [$s['id'] => $s['context'] + ['guidance' => $s['guidance']]])->all(),
        ];
    }

    public function submit(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'draft', 422, 'Only a draft packet can be submitted.');
        $snapshot = $this->buildLive($p);

        return $this->move($p, 'submit', 'submitted', [
            'snapshot' => $snapshot, 'snapshot_at' => now(), 'submitted_by' => $userId, 'submitted_at' => now(),
        ], $userId);
    }

    public function check(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'submitted', 422, 'Only a submitted packet can be checked.');

        return $this->move($p, 'check', 'checked', ['checked_by' => $userId, 'checked_at' => now()], $userId);
    }

    public function lock(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'checked', 422, 'Only a checked packet can be locked.');

        return $this->move($p, 'lock', 'locked', ['locked_by' => $userId, 'locked_at' => now()], $userId);
    }

    public function unlock(ScmPacket $p, int $userId, string $reason): ScmPacket
    {
        abort_unless($p->status === 'locked', 422, 'Only a locked packet can be unlocked.');

        return $this->move($p, 'unlock', 'draft', $this->clearedStamps(), $userId, $reason);
    }

    public function returnToDraft(ScmPacket $p, int $userId, string $reason): ScmPacket
    {
        abort_unless(in_array($p->status, ['submitted', 'checked'], true), 422, 'Only a submitted or checked packet can be returned.');

        return $this->move($p, 'return', 'draft', $this->clearedStamps(), $userId, $reason);
    }

    private function clearedStamps(): array
    {
        return [
            'snapshot' => null, 'snapshot_at' => null, 'submitted_by' => null, 'submitted_at' => null,
            'checked_by' => null, 'checked_at' => null, 'locked_by' => null, 'locked_at' => null,
        ];
    }

    private function move(ScmPacket $p, string $action, string $to, array $stamps, int $userId, ?string $reason = null): ScmPacket
    {
        DB::transaction(function () use ($p, $action, $to, $stamps, $userId, $reason) {
            $from = $p->status;
            $p->update($stamps + ['status' => $to]);
            AuditLogger::log([
                'user_id' => $userId, 'action' => "scm.packet.{$action}",
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => array_filter(['from' => $from, 'to' => $to, 'reason' => $reason]),
            ]);
        });

        return $p->fresh();
    }
}
```

- [ ] **Step 4: Run to verify they pass**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPacketServiceTest` — Expected: PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmPacketService.php tests/Feature/SCM/ScmPacketServiceTest.php
git commit -m "feat(scm): packet service with snapshot-on-submit workflow"
```

---
## Part C — Settings and workspace (Tasks 11–14)

### Task 11: Settings (subject groups, standing rules, signatories)

**Files:**
- Create: `app/Http/Controllers/SCM/SettingsController.php`, `routes/scm.php`, `resources/js/Pages/SCM/Settings.vue`, `database/seeders/SCMSettingsSeeder.php`
- Modify: `routes/web.php` (add `require __DIR__.'/scm.php';` directly after the existing `require __DIR__.'/homeroom-attendance.php';` line)
- Test: `tests/Feature/SCM/ScmSettingsTest.php`

**Interfaces:**
- Produces routes (`auth` + `permission:scm.config.manage`, prefix `scm/settings`, names `scm.settings.*`): `GET /` `index` (query `school_year_id` optional → defaults to the current school year), `POST /groups` `groups.store`, `PUT /groups/{group}` `groups.update`, `DELETE /groups/{group}` `groups.destroy`, `POST /groups/copy-forward` `groups.copy-forward` (body `school_year_id`), `PUT /rules` `rules.update`, `PUT /signatories` `signatories.update`.
- Group payload: `{school_year_id, level_id: 7..12, strand: ?string, label: string, items: [{label, patterns, weight > 0, in_smct: bool}]}`; the item order in the array becomes `sort`.
- `index` props: `schoolYears`, `schoolYear {id,name}`, `groups` (with `items`), `strands`, `rules` (the six `ScmRules` keys), `signatories`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\SCM\ScmStandingRule;
use App\Models\SCM\ScmSubjectGroup;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmSettingsTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->admin = $this->grant(User::factory()->create(), ['scm.config.manage']);
    }

    private function groupPayload(array $over = []): array
    {
        return array_merge([
            'school_year_id' => $this->sy->id, 'level_id' => 8, 'strand' => null, 'label' => 'Grade 8',
            'items' => [
                ['label' => 'MATH 2', 'patterns' => 'math 2', 'weight' => 1.0, 'in_smct' => true],
                ['label' => 'ENGLISH 2', 'patterns' => 'english 2', 'weight' => 1.0, 'in_smct' => false],
            ],
        ], $over);
    }

    public function test_requires_permission(): void
    {
        $this->actingAs(User::factory()->create())->get(route('scm.settings.index'))->assertForbidden();
    }

    public function test_index_renders_for_manager(): void
    {
        $this->actingAs($this->admin)->get(route('scm.settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/Settings')->has('groups')->has('rules')->where('rules.directors_list_gwa', 1.5));
    }

    public function test_store_group_persists_items_in_order(): void
    {
        $this->actingAs($this->admin)->post(route('scm.settings.groups.store'), $this->groupPayload())->assertRedirect();

        $group = ScmSubjectGroup::where('level_id', 8)->firstOrFail();
        $this->assertSame(['MATH 2', 'ENGLISH 2'], $group->items->pluck('label')->all());
        $this->assertSame([0, 1], $group->items->pluck('sort')->map(fn ($s) => (int) $s)->all());
        $this->assertTrue((bool) $group->items->first()->in_smct);
    }

    public function test_update_group_replaces_items(): void
    {
        $group = ScmSubjectGroup::create(['school_year_id' => $this->sy->id, 'level_id' => 8, 'strand' => null, 'label' => 'G8']);
        $group->items()->create(['label' => 'OLD', 'patterns' => 'old', 'weight' => 1, 'in_smct' => false, 'sort' => 0]);

        $this->actingAs($this->admin)->put(route('scm.settings.groups.update', $group), $this->groupPayload())->assertRedirect();

        $this->assertSame(['MATH 2', 'ENGLISH 2'], $group->fresh()->items->pluck('label')->all());
    }

    public function test_non_positive_weight_is_rejected(): void
    {
        $payload = $this->groupPayload();
        $payload['items'][0]['weight'] = 0;

        $this->actingAs($this->admin)->post(route('scm.settings.groups.store'), $payload)->assertSessionHasErrors('items.0.weight');
        $this->assertSame(0, ScmSubjectGroup::where('level_id', 8)->count());
    }

    public function test_rules_upsert_per_school_year(): void
    {
        $body = ['school_year_id' => $this->sy->id, 'directors_list_gwa' => 1.45, 'standard_gwa' => 2.25, 'max_unexcused' => 7,
            'low_grade_threshold' => 2.75, 'probation_at' => 8, 'termination_at' => 13];

        $this->actingAs($this->admin)->put(route('scm.settings.rules.update'), $body)->assertRedirect();
        $this->actingAs($this->admin)->put(route('scm.settings.rules.update'), ['directors_list_gwa' => 1.4] + $body)->assertRedirect();

        $this->assertSame(1, ScmStandingRule::where('school_year_id', $this->sy->id)->where('key', 'directors_list_gwa')->count());
        $this->assertSame(1.4, (float) ScmStandingRule::where('school_year_id', $this->sy->id)->where('key', 'directors_list_gwa')->value('value'));
    }

    public function test_copy_forward_copies_previous_year_groups_once(): void
    {
        $prev = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-06-01', 'end_date' => '2026-03-31', 'is_current' => false, 'status' => 'active']);
        $group = ScmSubjectGroup::create(['school_year_id' => $prev->id, 'level_id' => 9, 'strand' => null, 'label' => 'G9']);
        $group->items()->create(['label' => 'MATH 3', 'patterns' => 'math 3', 'weight' => 1, 'in_smct' => true, 'sort' => 0]);

        $url = route('scm.settings.groups.copy-forward');
        $this->actingAs($this->admin)->post($url, ['school_year_id' => $this->sy->id])->assertRedirect();
        $this->actingAs($this->admin)->post($url, ['school_year_id' => $this->sy->id])->assertRedirect();   // idempotent

        $copied = ScmSubjectGroup::where('school_year_id', $this->sy->id)->where('level_id', 9)->get();
        $this->assertCount(1, $copied);
        $this->assertSame(['MATH 3'], $copied->first()->items->pluck('label')->all());
    }

    public function test_signatories_are_replaced_as_a_list(): void
    {
        ScmSignatory::create(['role_key' => 'old', 'display_name' => 'OLD', 'title' => 'Old', 'sort' => 0]);

        $this->actingAs($this->admin)->put(route('scm.settings.signatories.update'), ['signatories' => [
            ['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar'],
            ['role_key' => 'cid_chief', 'display_name' => 'MICHELLE B. FERNANDO, PhD', 'title' => 'CID Chief'],
        ]])->assertRedirect();

        $this->assertSame(['registrar', 'cid_chief'], ScmSignatory::orderBy('sort')->pluck('role_key')->all());
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmSettingsTest` — Expected: FAIL (route not defined).

- [ ] **Step 3: Routes and controller**

`routes/scm.php`:

```php
<?php

use App\Http\Controllers\SCM\SettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SCM Documents Module Routes
|--------------------------------------------------------------------------
| Permissions: scm.packet.view|view-all|edit|submit|check|lock|unlock, scm.character.edit,
| scm.config.manage, scm.guidance.context. Section scope is enforced in ScmAccess.
*/

Route::middleware(['auth'])->prefix('scm')->name('scm.')->group(function () {
    Route::middleware('permission:scm.config.manage')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::post('/groups', [SettingsController::class, 'storeGroup'])->name('groups.store');
        Route::post('/groups/copy-forward', [SettingsController::class, 'copyForward'])->name('groups.copy-forward');
        Route::put('/groups/{group}', [SettingsController::class, 'updateGroup'])->name('groups.update');
        Route::delete('/groups/{group}', [SettingsController::class, 'destroyGroup'])->name('groups.destroy');
        Route::put('/rules', [SettingsController::class, 'updateRules'])->name('rules.update');
        Route::put('/signatories', [SettingsController::class, 'updateSignatories'])->name('signatories.update');
    });
});
```

`app/Http/Controllers/SCM/SettingsController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmSignatory;
use App\Models\SCM\ScmStandingRule;
use App\Models\SCM\ScmSubjectGroup;
use App\Services\SCM\ScmRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $schoolYears = SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']);
        $sy = $request->filled('school_year_id')
            ? $schoolYears->firstWhere('id', $request->integer('school_year_id'))
            : ($schoolYears->firstWhere('is_current', true) ?? $schoolYears->first());
        abort_unless($sy, 404, 'No school year configured.');

        return Inertia::render('SCM/Settings', [
            'schoolYears' => $schoolYears,
            'schoolYear' => ['id' => $sy->id, 'name' => $sy->name],
            'groups' => ScmSubjectGroup::with('items')->where('school_year_id', $sy->id)
                ->orderBy('level_id')->orderBy('strand')->get(),
            'strands' => Section::whereNotNull('strand')->where('strand', '!=', '')->distinct()->orderBy('strand')->pluck('strand'),
            'rules' => ScmRules::forSchoolYear($sy->id)->all(),
            'signatories' => ScmSignatory::orderBy('sort')->get(['id', 'role_key', 'display_name', 'title']),
        ]);
    }

    public function storeGroup(Request $request)
    {
        $data = $this->validateGroup($request, true);
        DB::transaction(function () use ($data) {
            $group = ScmSubjectGroup::create([
                'school_year_id' => $data['school_year_id'], 'level_id' => $data['level_id'],
                'strand' => $data['strand'] ?? null, 'label' => $data['label'],
            ]);
            $this->syncItems($group, $data['items']);
        });

        return back()->with('success', 'Subject group saved.');
    }

    public function updateGroup(Request $request, ScmSubjectGroup $group)
    {
        $data = $this->validateGroup($request, false);
        DB::transaction(function () use ($group, $data) {
            $group->update(['level_id' => $data['level_id'], 'strand' => $data['strand'] ?? null, 'label' => $data['label']]);
            $this->syncItems($group, $data['items']);
        });

        return back()->with('success', 'Subject group updated.');
    }

    public function destroyGroup(ScmSubjectGroup $group)
    {
        $group->delete();                                  // items cascade

        return back()->with('success', 'Subject group removed.');
    }

    /** Copies the closest earlier school year's groups into the target year, skipping (level, strand) pairs that already exist. */
    public function copyForward(Request $request)
    {
        $data = $request->validate(['school_year_id' => ['required', 'integer', 'exists:school_years,id']]);
        $target = SchoolYear::findOrFail($data['school_year_id']);
        $source = SchoolYear::where('id', '!=', $target->id)->where('start_date', '<', $target->start_date)
            ->orderByDesc('start_date')->first();
        abort_unless($source, 422, 'There is no earlier school year to copy from.');

        DB::transaction(function () use ($source, $target) {
            foreach (ScmSubjectGroup::with('items')->where('school_year_id', $source->id)->get() as $old) {
                $exists = ScmSubjectGroup::where('school_year_id', $target->id)->where('level_id', $old->level_id)
                    ->where(fn ($q) => $old->strand === null ? $q->whereNull('strand') : $q->where('strand', $old->strand))->exists();
                if ($exists) {
                    continue;
                }
                $copy = ScmSubjectGroup::create([
                    'school_year_id' => $target->id, 'level_id' => $old->level_id, 'strand' => $old->strand, 'label' => $old->label,
                ]);
                $this->syncItems($copy, $old->items->map(fn ($i) => [
                    'label' => $i->label, 'patterns' => $i->patterns, 'weight' => $i->weight, 'in_smct' => $i->in_smct,
                ])->all());
            }
        });

        return back()->with('success', "Copied subject groups from {$source->name}.");
    }

    public function updateRules(Request $request)
    {
        $keys = array_keys(ScmRules::DEFAULTS);
        $data = $request->validate(['school_year_id' => ['required', 'integer', 'exists:school_years,id']]
            + array_fill_keys($keys, ['required', 'numeric', 'min:0', 'max:100']));

        foreach ($keys as $key) {
            ScmStandingRule::updateOrCreate(
                ['school_year_id' => $data['school_year_id'], 'key' => $key],
                ['value' => $data[$key]],
            );
        }

        return back()->with('success', 'Standing rules saved.');
    }

    public function updateSignatories(Request $request)
    {
        $data = $request->validate([
            'signatories' => ['present', 'array'],
            'signatories.*.role_key' => ['required', 'string', 'max:40', 'distinct'],
            'signatories.*.display_name' => ['required', 'string', 'max:255'],
            'signatories.*.title' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data) {
            ScmSignatory::query()->delete();
            foreach (array_values($data['signatories']) as $i => $row) {
                ScmSignatory::create($row + ['sort' => $i]);
            }
        });

        return back()->with('success', 'Signatories saved.');
    }

    private function validateGroup(Request $request, bool $creating): array
    {
        return $request->validate([
            'school_year_id' => $creating ? ['required', 'integer', 'exists:school_years,id'] : ['sometimes', 'integer'],
            'level_id' => ['required', 'integer', 'between:7,12'],
            'strand' => ['nullable', 'string', 'max:100'],
            'label' => ['required', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.label' => ['required', 'string', 'max:100'],
            'items.*.patterns' => ['required', 'string', 'max:255'],
            'items.*.weight' => ['required', 'numeric', 'gt:0', 'max:99'],
            'items.*.in_smct' => ['boolean'],
        ]);
    }

    private function syncItems(ScmSubjectGroup $group, array $items): void
    {
        $group->items()->delete();
        foreach (array_values($items) as $i => $item) {
            $group->items()->create([
                'label' => $item['label'], 'patterns' => $item['patterns'], 'weight' => $item['weight'],
                'in_smct' => (bool) ($item['in_smct'] ?? false), 'sort' => $i,
            ]);
        }
    }
}
```

Seeder `database/seeders/SCMSettingsSeeder.php` (idempotent, run manually after deploy like the permission seeder):

```php
<?php

namespace Database\Seeders;

use App\Models\SCM\ScmSignatory;
use App\Models\SCM\ScmStandingRule;
use App\Services\SCM\ScmRules;
use Illuminate\Database\Seeder;

class SCMSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (ScmRules::DEFAULTS as $key => $value) {
            ScmStandingRule::updateOrCreate(['school_year_id' => null, 'key' => $key], ['value' => $value]);
        }

        $roles = [
            ['homeroom_coordinator', 'DIVINE FAITH G. ALMOCERA', 'Homeroom Coordinator'],
            ['registrar', 'MARIFE D. MALLONGA', 'Registrar'],
            ['acid_aa', 'GRETCHEN MAE B. EMPUESTO, PhD', 'Assistant CID Chief for Academic Affairs'],
            ['acid_sa', 'JOHN RIDAN D. DECHUSA', 'Assistant CID Chief for Student Affairs'],
            ['ssd_chief', 'JASMINE S. GUMAPAC', 'SSD Chief'],
            ['cid_chief', 'MICHELLE B. FERNANDO, PhD', 'CID Chief'],
            ['campus_director', 'MELBA C. PATACSIL, PhD', 'Campus Director'],
            ['student_conduct_officer', 'LILY DALE M. SUBLA', 'Student Conduct Officer'],
            ['sco_chair', 'JESSEVIM R. GALEON', 'Student Conduct Committee Chairperson'],
        ];
        foreach ($roles as $i => [$key, $name, $title]) {
            ScmSignatory::firstOrCreate(['role_key' => $key], ['display_name' => $name, 'title' => $title, 'sort' => $i]);
        }
    }
}
```
(Names are the ones printed in the Grade 7–8 template; the admin edits them in Settings, which `firstOrCreate` never overwrites.)

- [ ] **Step 4: Build `resources/js/Pages/SCM/Settings.vue`**

```vue
<script setup>
import { ref, computed } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon, ArrowUpIcon, ArrowDownIcon, DocumentDuplicateIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  schoolYears: Array, schoolYear: Object, groups: Array, strands: Array, rules: Object, signatories: Array,
})

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'
const th = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'

const tab = ref('groups')
const level = ref(7)
const levels = [7, 8, 9, 10, 11, 12]

function changeYear(e) {
  router.get(route('scm.settings.index'), { school_year_id: e.target.value }, { preserveState: false })
}

// ── Subject groups ───────────────────────────────────────────────────────
const levelGroups = computed(() => props.groups.filter((g) => g.level_id === level.value))
const editing = ref(null)

function blankItem() {
  return { label: '', patterns: '', weight: 1, in_smct: false }
}
function newGroup() {
  editing.value = { id: null, level_id: level.value, strand: null, label: `Grade ${level.value}`, items: [blankItem()] }
}
function editGroup(g) {
  editing.value = {
    id: g.id, level_id: g.level_id, strand: g.strand, label: g.label,
    items: g.items.map((i) => ({ label: i.label, patterns: i.patterns, weight: Number(i.weight), in_smct: !!i.in_smct })),
  }
}
function move(i, d) {
  const items = editing.value.items
  const j = i + d
  if (j < 0 || j >= items.length) return
  ;[items[i], items[j]] = [items[j], items[i]]
}
function saveGroup() {
  const g = editing.value
  const payload = { level_id: g.level_id, strand: g.strand || null, label: g.label, items: g.items }
  const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) }
  if (g.id) router.put(route('scm.settings.groups.update', g.id), payload, opts)
  else router.post(route('scm.settings.groups.store'), { ...payload, school_year_id: props.schoolYear.id }, opts)
}
function removeGroup(g) {
  if (confirm(`Remove "${g.label}"? Existing frozen packets are not affected.`))
    router.delete(route('scm.settings.groups.destroy', g.id), { preserveScroll: true })
}
function copyForward() {
  router.post(route('scm.settings.groups.copy-forward'), { school_year_id: props.schoolYear.id }, { preserveScroll: true })
}

// ── Rules ────────────────────────────────────────────────────────────────
const ruleLabels = {
  directors_list_gwa: ["Director's List — GWA (truncated) at or better than", '1.50'],
  standard_gwa: ['Meeting the standard — GWA/SMCT at or better than', '2.25'],
  max_unexcused: ['Maximum unexcused points for Director\'s List / standard', '7'],
  low_grade_threshold: ['Low grade — subject grade worse than', '2.75'],
  probation_at: ['Probationary from unexcused points', '8'],
  termination_at: ['Termination from unexcused points', '13'],
}
const ruleForm = useForm({ school_year_id: props.schoolYear.id, ...props.rules })
function saveRules() {
  ruleForm.put(route('scm.settings.rules.update'), { preserveScroll: true })
}

// ── Signatories ──────────────────────────────────────────────────────────
const sigs = ref(props.signatories.map((s) => ({ role_key: s.role_key, display_name: s.display_name, title: s.title })))
const savingSigs = ref(false)
function saveSigs() {
  savingSigs.value = true
  router.put(route('scm.settings.signatories.update'), { signatories: sigs.value }, {
    preserveScroll: true, onFinish: () => (savingSigs.value = false),
  })
}
</script>

<template>
  <Head title="SCM Settings" />
  <AdminLayout title="SCM Settings">
    <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">SCM Documents — Settings</h1>
          <p class="text-sm text-slate-500">Subject groups, standing rules and signatories used to build the quarterly packets.</p>
        </div>
        <select :class="input + ' !w-44'" :value="schoolYear.id" @change="changeYear">
          <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">S.Y. {{ sy.name }}</option>
        </select>
      </div>

      <div class="flex gap-1 border-b border-slate-200">
        <button v-for="t in [['groups', 'Subject groups'], ['rules', 'Standing rules'], ['sigs', 'Signatories']]" :key="t[0]"
          class="-mb-px border-b-2 px-4 py-2 text-sm font-medium"
          :class="tab === t[0] ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
          @click="tab = t[0]">{{ t[1] }}</button>
      </div>

      <!-- Subject groups -->
      <section v-if="tab === 'groups'" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex gap-1">
            <button v-for="l in levels" :key="l" class="rounded-lg px-3 py-1.5 text-sm font-medium"
              :class="level === l ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50'"
              @click="level = l; editing = null">G{{ l }}</button>
          </div>
          <div class="flex gap-2">
            <button :class="ghost" @click="copyForward"><DocumentDuplicateIcon class="mr-1 inline h-4 w-4" />Copy from last school year</button>
            <button :class="primary" @click="newGroup"><PlusIcon class="mr-1 inline h-4 w-4" />Add group</button>
          </div>
        </div>

        <p v-if="!levelGroups.length && !editing" class="rounded-lg border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">
          No subject group for Grade {{ level }} yet. Packets for these sections cannot be generated until one exists.
        </p>

        <div v-for="g in levelGroups" :key="g.id" class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex items-center justify-between">
            <div>
              <div class="font-medium text-slate-900">{{ g.label }} <span v-if="g.strand" class="text-slate-500">· {{ g.strand }}</span></div>
              <div class="text-xs text-slate-500">{{ g.items.map((i) => i.label).join(' · ') }}</div>
            </div>
            <div class="flex gap-2">
              <button :class="ghost" @click="editGroup(g)">Edit</button>
              <button :class="ghost + ' text-red-600'" @click="removeGroup(g)">Remove</button>
            </div>
          </div>
        </div>

        <div v-if="editing" class="space-y-4 rounded-xl border border-indigo-200 bg-white p-4">
          <div class="grid gap-3 sm:grid-cols-3">
            <label class="text-sm"><span :class="th">Label</span><input v-model="editing.label" :class="input" /></label>
            <label class="text-sm"><span :class="th">Grade level</span>
              <select v-model.number="editing.level_id" :class="input"><option v-for="l in levels" :key="l" :value="l">Grade {{ l }}</option></select>
            </label>
            <label class="text-sm"><span :class="th">Strand (SHS, optional)</span>
              <input v-model="editing.strand" list="scm-strands" :class="input" placeholder="All strands" />
              <datalist id="scm-strands"><option v-for="s in strands" :key="s" :value="s" /></datalist>
            </label>
          </div>
          <table class="w-full text-sm">
            <thead><tr class="text-left"><th :class="th">Column label</th><th :class="th">Matches subject name containing</th><th :class="th + ' w-24'">Units</th><th :class="th + ' w-16 text-center'">SMCT</th><th class="w-28"></th></tr></thead>
            <tbody>
              <tr v-for="(it, i) in editing.items" :key="i" class="align-top">
                <td class="pr-2 pb-2"><input v-model="it.label" :class="input" placeholder="MATH 5" /></td>
                <td class="pr-2 pb-2"><input v-model="it.patterns" :class="input" placeholder="math 5  (use | for alternatives: biology|chemistry|physics)" /></td>
                <td class="pr-2 pb-2"><input v-model.number="it.weight" type="number" step="0.1" min="0.1" :class="input" /></td>
                <td class="pb-2 text-center"><input v-model="it.in_smct" type="checkbox" class="mt-2.5 h-4 w-4 rounded border-slate-300 text-indigo-600" /></td>
                <td class="pb-2 text-right">
                  <button class="p-1.5 text-slate-400 hover:text-slate-700" @click="move(i, -1)"><ArrowUpIcon class="h-4 w-4" /></button>
                  <button class="p-1.5 text-slate-400 hover:text-slate-700" @click="move(i, 1)"><ArrowDownIcon class="h-4 w-4" /></button>
                  <button class="p-1.5 text-slate-400 hover:text-red-600" @click="editing.items.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
                </td>
              </tr>
            </tbody>
          </table>
          <div class="flex items-center justify-between">
            <button :class="ghost" @click="editing.items.push(blankItem())"><PlusIcon class="mr-1 inline h-4 w-4" />Add subject</button>
            <div class="flex gap-2"><button :class="ghost" @click="editing = null">Cancel</button><button :class="primary" @click="saveGroup">Save group</button></div>
          </div>
          <p class="text-xs text-slate-500">Weights are the subject units. Subjects marked SMCT count toward the SMCT average; all non-compliance subjects count toward GWA.</p>
        </div>
      </section>

      <!-- Rules -->
      <section v-if="tab === 'rules'" class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="grid gap-4 sm:grid-cols-2">
          <label v-for="(meta, key) in ruleLabels" :key="key" class="text-sm">
            <span class="block text-slate-700">{{ meta[0] }}</span>
            <input v-model.number="ruleForm[key]" type="number" step="0.01" :class="input + ' mt-1'" :placeholder="meta[1]" />
            <span v-if="ruleForm.errors[key]" class="text-xs text-red-600">{{ ruleForm.errors[key] }}</span>
          </label>
        </div>
        <div class="mt-5 flex justify-end"><button :class="primary" :disabled="ruleForm.processing" @click="saveRules">Save rules for S.Y. {{ schoolYear.name }}</button></div>
      </section>

      <!-- Signatories -->
      <section v-if="tab === 'sigs'" class="space-y-3 rounded-xl border border-slate-200 bg-white p-5">
        <div v-for="(s, i) in sigs" :key="i" class="grid gap-2 sm:grid-cols-[10rem_1fr_1fr_auto]">
          <input v-model="s.role_key" :class="input" placeholder="role_key" />
          <input v-model="s.display_name" :class="input" placeholder="FULL NAME, PhD" />
          <input v-model="s.title" :class="input" placeholder="Title" />
          <button class="p-2 text-slate-400 hover:text-red-600" @click="sigs.splice(i, 1)"><TrashIcon class="h-4 w-4" /></button>
        </div>
        <div class="flex items-center justify-between pt-2">
          <button :class="ghost" @click="sigs.push({ role_key: '', display_name: '', title: '' })"><PlusIcon class="mr-1 inline h-4 w-4" />Add signatory</button>
          <button :class="primary" :disabled="savingSigs" @click="saveSigs">Save signatories</button>
        </div>
        <p class="text-xs text-slate-500">Names are copied into each packet when it is submitted, so later edits never change a frozen packet.</p>
      </section>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 5: Run the tests**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmSettingsTest` — Expected: PASS (8 tests).
Then `npm run build` (see the `build` skill) — Expected: no errors. Dev login is Google-only: never forge a session; if you cannot sign in, say so and rely on the tests plus a successful build.

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Http/Controllers/SCM/SettingsController.php routes/scm.php routes/web.php resources/js/Pages/SCM/Settings.vue database/seeders/SCMSettingsSeeder.php tests/Feature/SCM/ScmSettingsTest.php
git commit -m "feat(scm): settings for subject groups, standing rules and signatories"
```

---

### Task 12: Command Center and Packet workspace

**Files:**
- Create: `app/Http/Controllers/SCM/CommandCenterController.php`, `app/Http/Controllers/SCM/PacketController.php`
- Modify: `routes/scm.php`, `resources/js/Layouts/navigation.js` (one entry, see Step 4)
- Create: `resources/js/Pages/SCM/CommandCenter.vue`, `resources/js/Pages/SCM/Packet/Show.vue`, `resources/js/Pages/SCM/components/StatusStepper.vue`, `DocTable.vue`, `AttendanceChart.vue`
- Test: `tests/Feature/SCM/ScmPacketControllerTest.php`

**Interfaces:**
- Consumes: `ScmAccess`, `ScmPacketService::generate/viewModel/submit/check/lock`, `ScmDataCollector::collect`, `ScmDocuments::ORDER/TITLES`, `ScmDocumentTables::forViewModel`.
- Produces routes (under `auth`):
  - `GET /scm` → `scm.index` (perm `scm.packet.view|scm.packet.view-all`): props `schoolYears`, `schoolYear {id,name}`, `quarter`, `sections: list<{id,name,level,packet: ?{id,status}, can_generate: bool}>`.
  - `POST /scm/packets` → `scm.packets.store` (body `section_id, school_year_id, quarter`): creates the draft (idempotent). Validation error key `packet` when the section is not ready (no subject group / quarter dates).
  - `GET /scm/packets/{packet}` → `scm.packets.show`: props `packet {id,status,section_id,quarter,school_year_id,snapshot_at,submitted_at,checked_at,locked_at}`, `viewModel`, `abilities {edit,submit,check,lock,unlock,return,settings}`, `docOrder: list<string>`, `docTitles: array<string,string>`, `tables: array<docKey,list<table>>` (server-built by `ScmDocumentTables`, so the screen, PDF and Excel can never disagree), `blocked: ?string` (the DomainException message when a draft cannot be built).
  - `POST /scm/packets/{packet}/submit|check|lock` → `scm.packets.submit|check|lock` (unlock/return come in Task 17).
- Authorization rules: `show` needs `ScmAccess::canViewSection`; `store` needs `canEditSection` OR `scm.packet.check` OR super admin; `submit` needs `canEditSection` + `scm.packet.submit`; `check` needs `scm.packet.check`; `lock` needs `scm.packet.lock`. `viewModel.context[*].guidance` is emptied unless the viewer has `scm.guidance.context`.

- [ ] **Step 1: Write the failing feature tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmPacketControllerTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.guidance.context']);
        $this->assignAdviser($this->adviser, $this->section);
    }

    public function test_adviser_sees_only_own_section_on_the_command_center(): void
    {
        $other = $this->makeScmSection(7);

        $this->actingAs($this->adviser)->get(route('scm.index', ['school_year_id' => $this->sy->id, 'quarter' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/CommandCenter')
                ->has('sections', 1)->where('sections.0.id', $this->section->id)->where('sections.0.can_generate', true));
        $this->assertNotSame($other->id, $this->section->id);
    }

    public function test_store_creates_a_draft_for_own_section_only(): void
    {
        $other = $this->makeScmSection(7);

        $this->actingAs($this->adviser)->post(route('scm.packets.store'), [
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('scm_packets', ['section_id' => $this->section->id, 'status' => 'draft']);

        $this->actingAs($this->adviser)->post(route('scm.packets.store'), [
            'section_id' => $other->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertForbidden();
    }

    public function test_store_reports_a_missing_subject_group_without_creating_a_packet(): void
    {
        $g8 = $this->makeScmSection(8);
        $adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($adviser, $g8);

        $this->actingAs($adviser)->post(route('scm.packets.store'), [
            'section_id' => $g8->id, 'school_year_id' => $this->sy->id, 'quarter' => 1,
        ])->assertSessionHasErrors('packet');
        $this->assertDatabaseCount('scm_packets', 0);
    }

    public function test_show_forbidden_for_another_section_and_open_for_the_owner(): void
    {
        $other = $this->makeScmSection(7);
        $theirs = $this->makeScmPacket(1, $other);
        $mine = $this->makeScmPacket(1);

        $this->actingAs($this->adviser)->get(route('scm.packets.show', $theirs))->assertForbidden();
        $this->actingAs($this->adviser)->get(route('scm.packets.show', $mine))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('SCM/Packet/Show')
                ->where('abilities.edit', true)->where('abilities.submit', true)->where('abilities.check', false)
                ->has('viewModel.documents.class_profile')->has('tables.class_profile'));
    }

    public function test_view_all_reviewer_is_read_only_and_sees_no_guidance_without_permission(): void
    {
        $reviewer = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $packet = $this->makeScmPacket();

        $this->actingAs($reviewer)->get(route('scm.packets.show', $packet))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('abilities.edit', false)->where('abilities.submit', false));
    }

    public function test_workflow_endpoints_enforce_permissions_and_order(): void
    {
        $packet = $this->makeScmPacket();

        $this->actingAs($this->adviser)->post(route('scm.packets.check', $packet))->assertForbidden();   // no scm.packet.check
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet), ['acknowledge_incomplete' => true])->assertRedirect();
        $this->assertSame('submitted', $packet->fresh()->status);

        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet->fresh()))->assertForbidden();   // no longer a draft

        $coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        $this->actingAs($coordinator)->post(route('scm.packets.lock', $packet->fresh()))->assertStatus(422);   // must be checked first
        $this->actingAs($coordinator)->post(route('scm.packets.check', $packet->fresh()))->assertRedirect();
        $this->actingAs($coordinator)->post(route('scm.packets.lock', $packet->fresh()))->assertRedirect();
        $this->assertSame('locked', $packet->fresh()->status);
    }

    public function test_frozen_packet_is_served_from_its_snapshot(): void
    {
        $packet = $this->makeScmPacket();
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $packet), ['acknowledge_incomplete' => true])->assertRedirect();
        \DB::table('class_record_scores')->update(['score' => 5]);

        $this->actingAs($this->adviser)->get(route('scm.packets.show', $packet->fresh()))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('viewModel.documents.class_profile.total', 1));
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPacketControllerTest` — Expected: FAIL (route not defined).

- [ ] **Step 3: Routes and controllers**

Append to `routes/scm.php` inside the `scm.` group (before its closing `});`):

```php
    Route::middleware('permission:scm.packet.view|scm.packet.view-all')->group(function () {
        Route::get('/', [\App\Http\Controllers\SCM\CommandCenterController::class, 'index'])->name('index');
        Route::post('/packets', [\App\Http\Controllers\SCM\PacketController::class, 'store'])->name('packets.store');
        Route::get('/packets/{packet}', [\App\Http\Controllers\SCM\PacketController::class, 'show'])->name('packets.show');
        Route::post('/packets/{packet}/submit', [\App\Http\Controllers\SCM\PacketController::class, 'submit'])->name('packets.submit');
        Route::post('/packets/{packet}/check', [\App\Http\Controllers\SCM\PacketController::class, 'check'])->name('packets.check');
        Route::post('/packets/{packet}/lock', [\App\Http\Controllers\SCM\PacketController::class, 'lock'])->name('packets.lock');
    });
```
(Prefer importing the two controllers with `use` at the top of the file, as the Settings controller is.) Reviewers who hold only `scm.packet.check`/`lock` also hold `view-all`, so a single view gate is enough; each action still checks its own permission inside the controller.

`app/Http/Controllers/SCM/CommandCenterController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CommandCenterController extends Controller
{
    public function index(Request $request, ScmAccess $access)
    {
        $user = $request->user();
        $schoolYears = SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']);
        $sy = $request->filled('school_year_id')
            ? $schoolYears->firstWhere('id', $request->integer('school_year_id'))
            : ($schoolYears->firstWhere('is_current', true) ?? $schoolYears->first());
        abort_unless($sy, 404, 'No school year configured.');
        $quarter = min(4, max(1, $request->integer('quarter', 1)));

        $visible = $access->visibleSectionIds($user);
        $sections = Section::where('school_year_id', $sy->id)->where('is_active', true)
            ->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))
            ->orderBy('levelid')->orderBy('sectionname')->get();
        $packets = ScmPacket::where('school_year_id', $sy->id)->where('quarter', $quarter)
            ->whereIn('section_id', $sections->pluck('id'))->get()->keyBy('section_id');

        $canCreateAny = $user->isSuperAdmin() || $user->hasPermission('scm.packet.check');

        return Inertia::render('SCM/CommandCenter', [
            'schoolYears' => $schoolYears,
            'schoolYear' => ['id' => $sy->id, 'name' => $sy->name],
            'quarter' => $quarter,
            'canManage' => $user->isSuperAdmin() || $user->hasPermission('scm.config.manage'),
            'sections' => $sections->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->sectionname, 'level' => (int) $s->levelid,
                'packet' => ($p = $packets->get($s->id)) ? ['id' => $p->id, 'status' => $p->status] : null,
                'can_generate' => $canCreateAny || $access->canEditSection($user, $s->id),
            ])->values(),
        ]);
    }
}
```

`app/Http/Controllers/SCM/PacketController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmDocumentTables;
use App\Services\SCM\ScmPacketService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PacketController extends Controller
{
    public function __construct(
        private ScmAccess $access,
        private ScmPacketService $packets,
    ) {
    }

    public function store(Request $request, ScmDataCollector $collector)
    {
        $data = $request->validate([
            'section_id' => ['required', 'integer', 'exists:sections,id'],
            'school_year_id' => ['required', 'integer', 'exists:school_years,id'],
            'quarter' => ['required', 'integer', 'between:1,4'],
        ]);
        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->hasPermission('scm.packet.check') || $this->access->canEditSection($user, $data['section_id']),
            403,
        );

        try {
            $collector->collect(new ScmPacket($data));          // dry run: surfaces a missing subject group / quarter dates before saving
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['packet' => $e->getMessage()]);
        }

        $packet = $this->packets->generate($data['section_id'], $data['school_year_id'], $data['quarter']);

        return redirect()->route('scm.packets.show', $packet);
    }

    public function show(Request $request, ScmPacket $packet)
    {
        $user = $request->user();
        abort_unless($this->access->canViewSection($user, $packet->section_id), 403);

        $blocked = null;
        $viewModel = null;
        try {
            $viewModel = $this->packets->viewModel($packet);
        } catch (DomainException $e) {
            $blocked = $e->getMessage();
        }

        if ($viewModel && ! $this->can($user, 'scm.guidance.context')) {
            $viewModel['context'] = array_map(fn ($c) => ['guidance' => []] + $c, $viewModel['context']);
        }

        return Inertia::render('SCM/Packet/Show', [
            'packet' => $packet->only(['id', 'status', 'section_id', 'quarter', 'school_year_id', 'snapshot_at', 'submitted_at', 'checked_at', 'locked_at']),
            'viewModel' => $viewModel,
            'blocked' => $blocked,
            'abilities' => $this->abilities($user, $packet),
            'docOrder' => $viewModel ? array_values(array_filter(ScmDocuments::ORDER, fn ($k) => isset($viewModel['documents'][$k]))) : [],
            'docTitles' => ScmDocuments::TITLES,
            'tables' => $viewModel ? ScmDocumentTables::forViewModel($viewModel) : [],
        ]);
    }

    public function submit(Request $request, ScmPacket $packet)
    {
        abort_unless($this->abilities($request->user(), $packet)['submit'], 403);
        $this->packets->submit($packet, $request->user()->id);

        return back()->with('success', 'Packet submitted. Its numbers are now frozen.');
    }

    public function check(Request $request, ScmPacket $packet)
    {
        abort_unless($this->can($request->user(), 'scm.packet.check') && $this->access->canViewSection($request->user(), $packet->section_id), 403);
        $this->packets->check($packet, $request->user()->id);

        return back()->with('success', 'Packet checked.');
    }

    public function lock(Request $request, ScmPacket $packet)
    {
        abort_unless($this->can($request->user(), 'scm.packet.lock') && $this->access->canViewSection($request->user(), $packet->section_id), 403);
        $this->packets->lock($packet, $request->user()->id);

        return back()->with('success', 'Packet locked.');
    }

    private function can(User $user, string $permission): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission($permission);
    }

    /** @return array{edit:bool,submit:bool,check:bool,lock:bool,unlock:bool,return:bool,settings:bool} */
    private function abilities(User $user, ScmPacket $packet): array
    {
        $draft = $packet->status === 'draft';
        $own = $this->access->canEditSection($user, $packet->section_id);

        return [
            'edit' => $draft && $own,
            'submit' => $draft && $own && $this->can($user, 'scm.packet.submit'),
            'check' => $packet->status === 'submitted' && $this->can($user, 'scm.packet.check'),
            'lock' => $packet->status === 'checked' && $this->can($user, 'scm.packet.lock'),
            'unlock' => $packet->status === 'locked' && $this->can($user, 'scm.packet.unlock'),
            'return' => in_array($packet->status, ['submitted', 'checked'], true) && $this->can($user, 'scm.packet.check'),
            'settings' => $this->can($user, 'scm.config.manage'),
        ];
    }
}
```

- [ ] **Step 4: Front end**

`resources/js/Layouts/navigation.js`: next to the homeroom-attendance entries (~line 1561) add an entry in the same object shape:

```js
{
  name: "SCM Documents",
  routeName: "scm.index",
  href: route("scm.index"),
  icon: DocumentChartBarIcon,          // add DocumentChartBarIcon to the file's existing @heroicons/vue/24/outline import
  permissions: ["scm.packet.view", "scm.packet.view-all"],
},
```
(Mirror the exact keys of the neighbouring entry — the sidebar auto-sorts, so only the shape matters. If `Settings` is a separate nav concept, add `scm.settings.index` with `permissions: ["scm.config.manage"]` the same way.)

`resources/js/Pages/SCM/components/StatusStepper.vue`:

```vue
<script setup>
const props = defineProps({ status: String })
const steps = [
  { key: 'draft', label: 'Draft' },
  { key: 'submitted', label: 'Submitted' },
  { key: 'checked', label: 'Checked' },
  { key: 'locked', label: 'Locked' },
]
const index = () => steps.findIndex((s) => s.key === props.status)
</script>

<template>
  <ol class="flex items-center gap-2 text-xs font-medium">
    <li v-for="(s, i) in steps" :key="s.key" class="flex items-center gap-2">
      <span class="flex h-6 w-6 items-center justify-center rounded-full border text-[11px]"
        :class="i < index() ? 'border-emerald-500 bg-emerald-500 text-white' : i === index() ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300 text-slate-400'">
        {{ i < index() ? '✓' : i + 1 }}
      </span>
      <span :class="i === index() ? 'text-slate-900' : 'text-slate-500'">{{ s.label }}</span>
      <span v-if="i < steps.length - 1" class="h-px w-6 bg-slate-300" />
    </li>
  </ol>
</template>
```

`resources/js/Pages/SCM/components/DocTable.vue` (renders the server-built table specs from `ScmDocumentTables`; `fmt` mirrors `ScmDocumentTables::format()`):

```vue
<script setup>
defineProps({ tables: { type: Array, required: true } })

const th = 'px-3 py-2 text-xs font-semibold text-slate-500 uppercase tracking-wide'
const align = (c) => (c.align === 'right' ? 'text-right' : c.align === 'center' ? 'text-center' : 'text-left')

function fmt(type, v) {
  if (v === null || v === undefined || v === '') return ''
  if (typeof v === 'boolean') return v ? '✓' : ''
  if (typeof v === 'string') return v
  switch (type) {
    case 'g3': return v.toFixed(3)
    case 'g2':
    case 'pts': return v.toFixed(2)
    case 'pct': return `${(v * 100).toFixed(1)}%`
    default: return String(v)
  }
}
</script>

<template>
  <div class="space-y-6">
    <div v-for="(t, ti) in tables" :key="ti" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div v-if="t.title" class="border-b border-slate-200 bg-slate-50 px-4 py-2 text-sm font-semibold text-slate-700">{{ t.title }}</div>
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm" :class="t.dense ? 'text-xs' : ''">
          <thead class="border-b border-slate-200"><tr>
            <th v-for="c in t.columns" :key="c.key" :class="[th, align(c), t.dense ? '!px-1 !py-1' : '']">{{ c.label }}</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="(r, ri) in t.rows" :key="ri" :class="r._heading ? 'bg-slate-50' : ''">
              <td v-if="r._heading" :colspan="t.columns.length" class="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide text-slate-600">{{ r._heading }}</td>
              <template v-else>
                <td v-for="c in t.columns" :key="c.key" :class="['text-slate-800', align(c), t.dense ? 'px-1 py-1' : 'px-3 py-2']">{{ fmt(c.type, r[c.key]) }}</td>
              </template>
            </tr>
            <tr v-if="!t.rows.length"><td :colspan="t.columns.length" class="px-3 py-6 text-center text-slate-400">None</td></tr>
          </tbody>
        </table>
      </div>
      <ul v-if="t.notes?.length" class="space-y-0.5 border-t border-slate-100 px-4 py-2 text-xs text-slate-500">
        <li v-for="(n, ni) in t.notes" :key="ni">{{ n }}</li>
      </ul>
    </div>
  </div>
</template>
```

`resources/js/Pages/SCM/components/AttendanceChart.vue` (check `resources/js/Pages/Registrar/Analytics/Index.vue` lines ~10–40 for the exact `chart.js` registration it uses and copy that registration style):

```vue
<script setup>
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale } from 'chart.js'

ChartJS.register(Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale)

const props = defineProps({ months: Array, series: Object })
const colors = { 'Perfect Attendance': '#4f46e5', Tardies: '#f59e0b', 'Cutting Class': '#ef4444', Absences: '#64748b' }

const data = computed(() => ({
  labels: props.months,
  datasets: Object.entries(props.series).map(([label, values]) => ({
    label, data: values, backgroundColor: colors[label] || '#94a3b8', borderRadius: 4,
  })),
}))
const options = { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
</script>

<template>
  <div class="h-72 rounded-xl border border-slate-200 bg-white p-4"><Bar :data="data" :options="options" /></div>
</template>
```

`resources/js/Pages/SCM/Packet/Show.vue`:

```vue
<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import StatusStepper from './../components/StatusStepper.vue'
import DocTable from './../components/DocTable.vue'
import AttendanceChart from './../components/AttendanceChart.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  packet: Object, viewModel: Object, blocked: String, abilities: Object, docOrder: Array, docTitles: Object, tables: Object,
})

const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'

const tab = ref(props.docOrder[0] || null)
const meta = computed(() => props.viewModel?.meta)
const doc = computed(() => (tab.value ? props.viewModel.documents[tab.value] : null))
const tabTables = computed(() => (tab.value ? props.tables?.[tab.value] ?? [] : []))
const frozen = computed(() => props.packet.status !== 'draft')
const busy = ref(false)

function act(name) {
  busy.value = true
  router.post(route(`scm.packets.${name}`, props.packet.id), {}, { preserveScroll: true, onFinish: () => (busy.value = false) })
}
const when = (d) => (d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
</script>

<template>
  <Head :title="`SCM — ${meta?.section ?? 'Packet'}`" />
  <AdminLayout title="SCM Documents">
    <div class="mx-auto max-w-7xl space-y-5 p-4 sm:p-6">
      <Link :href="route('scm.index', { school_year_id: packet.school_year_id, quarter: packet.quarter })" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-800">
        <ArrowLeftIcon class="h-4 w-4" /> Command Center
      </Link>

      <div v-if="blocked" class="rounded-xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-900">
        <div class="font-medium">This packet cannot be built yet</div>
        <p class="mt-1">{{ blocked }}</p>
        <Link v-if="abilities.settings" :href="route('scm.settings.index')" class="mt-2 inline-block text-indigo-700 underline">Open SCM Settings</Link>
      </div>

      <template v-else>
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h1 class="text-xl font-semibold text-slate-900">Grade {{ meta.level }} – {{ meta.section }}</h1>
            <p class="text-sm text-slate-500">{{ meta.quarter_label }} · S.Y. {{ meta.school_year }} · Adviser: {{ meta.adviser || '—' }}</p>
          </div>
          <StatusStepper :status="packet.status" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-sm" :class="frozen ? 'text-slate-600' : 'text-emerald-700'">
            <template v-if="frozen">Frozen snapshot · submitted {{ when(packet.submitted_at) }}</template>
            <template v-else>Live data — numbers refresh each time you open this page. Submitting freezes them.</template>
          </p>
          <div class="flex flex-wrap gap-2">
            <button v-if="abilities.submit" :class="primary" :disabled="busy" @click="act('submit')">Submit packet</button>
            <button v-if="abilities.check" :class="primary" :disabled="busy" @click="act('check')">Mark as checked</button>
            <button v-if="abilities.lock" :class="primary" :disabled="busy" @click="act('lock')">Lock packet</button>
          </div>
        </div>

        <nav class="flex gap-1 overflow-x-auto border-b border-slate-200">
          <button v-for="k in docOrder" :key="k" class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium"
            :class="tab === k ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
            @click="tab = k">{{ docTitles[k] }}</button>
        </nav>

        <AttendanceChart v-if="tab === 'attendance_graph'" :months="doc.months" :series="doc.series" />
        <DocTable v-if="tab !== 'attendance_graph'" :tables="tabTables" />

        <!-- editors: Task 13 (narratives) and Task 14 (character ratings) replace this line -->
      </template>
    </div>
  </AdminLayout>
</template>
```

`resources/js/Pages/SCM/CommandCenter.vue`:

```vue
<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { Cog6ToothIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ schoolYears: Array, schoolYear: Object, quarter: Number, sections: Array, canManage: Boolean })

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const chip = {
  null: ['Not started', 'bg-slate-100 text-slate-600'],
  draft: ['Draft', 'bg-amber-100 text-amber-800'],
  submitted: ['Submitted', 'bg-sky-100 text-sky-800'],
  checked: ['Checked', 'bg-indigo-100 text-indigo-800'],
  locked: ['Locked', 'bg-emerald-100 text-emerald-800'],
}
const groups = computed(() => {
  const by = {}
  props.sections.forEach((s) => (by[s.level] ??= []).push(s))
  return Object.entries(by).sort((a, b) => a[0] - b[0])
})
const progress = computed(() => {
  const total = props.sections.length
  const done = props.sections.filter((s) => ['submitted', 'checked', 'locked'].includes(s.packet?.status)).length
  return { total, done }
})

function go(params) {
  router.get(route('scm.index'), { school_year_id: props.schoolYear.id, quarter: props.quarter, ...params }, { preserveState: true })
}
function generate(s) {
  router.post(route('scm.packets.store'), { section_id: s.id, school_year_id: props.schoolYear.id, quarter: props.quarter })
}
</script>

<template>
  <Head title="SCM Documents" />
  <AdminLayout title="SCM Documents">
    <div class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">SCM Documents</h1>
          <p class="text-sm text-slate-500">Scholarship Committee Meeting packets · {{ progress.done }} of {{ progress.total }} sections submitted</p>
        </div>
        <div class="flex items-center gap-2">
          <select :class="input" :value="schoolYear.id" @change="go({ school_year_id: $event.target.value })">
            <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">S.Y. {{ sy.name }}</option>
          </select>
          <select :class="input" :value="quarter" @change="go({ quarter: $event.target.value })">
            <option v-for="q in 4" :key="q" :value="q">Quarter {{ q }}</option>
          </select>
          <Link v-if="canManage" :href="route('scm.settings.index')" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-500 hover:text-slate-800" title="Settings">
            <Cog6ToothIcon class="h-5 w-5" />
          </Link>
        </div>
      </div>

      <p v-if="$page.props.errors?.packet" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $page.props.errors.packet }}</p>

      <p v-if="!sections.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">
        No sections are available to you for this school year.
      </p>

      <section v-for="[level, list] in groups" :key="level" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <header class="border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Grade {{ level }}</header>
        <ul class="divide-y divide-slate-100">
          <li v-for="s in list" :key="s.id" class="flex items-center justify-between gap-3 px-4 py-3">
            <span class="font-medium text-slate-900">{{ s.name }}</span>
            <span class="flex items-center gap-3">
              <span class="rounded-full px-2.5 py-0.5 text-xs font-medium" :class="chip[s.packet?.status ?? null][1]">{{ chip[s.packet?.status ?? null][0] }}</span>
              <Link v-if="s.packet" :href="route('scm.packets.show', s.packet.id)" class="text-sm font-medium text-indigo-700 hover:underline">Open</Link>
              <button v-else-if="s.can_generate" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700" @click="generate(s)">Generate</button>
            </span>
          </li>
        </ul>
      </section>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 5: Run the tests and build**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPacketControllerTest` — Expected: PASS (7 tests). Then `npm run build` — Expected: no errors.

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Http/Controllers/SCM/CommandCenterController.php app/Http/Controllers/SCM/PacketController.php routes/scm.php resources/js/Layouts/navigation.js resources/js/Pages/SCM tests/Feature/SCM/ScmPacketControllerTest.php
git commit -m "feat(scm): command center and packet workspace"
```

---

### Task 13: Narrative authoring (backend + inline editors)

**Files:**
- Create: `app/Http/Controllers/SCM/NarrativeController.php`, `resources/js/Pages/SCM/components/NarrativeEditor.vue`, `resources/js/Pages/SCM/components/NarrativeSection.vue`
- Modify: `app/Models/SCM/ScmNarrative.php` (add `FIELDS`), `routes/scm.php`, `resources/js/Pages/SCM/Packet/Show.vue`
- Test: `tests/Feature/SCM/ScmNarrativeTest.php`

**Interfaces:**
- Produces `ScmNarrative::FIELDS` (whitelist per kind):

```php
public const FIELDS = [
    'low_grade' => ['observable_academic', 'observable_behavioral', 'observable_attendance', 'reasons',
        'actions_student', 'actions_teacher', 'actions_adviser', 'actions_life_coach', 'actions_dorm_manager'],
    'anecdotal' => ['narrative', 'status'],
    'smct_gwa' => ['problem', 'actions_adviser', 'actions_teacher'],
];
```
- Route `PUT /scm/packets/{packet}/narratives` → `scm.packets.narratives.upsert` (middleware `permission:scm.packet.edit`). JSON body `{student_id:int, kind:'low_grade'|'anecdotal'|'smct_gwa', subject_key:''|string (the subject-group item label for low_grade), fields:{<whitelisted key>: string ≤ 4000}}`; the `fields` object REPLACES the stored fields for that (student, kind, subject_key). Success: `{ok:true, saved_at:ISO8601}`. Errors: 403 (not the section's adviser), 422 (packet frozen / unknown field / student not on the section roster).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmNarrativeTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->makeScmClassRecord('Math 1', [$this->sid => 45]);                       // a low grade
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function url(): string
    {
        return route('scm.packets.narratives.upsert', $this->packet);
    }

    private function payload(array $fields = ['reasons' => 'Overslept']): array
    {
        return ['student_id' => $this->sid, 'kind' => 'low_grade', 'subject_key' => 'MATH 1', 'fields' => $fields];
    }

    public function test_adviser_creates_then_updates_the_same_row(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload())->assertOk()->assertJson(['ok' => true]);
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => 'Transport problem', 'actions_adviser' => 'Parent conference']))->assertOk();

        $this->assertSame(1, ScmNarrative::count());
        $this->assertSame('Transport problem', ScmNarrative::first()->fields['reasons']);
        $this->assertSame($this->adviser->id, ScmNarrative::first()->updated_by);
    }

    public function test_the_saved_narrative_appears_in_the_view_model(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => 'Overslept']))->assertOk();

        $vm = app(ScmPacketService::class)->viewModel($this->packet->fresh());

        $this->assertSame('Overslept', $vm['documents']['low_grade_report']['entries'][0]['reasons']);
        $this->assertFalse($vm['documents']['low_grade_report']['entries'][0]['needs_narrative']);
    }

    public function test_another_adviser_cannot_write(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->putJson($this->url(), $this->payload())->assertForbidden();
        $this->assertSame(0, ScmNarrative::count());
    }

    public function test_user_without_the_edit_permission_cannot_write(): void
    {
        $viewer = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($viewer, $this->section);

        $this->actingAs($viewer)->putJson($this->url(), $this->payload())->assertForbidden();
    }

    public function test_frozen_packet_is_read_only(): void
    {
        $this->packet->update(['status' => 'submitted']);

        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload())->assertStatus(422);
    }

    public function test_unknown_field_and_unknown_kind_are_rejected(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['not_a_field' => 'x']))->assertStatus(422);
        $this->actingAs($this->adviser)->putJson($this->url(), ['kind' => 'secret'] + $this->payload())->assertStatus(422);
        $this->assertSame(0, ScmNarrative::count());
    }

    public function test_field_longer_than_4000_characters_is_rejected(): void
    {
        $this->actingAs($this->adviser)->putJson($this->url(), $this->payload(['reasons' => str_repeat('x', 4001)]))->assertStatus(422);
    }

    public function test_student_not_on_the_roster_is_rejected(): void
    {
        $stranger = $this->makeScmStudent('OTHER', 'Ola', 'M');                         // not enrolled in this section

        $this->actingAs($this->adviser)->putJson($this->url(), ['student_id' => $stranger] + $this->payload())->assertStatus(422);
        $this->assertSame(0, ScmNarrative::count());
    }
}
```

- [ ] **Step 2: Run to verify they fail**

Run: `OTEL_SDK_DISABLED=true php artisan test --filter=ScmNarrativeTest` — Expected: FAIL (route not defined).

- [ ] **Step 3: Implement**

Add `FIELDS` (above) to `app/Models/SCM/ScmNarrative.php`. Add to `routes/scm.php` inside the `scm.` group:

```php
    Route::put('/packets/{packet}/narratives', [NarrativeController::class, 'upsert'])
        ->middleware('permission:scm.packet.edit')->name('packets.narratives.upsert');
```
(plus `use App\Http\Controllers\SCM\NarrativeController;` at the top).

`app/Http/Controllers/SCM/NarrativeController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NarrativeController extends Controller
{
    public function __construct(private ScmAccess $access, private RosterService $roster)
    {
    }

    public function upsert(Request $request, ScmPacket $packet)
    {
        $user = $request->user();
        abort_unless($this->access->canEditSection($user, $packet->section_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be edited.');

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(array_keys(ScmNarrative::FIELDS))],
            'subject_key' => ['nullable', 'string', 'max:80'],
            'fields' => ['required', 'array'],
            'fields.*' => ['nullable', 'string', 'max:4000'],
        ]);

        $unknown = array_diff(array_keys($data['fields']), ScmNarrative::FIELDS[$data['kind']]);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['fields' => 'Unknown field(s): '.implode(', ', $unknown)]);
        }

        $onRoster = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)
            ->contains(fn ($s) => (int) $s->id === (int) $data['student_id']);
        abort_unless($onRoster, 422, "That student is not on this section's roster.");

        $narrative = ScmNarrative::updateOrCreate(
            ['packet_id' => $packet->id, 'student_id' => $data['student_id'], 'kind' => $data['kind'], 'subject_key' => $data['subject_key'] ?? ''],
            ['fields' => array_map(fn ($v) => (string) ($v ?? ''), $data['fields']), 'updated_by' => $user->id],
        );

        return response()->json(['ok' => true, 'saved_at' => $narrative->updated_at->toIso8601String()]);
    }
}
```

- [ ] **Step 4: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmNarrativeTest` → PASS (8 tests).

- [ ] **Step 5: Front end**

`resources/js/Pages/SCM/components/NarrativeEditor.vue` (autosaves; failures are loud, never silent):

```vue
<script setup>
import { reactive, ref, onBeforeUnmount } from 'vue'
import axios from 'axios'

const props = defineProps({
  packetId: Number, kind: String, studentId: Number, subjectKey: { type: String, default: '' },
  fields: Array, initial: { type: Object, default: () => ({}) }, editable: Boolean,
})

const values = reactive(Object.fromEntries(props.fields.map((f) => [f.key, props.initial?.[f.key] ?? ''])))
const state = ref('idle') // idle | dirty | saving | saved | error
const message = ref('')
let timer = null

async function save() {
  state.value = 'saving'
  try {
    await axios.put(route('scm.packets.narratives.upsert', props.packetId), {
      student_id: props.studentId, kind: props.kind, subject_key: props.subjectKey, fields: { ...values },
    })
    state.value = 'saved'
  } catch (e) {
    state.value = 'error'
    message.value = e.response?.data?.message || 'Could not save. Check your connection and try again.'
  }
}
function changed() {
  if (!props.editable) return
  clearTimeout(timer)
  state.value = 'dirty'
  timer = setTimeout(save, 800)
}
function append(key, text) {
  values[key] = values[key] ? `${values[key]}\n${text}` : text
  changed()
}
onBeforeUnmount(() => {
  if (state.value === 'dirty') { clearTimeout(timer); save() }
})
defineExpose({ append })
</script>

<template>
  <div class="space-y-3">
    <label v-for="f in fields" :key="f.key" class="block text-sm">
      <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ f.label }}</span>
      <textarea v-model="values[f.key]" :rows="f.rows || 2" maxlength="4000" :disabled="!editable"
        class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-50 disabled:text-slate-600"
        @input="changed" />
    </label>
    <div v-if="editable" class="flex items-center justify-between text-xs">
      <span v-if="state === 'dirty'" class="text-slate-400">Unsaved changes…</span>
      <span v-else-if="state === 'saving'" class="text-slate-500">Saving…</span>
      <span v-else-if="state === 'saved'" class="text-emerald-600">Saved ✓</span>
      <span v-else-if="state === 'error'" class="text-red-600">
        {{ message }} <button class="ml-2 font-medium underline" @click="save">Retry</button>
      </span>
      <span v-else />
    </div>
  </div>
</template>
```

`resources/js/Pages/SCM/components/NarrativeSection.vue`:

```vue
<script setup>
import { computed, reactive } from 'vue'
import NarrativeEditor from './NarrativeEditor.vue'

const props = defineProps({
  tab: String, doc: Object, packetId: Number, editable: Boolean, narratives: Object, context: Object,
})

const DEFS = {
  low_grade: [
    { key: 'observable_academic', label: 'Observable signs — academic', rows: 2 },
    { key: 'observable_behavioral', label: 'Observable signs — behavioral', rows: 2 },
    { key: 'observable_attendance', label: 'Observable signs — attendance', rows: 2 },
    { key: 'reasons', label: 'Underlying reasons as expressed by the student', rows: 3 },
    { key: 'actions_student', label: 'Actions taken — student', rows: 2 },
    { key: 'actions_teacher', label: 'Actions taken — subject teacher', rows: 2 },
    { key: 'actions_adviser', label: 'Actions taken — adviser', rows: 2 },
    { key: 'actions_life_coach', label: 'Actions taken — life coach designate', rows: 2 },
    { key: 'actions_dorm_manager', label: 'Actions taken — dorm manager', rows: 2 },
  ],
  smct_gwa: [
    { key: 'problem', label: 'Problem', rows: 3 },
    { key: 'actions_adviser', label: 'Actions taken by the adviser within the quarter', rows: 3 },
    { key: 'actions_teacher', label: 'Actions taken by the subject teacher within the quarter', rows: 3 },
  ],
  anecdotal: [
    { key: 'narrative', label: 'Narrative', rows: 6 },
    { key: 'status', label: 'Status', rows: 1 },
  ],
}
const INSERT_TARGET = { low_grade: 'actions_adviser', smct_gwa: 'actions_adviser', anecdotal: 'narrative' }

const cards = computed(() => {
  if (props.tab === 'low_grade_report') {
    return props.doc.entries.map((e) => ({
      id: `${e.student_id}|${e.subject_key}`, title: `${e.name} — ${e.subject}`, studentId: e.student_id,
      kind: 'low_grade', subjectKey: e.subject_key, needs: e.needs_narrative,
    }))
  }
  const kind = props.tab === 'smct_gwa_summary' ? 'smct_gwa' : 'anecdotal'
  return props.doc.rows.map((r) => ({
    id: `${r.student_id}|${kind}`, title: r.name, studentId: r.student_id, kind, subjectKey: '', needs: r.needs_narrative,
  }))
})

const editors = reactive({})
const initial = (c) => props.narratives?.[`${c.studentId}|${c.kind}|${c.subjectKey}`] ?? {}
const ctx = (c) => props.context?.[c.studentId] ?? { discipline: 0, clinic: 0, guidance: [] }
const day = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
function insertReferral(c, g) {
  editors[c.id]?.append(INSERT_TARGET[c.kind], `Referred to the Guidance Counselor on ${day(g.date)} (${g.status}).`)
}
</script>

<template>
  <section class="space-y-4">
    <h2 class="text-sm font-semibold text-slate-700">
      Narratives <span class="font-normal text-slate-500">— {{ cards.length ? 'write what the committee should read next to each student' : 'nobody needs a narrative this quarter' }}</span>
    </h2>

    <article v-for="c in cards" :key="c.id" class="rounded-xl border border-slate-200 bg-white p-4">
      <header class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <span class="h-2 w-2 rounded-full" :class="c.needs ? 'bg-red-500' : 'bg-emerald-500'" :title="c.needs ? 'Needs a narrative' : 'Narrative written'" />
          <h3 class="font-medium text-slate-900">{{ c.title }}</h3>
        </div>
        <div class="flex flex-wrap gap-2 text-xs text-slate-500">
          <span v-if="ctx(c).discipline" class="rounded-full bg-slate-100 px-2 py-0.5">{{ ctx(c).discipline }} discipline case(s)</span>
          <span v-if="ctx(c).clinic" class="rounded-full bg-slate-100 px-2 py-0.5">{{ ctx(c).clinic }} clinic visit(s)</span>
        </div>
      </header>

      <div v-if="editable && ctx(c).guidance?.length" class="mb-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
        <div class="mb-1 font-semibold uppercase tracking-wide text-slate-500">Guidance referrals this quarter (dates and status only)</div>
        <div v-for="g in ctx(c).guidance" :key="g.id" class="flex items-center justify-between gap-2 py-0.5">
          <span>{{ day(g.date) }} · {{ g.type === 'referred' ? 'Referred' : 'Walk-in' }} · {{ g.status }}<template v-if="g.session_report"> · session report on file</template></span>
          <button class="font-medium text-indigo-700 hover:underline" @click="insertReferral(c, g)">Insert in narrative</button>
        </div>
      </div>

      <NarrativeEditor :ref="(el) => (editors[c.id] = el)" :packet-id="packetId" :kind="c.kind" :student-id="c.studentId"
        :subject-key="c.subjectKey" :fields="DEFS[c.kind]" :initial="initial(c)" :editable="editable" />
    </article>
  </section>
</template>
```

In `Show.vue` (Task 12): add `import NarrativeSection from './../components/NarrativeSection.vue'` to the script and replace the line `<!-- editors: Task 13 (narratives) and Task 14 (character ratings) replace this line -->` with:

```vue
        <NarrativeSection v-if="['low_grade_report', 'smct_gwa_summary', 'anecdotal_report'].includes(tab)"
          :tab="tab" :doc="doc" :packet-id="packet.id" :editable="abilities.edit"
          :narratives="viewModel.narratives" :context="viewModel.context" />
        <!-- character-rating grid: Task 14 -->
```

- [ ] **Step 6: Run the tests and build** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmNarrativeTest` → PASS; `npm run build` → no errors.

- [ ] **Step 7: Commit**

```bash
git status --short && git branch --show-current
git add app/Http/Controllers/SCM/NarrativeController.php app/Models/SCM/ScmNarrative.php routes/scm.php resources/js/Pages/SCM tests/Feature/SCM/ScmNarrativeTest.php
git commit -m "feat(scm): inline narrative authoring with autosave and guidance referral helper"
```

---

### Task 14: Character rating entry (backend + grid)

**Files:**
- Create: `app/Http/Controllers/SCM/CharacterRatingController.php`, `resources/js/Pages/SCM/components/CharacterGrid.vue`
- Modify: `routes/scm.php`, `resources/js/Pages/SCM/Packet/Show.vue`
- Test: `tests/Feature/SCM/ScmCharacterRatingTest.php`

**Interfaces:**
- Consumes: `BehaviorDocuments::TRAITS` / `characterRating()` (Task 8), `ScmAccess::canEditSection`, `RosterService::studentsForSection`, `ScmCharacterRating`.
- Produces (middleware `permission:scm.character.edit`):
  - `PUT /scm/packets/{packet}/character-ratings` → `scm.packets.ratings.upsert`; body `{student_id:int, ratings:{ "A": [7 cells of "E"|"VG"|"NI"|null], … }}` — only the traits sent are touched; `null` deletes that cell. Response `{ok:true, traits:{A:{ratings,E,VG,NI,mode}…}, summary:{E,VG,NI,mode}, complete:bool}` (server-computed, so the grid never re-implements the MODE rule).
  - `POST /scm/packets/{packet}/character-ratings/fill` → `scm.packets.ratings.fill`; body `{rating:'E'|'VG'|'NI', student_ids:int[]}` sets all 49 cells for those students. Response `{ok:true,count:int}`.
- 403 for non-owner, 422 for a frozen packet, an unknown trait, a rating outside E/VG/NI, or a student not on the roster.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmCharacterRatingTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private int $a;

    private int $b;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);                          // a packet needs a subject group to build
        $this->a = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->b = $this->makeScmStudent('BRAVO', 'Bo', 'M');
        $this->enrollScm($this->a);
        $this->enrollScm($this->b);
        $this->makeScmClassRecord('Math 1', [$this->a => 90, $this->b => 85]);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function grid(string $rating = 'VG'): array
    {
        return array_fill_keys(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_fill(0, 7, $rating));
    }

    private function putRatings(array $body)
    {
        return $this->actingAs($this->adviser)->putJson(route('scm.packets.ratings.upsert', $this->packet), $body);
    }

    public function test_upsert_stores_up_to_49_cells_and_returns_the_server_summary(): void
    {
        $ratings = $this->grid();
        $ratings['A'] = ['VG', 'VG', 'VG', 'E', 'E', 'VG', 'VG'];

        $res = $this->putRatings(['student_id' => $this->a, 'ratings' => $ratings])->assertOk();

        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(['E' => 2, 'VG' => 5, 'NI' => 0, 'mode' => 'VG'], array_intersect_key($res->json('traits.A'), array_flip(['E', 'VG', 'NI', 'mode'])));
        $this->assertSame('VG', $res->json('summary.mode'));
        $this->assertTrue($res->json('complete'));
    }

    public function test_null_deletes_a_cell_and_untouched_traits_are_kept(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid()])->assertOk();

        $this->putRatings(['student_id' => $this->a, 'ratings' => ['A' => ['VG', null, 'VG', 'VG', 'VG', 'VG', 'VG']]])->assertOk();

        $this->assertSame(48, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(0, ScmCharacterRating::where(['student_id' => $this->a, 'trait' => 'A', 'indicator' => 2])->count());
        $this->assertSame(7, ScmCharacterRating::where(['student_id' => $this->a, 'trait' => 'B'])->count());
    }

    public function test_invalid_rating_trait_or_roster_student_is_rejected(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => ['A' => ['GOOD', null, null, null, null, null, null]]])->assertStatus(422);
        $this->putRatings(['student_id' => $this->a, 'ratings' => ['Z' => array_fill(0, 7, 'VG')]])->assertStatus(422);
        $this->putRatings(['student_id' => $this->makeScmStudent('OTHER', 'Ola', 'M'), 'ratings' => $this->grid()])->assertStatus(422);
        $this->assertSame(0, ScmCharacterRating::count());
    }

    public function test_frozen_packet_and_other_advisers_are_blocked(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.character.edit']);
        $this->assignAdviser($other, $this->makeScmSection(7));
        $this->actingAs($other)->putJson(route('scm.packets.ratings.upsert', $this->packet), ['student_id' => $this->a, 'ratings' => $this->grid()])->assertForbidden();

        $this->packet->update(['status' => 'submitted']);
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid()])->assertStatus(422);
        $this->assertSame(0, ScmCharacterRating::count());
    }

    public function test_fill_sets_only_the_requested_students(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), ['rating' => 'VG', 'student_ids' => [$this->a]])
            ->assertOk()->assertJson(['ok' => true, 'count' => 49]);

        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->count());
        $this->assertSame(0, ScmCharacterRating::where('student_id', $this->b)->count());

        $this->actingAs($this->adviser)->postJson(route('scm.packets.ratings.fill', $this->packet), ['rating' => 'NI', 'student_ids' => [$this->a]])->assertOk();
        $this->assertSame(49, ScmCharacterRating::where('student_id', $this->a)->where('rating', 'NI')->count());    // upsert, no duplicates
    }

    public function test_the_ratings_flow_into_the_view_model(): void
    {
        $this->putRatings(['student_id' => $this->a, 'ratings' => $this->grid('E')])->assertOk();

        $vm = app(\App\Services\SCM\ScmPacketService::class)->buildLive($this->packet->fresh());
        $row = collect($vm['documents']['character_rating']['males'])->firstWhere('student_id', $this->a);

        $this->assertSame('E', $row['summary']['mode']);
        $this->assertTrue($row['complete']);
        $this->assertNull(collect($vm['documents']['character_rating']['males'])->firstWhere('student_id', $this->b)['summary']['mode']);
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmCharacterRatingTest` → FAIL (route not defined).

- [ ] **Step 3: Implement**

Routes (inside the `scm.` group, plus `use App\Http\Controllers\SCM\CharacterRatingController;`):

```php
    Route::middleware('permission:scm.character.edit')->group(function () {
        Route::put('/packets/{packet}/character-ratings', [CharacterRatingController::class, 'upsert'])->name('packets.ratings.upsert');
        Route::post('/packets/{packet}/character-ratings/fill', [CharacterRatingController::class, 'fill'])->name('packets.ratings.fill');
    });
```

`app/Http/Controllers/SCM/CharacterRatingController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmPacket;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\SCM\Documents\BehaviorDocuments;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CharacterRatingController extends Controller
{
    public function __construct(
        private ScmAccess $access,
        private RosterService $roster,
        private BehaviorDocuments $behavior,
    ) {
    }

    public function upsert(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'ratings' => ['required', 'array'],
            'ratings.*' => ['array', 'max:7'],
            'ratings.*.*' => ['nullable', Rule::in(['E', 'VG', 'NI'])],
        ]);
        $this->assertOnRoster($packet, [$data['student_id']]);

        $codes = array_column(BehaviorDocuments::TRAITS, 'code');
        foreach (array_keys($data['ratings']) as $trait) {
            abort_unless(in_array($trait, $codes, true), 422, "Unknown trait {$trait}.");
        }

        DB::transaction(function () use ($packet, $data) {
            foreach ($data['ratings'] as $trait => $cells) {
                foreach (array_pad(array_values($cells), 7, null) as $i => $rating) {
                    $key = ['packet_id' => $packet->id, 'student_id' => $data['student_id'], 'trait' => $trait, 'indicator' => $i + 1];
                    $rating === null
                        ? ScmCharacterRating::where($key)->delete()
                        : ScmCharacterRating::updateOrCreate($key, ['rating' => $rating]);
                }
            }
        });

        $map = [];
        foreach (ScmCharacterRating::where('packet_id', $packet->id)->where('student_id', $data['student_id'])->get() as $r) {
            $map[$r->student_id][$r->trait] ??= array_fill(0, 7, null);
            $map[$r->student_id][$r->trait][$r->indicator - 1] = $r->rating;
        }
        $row = $this->behavior->characterRating(['students' => [['id' => $data['student_id'], 'sex' => 'M', 'name' => '']]], $map)['males'][0];

        return response()->json(['ok' => true, 'traits' => $row['traits'], 'summary' => $row['summary'], 'complete' => $row['complete']]);
    }

    public function fill(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'rating' => ['required', Rule::in(['E', 'VG', 'NI'])],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['integer'],
        ]);
        $ids = array_values(array_unique($data['student_ids']));
        $this->assertOnRoster($packet, $ids);

        $now = now();
        $rows = [];
        foreach ($ids as $sid) {
            foreach (BehaviorDocuments::TRAITS as $t) {
                for ($i = 1; $i <= 7; $i++) {
                    $rows[] = ['packet_id' => $packet->id, 'student_id' => $sid, 'trait' => $t['code'], 'indicator' => $i,
                        'rating' => $data['rating'], 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                ScmCharacterRating::upsert($chunk, ['packet_id', 'student_id', 'trait', 'indicator'], ['rating', 'updated_at']);
            }
        });

        return response()->json(['ok' => true, 'count' => count($rows)]);
    }

    private function guard(Request $request, ScmPacket $packet): void
    {
        abort_unless($this->access->canEditSection($request->user(), $packet->section_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be edited.');
    }

    /** @param list<int> $studentIds */
    private function assertOnRoster(ScmPacket $packet, array $studentIds): void
    {
        $roster = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        abort_unless(array_diff(array_map('intval', $studentIds), $roster) === [], 422, "A student is not on this section's roster.");
    }
}
```

- [ ] **Step 4: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmCharacterRatingTest` → PASS (6 tests).

- [ ] **Step 5: Front end — `resources/js/Pages/SCM/components/CharacterGrid.vue`**

```vue
<script setup>
import { reactive } from 'vue'
import axios from 'axios'

const props = defineProps({ packetId: Number, doc: Object, editable: Boolean })

const CYCLE = [null, 'VG', 'E', 'NI']
const cellClass = { VG: 'bg-indigo-50 text-indigo-700', E: 'bg-emerald-50 text-emerald-700', NI: 'bg-amber-50 text-amber-700' }
const people = [
  ...props.doc.males.map((r) => ({ ...r, sex: 'M' })),
  ...props.doc.females.map((r) => ({ ...r, sex: 'F' })),
]

const grid = reactive({})
const summaries = reactive({})
const state = reactive({})
const timers = {}
const error = reactive({ message: '' })

for (const r of people) {
  grid[r.student_id] = Object.fromEntries(props.doc.traits.map((t) => [t.code, [...r.traits[t.code].ratings]]))
  summaries[r.student_id] = { traits: Object.fromEntries(props.doc.traits.map((t) => [t.code, r.traits[t.code].mode])), summary: r.summary }
}

function cycle(sid, trait, i) {
  if (!props.editable) return
  const cur = grid[sid][trait][i]
  grid[sid][trait][i] = CYCLE[(CYCLE.indexOf(cur) + 1) % CYCLE.length]
  queue(sid)
}
function queue(sid) {
  state[sid] = 'dirty'
  clearTimeout(timers[sid])
  timers[sid] = setTimeout(() => save(sid), 600)
}
async function save(sid) {
  state[sid] = 'saving'
  try {
    const { data } = await axios.put(route('scm.packets.ratings.upsert', props.packetId), { student_id: sid, ratings: grid[sid] })
    summaries[sid] = { traits: Object.fromEntries(Object.entries(data.traits).map(([k, v]) => [k, v.mode])), summary: data.summary }
    state[sid] = 'saved'
    error.message = ''
  } catch (e) {
    state[sid] = 'error'
    error.message = e.response?.data?.message || 'A rating could not be saved. Check your connection and retry.'
  }
}
async function fillVG(ids) {
  try {
    await axios.post(route('scm.packets.ratings.fill', props.packetId), { rating: 'VG', student_ids: ids })
    for (const sid of ids) {
      for (const t of props.doc.traits) grid[sid][t.code] = Array(7).fill('VG')
      summaries[sid] = { traits: Object.fromEntries(props.doc.traits.map((t) => [t.code, 'VG'])), summary: { E: 0, VG: 7, NI: 0, mode: 'VG' } }
      state[sid] = 'saved'
    }
    error.message = ''
  } catch (e) {
    error.message = e.response?.data?.message || 'Could not fill the ratings. Try again.'
  }
}
const stateLabel = { dirty: 'unsaved…', saving: 'saving…', saved: 'saved ✓', error: 'failed — click a cell to retry' }
</script>

<template>
  <section class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-sm font-semibold text-slate-700">Character rating <span class="font-normal text-slate-500">— click a cell to cycle · → VG → E → NI → blank</span></h2>
      <button v-if="editable" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"
        @click="fillVG(people.map((p) => p.student_id))">Set everyone to VG</button>
    </div>
    <p v-if="error.message" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ error.message }}</p>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table class="min-w-full text-xs">
        <thead class="border-b border-slate-200 bg-slate-50">
          <tr>
            <th class="sticky left-0 z-10 min-w-[11rem] bg-slate-50 px-3 py-2 text-left font-semibold uppercase tracking-wide text-slate-500">Name</th>
            <th v-for="t in doc.traits" :key="t.code" colspan="8" class="border-l border-slate-200 px-2 py-2 text-center font-semibold text-slate-600" :title="t.name">{{ t.code }} · {{ t.name }}</th>
            <th class="border-l border-slate-200 px-2 py-2 text-center font-semibold text-slate-600" colspan="4">Summary</th>
            <th class="w-24 px-2 py-2" />
          </tr>
        </thead>
        <tbody>
          <template v-for="(p, idx) in people" :key="p.student_id">
            <tr v-if="idx === 0 || people[idx - 1].sex !== p.sex" class="bg-slate-100">
              <td :colspan="1 + 8 * 7 + 4 + 1" class="px-3 py-1 text-[11px] font-semibold uppercase tracking-wide text-slate-600">{{ p.sex === 'M' ? 'Male' : 'Female' }}</td>
            </tr>
            <tr class="border-t border-slate-100">
              <td class="sticky left-0 z-10 bg-white px-3 py-1.5 font-medium text-slate-800">{{ p.name }}</td>
              <template v-for="t in doc.traits" :key="t.code">
                <td v-for="i in 7" :key="i" class="p-0.5 text-center" :class="i === 1 ? 'border-l border-slate-200' : ''">
                  <button class="h-6 w-6 rounded text-[11px] font-semibold" :class="cellClass[grid[p.student_id][t.code][i - 1]] || 'text-slate-300'"
                    :disabled="!editable" @click="cycle(p.student_id, t.code, i - 1)">{{ grid[p.student_id][t.code][i - 1] || '·' }}</button>
                </td>
                <td class="px-1 text-center font-semibold text-slate-700">{{ summaries[p.student_id].traits[t.code] || '' }}</td>
              </template>
              <td class="border-l border-slate-200 px-1 text-center">{{ summaries[p.student_id].summary.E }}</td>
              <td class="px-1 text-center">{{ summaries[p.student_id].summary.VG }}</td>
              <td class="px-1 text-center">{{ summaries[p.student_id].summary.NI }}</td>
              <td class="px-2 text-center font-semibold text-slate-800">{{ summaries[p.student_id].summary.mode || '' }}</td>
              <td class="px-2 text-right">
                <span v-if="state[p.student_id]" class="mr-2" :class="state[p.student_id] === 'error' ? 'text-red-600' : 'text-slate-400'">{{ stateLabel[state[p.student_id]] }}</span>
                <button v-if="editable" class="text-indigo-700 hover:underline" @click="fillVG([p.student_id])">All VG</button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <p class="text-xs text-slate-500">E = Excellent · VG = Very Good · NI = Needs Improvement. The overall rating is the most frequent rating (ties resolve E, then VG, then NI).</p>
  </section>
</template>
```

In `Show.vue`: `import CharacterGrid from './../components/CharacterGrid.vue'`; replace the line `<!-- character-rating grid: Task 14 -->` with:

```vue
        <CharacterGrid v-if="tab === 'character_rating'" :key="packet.id" :packet-id="packet.id" :doc="doc" :editable="abilities.edit" />
```
and hide the generic `DocTable` for that tab: change `<DocTable v-if="tab !== 'attendance_graph'" ...>` to `<DocTable v-if="!['attendance_graph', 'character_rating'].includes(tab)" ...>`. (The 62-column table still exists for PDF/Excel.)

- [ ] **Step 6: Run the tests and build** — tests PASS; `npm run build` no errors.

- [ ] **Step 7: Commit**

```bash
git status --short && git branch --show-current
git add app/Http/Controllers/SCM/CharacterRatingController.php routes/scm.php resources/js/Pages/SCM tests/Feature/SCM/ScmCharacterRatingTest.php
git commit -m "feat(scm): character rating entry grid"
```

---

## Part D — Output and review (Tasks 15–18)

### Task 15: PDF rendering (single documents and combined packet)

**Files:**
- Create: `app/Services/SCM/ScmPdfService.php`, `app/Http/Controllers/SCM/ExportController.php`
- Create: `resources/views/scm/packet.blade.php`, `resources/views/scm/_header.blade.php`, `resources/views/scm/_tables.blade.php`, `resources/views/scm/_signatures.blade.php`, `resources/views/scm/docs/attendance_graph.blade.php`, `resources/views/scm/docs/low_grade_report.blade.php`
- Modify: `routes/scm.php`
- Test: `tests/Feature/SCM/ScmPdfTest.php`

**Interfaces:**
- Consumes: the packet view model, `ScmDocumentTables::forViewModel`, `ScmDocuments::ORDER/TITLES/LANDSCAPE`.
- Produces: `ScmPdfService::render(array $viewModel, ?string $docKey = null): string` (PDF bytes). Route `GET /scm/packets/{packet}/pdf/{docKey?}` → `scm.packets.pdf` (`docKey` constrained to `ScmDocuments::ORDER`; absent = combined packet in canonical order, each document on its own page in its own orientation). Response `application/pdf`, `Content-Disposition: inline`. Authorization: `ScmAccess::canViewSection`. Guidance metadata is NEVER rendered (the view model's `context` is not passed to any view).
- Layout: portrait for `class_profile, attendance_graph, attendance_infraction, directors_list, low_grade_summary, anecdotal_report`; landscape for `ScmDocuments::LANDSCAPE`. Black/gray only — no indigo or purple.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmPdfTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $a = $this->makeScmStudent('PEÑA', 'Joaquín', 'M', ['schocat' => 'City']);   // non-ASCII on purpose
        $b = $this->makeScmStudent('BRAVO', 'Bea', 'F', ['schocat' => 'Regional']);
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 95, $b => 45]);                          // b has a low grade
        ScmSignatory::create(['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'sort' => 1]);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function assertPdf($response, string $label = ''): void
    {
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('%PDF', substr($response->getContent(), 0, 4), $label);
    }

    public function test_every_document_renders_on_its_own(): void
    {
        foreach (ScmDocuments::ORDER as $key) {
            $this->assertPdf($this->actingAs($this->adviser)->get(route('scm.packets.pdf', [$this->packet, $key])), $key);
        }
    }

    public function test_combined_packet_is_larger_than_any_single_document(): void
    {
        $single = strlen($this->actingAs($this->adviser)->get(route('scm.packets.pdf', [$this->packet, 'class_profile']))->getContent());
        $all = $this->actingAs($this->adviser)->get(route('scm.packets.pdf', $this->packet));

        $this->assertPdf($all, 'combined');
        $this->assertGreaterThan($single, strlen($all->getContent()));
    }

    public function test_unknown_document_key_is_404(): void
    {
        $this->actingAs($this->adviser)->get('/scm/packets/'.$this->packet->id.'/pdf/not_a_document')->assertNotFound();
    }

    public function test_other_sections_adviser_is_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->get(route('scm.packets.pdf', $this->packet))->assertForbidden();
    }

    public function test_a_frozen_packet_renders_without_touching_class_record_tables(): void
    {
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true])->assertRedirect();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertPdf($this->actingAs($this->adviser)->get(route('scm.packets.pdf', $this->packet->fresh())));
        $touched = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'class_record') || str_contains($q, 'homeroom_attendance'));

        $this->assertCount(0, $touched, 'a frozen packet must render from its snapshot only');
    }

    public function test_pdf_service_rejects_a_document_that_is_not_in_the_view_model(): void
    {
        $vm = app(ScmPacketService::class)->viewModel($this->packet);
        unset($vm['documents']['directors_list']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\SCM\ScmPdfService::class)->render($vm, 'directors_list');
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPdfTest` → FAIL (route not defined).

- [ ] **Step 3: Service, controller and route**

`app/Services/SCM/ScmPdfService.php`:

```php
<?php

namespace App\Services\SCM;

use Mpdf\Mpdf;

class ScmPdfService
{
    private const STANDARD_CHECKED = [
        ['homeroom_coordinator', 'registrar'], ['acid_aa', 'acid_sa'], ['ssd_chief', 'cid_chief'], ['campus_director'],
    ];

    /** Per-document override of the "Checked by" rows (role keys), following each template sheet. */
    private const CHECKED = [
        'low_grade_report' => [['homeroom_coordinator', 'acid_sa'], ['acid_aa', 'ssd_chief'], ['cid_chief', 'campus_director']],
        'academic_behavior_summary' => [
            ['homeroom_coordinator', 'student_conduct_officer', 'sco_chair'], ['acid_sa', 'acid_aa'], ['ssd_chief', 'cid_chief', 'campus_director'],
        ],
    ];

    /** @return string PDF bytes */
    public function render(array $vm, ?string $docKey = null): string
    {
        $available = array_values(array_filter(ScmDocuments::ORDER, fn ($k) => isset($vm['documents'][$k])));
        $keys = $docKey === null ? $available : [$docKey];
        abort_if($keys === [] || ($docKey !== null && ! in_array($docKey, $available, true)), 404, 'Unknown document.');

        $signatures = [];
        foreach ($keys as $k) {
            $signatures[$k] = $this->signatureBlocks($vm, $k);
        }

        $html = view('scm.packet', [
            'vm' => $vm, 'keys' => $keys, 'tables' => ScmDocumentTables::forViewModel($vm), 'signatures' => $signatures,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => in_array($keys[0], ScmDocuments::LANDSCAPE, true) ? 'A4-L' : 'A4',
            'margin_top' => 12, 'margin_bottom' => 14, 'margin_left' => 12, 'margin_right' => 12,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('SCM Documents — Grade '.$vm['meta']['level'].' '.$vm['meta']['section'].' — '.$vm['meta']['quarter_label']);
        $mpdf->SetHTMLFooter('<div style="text-align:right;font-size:7pt;color:#4b5563;">Page {PAGENO} of {nb}</div>');
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** @return array{prepared:array{name:string,title:string},checked:list<list<array{name:string,title:string}>>} */
    private function signatureBlocks(array $vm, string $key): array
    {
        $by = collect($vm['signatories'] ?? [])->keyBy('role_key');
        $person = fn (string $role) => isset($by[$role]) ? ['name' => $by[$role]['name'], 'title' => $by[$role]['title']] : null;

        $checked = [];
        foreach (self::CHECKED[$key] ?? self::STANDARD_CHECKED as $row) {
            $people = array_values(array_filter(array_map($person, $row)));
            $people !== [] && $checked[] = $people;
        }

        return ['prepared' => ['name' => (string) ($vm['meta']['adviser'] ?? ''), 'title' => 'Homeroom Adviser'], 'checked' => $checked];
    }
}
```

`app/Http/Controllers/SCM/ExportController.php`:

```php
<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use DomainException;
use Illuminate\Http\Request;

class ExportController extends Controller
{
    public function __construct(private ScmAccess $access, private ScmPacketService $packets)
    {
    }

    public function pdf(Request $request, ScmPacket $packet, ScmPdfService $pdf, ?string $docKey = null)
    {
        $vm = $this->viewModel($request, $packet);
        $bytes = $pdf->render($vm, $docKey);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($vm, $docKey ?? 'packet').'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    private function viewModel(Request $request, ScmPacket $packet): array
    {
        abort_unless($this->access->canViewSection($request->user(), $packet->section_id), 403);

        try {
            return $this->packets->viewModel($packet);
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }
    }

    private function filename(array $vm, string $suffix): string
    {
        $slug = fn (string $s) => trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');

        return 'SCM_G'.$vm['meta']['level'].'-'.$slug($vm['meta']['section']).'_Q'.$vm['meta']['quarter'].'_'.$slug($vm['meta']['school_year']).'_'.$suffix;
    }
}
```
(Task 16 adds `xlsx()` to this controller and reuses `viewModel()`/`filename()`.)

Route (inside the `scm.` group, with `use App\Http\Controllers\SCM\ExportController; use App\Services\SCM\ScmDocuments;`):

```php
    Route::middleware('permission:scm.packet.view|scm.packet.view-all')->group(function () {
        Route::get('/packets/{packet}/pdf/{docKey?}', [ExportController::class, 'pdf'])
            ->where('docKey', implode('|', ScmDocuments::ORDER))->name('packets.pdf');
    });
```

- [ ] **Step 4: Blade views**

`resources/views/scm/packet.blade.php`:

```blade
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #000; }
    .header { text-align: center; }
    .header .system { font-size: 10pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 8pt; margin-top: 1mm; }
    .title { text-align: center; font-size: 11pt; font-weight: bold; text-transform: uppercase; margin: 3mm 0 1mm; }
    .sub { text-align: center; font-size: 8.5pt; text-transform: uppercase; }
    table.grid { width: 100%; border-collapse: collapse; margin-top: 3mm; }
    table.grid th, table.grid td { border: 0.4pt solid #333; padding: 1mm 1.5mm; font-size: 7.5pt; vertical-align: top; }
    table.grid th { background: #e5e7eb; font-weight: bold; text-transform: uppercase; font-size: 7pt; }
    table.grid tr.heading td { background: #f3f4f6; font-weight: bold; text-transform: uppercase; }
    table.grid.dense th, table.grid.dense td { padding: 0.4mm 0.2mm; font-size: 5.5pt; }
    .l { text-align: left; } .r { text-align: right; } .c { text-align: center; }
    .tbl-title { font-weight: bold; margin-top: 4mm; font-size: 8.5pt; }
    .notes { font-size: 7pt; color: #374151; margin-top: 1.5mm; }
    table.sig { width: 100%; margin-top: 8mm; page-break-inside: avoid; }
    table.sig td { vertical-align: top; padding: 0 3mm; }
    .sigline { border-top: 0.5pt solid #000; margin-top: 9mm; padding-top: 0.8mm; font-weight: bold; text-transform: uppercase; font-size: 8pt; }
    .sigrole { font-size: 7.5pt; color: #374151; }
    .siglbl { font-size: 7.5pt; margin-top: 3mm; font-weight: bold; }
    .box { border: 0.4pt solid #333; padding: 1.5mm 2mm; margin-top: 1.5mm; font-size: 7.5pt; }
    .box b { font-size: 7pt; text-transform: uppercase; }
  </style>
</head>
<body>
@php($docs = \App\Services\SCM\ScmDocuments::class)
@foreach ($keys as $key)
  @if (! $loop->first)
    <pagebreak orientation="{{ in_array($key, $docs::LANDSCAPE, true) ? 'L' : 'P' }}" />
  @endif
  @include('scm._header', ['title' => $docs::TITLES[$key]])
  @if (view()->exists('scm.docs.'.$key))
    @include('scm.docs.'.$key, ['doc' => $vm['documents'][$key]])
  @else
    @include('scm._tables', ['tables' => $tables[$key]])
  @endif
  @include('scm._signatures', ['blocks' => $signatures[$key]])
@endforeach
</body>
</html>
```

`resources/views/scm/_header.blade.php`:

```blade
<div class="header">
  <div class="system">Philippine Science High School System</div>
  <div class="campus">Campus: CRC in Butuan City</div>
</div>
<div class="title">{{ $title }}</div>
<div class="sub">{{ $vm['meta']['quarter_label'] }} · S.Y. {{ $vm['meta']['school_year'] }}</div>
<div class="sub">Grade {{ $vm['meta']['level'] }} – {{ $vm['meta']['section'] }}</div>
```

`resources/views/scm/_tables.blade.php`:

```blade
@php($fmt = fn ($type, $value) => \App\Services\SCM\ScmDocumentTables::format($type, $value))
@php($cls = fn ($c) => $c['align'] === 'right' ? 'r' : ($c['align'] === 'center' ? 'c' : 'l'))
@foreach ($tables as $t)
  @if (! empty($t['title']))<div class="tbl-title">{{ $t['title'] }}</div>@endif
  <table class="grid {{ ! empty($t['dense']) ? 'dense' : '' }}">
    <thead>
      <tr>@foreach ($t['columns'] as $c)<th class="{{ $cls($c) }}">{{ $c['label'] }}</th>@endforeach</tr>
    </thead>
    <tbody>
      @forelse ($t['rows'] as $r)
        @if (isset($r['_heading']))
          <tr class="heading"><td colspan="{{ count($t['columns']) }}">{{ $r['_heading'] }}</td></tr>
        @else
          <tr>@foreach ($t['columns'] as $c)<td class="{{ $cls($c) }}">{{ $fmt($c['type'], $r[$c['key']] ?? null) }}</td>@endforeach</tr>
        @endif
      @empty
        <tr><td colspan="{{ count($t['columns']) }}" class="c">None</td></tr>
      @endforelse
    </tbody>
  </table>
  @foreach ($t['notes'] ?? [] as $note)<div class="notes">{{ $note }}</div>@endforeach
@endforeach
```

`resources/views/scm/_signatures.blade.php`:

```blade
@if (! empty($blocks['prepared']['name']) || ! empty($blocks['checked']))
  <table class="sig">
    <tr><td colspan="3"><div class="siglbl">Prepared by:</div></td></tr>
    <tr>
      <td width="33%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">{{ $blocks['prepared']['name'] }}</div><div class="sigrole">{{ $blocks['prepared']['title'] }}</div></td>
      <td></td><td></td>
    </tr>
    @if (! empty($blocks['checked']))
      <tr><td colspan="3"><div class="siglbl">Checked by:</div></td></tr>
      @foreach ($blocks['checked'] as $row)
        <tr>
          @foreach ($row as $p)<td width="33%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">{{ $p['name'] }}</div><div class="sigrole">{{ $p['title'] }}</div></td>@endforeach
          @for ($i = count($row); $i < 3; $i++)<td></td>@endfor
        </tr>
      @endforeach
    @endif
  </table>
@endif
```

`resources/views/scm/docs/attendance_graph.blade.php` (server-drawn SVG so it prints identically without a browser):

```blade
@php
  $months = $doc['months'];
  $series = $doc['series'];
  $palette = ['Perfect Attendance' => '#111827', 'Tardies' => '#6b7280', 'Cutting Class' => '#9ca3af', 'Absences' => '#d1d5db'];
  $max = max(1, ...array_values(array_map(fn ($v) => max($v ?: [0]), $series)));
  $w = 640; $h = 250; $padL = 34; $padB = 30; $padT = 12; $padR = 8;
  $plotW = $w - $padL - $padR; $plotH = $h - $padB - $padT;
  $groupW = $plotW / max(1, count($months));
  $barW = $groupW / (count($series) + 1);
  $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">';
  $svg .= '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';
  for ($i = 0; $i <= 4; $i++) {
      $val = (int) round($max * $i / 4);
      $y = $padT + $plotH - ($plotH * $i / 4);
      $svg .= '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($w - $padR).'" y2="'.$y.'" stroke="#e5e7eb" stroke-width="0.6"/>';
      $svg .= '<text x="'.($padL - 4).'" y="'.($y + 3).'" font-size="8" text-anchor="end" fill="#374151">'.$val.'</text>';
  }
  foreach ($months as $mi => $label) {
      $gx = $padL + $mi * $groupW + $barW / 2;
      $si = 0;
      foreach ($series as $name => $values) {
          $v = $values[$mi] ?? 0;
          $bh = $plotH * $v / $max;
          $svg .= '<rect x="'.($gx + $si * $barW).'" y="'.($padT + $plotH - $bh).'" width="'.($barW - 1.5).'" height="'.$bh.'" fill="'.$palette[$name].'" stroke="#111827" stroke-width="0.3"/>';
          $svg .= '<text x="'.($gx + $si * $barW + ($barW - 1.5) / 2).'" y="'.($padT + $plotH - $bh - 2).'" font-size="7" text-anchor="middle" fill="#111827">'.$v.'</text>';
          $si++;
      }
      $svg .= '<text x="'.($padL + $mi * $groupW + $groupW / 2).'" y="'.($h - 12).'" font-size="9" text-anchor="middle" fill="#111827">'.e($label).'</text>';
  }
  $svg .= '<line x1="'.$padL.'" y1="'.($padT + $plotH).'" x2="'.($w - $padR).'" y2="'.($padT + $plotH).'" stroke="#111827" stroke-width="0.8"/></svg>';
@endphp
<div style="text-align:center;margin-top:4mm;"><img src="data:image/svg+xml;base64,{{ base64_encode($svg) }}" width="{{ $w }}" height="{{ $h }}"></div>
<div style="text-align:center;font-size:7.5pt;margin-top:1mm;">
  @foreach ($palette as $name => $color)
    <span style="background-color:{{ $color }};">&nbsp;&nbsp;&nbsp;&nbsp;</span> {{ $name }} &nbsp;&nbsp;
  @endforeach
</div>
@include('scm._tables', ['tables' => $tables['attendance_graph']])
```

`resources/views/scm/docs/low_grade_report.blade.php` (one sheet per low grade, like the template's LGReports):

```blade
@php($g = fn ($v) => $v === null ? '—' : number_format($v, 3))
@forelse ($doc['entries'] as $e)
  @if (! $loop->first)
    <pagebreak />
    @include('scm._header', ['title' => \App\Services\SCM\ScmDocuments::TITLES['low_grade_report']])
  @endif
  <table class="grid">
    <tr><th class="l" width="16%">Name</th><td width="34%">{{ $e['name'] }}</td><th class="l" width="16%">Subject</th><td>{{ $e['subject'] }}</td></tr>
    <tr><th class="l">Present grade</th><td>{{ $g($e['present_grade']) }}</td><th class="l">Previous grade</th><td>{{ $g($e['previous_grade']) }}</td></tr>
  </table>
  @if ($e['breakdown'])
    <table class="grid">
      <thead><tr><th class="l">Grade breakdown</th><th class="r" width="18%">Score</th><th class="r" width="18%">Weighted</th></tr></thead>
      <tbody>@foreach ($e['breakdown'] as $b)<tr><td>{{ $b['label'] }}</td><td class="r">{{ $b['score'] }}</td><td class="r">{{ number_format($b['weighted'], 4) }}</td></tr>@endforeach</tbody>
    </table>
  @endif
  <div class="box"><b>Observable signs — academic</b><br>{!! nl2br(e($e['observable']['academic'])) !!}</div>
  <div class="box"><b>Observable signs — behavioral</b><br>{!! nl2br(e($e['observable']['behavioral'])) !!}</div>
  <div class="box"><b>Observable signs — attendance</b><br>{!! nl2br(e($e['observable']['attendance'])) !!}</div>
  <div class="box"><b>Underlying reasons as expressed by the student</b><br>{!! nl2br(e($e['reasons'])) !!}</div>
  <table class="grid">
    <thead><tr><th colspan="5" class="c">Actions taken within the quarter when the low grade was incurred</th></tr>
      <tr><th>Student</th><th>Subject teacher</th><th>Adviser</th><th>Life coach designate</th><th>Dorm manager</th></tr></thead>
    <tbody><tr>
      @foreach (['student', 'teacher', 'adviser', 'life_coach', 'dorm_manager'] as $who)<td width="20%">{!! nl2br(e($e['actions'][$who])) !!}</td>@endforeach
    </tr></tbody>
  </table>
  <table class="sig"><tr>
    @foreach (['Subject Teacher', 'Adviser', 'Life Coach', 'Dorm Manager'] as $role)<td width="25%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</div><div class="sigrole">{{ $role }}</div></td>@endforeach
  </tr></table>
@empty
  <p class="c" style="margin-top:8mm;">NONE</p>
@endforelse
```

- [ ] **Step 5: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmPdfTest` → PASS (6 tests).

- [ ] **Step 6: Visual check (required, not optional)** — in the dev container build a packet from real dev data, save `Output` to `$TMPDIR/scm-sample.pdf`, rasterise pages (`pdftoppm -r 70 -png` if available) and look at each page against the template sheets: column order, "(Male - n , Female - m)" footers, signature blocks, landscape pages, no clipped columns in the 62-column character rating table (if clipped, reduce `.dense` font to 5pt or the name column width). State plainly in your report if you could not view the pages.

- [ ] **Step 7: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmPdfService.php app/Http/Controllers/SCM/ExportController.php routes/scm.php resources/views/scm tests/Feature/SCM/ScmPdfTest.php
git commit -m "feat(scm): PDF rendering for single documents and the combined packet"
```

---

### Task 16: Excel export

**Files:**
- Create: `app/Services/SCM/ScmExcelService.php`
- Modify: `app/Http/Controllers/SCM/ExportController.php` (add `xlsx`), `routes/scm.php`
- Test: `tests/Feature/SCM/ScmExcelTest.php`

**Interfaces:**
- Consumes: `ScmDocumentTables::forViewModel` (raw values + column types), `ScmDocuments::SHEET_NAMES/TITLES/LANDSCAPE`.
- Produces: `ScmExcelService::build(array $viewModel): string` — path to a temp `.xlsx` in `sys_get_temp_dir()` (the controller deletes it after sending). One worksheet per document using the original sheet names (`ClassPro`, `AtGraph`, `AtInfra`, `SAPRep`, `SoUACT`, `SoG`, `DL`, `SoLG`, `LGReports`, `SoS(SMCT & GWA)`, `AnecRep`, `SoS(Academic&Behavior)`, `Concha`). Numeric cells are real numbers with formats: `g3 → 0.000`, `g2 → 0.00`, `pts → 0.00`, `pct → 0.0%`, `int → 0`. Route `GET /scm/packets/{packet}/xlsx` → `scm.packets.xlsx` (same view permission as PDF).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ScmExcelTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $a = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $b = $this->makeScmStudent('BRAVO', 'Bea', 'F');
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 95, $b => 45]);
        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function load(): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $response = $this->actingAs($this->adviser)->get(route('scm.packets.xlsx', $this->packet));
        $response->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $path = sys_get_temp_dir().'/scm-test-'.uniqid().'.xlsx';
        file_put_contents($path, $response->streamedContent());

        return IOFactory::load($path);
    }

    public function test_one_sheet_per_document_with_the_template_names(): void
    {
        $book = $this->load();

        $this->assertSame(array_values(ScmDocuments::SHEET_NAMES), $book->getSheetNames());
    }

    public function test_grades_are_real_numbers_with_formats(): void
    {
        $sheet = $this->load()->getSheetByName('SoG');
        $found = null;
        foreach ($sheet->toArray(null, true, false, false) as $r => $row) {
            if (($row[1] ?? null) === 'ALPHA, AL X.' || str_contains((string) ($row[1] ?? ''), 'ALPHA')) {
                $found = $r + 1;
            }
        }

        $this->assertNotNull($found, 'student row present on SoG');
        $cell = $sheet->getCell('C'.$found);                                          // first subject column
        $this->assertIsNumeric($cell->getValue());
        $this->assertSame('0.000', $cell->getStyle()->getNumberFormat()->getFormatCode());
    }

    public function test_directors_list_sheet_only_has_qualifying_students(): void
    {
        $text = json_encode($this->load()->getSheetByName('DL')->toArray());

        $this->assertStringContainsString('ALPHA', $text);
        $this->assertStringNotContainsString('BRAVO', $text);
    }

    public function test_other_sections_adviser_is_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->get(route('scm.packets.xlsx', $this->packet))->assertForbidden();
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmExcelTest` → FAIL (route not defined).

- [ ] **Step 3: Implement**

`app/Services/SCM/ScmExcelService.php`:

```php
<?php

namespace App\Services\SCM;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ScmExcelService
{
    private const FORMATS = ['g3' => '0.000', 'g2' => '0.00', 'pts' => '0.00', 'pct' => '0.0%', 'int' => '0'];

    /** @return string path of a temporary .xlsx (caller deletes it) */
    public function build(array $vm): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach (ScmDocumentTables::forViewModel($vm) as $key => $tables) {
            $sheet = $book->createSheet();
            $sheet->setTitle(ScmDocuments::SHEET_NAMES[$key]);
            $this->fill($sheet, $key, $tables, $vm['meta']);
        }
        $book->setActiveSheetIndex(0);

        $path = sys_get_temp_dir().'/scm-'.bin2hex(random_bytes(6)).'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function fill(Worksheet $sheet, string $key, array $tables, array $meta): void
    {
        $row = 1;
        $sheet->setCellValue([1, $row++], 'PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM — CARAGA REGION CAMPUS, BUTUAN CITY');
        $sheet->setCellValue([1, $row++], mb_strtoupper(ScmDocuments::TITLES[$key]));
        $sheet->setCellValue([1, $row++], mb_strtoupper($meta['quarter_label']).' · S.Y. '.$meta['school_year']);
        $sheet->setCellValue([1, $row], 'GRADE '.$meta['level'].' – '.mb_strtoupper($meta['section']));
        $sheet->getStyle('A1:A4')->getFont()->setBold(true);
        $row += 2;

        $widest = 1;
        foreach ($tables as $t) {
            $cols = $t['columns'];
            $widest = max($widest, count($cols));

            if (! empty($t['title'])) {
                $sheet->setCellValue([1, $row], $t['title']);
                $sheet->getStyle([1, $row])->getFont()->setBold(true);
                $row++;
            }

            foreach ($cols as $i => $c) {
                $sheet->setCellValue([$i + 1, $row], $c['label']);
            }
            $header = Coordinate::stringFromColumnIndex(1).$row.':'.Coordinate::stringFromColumnIndex(count($cols)).$row;
            $sheet->getStyle($header)->getFont()->setBold(true);
            $sheet->getStyle($header)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
            $sheet->getStyle($header)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
            $first = $row;
            $row++;

            foreach ($t['rows'] as $r) {
                if (isset($r['_heading'])) {
                    $sheet->setCellValue([1, $row], $r['_heading']);
                    $span = Coordinate::stringFromColumnIndex(1).$row.':'.Coordinate::stringFromColumnIndex(count($cols)).$row;
                    $sheet->mergeCells($span);
                    $sheet->getStyle($span)->getFont()->setBold(true);
                    $sheet->getStyle($span)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3F4F6');
                    $row++;

                    continue;
                }
                foreach ($cols as $i => $c) {
                    $value = $r[$c['key']] ?? null;
                    $cell = $sheet->getCell([$i + 1, $row]);
                    if (is_bool($value)) {
                        $cell->setValue($value ? '✓' : '');
                    } elseif ($value !== null) {
                        $cell->setValue($value);
                    }
                    if (is_int($value) || is_float($value)) {
                        $sheet->getStyle([$i + 1, $row])->getNumberFormat()->setFormatCode(self::FORMATS[$c['type']] ?? 'General');
                    }
                    $sheet->getStyle([$i + 1, $row])->getAlignment()->setHorizontal(match ($c['align']) {
                        'right' => Alignment::HORIZONTAL_RIGHT, 'center' => Alignment::HORIZONTAL_CENTER, default => Alignment::HORIZONTAL_LEFT,
                    })->setWrapText($c['type'] === 'text');
                }
                $row++;
            }

            $block = Coordinate::stringFromColumnIndex(1).$first.':'.Coordinate::stringFromColumnIndex(count($cols)).($row - 1);
            $sheet->getStyle($block)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

            foreach ($t['notes'] ?? [] as $note) {
                $sheet->setCellValue([1, $row], $note);
                $sheet->getStyle([1, $row])->getFont()->setItalic(true)->setSize(9);
                $row++;
            }
            $row++;
        }

        for ($i = 1; $i <= $widest; $i++) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
        $sheet->getPageSetup()
            ->setOrientation(in_array($key, ScmDocuments::LANDSCAPE, true) ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0);
    }
}
```

Add to `ExportController`:

```php
    public function xlsx(Request $request, ScmPacket $packet, \App\Services\SCM\ScmExcelService $excel)
    {
        $vm = $this->viewModel($request, $packet);
        $path = $excel->build($vm);

        return response()->download($path, $this->filename($vm, 'workbook').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
```
and in `routes/scm.php` (same group as the PDF route): `Route::get('/packets/{packet}/xlsx', [ExportController::class, 'xlsx'])->name('packets.xlsx');`

- [ ] **Step 4: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmExcelTest` → PASS (4 tests).

- [ ] **Step 5: Add the export buttons to `Show.vue`** — in the action bar add two plain links (no Inertia — they download/open files):

```vue
<a :href="route('scm.packets.pdf', packet.id)" target="_blank" :class="ghost">Print packet (PDF)</a>
<a v-if="tab" :href="route('scm.packets.pdf', [packet.id, tab])" target="_blank" :class="ghost">Print this document</a>
<a :href="route('scm.packets.xlsx', packet.id)" :class="ghost">Download Excel</a>
```

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmExcelService.php app/Http/Controllers/SCM/ExportController.php routes/scm.php resources/js/Pages/SCM/Packet/Show.vue tests/Feature/SCM/ScmExcelTest.php
git commit -m "feat(scm): Excel export mirroring the template sheets"
```

---

### Task 17: Review workflow — completeness, return to draft, unlock, matrix

**Files:**
- Create: `app/Services/SCM/ScmCompleteness.php`
- Modify: `app/Http/Controllers/SCM/PacketController.php`, `app/Http/Controllers/SCM/CommandCenterController.php`, `routes/scm.php`, `resources/js/Pages/SCM/Packet/Show.vue`, `resources/js/Pages/SCM/CommandCenter.vue`
- Test: `tests/Feature/SCM/ScmWorkflowTest.php`

**Interfaces:**
- Produces `ScmCompleteness::for(array $viewModel): array{narratives:int,ratings:int,items:list<string>}` — `narratives` = number of entries/rows (low-grade report, SMCT/GWA summary, anecdotal report) with `needs_narrative === true`; `ratings` = number of students whose character rating is not `complete`; `items` = human-readable lines (`"Low grade report — CHARLIE, Cy X. (MATH 1)"`, `"Character rating — BRAVO, Bo X."`). Works on live view models and on snapshots.
- Submit guard: `POST /scm/packets/{packet}/submit` accepts `acknowledge_incomplete: bool`; when anything is missing and it is not `true`, respond **422** with `{message, missing: items[]}`.
- New routes: `POST /scm/packets/{packet}/unlock` (`scm.packets.unlock`, body `reason` required ≤ 500), `POST /scm/packets/{packet}/return` (`scm.packets.return`, body `reason` required ≤ 500; notifies the adviser), `GET /scm/packets/{packet}/completeness` (`scm.packets.completeness`, JSON `{narratives,ratings}`) used by the Command Center to fill its matrix lazily.
- Authorization: `unlock` → `scm.packet.unlock`; `return` → `scm.packet.check`; completeness → view access. The adviser notification uses `NotificationService::notifyUser(User $user, string $requestType, string $referenceNo, string $newStatus, string $url, ?string $remarks)` wrapped in try/catch exactly like `DocumentTrackingController` does.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\SCM\ScmCompleteness;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmWorkflowTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private User $coordinator;

    private User $admin;

    private int $sid;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->makeScmClassRecord('Math 1', [$this->sid => 45]);                        // low grade → needs a narrative

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        $this->admin = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock']);
        $this->packet = $this->makeScmPacket();
    }

    private function complete(): void
    {
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'low_grade', 'subject_key' => 'MATH 1', 'fields' => ['reasons' => 'x']]);
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'smct_gwa', 'subject_key' => '', 'fields' => ['problem' => 'x']]);
        ScmNarrative::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'kind' => 'anecdotal', 'subject_key' => '', 'fields' => ['narrative' => 'x']]);
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $t) {
            for ($i = 1; $i <= 7; $i++) {
                ScmCharacterRating::create(['packet_id' => $this->packet->id, 'student_id' => $this->sid, 'trait' => $t, 'indicator' => $i, 'rating' => 'VG']);
            }
        }
    }

    public function test_completeness_lists_missing_narratives_and_ratings(): void
    {
        $c = ScmCompleteness::for(app(ScmPacketService::class)->viewModel($this->packet));

        $this->assertSame(3, $c['narratives']);                                           // low-grade report, SMCT/GWA summary, anecdotal report
        $this->assertSame(1, $c['ratings']);
        $this->assertContains('Character rating — ALPHA, Al X.', $c['items']);
    }

    public function test_submit_is_blocked_while_incomplete_unless_acknowledged(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet))
            ->assertStatus(422)->assertJsonStructure(['message', 'missing']);
        $this->assertSame('draft', $this->packet->fresh()->status);

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true])->assertOk();
        $this->assertSame('submitted', $this->packet->fresh()->status);
    }

    public function test_complete_packet_submits_without_acknowledgement(): void
    {
        $this->complete();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet))->assertOk();
        $this->assertSame(0, ScmCompleteness::for(app(ScmPacketService::class)->viewModel($this->packet->fresh()))['narratives']);
    }

    public function test_return_to_draft_keeps_narratives_and_ratings_and_notifies_the_adviser(): void
    {
        $this->complete();
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet))->assertOk();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.return', $this->packet), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.return', $this->packet), [])->assertStatus(422);              // reason required
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.return', $this->packet), ['reason' => 'Fix the grade narrative'])->assertOk();

        $fresh = $this->packet->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->snapshot);
        $this->assertSame(3, ScmNarrative::count());
        $this->assertSame(49, ScmCharacterRating::count());
        $this->assertSame(1, \DB::table('notifications')->where('notifiable_id', $this->adviser->id)->count());
    }

    public function test_unlock_needs_the_unlock_permission_and_a_reason_and_is_audited(): void
    {
        $this->packet->update(['status' => 'locked', 'locked_by' => $this->admin->id, 'locked_at' => now()]);

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.unlock', $this->packet), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->postJson(route('scm.packets.unlock', $this->packet), [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(route('scm.packets.unlock', $this->packet), ['reason' => 'Wrong subject group'])->assertOk();

        $this->assertSame('draft', $this->packet->fresh()->status);
        $log = AuditLog::where('action', 'scm.packet.unlock')->first();
        $this->assertSame('Wrong subject group', $log->new_values['reason']);
    }

    public function test_completeness_endpoint_returns_counts_for_viewers_only(): void
    {
        $this->actingAs($this->adviser)->getJson(route('scm.packets.completeness', $this->packet))
            ->assertOk()->assertJson(['narratives' => 3, 'ratings' => 1]);

        $stranger = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($stranger, $this->makeScmSection(7));
        $this->actingAs($stranger)->getJson(route('scm.packets.completeness', $this->packet))->assertForbidden();
    }
}
```

- [ ] **Step 2: Run to verify they fail** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmWorkflowTest` → FAIL.

- [ ] **Step 3: Implement**

`app/Services/SCM/ScmCompleteness.php`:

```php
<?php

namespace App\Services\SCM;

class ScmCompleteness
{
    /** @return array{narratives:int,ratings:int,items:list<string>} */
    public static function for(array $vm): array
    {
        $items = [];
        $narratives = 0;
        $docs = $vm['documents'];

        foreach ($docs['low_grade_report']['entries'] ?? [] as $e) {
            if ($e['needs_narrative']) {
                $narratives++;
                $items[] = "Low grade report — {$e['name']} ({$e['subject_key']})";
            }
        }
        foreach ($docs['smct_gwa_summary']['rows'] ?? [] as $r) {
            if ($r['needs_narrative']) {
                $narratives++;
                $items[] = "SMCT / GWA summary — {$r['name']}";
            }
        }
        foreach ($docs['anecdotal_report']['rows'] ?? [] as $r) {
            if ($r['needs_narrative']) {
                $narratives++;
                $items[] = "Anecdotal report — {$r['name']}";
            }
        }

        $ratings = 0;
        foreach (array_merge($docs['character_rating']['males'] ?? [], $docs['character_rating']['females'] ?? []) as $r) {
            if (! $r['complete']) {
                $ratings++;
                $items[] = "Character rating — {$r['name']}";
            }
        }

        return ['narratives' => $narratives, 'ratings' => $ratings, 'items' => $items];
    }
}
```

`PacketController` changes:

```php
    public function submit(Request $request, ScmPacket $packet)
    {
        abort_unless($this->abilities($request->user(), $packet)['submit'], 403);

        $missing = ScmCompleteness::for($this->packets->buildLive($packet));
        if ($missing['items'] !== [] && ! $request->boolean('acknowledge_incomplete')) {
            return response()->json([
                'message' => 'This packet is missing '.count($missing['items']).' item(s). Complete them, or submit anyway.',
                'missing' => $missing['items'],
            ], 422);
        }

        $this->packets->submit($packet, $request->user()->id);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet submitted. Its numbers are now frozen.');
    }

    public function unlock(Request $request, ScmPacket $packet)
    {
        abort_unless($this->can($request->user(), 'scm.packet.unlock'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->packets->unlock($packet, $request->user()->id, $data['reason']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet unlocked and returned to draft.');
    }

    public function returnToDraft(Request $request, ScmPacket $packet)
    {
        abort_unless($this->can($request->user(), 'scm.packet.check') && $this->access->canViewSection($request->user(), $packet->section_id), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->packets->returnToDraft($packet, $request->user()->id, $data['reason']);

        $this->notifyAdviser($packet, $data['reason']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('success', 'Packet returned to the adviser.');
    }

    public function completeness(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canViewSection($request->user(), $packet->section_id), 403);
        $c = ScmCompleteness::for($this->packets->viewModel($packet));

        return response()->json(['narratives' => $c['narratives'], 'ratings' => $c['ratings']]);
    }

    private function notifyAdviser(ScmPacket $packet, string $reason): void
    {
        try {
            $term = app(RosterService::class)->currentAcademicTerm($packet->schoolYear);
            $adviserId = app(AdvisoryScheduleScopeService::class)->adviserUserIdsBySection($term->id, [$packet->section_id])->get($packet->section_id);
            $adviser = $adviserId ? User::find($adviserId) : null;
            $adviser && NotificationService::notifyUser(
                $adviser, 'SCM Packet', "SCM-{$packet->id}", 'Returned for revision',
                route('scm.packets.show', $packet), $reason,
            );
        } catch (\Throwable) {
            // a failed notification must never undo the workflow step
        }
    }
```
(import `ScmCompleteness`, `RosterService`, `AdvisoryScheduleScopeService`, `NotificationService`.) Routes (in the same `scm.` group; unlock/return/completeness share the view middleware):

```php
Route::post('/packets/{packet}/unlock', [PacketController::class, 'unlock'])->name('packets.unlock');
Route::post('/packets/{packet}/return', [PacketController::class, 'returnToDraft'])->name('packets.return');
Route::get('/packets/{packet}/completeness', [PacketController::class, 'completeness'])->name('packets.completeness');
```

> The Task 12 `submit()` is replaced by the version above (it now also answers JSON). The Task 12 and Task 15 tests already post `acknowledge_incomplete => true` when they submit, so the new guard does not change their outcome; run them again in Step 5 to confirm.

- [ ] **Step 4: Front end**

`Show.vue` — add a reason dialog and an incomplete-submit confirmation. Add to `<script setup>`:

```js
import axios from 'axios'
const missing = ref([])
const reasonFor = ref(null)      // 'unlock' | 'return'
const reason = ref('')
const reasonError = ref('')

async function submitPacket(acknowledge = false) {
  busy.value = true
  try {
    await axios.post(route('scm.packets.submit', props.packet.id), { acknowledge_incomplete: acknowledge })
    router.reload({ preserveScroll: true })
  } catch (e) {
    if (e.response?.status === 422 && e.response.data?.missing) missing.value = e.response.data.missing
    else reasonError.value = e.response?.data?.message || 'Could not submit the packet.'
  } finally { busy.value = false }
}
async function sendReason() {
  reasonError.value = ''
  try {
    await axios.post(route(`scm.packets.${reasonFor.value}`, props.packet.id), { reason: reason.value })
    reasonFor.value = null; reason.value = ''
    router.reload({ preserveScroll: true })
  } catch (e) { reasonError.value = e.response?.data?.errors?.reason?.[0] || e.response?.data?.message || 'Failed.' }
}
```
In the action bar replace the Submit button with `@click="submitPacket(false)"` and add:

```vue
<button v-if="abilities.return" :class="ghost" @click="reasonFor = 'return'">Return to adviser</button>
<button v-if="abilities.unlock" :class="ghost" @click="reasonFor = 'unlock'">Unlock</button>
```
and below the action bar:

```vue
<div v-if="missing.length" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
  <div class="font-medium">{{ missing.length }} item(s) are still missing</div>
  <ul class="mt-1 list-disc pl-5"><li v-for="m in missing.slice(0, 8)" :key="m">{{ m }}</li><li v-if="missing.length > 8">…and {{ missing.length - 8 }} more</li></ul>
  <div class="mt-3 flex gap-2">
    <button :class="ghost" @click="missing = []">Keep editing</button>
    <button :class="primary" @click="submitPacket(true); missing = []">Submit anyway</button>
  </div>
</div>
<div v-if="reasonFor" class="rounded-xl border border-slate-200 bg-white p-4">
  <label class="text-sm font-medium text-slate-700">Reason ({{ reasonFor === 'unlock' ? 'recorded in the audit log' : 'sent to the adviser' }})</label>
  <textarea v-model="reason" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
  <p v-if="reasonError" class="mt-1 text-sm text-red-600">{{ reasonError }}</p>
  <div class="mt-2 flex gap-2"><button :class="ghost" @click="reasonFor = null">Cancel</button><button :class="primary" :disabled="!reason.trim()" @click="sendReason">Confirm</button></div>
</div>
```

`CommandCenter.vue` — lazily fill the matrix. Add:

```js
import { ref, onMounted } from 'vue'
import axios from 'axios'
const missing = ref({})            // packetId -> {narratives, ratings}
onMounted(async () => {            // sequential on purpose: each call builds a packet from live data
  for (const s of props.sections) {
    if (!s.packet) continue
    try { missing.value[s.packet.id] = (await axios.get(route('scm.packets.completeness', s.packet.id))).data } catch (e) { /* leave blank */ }
  }
})
```
and in each row, after the status chip:

```vue
<span v-if="s.packet && missing[s.packet.id]" class="text-xs"
  :class="missing[s.packet.id].narratives + missing[s.packet.id].ratings ? 'text-red-600' : 'text-emerald-600'">
  {{ missing[s.packet.id].narratives + missing[s.packet.id].ratings ? `${missing[s.packet.id].narratives} narrative(s), ${missing[s.packet.id].ratings} rating(s) missing` : 'Complete' }}
</span>
```

- [ ] **Step 5: Run to verify they pass** — `OTEL_SDK_DISABLED=true php artisan test --filter="ScmWorkflowTest|ScmPacketControllerTest|ScmPdfTest"` → PASS; `npm run build` → no errors.

- [ ] **Step 6: Commit**

```bash
git status --short && git branch --show-current
git add app/Services/SCM/ScmCompleteness.php app/Http/Controllers/SCM routes/scm.php resources/js/Pages/SCM tests/Feature/SCM/ScmWorkflowTest.php tests/Feature/SCM/ScmPacketControllerTest.php
git commit -m "feat(scm): completeness guard, return-to-draft, unlock and review matrix"
```

---

### Task 18: End-to-end verification and regression run

**Files:** none new — only fixes for what this task finds.

- [ ] **Step 1: Full SCM suite.** Run `OTEL_SDK_DISABLED=true php artisan test tests/Unit/SCM tests/Feature/SCM`. Expected: all PASS. If the shared `bugsaymis_test` DB is locked, poll `SHOW PROCESSLIST` and retry — never drop it.
- [ ] **Step 2: Neighbour regressions.** Run `OTEL_SDK_DISABLED=true php artisan test tests/Feature/HomeroomAttendance tests/Feature/ClassRecord tests/Feature/Learn`. Then `git diff --stat main..HEAD -- app/Services/HomeroomAttendance app/Services/ClassRecord app/Models/HomeroomAttendance app/Models/ClassRecord` must print nothing (this module only READS those modules).
- [ ] **Step 3: Seed dev.** `php artisan db:seed --class=SCMPermissionSeeder` and `--class=SCMSettingsSeeder`. Grant yourself `scm.config.manage` via the Roles UI if needed. In SCM Settings create the Grade 7 subject group from the Grade 7–8 workbook header (ADTECH 1, COM SCI 1, ENGLISH 1, EARTH SCI, FILIPINO 1, IS 1, MATH 1, PEHM 1, SOC SCI 1, VAL ED 1 — units from the school's program; mark the SMCT subjects as the user defines them).
- [ ] **Step 4: Walk it in the browser** (dev login is Google-only — never forge a session; if you cannot sign in, say so and stop at the tests). Generate a packet for a real dev section; open every tab; write one low-grade narrative and watch it autosave; fill the character rating grid; submit with and without "Submit anyway"; as a checker run check → lock → unlock (with reason) → return. Download the combined PDF and the Excel.
- [ ] **Step 5: Reconcile with a hand computation.** Pick one section and compare against the template logic by hand: SMCT, GWA (`TRUNC` 3 dp and 2 dp), Director's List membership (GWA ≤ 1.50 after truncation, ≤ 7 unexcused points), standing remark, perfect-attendance count, and the Class Profile counts. Any disagreement is a bug in the compute/source code, not in the template.
- [ ] **Step 6: Lint and build.** `vendor/bin/pint --test` if configured, otherwise the `lint` skill over the touched PHP files; `npm run build`.
- [ ] **Step 7: Report honestly.** List: branch, `git log --oneline main..HEAD`, test counts, what you saw in the browser, what you could NOT verify (PDF fidelity vs the template pages, real guidance data, prod subject-group definitions). Do not push or merge.

---

## Self-Review (spec coverage)

| Spec section | Task |
|---|---|
| §2 documents (13) | attendance docs T6, academic T7, behavior T8, tables/screen/PDF/Excel T9, T12, T15, T16 |
| §3 computation rules | T2 (pure, workbook-verified; Director's List 1.50 corrected), T4 (grades/attendance weights), T5 |
| §4 data model | T1 (+ deviations listed in the header) |
| §5 services | T2–T10, T15, T16 |
| §6 permissions & workflow | T3, T12, T17 |
| §7 UI | T11, T12, T13, T14, T17 |
| §8 edge cases | missing group/quarter dates (T5/T12), no data → null not 0 (T2/T4/T5, Review Focus 1), compliance subjects (T4/T5/T7), withdrawn students (T5/T10/T13), frozen = snapshot (T10/T15), adviser vs coordinator scope (T3) |
| §9 testing | TDD in every task; workbook fixtures in T2; shared `BuildsScmWorld` / `BuildsScmData` |
| Guidance (user request) | `ScmGuidanceSource` (T4), context in collector (T5) and view model (T10), `scm.guidance.context` gate (T3/T12), "Insert referral" helper (T13); contents never read |
| Execution order vs spec §10 phasing | Phase 1–2 value is available after T12 (all computed documents visible); T13–T14 add authoring; T15–T16 add output; T17 the review workflow. Each task commits independently. |

**Still to confirm with the user during execution (none blocks starting):** that `max_unexcused` (7) applies to the Director's List as well as "Meeting the Standard" (the workbook note only states it for the latter); the SMCT subject membership per grade level (entered in Settings); whether the printed quarter grade is the running grade (assumed — matches the report card).
