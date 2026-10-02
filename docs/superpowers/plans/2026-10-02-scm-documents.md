# SCM Documents Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Generate, review, freeze and print the quarterly Scholarship Committee Meeting (SCM) documents per section (Grade 7–12), with PDF + Excel export, from data already in BugSayMis plus adviser-authored narratives and character ratings.

**Architecture:** A per-section/per-quarter `ScmPacket` (draft → submitted → checked → locked). Pure computation lives in `ScmComputeService`; read-only source classes (`ScmGradeSource`, `ScmAttendanceSource`, `ScmDisciplineSource`) feed `ScmDataCollector`; three document-builder classes turn collected data into per-document view models; PDF (mPDF + Blade views) and Excel (PhpSpreadsheet) render those view models. Submit freezes the view models into `scm_packets.snapshot`; submitted/checked/locked packets render only from the snapshot.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (`<script setup>`, plain JS), Tailwind 3, Heroicons 2, mPDF 8, PhpSpreadsheet, Chart.js, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-10-02-scm-documents-design.md`

**Deviations from the spec (decided while reading the code; all simplify):**
1. Roster comes from `student_enrollments` via `Homeroom RosterService::studentsForSection()` (the canonical source; the spec's `section_students` mention is superseded — see memory `project_section_students_mirror`).
2. One `scm_subject_groups` row per (school year, level, strand) holds all subjects as `scm_subject_group_items` with an `in_smct` flag and `patterns` (pipe-separated, case-insensitive `subject_name` contains-match, so a "Science Core" slot matches Biology/Chemistry/Physics per student). This replaces the spec's separate smct/gwa group kinds.
3. Tardy/cutting/absence deduction weights come from the existing `AttendanceSetting::deductionPoints()` (0.2 / 0.5 / 1.0) — not duplicated in `scm_standing_rules`.
4. `scm_signatories` is a flat role table (no effective dating); names are snapshotted into the packet at submit.
5. Guidance: `GuidanceSessionReport` has no `student_id`, so only Discipline cases and Health `Consultation` rows (which have `student_id`) are shown as per-student context hints. Guidance linkage is an open item.
6. Section scope uses `AdvisoryScheduleScopeService::sectionIds()` (Designations), not the legacy `Section::adviser` column.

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
- Defaults: Director's List GWA ≤ 2.25 and unexcused points ≤ 7; low grade = numeric grade ≥ 2.75; SMCT-low threshold 2.25 (to be confirmed); Probationary at 8; Termination at 13.
- Template tardy/cutting/absence weights: 0.2 / 0.5 / 1.0 (from `AttendanceSetting`).

## Review Focus

1. A student with a missing subject grade (no class-record row / null score) must yield `null` SMCT/GWA, show "INC"/blank, never `0`, and never qualify for the Director's List.
2. Compliance-mode class records (`GradingOption::grading_mode === 'compliance'`, e.g. Values Ed.) must be excluded from SMCT/GWA and displayed as "Comp".
3. Withdrawn/transferred students (not `active()` in `student_enrollments`) must not appear on the roster; a packet refresh in draft must drop them without deleting their narratives (narratives are kept but not rendered).
4. An adviser must never read or write another section's packet (UI hides it, but the controller must 403 on direct URLs); a grade-wide coordinator/view-all user must be read-only.
5. After submit, changing class-record or attendance data must not alter the packet output; unlock by Administrator re-opens it as draft with live data.

---

## File Structure

**Migrations** (`database/migrations/`)
- `2026_10_02_100000_create_scm_config_tables.php` — subject groups/items, standing rules, signatories.
- `2026_10_02_100100_create_scm_packet_tables.php` — packets, character ratings, narratives.

**Models** (`app/Models/SCM/`): `ScmPacket`, `ScmSubjectGroup`, `ScmSubjectGroupItem`, `ScmStandingRule`, `ScmSignatory`, `ScmCharacterRating`, `ScmNarrative`.

**Services** (`app/Services/SCM/`)
- `ScmRules.php` — value object of thresholds for a school year.
- `ScmComputeService.php` — pure computation.
- `ScmAccess.php` — section scope + role checks.
- `ScmGradeSource.php`, `ScmAttendanceSource.php`, `ScmDisciplineSource.php` — read-only DB sources.
- `ScmDataCollector.php` — assembles the normalized `$data` array.
- `Documents/AttendanceDocuments.php`, `Documents/AcademicDocuments.php`, `Documents/BehaviorDocuments.php` — per-document view models.
- `ScmPacketService.php` — generate/refresh/submit/check/lock/unlock + `viewModel()`.
- `ScmPdfService.php`, `ScmExcelService.php`.

**HTTP** (`app/Http/Controllers/SCM/`): `CommandCenterController`, `PacketController`, `NarrativeController`, `CharacterRatingController`, `SettingsController`, `ExportController`. Routes in `routes/scm.php` (required from `routes/web.php`).

**Seeder:** `database/seeders/SCMPermissionSeeder.php`.

**Views (PDF):** `resources/views/scm/_layout.blade.php`, one partial per document `resources/views/scm/docs/{key}.blade.php`, `resources/views/scm/packet.blade.php`.

**Frontend** (`resources/js/Pages/SCM/`): `CommandCenter.vue`, `Packet/Show.vue`, `Settings.vue`, components under `resources/js/Pages/SCM/components/` (`DocTable.vue`, `NarrativeEditor.vue`, `CharacterGrid.vue`, `StatusStepper.vue`, `AttendanceChart.vue`). Sidebar entry in `resources/js/Layouts/navigation.js`.

**Tests:** `tests/Unit/SCM/ScmComputeServiceTest.php`, `tests/Feature/SCM/*.php`.

---

## Phase 1 — Foundation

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

`ScmSubjectGroup.php` (hasMany `items()` ordered by `sort`), `ScmSubjectGroupItem.php` (casts `weight` => `float`, `in_smct` => `boolean`; `patternList(): array` returns `array_filter(array_map('trim', explode('|', $this->patterns)))`), `ScmStandingRule.php` (`$fillable = ['school_year_id','key','value']`, cast `value` => `float`), `ScmSignatory.php` (`$fillable = ['role_key','display_name','title','user_id','sort']`), `ScmCharacterRating.php` (`$fillable = ['packet_id','student_id','trait','indicator','rating']`), `ScmNarrative.php` (`$fillable = ['packet_id','student_id','kind','subject_key','fields','updated_by']`, cast `fields` => `array`). Each is a plain Eloquent model with `protected $table` set to its table name. Write them in full — each is ~15 lines following `ScmPacket`'s style.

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
  - `qualifiesDirectorsList(?float $gwa, float $unexcusedPoints, ScmRules $r): bool`.
  - `isLowGrade(?float $grade, ScmRules $r): bool`; `isBelowStandard(?float $gwa, ScmRules $r): bool` (GWA > 2.25).
  - `characterTraitSummary(array $ratings): array{E:int,VG:int,NI:int,mode:?string}` — mode ties resolve in order E, VG, NI (Excel `MATCH(MAX(),…,0)`); `null` mode when no ratings.
  - `characterOverall(array $traitModes): array` (same shape over the modes of traits A–G).
  - `percent(int $part, int $whole): float` (0 when `$whole === 0`).

Fixtures below come from the Grade 11 – Mercury workbook (`SoG G11`): student 1 grades Science 1.75, Res2 1.25, Math5 2.0, Elective 1.25, English 1.5, Filipino 1.5, SocSci 1.75 → SMCT 1.5, GWA 1.526 (display 1.52); student 2 → SMCT 1.539, GWA 1.553.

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

    public function test_directors_list_requires_gwa_and_attendance(): void
    {
        $this->assertTrue($this->c->qualifiesDirectorsList(2.25, 7, $this->rules));
        $this->assertFalse($this->c->qualifiesDirectorsList(2.26, 0, $this->rules));
        $this->assertFalse($this->c->qualifiesDirectorsList(1.5, 7.2, $this->rules));
        $this->assertFalse($this->c->qualifiesDirectorsList(null, 0, $this->rules));
    }

    public function test_low_grade_is_numerically_at_or_above_threshold(): void
    {
        $this->assertTrue($this->c->isLowGrade(2.75, $this->rules));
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
        'directors_list_gwa' => 2.25,
        'directors_list_max_unexcused' => 7.0,
        'low_grade_threshold' => 2.75,
        'smct_low_threshold' => 2.25,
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
            && $gwa <= $rules->get('directors_list_gwa')
            && $unexcusedPoints <= $rules->get('directors_list_max_unexcused');
    }

    public function isLowGrade(?float $grade, ScmRules $rules): bool
    {
        return $grade !== null && $grade >= $rules->get('low_grade_threshold');
    }

    public function isBelowStandard(?float $gwa, ScmRules $rules): bool
    {
        return $gwa !== null && $gwa > $rules->get('directors_list_gwa');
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
Expected: PASS (10 tests).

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
- Test: `tests/Feature/SCM/ScmAccessTest.php`

**Interfaces:**
- Consumes: `App\Services\HomeroomAttendance\RosterService::currentSchoolYear(): SchoolYear`, `::currentAcademicTerm(SchoolYear): AcademicTerm`, `::scopedSectionIds(User, int $termId): array`; `User::hasPermission()`, `isSuperAdmin()`.
- Produces:
  - Permissions: `scm.packet.view`, `scm.packet.view-all`, `scm.packet.edit`, `scm.packet.submit`, `scm.packet.check`, `scm.packet.lock`, `scm.packet.unlock`, `scm.character.edit`, `scm.config.manage`.
  - `ScmAccess::canViewSection(User $u, int $sectionId): bool` (view-all, or `scm.packet.view` AND section in adviser scope).
  - `ScmAccess::canEditSection(User $u, int $sectionId): bool` (`scm.packet.edit` AND own section; view-all alone does NOT grant edit; super admin yes).
  - `ScmAccess::visibleSectionIds(User $u): ?array` (`null` = all).

- [ ] **Step 1: Write the failing test** — model it on `tests/Feature/HomeroomAttendance/MyAdvisoryTest.php` (copy its `setUp` building SY/term and its adviser-designation helper). Cases: (a) an adviser with `scm.packet.edit` can edit only own section (assert `canEditSection` true for own, false for other); (b) a user with only `scm.packet.view-all` can view any section and edit none; (c) a super admin can do both; (d) `visibleSectionIds` returns `null` for view-all and the scoped list for an adviser.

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
    ];

    private const ROLE_MAP = [
        'Faculty' => ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit', 'scm.character.edit'],
        'Registrar' => ['scm.packet.view-all'],
        'CID Chief' => ['scm.packet.view-all'],
        'Administrator' => ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock', 'scm.config.manage'],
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
use App\Services\HomeroomAttendance\RosterService;

class ScmAccess
{
    public function __construct(private RosterService $roster)
    {
    }

    public function visibleSectionIds(User $user): ?array
    {
        if ($user->isSuperAdmin() || $user->hasPermission('scm.packet.view-all')) {
            return null;
        }
        if (! $user->hasPermission('scm.packet.view')) {
            return [];
        }

        return $this->ownSectionIds($user);
    }

    public function canViewSection(User $user, int $sectionId): bool
    {
        $ids = $this->visibleSectionIds($user);

        return $ids === null || in_array($sectionId, $ids, true);
    }

    public function canEditSection(User $user, int $sectionId): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->hasPermission('scm.packet.edit')
            && in_array($sectionId, $this->ownSectionIds($user), true);
    }

    /** @return list<int> */
    private function ownSectionIds(User $user): array
    {
        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        return array_map('intval', $this->roster->scopedSectionIds($user, $term->id));
    }
}
```

- [ ] **Step 4: Run seeder in dev and the test**

Run: `php artisan db:seed --class=SCMPermissionSeeder`, then `OTEL_SDK_DISABLED=true php artisan test --filter=ScmAccessTest` — Expected: PASS.

- [ ] **Step 5: Commit** — `git add database/seeders/SCMPermissionSeeder.php app/Services/SCM/ScmAccess.php tests/Feature/SCM/ScmAccessTest.php && git commit -m "feat(scm): permissions seeder and section-scoped access service"`

---

### Task 4: Data sources — grades, attendance, discipline/health context

**Files:**
- Create: `app/Services/SCM/ScmGradeSource.php`, `ScmAttendanceSource.php`, `ScmDisciplineSource.php`
- Test: `tests/Feature/SCM/ScmAttendanceSourceTest.php`, `tests/Feature/SCM/ScmGradeSourceTest.php`

**Interfaces:**
- Consumes: `GradeComputationService::computeFullClassRecord()`, `StanineLookup`, `ClassRecord`, `ClassRecordQuarter`, `AttendanceSetting::deductionPoints()`, `AttendanceRecord`/`AttendanceDate`, `DisciplineCase`, `Consultation`.
- Produces:
  - `ScmGradeSource::forSection(int $sectionId, int $schoolYearId, int $quarter, array $items): array` where `$items` is the list of `ScmSubjectGroupItem` rows → returns `array<int $studentId, array<string $itemLabel, array{grade:?float, subject:?string, compliance:bool}>>`. Quarter grade = the **running grade** (same rolling formula as the report card: Q1 = GE; Qn = floor3(GE·2/3 + prev·1/3)); compliance-mode records yield `compliance:true, grade:null`.
  - `ScmAttendanceSource::forSection(int $sectionId, array $studentIds, string $start, string $end): array` → `array<int $studentId, array<string 'Y-m', array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int,points:float}>>`. `points = UT·tardy + UCC·cutting + UA·absence` using `AttendanceSetting::deductionPoints()`. Absent+`n_a` counts as unexcused (same as `MonthlyReportService`). Cutting = `class_record_attendance_records.status='cut_class'` split by `excused_status`, plus the "suspected" absent-while-present-in-homeroom rows (always unexcused), de-duplicated by record id.
  - `ScmDisciplineSource::casesForSection(int $sectionId, array $studentIds, string $start, string $end): array` → `array<int $studentId, list<array{case_no,offense,date,status,sanction,resolution,interventions}>>`; `contextCounts(array $studentIds, string $start, string $end): array<int, array{discipline:int, clinic:int}>`.

- [ ] **Step 1: Write the failing attendance test**

```php
// tests/Feature/SCM/ScmAttendanceSourceTest.php
// Arrange: SY + Section + Student; AttendanceDate rows for 2026-07-06..2026-07-10 for the section;
// AttendanceRecord: one 'tardy' excused_status 'excused', two 'tardy' 'unexcused', one 'absent' 'unexcused',
// one 'absent' 'excused'; no class-record rows.
// Act:   $out = app(ScmAttendanceSource::class)->forSection($section->id, [$student->id], '2026-07-01', '2026-07-31');
// Assert:
//   $out[$student->id]['2026-07'] === ['ET'=>1,'UT'=>2,'ECC'=>0,'UCC'=>0,'EA'=>1,'UA'=>1,'inc_uniform'=>0,'points'=>1.4]
//   (2×0.2 + 1×1.0 = 1.4)
// Also assert a student with no records returns an empty month map (not missing key errors): $out[$other] ?? [] === [].
```
Write this test out in full using `AttendanceDate::create([...])` / `AttendanceRecord::create([...])` (fillable fields are listed in the model; `taken_by` may be null-safe — check the migration and supply a user if required).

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
}
```

- [ ] **Step 4: Run attendance test to verify it passes** — PASS.

- [ ] **Step 5: Write failing grade-source test, then implement `ScmGradeSource`**

Test arranges: one `ClassRecord` (subject_name `"Math 5"`, section, SY, numeric `GradingOption` with one category weight 1.0), a `ClassRecordQuarter` for quarter 1 with one assessment (max 50), one `ClassRecordStudent` (student_id = student) with a score of 45, and `StanineLookup` rows (copy a minimal lookup the way `tests/Feature/ClassRecord/*` does — find the existing factory/seed helper with `grep -rn "StanineLookup" tests`). Item `['label'=>'MATH 5','patterns'=>'math 5']`. Assert result `[$student->id]['MATH 5']['grade']` equals the GE the grader returns for 90% and `['subject']` equals `"Math 5"`; a second case with a `grading_mode='compliance'` option asserts `compliance === true` and `grade === null`; a third with no matching record asserts the label key is absent (collector treats absent as missing).

Implementation outline (write in full):

```php
public function forSection(int $sectionId, int $schoolYearId, int $quarter, array $items): array
{
    $stanine = StanineLookup::orderByDesc('percentage')->get()->toArray();
    $records = ClassRecord::with('gradingOption.categories')
        ->where('section_id', $sectionId)->where('school_year_id', $schoolYearId)
        ->whereNull('archived_at')->get();

    $out = [];
    foreach ($records as $record) {
        $item = $this->matchItem($items, (string) $record->subject_name);
        if (! $item) {
            continue;
        }
        $compliance = $record->gradingOption?->isCompliance() ?? false; // grading_mode === 'compliance' (GradingOption.php:37 is the helper — use its real name)
        $running = $this->runningGrades($record, $quarter, $stanine); // array<studentId, ?float>
        foreach ($running as $studentId => $grade) {
            // First match wins when several records fit a multi-pattern slot (documented limitation).
            $out[$studentId][$item->label] ??= [
                'grade' => $compliance ? null : $grade,
                'subject' => $record->subject_name,
                'compliance' => $compliance,
            ];
        }
    }

    return $out;
}
```

`runningGrades()` loops quarters `1..$quarter`, loading `ClassRecordQuarter` with `['assessments.gradingCategory','students.scores']`, and for each `students` row computes the single-quarter GE exactly like `StudentTranscriptService::computeSingleQuarterGE` (lines 224–262: build `$categories` from `gradingOption->categories` + `$quarter->assessments`, build scores map from `$studentRow->scores` keyed by `class_record_assessment_id`, call `computeFullClassRecord` with `quarter=>1`, read `runningGrade`), then applies the rolling formula `floor((ge·2/3 + prev·1/3)·1000)/1000` (lines 183–190). Skip inactive rows (`is_active = false`). `matchItem()` does a case-insensitive `str_contains` against each `patternList()` entry. **Before writing, open `app/Models/ClassRecord/GradingOption.php:30-40` and use the real compliance helper method name.**

- [ ] **Step 6: Implement `ScmDisciplineSource`** — `casesForSection` queries `DisciplineCase` joined to `DisciplineOffense` (`offense_id`) where `student_id IN (...)` and `incident_date BETWEEN start AND end`, mapping to the shape in Interfaces (`offense` = `DisciplineOffense.title ?? nature_of_offense`). `contextCounts` returns per-student counts of those cases plus `Consultation` rows (`student_id`, `date_attended` in range). Add a feature test with one case inside and one outside the range asserting only the inside one is returned.

- [ ] **Step 7: Run all three source tests** — `OTEL_SDK_DISABLED=true php artisan test --filter="ScmAttendanceSourceTest|ScmGradeSourceTest|ScmDisciplineSourceTest"` — Expected: PASS.

- [ ] **Step 8: Commit** — `git add app/Services/SCM/ScmGradeSource.php app/Services/SCM/ScmAttendanceSource.php app/Services/SCM/ScmDisciplineSource.php tests/Feature/SCM/ScmAttendanceSourceTest.php tests/Feature/SCM/ScmGradeSourceTest.php tests/Feature/SCM/ScmDisciplineSourceTest.php && git commit -m "feat(scm): grade, attendance and discipline data sources"`

---

### Task 5: ScmDataCollector

**Files:**
- Create: `app/Services/SCM/ScmDataCollector.php`
- Test: `tests/Feature/SCM/ScmDataCollectorTest.php`

**Interfaces:**
- Consumes: Task 2 `ScmComputeService`, `ScmRules`; Task 4 sources; `RosterService::studentsForSection(int,int): Collection<Student>`; `SchoolYearQuarter` rows; `ScmSubjectGroup`.
- Produces: `ScmDataCollector::collect(ScmPacket $packet): array` returning

```php
[
  'meta' => ['section_id'=>int,'section'=>string,'level'=>int,'school_year'=>string,'quarter'=>int,
             'quarter_label'=>string,'quarter_start'=>'Y-m-d','quarter_end'=>'Y-m-d',
             'months'=>list<array{key:'Y-m',label:string}>,'adviser'=>?string],
  'rules'=> array<string,float>,
  'subjects'=> list<array{label:string,weight:float,in_smct:bool}>,
  'students'=> list<array{
      id:int,name:string,last:string,first:string,mi:string,sex:'M'|'F',
      scholar:?string,dormer:bool,
      grades: array<string,array{grade:?float,subject:?string,compliance:bool}>,
      smct:?float,gwa:?float,gwa_display:?float,
      months: array<string,array{ET:int,UT:int,ECC:int,UCC:int,EA:int,UA:int,inc_uniform:int,points:float}>,
      unexcused_points:float,perfect:bool,standing:string,
      cases: list<array>, context: array{discipline:int,clinic:int}
  }>,
]
```
Sex is normalized with `strtoupper(substr((string)$student->sex,0,1)) === 'M' ? 'M' : 'F'`. `scholar` is `students.schocat` mapped via contains-match ("Regional"→`Regional`, "City"→`City`, else null). `dormer` is truthy `students.dormer`. `perfect` = no ET/UT/ECC/UCC/EA/UA in any month of the quarter. `unexcused_points` = Σ month `points`. `name` = `"LAST, First M."`. Throws `DomainException('No subject group configured for Grade X')` (caught by the controller → 422 with a pointer to Settings) if no `ScmSubjectGroup` matches `(school_year_id, level_id [, strand])`.

- [ ] **Step 1: Write the failing test** — build SY (`is_current`), a `SchoolYearQuarter` Q1 (2026-07-01 → 2026-10-02), a `Section` (`levelid=7`), two enrolled students (`StudentEnrollment` active), one `ScmSubjectGroup` + two items, one `ClassRecord` + quarter + scores for one student only, attendance rows as in Task 4. Assert: roster size 2; student with grades has non-null `gwa` only if every weighted slot is present (here, only one subject configured → compute accordingly), the student with no class-record row has `gwa === null`; `perfect` true for the student with no attendance rows; withdrawn enrollment (`status` not active) excluded; throws `DomainException` when no group exists.

- [ ] **Step 2: Run to verify it fails** — FAIL.

- [ ] **Step 3: Implement** `ScmDataCollector` — constructor-inject `RosterService`, `ScmGradeSource`, `ScmAttendanceSource`, `ScmDisciplineSource`, `ScmComputeService`. Steps inside `collect()`: load section/SY/quarter; resolve the group (`where('level_id', $section->levelid)->where(fn ($q) => $q->where('strand', $section->strand)->orWhereNull('strand'))->orderByRaw('strand IS NULL')->first()` — SY-specific strand match wins); `months` = month keys from quarter start to end (use `CarbonPeriod::create($start->copy()->startOfMonth(), '1 month', $end)`); roster via `RosterService::studentsForSection`; grades via `ScmGradeSource` using `$group->items`; for each student build `weights`/`grades` arrays keyed by item label (`compliance` items are excluded from both) and call `weightedAverage` for SMCT (items with `in_smct`) and GWA (all numeric items); attendance via `ScmAttendanceSource`; `standing` via `ScmComputeService::standing`; cases/context via `ScmDisciplineSource`. Adviser name via `AdvisoryScheduleScopeService::adviserNamesBySection($termId, [$sectionId])` formatted with `PersonNameFormatter`.

- [ ] **Step 4: Run to verify it passes** — PASS.

- [ ] **Step 5: Commit** — `git add app/Services/SCM/ScmDataCollector.php tests/Feature/SCM/ScmDataCollectorTest.php && git commit -m "feat(scm): data collector assembling per-section quarter data"`

---

### Task 6: Attendance document builders

**Files:**
- Create: `app/Services/SCM/Documents/AttendanceDocuments.php`
- Test: `tests/Unit/SCM/AttendanceDocumentsTest.php`

**Interfaces:**
- Consumes: the collector array (Task 5 shape) and `ScmComputeService`.
- Produces (all pure, take `array $data`, return arrays; keys documented here are the contract for PDF/Excel/Vue):
  - `classProfile(array $data): array` → `['total'=>int,'rows'=>list<array{label,male,female,total,pct,note?}>]` mirroring ClassPro rows: Director's List (+ City/Regional split), Meeting the Standard, GWA lower than 2.25 (+ split), Low Grades count, Perfect Attendance, Tardies/Cutting/Absences each Excused and Unexcused (count of **students** with ≥1 incident of that kind), and Exceeded allowable absences (`standing === 'Termination'`).
  - `attendanceGraph(array $data): array` → `['months'=>[...labels], 'series'=>['Perfect Attendance'=>[...],'Tardies'=>[...],'Cutting Class'=>[...],'Absences'=>[...]]]` (counts of students per month; a student counts in "Perfect Attendance" for a month if that month has no ET/UT/ECC/UCC/EA/UA).
  - `attendanceInfraction(array $data, array $reasons): array` → `['summary'=>[Unexcused Tardies, Unexcused Absences, Unexcused Cutting Class: {students,pct}],'reasons'=>['tardies'=>list<{reason,count,pct}>,'absences'=>…,'cutting'=>…]]`; `$reasons` is supplied by the collector's `reasonsFor()` (see step 3).
  - `attendanceSummary(array $data): array` → per-student per-month codes: `['males'=>list,'females'=>list]` rows `{name, months: array<key, {T:int,CC:int,A:int,perfect:bool}>, totals}` plus the M/F "Summary of students with T/CC/A" block.
  - `unexcusedSummary(array $data): array` → `['males'=>list<{no,name,months:{key:float},total:float,remark:string}>,'females'=>…,'legend'=>…]`.

- [ ] **Step 1: Write the failing tests** using a hand-built `$data` array with 4 students (2 M, 2 F) and months `2026-07..2026-09`; assert for `classProfile`: with student A having `UT=1` in July → "Tardies — Unexcused" male count 1, pct `1/4`; `perfect` counts only students with zero incidents; `unexcusedSummary` remark for a student with 8.4 points is `Probationary` and monthly cell shows the month's `points`. Add a test that a student with `gwa=null` is counted in neither "meeting the standard" nor "lower than 2.25" (excluded, listed under `incomplete`).

- [ ] **Step 2: Run** — FAIL. 

- [ ] **Step 3: Implement** the five methods (each ≤ 40 lines) using only the collector fields and `ScmComputeService::percent`. Reasons: add `ScmAttendanceSource::reasonsForSection(int $sectionId, string $start, string $end): array{tardies:array<string,int>,absences:array<string,int>,cutting:array<string,int>}` which tallies non-empty `homeroom_attendance_records.remarks` (status tardy→tardies, absent→absences) and `cut_class` row `remarks` (cutting) that are unexcused, lowercased-trimmed and counted by frequency; add one test in `ScmAttendanceSourceTest` (remarks "overslept" ×2, "traffic" ×1 → `['overslept'=>2,'traffic'=>1]`). The collector exposes this under `$data['reasons']`.

- [ ] **Step 4: Run** — PASS (`--filter="AttendanceDocumentsTest|ScmAttendanceSourceTest"`).

- [ ] **Step 5: Commit** — `git add app/Services/SCM/Documents/AttendanceDocuments.php app/Services/SCM/ScmAttendanceSource.php app/Services/SCM/ScmDataCollector.php tests/Unit/SCM/AttendanceDocumentsTest.php tests/Feature/SCM/ScmAttendanceSourceTest.php && git commit -m "feat(scm): attendance document view models"`

---

### Task 7: ScmPacketService (generate, snapshot, workflow)

**Files:**
- Create: `app/Services/SCM/ScmPacketService.php`
- Test: `tests/Feature/SCM/ScmPacketServiceTest.php`

**Interfaces:**
- Consumes: Task 5 collector, Task 6 (+ later Task 9/12) document builders.
- Produces:
  - `generate(int $sectionId, int $schoolYearId, int $quarter): ScmPacket` (`firstOrCreate`, status `draft`).
  - `viewModel(ScmPacket $packet): array` — `['meta'=>…,'documents'=>array<docKey, array>,'signatories'=>…]`; for a frozen packet returns `$packet->snapshot` untouched; for a draft builds live from the collector + builders + narratives/ratings.
  - `submit(ScmPacket $p, int $userId): ScmPacket` — draft only; stores `snapshot = viewModel(live)`, `snapshot_at`, status `submitted`.
  - `check(ScmPacket, int $userId)` (submitted → checked), `lock(ScmPacket, int $userId)` (checked → locked), `unlock(ScmPacket, int $userId)` (locked → draft, clears `snapshot`/stamps).
  - Every illegal transition `abort(422, '…')`; every transition writes an `AuditLogger` entry (look at an existing call, e.g. `grep -rn "AuditLogger::" app/Services | head -3`, and mirror its signature).
  - Document keys: `class_profile, attendance_graph, attendance_infraction, attendance_summary, unexcused_summary, grading_sheet, directors_list, low_grade_summary, low_grade_report, smct_gwa_summary, anecdotal_report, academic_behavior_summary, character_rating`. Builders for keys not yet implemented are registered as they are built in later tasks (`documentBuilders()` returns only implemented keys).

- [ ] **Step 1: Write failing tests**: (a) `generate` is idempotent (second call returns same id); (b) `submit` freezes: after submit, mutate a `ClassRecordScore`/attendance row and assert `viewModel()` is byte-identical to the stored snapshot; (c) illegal transitions 422 (`check` on a draft, `lock` on a submitted); (d) `unlock` returns to draft and clears snapshot; (e) signatory names present in the snapshot match the `scm_signatories` rows at submit time even if the rows change afterwards.

- [ ] **Step 2: Run** — FAIL.

- [ ] **Step 3: Implement** with `DB::transaction` around each transition; `snapshot` is the full `viewModel` array (it already casts to JSON via the model cast). Signatories: read `ScmSignatory::orderBy('sort')->get()` into `['role_key'=>…, 'name'=>…, 'title'=>…]` and inject into the view model (+ the adviser from `meta.adviser`).

- [ ] **Step 4: Run** — PASS.

- [ ] **Step 5: Commit** — `git add app/Services/SCM/ScmPacketService.php tests/Feature/SCM/ScmPacketServiceTest.php && git commit -m "feat(scm): packet service with snapshot-on-submit workflow"`

---

### Task 8: Settings backend + UI (subject groups, rules, signatories)

**Files:**
- Create: `app/Http/Controllers/SCM/SettingsController.php`, `routes/scm.php`
- Modify: `routes/web.php` (add `require __DIR__.'/scm.php';` next to the homeroom-attendance require at line ~3101)
- Create: `resources/js/Pages/SCM/Settings.vue`
- Test: `tests/Feature/SCM/ScmSettingsTest.php`

**Interfaces:**
- Produces routes (all under `auth` + `permission:scm.config.manage`, prefix `scm/settings`, name `scm.settings.*`): `GET /` `index`, `POST /groups` `groups.store`, `PUT /groups/{group}` `groups.update` (accepts `items[]` with `label, patterns, weight, in_smct, sort`; replaces the items atomically), `DELETE /groups/{group}`, `POST /groups/copy-forward` (copies the previous SY's groups into the current SY), `PUT /rules` `rules.update` (`school_year_id` + the six `ScmRules::DEFAULTS` keys), `PUT /signatories` `signatories.update` (full list replace).
- `index` props: `groups` (with items), `levels` (7–12), `strands` (distinct `sections.strand`), `rules`, `signatories`, `schoolYear`.

- [ ] **Step 1: Write failing feature tests**: non-permitted user gets 403; permitted user can create a group with items and the rows persist with `sort` order; updating replaces items; invalid `weight` (≤ 0) → 422; `rules.update` upserts `scm_standing_rules` rows; `copy-forward` copies groups+items from the previous school year and is idempotent (no duplicates on second call).

- [ ] **Step 2: Run** — FAIL.

- [ ] **Step 3: Implement** the controller (`$request->validate`, `DB::transaction`, `back()->with('success', …)`) and `routes/scm.php`:

```php
<?php

use App\Http\Controllers\SCM\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('scm')->name('scm.')->group(function () {
    Route::middleware('permission:scm.config.manage')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::post('/groups', [SettingsController::class, 'storeGroup'])->name('groups.store');
        Route::put('/groups/{group}', [SettingsController::class, 'updateGroup'])->name('groups.update');
        Route::delete('/groups/{group}', [SettingsController::class, 'destroyGroup'])->name('groups.destroy');
        Route::post('/groups/copy-forward', [SettingsController::class, 'copyForward'])->name('groups.copy-forward');
        Route::put('/rules', [SettingsController::class, 'updateRules'])->name('rules.update');
        Route::put('/signatories', [SettingsController::class, 'updateSignatories'])->name('signatories.update');
    });
});
```

Controller `index` returns `Inertia::render('SCM/Settings', [...])`.

- [ ] **Step 4: Build `Settings.vue`** — `AdminLayout`, three sections (Subject Groups, Standing Rules, Signatories). Follow CLAUDE.md Tailwind conventions (inputs `rounded-lg border border-slate-200 …`, primary button `bg-indigo-600 …`, headers `text-xs font-semibold text-slate-500 uppercase tracking-wide`). Subject Groups: grade-level tabs 7–12, a table of items (label, patterns, weight, SMCT checkbox, drag-free up/down sort buttons), "Copy from last school year" button. Use `router.put(route('scm.settings.groups.update', group.id), { items }, { preserveScroll: true })`. Rules: six numeric inputs with units hints. Signatories: ordered list of `{role_key, display_name, title}` rows.

- [ ] **Step 5: Run tests; load `/scm/settings` in the dev browser (`http://localhost:8080`) and confirm it renders (dev login is Google-only — never forge a session; if you cannot sign in, say so and verify via the feature test only).** — `OTEL_SDK_DISABLED=true php artisan test --filter=ScmSettingsTest` → PASS.

- [ ] **Step 6: Seed defaults** — add `database/seeders/SCMSettingsSeeder.php` seeding the default rules (global row) and the 9 signatory roles (`registrar, acid_aa, acid_sa, ssd_chief, cid_chief, campus_director, homeroom_coordinator, student_conduct_officer, sco_chair`) with `display_name` from the template (e.g. `MARIFE D. MALLONGA` for Registrar) and `title` text; it uses `updateOrCreate` so re-running is safe.

- [ ] **Step 7: Commit** — `git add app/Http/Controllers/SCM/SettingsController.php routes/scm.php routes/web.php resources/js/Pages/SCM/Settings.vue database/seeders/SCMSettingsSeeder.php tests/Feature/SCM/ScmSettingsTest.php && git commit -m "feat(scm): settings for subject groups, standing rules and signatories"`

---

### Task 9: Command Center + Packet workspace shell (first documents visible)

**Files:**
- Create: `app/Http/Controllers/SCM/CommandCenterController.php`, `PacketController.php`
- Modify: `routes/scm.php`, `resources/js/Layouts/navigation.js` (add a "SCM Documents" entry near the homeroom-attendance entries at ~line 1561; permissions `['scm.packet.view','scm.packet.view-all']`)
- Create: `resources/js/Pages/SCM/CommandCenter.vue`, `resources/js/Pages/SCM/Packet/Show.vue`, `resources/js/Pages/SCM/components/StatusStepper.vue`, `DocTable.vue`, `AttendanceChart.vue`
- Test: `tests/Feature/SCM/ScmPacketControllerTest.php`

**Interfaces:**
- Consumes: `ScmAccess`, `ScmPacketService::generate/viewModel`, `SchoolYear`, `SchoolYearQuarter`, `Section`.
- Produces routes: `GET /scm` → `scm.index` (props: `schoolYears`, `schoolYear`, `quarter`, `sections` each `{id,name,level,packet:{id,status}|null,missing:{narratives:int,ratings:int}}`, `canGenerate`), `POST /scm/packets` → `scm.packets.store` (`section_id, school_year_id, quarter`; 403 unless `canEditSection` or `scm.packet.check`), `GET /scm/packets/{packet}` → `scm.packets.show` (props `packet`, `viewModel`, `abilities:{edit,submit,check,lock,unlock}`), `POST /scm/packets/{packet}/refresh` (draft only), `/submit`, `/check`, `/lock`, `/unlock`.
- Inertia payload for charts stays plain arrays.

- [ ] **Step 1: Write failing feature tests**: adviser sees only own section on index; GET another section's packet → 403; `store` for an own section creates a draft; view-all user can `show` but gets `abilities.edit === false`; `refresh` on a submitted packet → 422; the `DomainException` for a missing subject group is returned as a 422 with a message mentioning Settings.

- [ ] **Step 2: Run** — FAIL. 

- [ ] **Step 3: Implement controllers** (thin; all authorization through `ScmAccess` + permission checks via `$this->authorize` style used elsewhere, e.g. `abort_unless($access->canViewSection(...), 403)`), and routes (view routes under `permission:scm.packet.view|scm.packet.view-all`; workflow routes each with their own permission middleware).

- [ ] **Step 4: Build UI.** `CommandCenter.vue`: header with school-year and quarter selects (`router.get` with `preserveState`), a responsive section × status table (chips: Not started / Draft / Submitted / Checked / Locked using real status colors per the palette memory), counts of missing narratives, "Open" / "Generate" actions; grouped by grade level with sticky level headers. `Packet/Show.vue`: `StatusStepper` (draft → submitted → checked → locked) on top, role-aware action buttons, tab bar with one tab per implemented document key, each tab rendering `DocTable` (a generic table taking `columns` + `rows`) and for `attendance_graph` the `AttendanceChart` (Chart.js bar, month categories; import `chart.js/auto` as `Pages/Registrar/Analytics` does — check how it imports). Show a "Live data — last refreshed …" indicator for drafts and "Frozen snapshot — submitted …" for frozen packets.

- [ ] **Step 5: Verify** feature tests pass; run `npm run build` (container/host as the repo does; see the `build` skill) and confirm no build errors.

- [ ] **Step 6: Commit** — `git add app/Http/Controllers/SCM routes/scm.php resources/js/Layouts/navigation.js resources/js/Pages/SCM tests/Feature/SCM/ScmPacketControllerTest.php && git commit -m "feat(scm): command center and packet workspace with attendance documents"`

---

## Phase 2 — Academic documents

### Task 10: Academic document builders

**Files:**
- Create: `app/Services/SCM/Documents/AcademicDocuments.php`
- Modify: `app/Services/SCM/ScmPacketService.php` (register builders)
- Test: `tests/Unit/SCM/AcademicDocumentsTest.php`

**Interfaces:**
- Produces:
  - `gradingSheet(array $data): array` → `['columns'=>subjects+['SMCT AVERAGE','GWA','TRUNC'],'males'=>list<{no,name,cells:{label:{grade,subject,compliance}},smct,gwa,trunc}>,'females'=>…]` (`trunc = trunc(gwa,2)`).
  - `directorsList(array $data, ScmComputeService $c, ScmRules $r): array` → `['males'=>list<{no,name,scholar,average}>,'females'=>…,'count'=>['male','female'],'footer'=>'(Male - 7 , Female - 5)']`, ordered by average ascending (best first).
  - `lowGradeSummary(...)` → rows `{name,sex,subject,units,grade,smct,gwa,total_units}` for each subject with `isLowGrade`, plus `'footer'` counts of **distinct** students per sex.
  - `smctGwaSummary(...)` → students where `smct` > `smct_low_threshold` OR `isBelowStandard(gwa)`; rows pull `problem/actions_adviser/actions_teacher` from narratives kind `smct_gwa`.
  - `lowGradeReport(...)` → one entry per student×low-grade subject: `{name,subject,present_grade,previous_grade,breakdown:[],academic,behavioral,attendance,reasons,actions:{student,teacher,adviser,life_coach,dorm_manager}}` — `previous_grade` is the running grade of `quarter-1` (null for Q1); `breakdown` rows (`label`, `score/max`, `weighted`) are computed by `ScmGradeSource::breakdownFor(int $studentId, ClassRecord…)` — add that method here with a test asserting weights sum to the percentage used for the GE.

- [ ] **Step 1: Failing tests** with hand-built `$data` (G11 fixtures): `gradingSheet` TRUNC for GWA 1.526 is 1.52; `directorsList` excludes a student with 8 unexcused points and one with `gwa=null`; `lowGradeSummary` footer counts distinct students (one student with two low subjects counts once); `smctGwaSummary` includes a student whose GWA is 2.3 but SMCT 2.0.
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement.** **Step 4: Run** — PASS (`--filter=AcademicDocumentsTest`).
- [ ] **Step 5: Commit** — `git add app/Services/SCM/Documents/AcademicDocuments.php app/Services/SCM/ScmPacketService.php app/Services/SCM/ScmGradeSource.php tests/Unit/SCM/AcademicDocumentsTest.php && git commit -m "feat(scm): academic document view models"`

### Task 11: Narrative editing (backend + UI)

**Files:**
- Create: `app/Http/Controllers/SCM/NarrativeController.php`, `resources/js/Pages/SCM/components/NarrativeEditor.vue`
- Modify: `routes/scm.php`, `resources/js/Pages/SCM/Packet/Show.vue`
- Test: `tests/Feature/SCM/ScmNarrativeTest.php`

**Interfaces:**
- Produces: `PUT /scm/packets/{packet}/narratives` → `scm.packets.narratives.upsert` with JSON `{ student_id, kind (low_grade|anecdotal|smct_gwa), subject_key (''|string), fields: {…} }`. Validates `fields` keys against a per-kind whitelist (`low_grade`: `observable_academic, observable_behavioral, observable_attendance, reasons, actions_student, actions_teacher, actions_adviser, actions_life_coach, actions_dorm_manager`; `anecdotal`: `narrative, status`; `smct_gwa`: `problem, actions_adviser, actions_teacher`), each ≤ 4000 chars; `student_id` must belong to the packet's section roster (`RosterService::studentsForSection`) else 422.
- Authorization: `ScmAccess::canEditSection`; packet must not be frozen (422).

- [ ] **Step 1: Failing tests**: adviser upserts and updates (second call updates the same row, no duplicate); non-adviser 403; frozen packet 422; unknown field key 422; student not in section 422; a narrative for a withdrawn student is stored but not rendered in `viewModel` (Review Focus 3).
- [ ] **Step 2: Run** — FAIL. **Step 3: Implement** (`updateOrCreate` on the unique key; set `updated_by`; JSON response `{ok:true}` because the editor saves inline via axios JSON, no Inertia reload).
- [ ] **Step 4: UI** — `NarrativeEditor.vue`: per flagged student card with textareas bound to `fields`, debounced autosave (800 ms) via `axios.put(route(...), payload)`, "Saved ✓ / Saving… / Failed — retry" indicator (loud failure, not silent), character counters, and a "needs narrative" red dot when all fields are empty. Surface it inside the Low Grade Report, SMCT & GWA Summary and Anecdotal tabs.
- [ ] **Step 5: Run tests** — PASS. **Step 6: Commit** — `git add app/Http/Controllers/SCM/NarrativeController.php routes/scm.php resources/js/Pages/SCM tests/Feature/SCM/ScmNarrativeTest.php && git commit -m "feat(scm): inline narrative authoring with autosave"`

---

## Phase 3 — Behavior, Character Rating, exports

### Task 12: Behavior document builders (Anecdotal, Academic & Behavior) + Character Rating

**Files:**
- Create: `app/Services/SCM/Documents/BehaviorDocuments.php`
- Modify: `app/Services/SCM/ScmPacketService.php`
- Test: `tests/Unit/SCM/BehaviorDocumentsTest.php`

**Interfaces:**
- Produces:
  - `anecdotalReport(array $data): array` → students flagged by `smct`/`gwa` below standard (same predicate as `smctGwaSummary`) with `{name, smct, gwa, narrative, status}` from narratives kind `anecdotal`; `'none'=>true` when empty (renders "NONE").
  - `academicBehaviorSummary(array $data): array` → per student with discipline cases in the quarter: `{name, sex, nature_of_offense (distinct offense titles joined), frequency (case count), actions (case sanctions/interventions joined), status (worst-case status: filed|received|under_review|resolved ordered by severity of being unresolved first)}` plus the "Please refer to the SDO for this part" note and `footer` `(MALE - n , FEMALE - m)`.
  - `characterRating(array $data, ScmComputeService $c): array` → `['traits'=>[A..G with names],'males'=>list<{no,name,traits:{A:{ratings:[7],E,VG,NI,mode}…},summary:{mode_by_trait:{A..G},E,VG,NI,mode}}>,'females'=>…]` using `characterTraitSummary`/`characterOverall`. Trait names: A Integrity, B Industry and Resourcefulness, C School Rules and Regulations, D Cooperation, E Responsibility, F Respect for Others and Property, G Physical Well-being, Health Consciousness and Grooming.

- [ ] **Step 1–4:** failing tests (e.g. the Concha row `VG,VG,VG,E,E,VG,VG` → `E=2,VG=5,NI=0,mode=VG`; overall for traits all VG → mode VG; a student with no ratings yields `null` modes, not `VG`), implement, run, pass. **Step 5: Commit** — `git add app/Services/SCM/Documents/BehaviorDocuments.php app/Services/SCM/ScmPacketService.php tests/Unit/SCM/BehaviorDocumentsTest.php && git commit -m "feat(scm): behavior and character-rating view models"`

### Task 13: Character Rating entry (backend + grid UI)

**Files:**
- Create: `app/Http/Controllers/SCM/CharacterRatingController.php`, `resources/js/Pages/SCM/components/CharacterGrid.vue`
- Modify: `routes/scm.php`, `Packet/Show.vue`
- Test: `tests/Feature/SCM/ScmCharacterRatingTest.php`

**Interfaces:**
- Produces: `PUT /scm/packets/{packet}/character-ratings` → `scm.packets.ratings.upsert` with `{ student_id, ratings: { "A": ["VG","VG","E",null,…7], … "G": […] } }`; `null` deletes that cell. Validation: trait ∈ A–G, array length ≤ 7, rating ∈ E|VG|NI|null. `bulk-fill` action `POST …/character-ratings/fill` with `{ rating: 'VG', student_ids: [] }` sets every cell for chosen students (advisers typically default everyone to VG then adjust).
- Permission `scm.character.edit` + `canEditSection` + packet not frozen.

- [ ] **Step 1: Failing tests**: upsert persists 49 rows max; sending `null` removes a cell; invalid rating 422; frozen 403/422; non-owner 403; bulk fill sets only the requested students.
- [ ] **Step 2: Run** FAIL → **Step 3: Implement** (single transaction, `upsert` on the unique key) → **Step 4: UI** — `CharacterGrid.vue`: sticky student column, 7 trait groups × 7 indicator cells; each cell is a compact button cycling `· → VG → E → NI` on click, keyboard arrows between cells, row-level "Set all VG", live E/VG/NI/MODE columns computed client-side from the same ordering rule (mirror `characterTraitSummary`; add a small JS test or reuse by returning computed values from the server response and displaying those — prefer server values to avoid divergent logic), autosave per row with the same Saved/Failed indicator. **Step 5: Run** PASS. **Step 6: Commit** — `git add app/Http/Controllers/SCM/CharacterRatingController.php routes/scm.php resources/js/Pages/SCM tests/Feature/SCM/ScmCharacterRatingTest.php && git commit -m "feat(scm): character rating entry grid"`

### Task 14: PDF rendering (single documents + combined packet)

**Files:**
- Create: `app/Services/SCM/ScmPdfService.php`, `resources/views/scm/_layout.blade.php`, `resources/views/scm/packet.blade.php`, `resources/views/scm/docs/{class_profile,attendance_graph,attendance_infraction,attendance_summary,unexcused_summary,grading_sheet,directors_list,low_grade_summary,low_grade_report,smct_gwa_summary,anecdotal_report,academic_behavior_summary,character_rating}.blade.php`
- Create: `app/Http/Controllers/SCM/ExportController.php`; Modify: `routes/scm.php`
- Test: `tests/Feature/SCM/ScmPdfTest.php`

**Interfaces:**
- Produces: `ScmPdfService::render(array $viewModel, ?string $docKey = null): string` (PDF bytes; `null` = combined packet in canonical order). Routes: `GET /scm/packets/{packet}/pdf` (combined), `GET /scm/packets/{packet}/pdf/{docKey}` (single). Orientation per doc: portrait for class_profile, directors_list, anecdotal_report, low_grade_summary; landscape for grading_sheet, attendance_summary, unexcused_summary, character_rating, smct_gwa_summary, academic_behavior_summary, low_grade_report. mPDF `tempDir` = `sys_get_temp_dir()`; `Mpdf` with `format` `A4`/`A4-L`; combined mode uses `AddPageByArray(['orientation'=>…])` between documents.
- Layout: school header (campus name text, document title, "FIRST QUARTER", "S.Y. 2026 – 2027", section) in the template's formal style, black text, thin rules, no colors beyond grayscale; signature blocks driven by `viewModel['signatories']` + adviser, in the order and wording of each template sheet (Prepared by / Checked by rows; e.g. DL: Adviser + Registrar; LGReports: Homeroom Coordinator, ACID-SA, ACID-AA, SSD Chief, CID Chief, Campus Director).
- The attendance graph PDF embeds a server-rendered SVG bar chart (hand-built inline SVG in the Blade partial; do not rely on Chart.js in mPDF).
- Authorization: `ScmAccess::canViewSection`; the response sets `Content-Disposition: inline`.

- [ ] **Step 1: Failing tests**: each doc key returns bytes beginning with `%PDF`; combined PDF page count equals the sum for the implemented docs (use `smalot/pdfparser` only if already installed — otherwise assert `%PDF` and size > 5 KB); a student with a Unicode name (`Ñ`) renders without exception; 403 for a non-owner; a frozen packet renders from the snapshot even after the underlying data is deleted (delete the `ClassRecord` rows and re-render).
- [ ] **Step 2: Run** FAIL → **Step 3: Implement** service + views → **Step 4: Run** PASS. 
- [ ] **Step 5: Visual check** — render the G7 fixture packet to `$TMPDIR/scm-sample.pdf` and open each page image (e.g. `pdftoppm -png` if available) or the PDF itself; verify layout against the template sheets before committing. State plainly if you could not view it.
- [ ] **Step 6: Commit** — `git add app/Services/SCM/ScmPdfService.php resources/views/scm app/Http/Controllers/SCM/ExportController.php routes/scm.php tests/Feature/SCM/ScmPdfTest.php && git commit -m "feat(scm): PDF rendering for single documents and combined packet"`

### Task 15: Excel export

**Files:**
- Create: `app/Services/SCM/ScmExcelService.php`; Modify: `ExportController`, `routes/scm.php`
- Test: `tests/Feature/SCM/ScmExcelTest.php`

**Interfaces:**
- Produces: `ScmExcelService::build(array $viewModel): string` (path to a temp `.xlsx` in `sys_get_temp_dir()`); route `GET /scm/packets/{packet}/xlsx` → download named `SCM_{Section}_Q{n}_{SY}.xlsx`. One worksheet per implemented document using the template sheet names (`ClassPro, AtGraph, AtInfra, SAPRep, SoUACT, SoG, DL, SoLG, LGReports, SoS(SMCT & GWA), AnecRep, SoS(Academic&Behavior), Concha`), the same column order as the templates, numeric cells as numbers (grades with `0.000` format, percents with `0.0%`), header rows bold, freeze panes under headers, auto column width, print setup (orientation + fit-to-width) per sheet. Sheet names ≤ 31 chars and must not contain `:\/?*[]` (sanitize).

- [ ] **Step 1: Failing tests**: load the generated file with `PhpSpreadsheet\IOFactory`; assert sheet names, that a known student's GWA cell is numeric `1.526`, that the DL sheet lists only qualifying students, and that the response has `Content-Disposition: attachment`; assert 403 for non-owner.
- [ ] **Step 2: Run** FAIL → **Step 3: Implement** → **Step 4: Run** PASS → **Step 5: Commit** — `git add app/Services/SCM/ScmExcelService.php app/Http/Controllers/SCM/ExportController.php routes/scm.php tests/Feature/SCM/ScmExcelTest.php && git commit -m "feat(scm): Excel export mirroring the template sheets"`

---

## Phase 4 — Review workflow polish

### Task 16: Coordinator matrix, review actions and audit trail

**Files:**
- Modify: `CommandCenterController`, `CommandCenter.vue`, `Packet/Show.vue`, `ScmPacketService`
- Test: `tests/Feature/SCM/ScmWorkflowTest.php`

**Interfaces:**
- Produces: Command Center columns for each document key showing ✓/– completion (computed: narrative-required docs complete when every flagged student has non-empty narrative fields; character rating complete when every student has 49 ratings; computed docs always ✓), a "Check" button for `scm.packet.check`, "Lock" for `scm.packet.lock`, "Unlock" (Administrator, requires a reason text ≤ 500 chars stored in the audit log), a returned-for-revision path: `POST /scm/packets/{packet}/return` (submitted/checked → draft, requires `reason`, notifies the adviser via `NotificationService` — mirror an existing use, `grep -rn "NotificationService" app/Services/HomeroomAttendance | head -3`).
- Submit guard: `submit` refuses (422, listing what is missing) when any flagged student lacks a narrative or the character rating grid is incomplete, unless the user passes `acknowledge_incomplete=true` (adviser must tick "Submit with missing items").

- [ ] **Step 1: Failing tests**: submit with a missing narrative → 422 listing the student; with `acknowledge_incomplete` → ok; return-to-draft clears stamps and keeps narratives/ratings; unlock without `scm.packet.unlock` 403; audit-log rows exist for check/lock/unlock/return (assert via the `AuditLog` model).
- [ ] **Step 2: Run** FAIL → **Step 3: Implement** → **Step 4: Run** PASS → **Step 5: Commit** — `git add app/Http/Controllers/SCM app/Services/SCM resources/js/Pages/SCM tests/Feature/SCM/ScmWorkflowTest.php && git commit -m "feat(scm): coordinator review matrix, return-to-draft and audit trail"`

### Task 17: End-to-end verification and regression run

**Files:** none new (fixes only).

- [ ] **Step 1:** Run the whole SCM suite: `OTEL_SDK_DISABLED=true php artisan test --filter=SCM` (use `--testsuite` dirs `tests/Unit/SCM tests/Feature/SCM`). Expected: all PASS.
- [ ] **Step 2:** Run `php artisan test tests/Feature/HomeroomAttendance tests/Feature/ClassRecord` to confirm no regression in the modules whose logic was read (nothing in them should have changed; `git diff --stat main..HEAD -- app/Services/HomeroomAttendance app/Services/ClassRecord` must be empty).
- [ ] **Step 3:** Seed dev (`SCMPermissionSeeder`, `SCMSettingsSeeder`), configure a Grade 7 subject group in Settings (ADTECH 1, COM SCI 1, ENGLISH 1, EARTH SCI, FILIPINO 1, IS 1, MATH 1, PEHM 1, SOC SCI 1, VAL ED 1 — weights per the G7 SoG header; `in_smct` per the school's definition entered by the user), generate a packet for a real dev section and walk every tab, then download the combined PDF and the Excel; compare totals against a hand-computed section from the template. Report exactly what you saw; if dev login blocks you, say so and do not forge a session.
- [ ] **Step 4:** Run `vendor/bin/pint --test` (if configured in the repo; otherwise `php -l` over the touched files via the `lint` skill) and `npm run build`.
- [ ] **Step 5:** Final commit only if fixes were made; do not push or merge. Report: branch, commit list (`git log --oneline main..HEAD`), what is verified, what is not (visual PDF fidelity vs template, subject-group definitions, guidance linkage).

---

## Self-Review (spec coverage)

| Spec section | Task |
|---|---|
| §2 documents (13) | classProfile/graph/infraction/summary/unexcused → T6; SoG/DL/SoLG/LGReports/SoS(SMCT&GWA) → T10; Anecdotal/SoS(A&B)/Concha → T12 |
| §3 computation rules | T2 (pure + workbook fixtures), T4 (attendance weights), T5 |
| §4 data model | T1 |
| §5 services | T2–T7, T14, T15 |
| §6 permissions/workflow | T3, T9, T16 |
| §7 UI | T8, T9, T11, T13, T16 |
| §8 edge cases | missing group (T5/T9), no data null grades (T2/T5/Review Focus 1), withdrawn students (T5/T11), refresh-after-submit 422 (T9) |
| §9 testing | every task is TDD; fixtures from G7/G11 in T2 |
| §10 phasing | Phase 1 = T1–T9, Phase 2 = T10–T11, Phase 3 = T12–T15, Phase 4 = T16–T17 |
| §11 open items | low-grade direction (T2 default + Settings), schocat mapping (T5), reasons source (T6 uses attendance `remarks`); guidance linkage left open (deviation 5) |

**Known open items to confirm with the user during execution:** SMCT subject membership per grade level (entered in Settings, not hard-coded); whether the printed quarter grade is the running grade (assumed, matches the report card); SMCT-low cutoff (assumed 2.25); whether guidance sessions should be linked to students (needs a `student_id` on `guidance_session_reports` — out of scope here).
