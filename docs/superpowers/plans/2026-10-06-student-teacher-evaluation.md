# Student Evaluation of Teaching Performance — Plan A Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build forms, evaluation periods, the supervised student evaluation flow, CID monitoring, results with moderation and AI-drafted remarks, the four reports, release (in-app + email), and teacher/AUH result views.

**Architecture:** Standalone module under `App\Models\TeacherEvaluation` / `App\Services\TeacherEvaluation`, additive tables prefixed `teacher_eval_`. Answers are stored with no link to the student; completion is tracked separately on tasks. Controllers are thin; Inertia + Vue 3 pages.

**Tech Stack:** Laravel 12 / PHP 8.4, Vue 3 `<script setup>` + Inertia 2, Tailwind 3, mPDF 8, PhpSpreadsheet, AWS Bedrock (`DynaBedrockClientFactory`), S3 (private), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-10-06-student-teacher-evaluation-design.md` (Plan B — Steps 4–6: conference, improvement plan, filing — is a separate later plan.)

## Global Constraints

- Branch `devoct2026`; stage files **by path** (never `git add -A` / `.`); check `git status --short` before every commit (shared checkout).
- Migrations are additive only (new tables). Name format `YYYY_MM_DD_HHMMSS_description.php`, always a `down()`.
- Controllers return `Inertia::render(...)` or JSON; never Blade pages. PDFs via mPDF with `'tempDir' => sys_get_temp_dir()`.
- Files: `Storage::disk('s3')` only; **never** `multipart/form-data` — JSON/base64 only (Cloudflare WAF).
- Plain JS in Vue (no TypeScript). Philippine locale for dates/numbers. Tailwind conventions from CLAUDE.md; indigo-dominant UI; **no purple/indigo in PDFs**; no gradient text / glassmorphism.
- No `new DateTime()` with Eloquent date casts — use `Carbon::parse()`.
- Do not use `Auth::user()->role_id`; use `hasPermission()` / `hasAnyRole()`.
- `teacher_eval_tasks` and `teacher_eval_responses` have **no timestamps** (anonymity); tasks keep `submitted_on` as a date only.
- Scoring: 21 items / 6 sections, weights 3/3/5/4/4/2 (= item counts); GWA = Σ(section mean × weight) / Σ weight; compute unrounded, display 2 decimals (`PHP_ROUND_HALF_UP`).
- Small-class safeguard: `config('teacher_evaluation.min_respondents_for_comments')` = 5.
- Teacher/AUH never see results before `released_at`. AUH scoping uses `UnitResolver` (wraps `IPCRWorkflowService::academicUnitHeadFor()`), never `subjects.academic_unit_id`.
- Prod never auto-seeds: permissions seeder is run by hand post-deploy via ECS exec. The CID-17 form is created by an idempotent migration.
- Dev `.env` sends REAL mail: tests use `Mail::fake()`; never send real mail during manual checks.
- Test command (private scratch DB if `bugsaymis_test` is contended — poll `SHOW PROCESSLIST`, never drop it):
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=<Name>"`

## Review Focus

1. **Anonymity leak via ordering/timestamps:** no student/user column and no timestamps on response tables; tasks have no `updated_at` — pinned in the Task 1 schema test.
2. **Student with no open period / zero tasks:** portal shows an empty state, not 404/500 — Task 5.
3. **Teacher with 1–4 respondents:** comments hidden from teacher, AUH and PDFs, still visible to the CID — Tasks 8 and 10.
4. **Double submit / submit after close / another student's task:** exactly one response; 403/404 otherwise — Task 5.
5. **Teacher reassigned or student withdrawn mid-period, and a teacher-subject with zero responses:** Sync keeps submitted tasks, removes only stale pending ones, never duplicates (including one teacher with parallel Science Core classes); classes with an empty roster are listed in Monitoring; results skip groups with no responses (no divide-by-zero) — Tasks 3 and 8.
6. **Release after moderation edit / released results vs recompute:** released rows are frozen against recompute; re-release bumps `release_version`; one teacher's mail failure never blocks others — Task 11.

## File Structure

| Path | Responsibility |
|---|---|
| `database/migrations/2026_10_06_100000_create_teacher_evaluation_tables.php` | All Plan A tables |
| `database/migrations/2026_10_06_100100_seed_cid17_teacher_evaluation_form.php` | Idempotent CID-17 form seed |
| `database/data/teacher_evaluation_cid17.php` | Form definition array (shared by seed + tests) |
| `config/teacher_evaluation.php` | Scale labels, thresholds |
| `app/Models/TeacherEvaluation/{Form,Section,Item,Period,Task,Response,ResponseItem,Result}.php` | Eloquent models |
| `app/Services/TeacherEvaluation/ScoringService.php` | Pure scoring math |
| `app/Services/TeacherEvaluation/TaskGenerationService.php` | Generate/Sync tasks |
| `app/Services/TeacherEvaluation/PeriodService.php` | Lifecycle + gate |
| `app/Services/TeacherEvaluation/StudentEvaluationService.php` | Student-facing list/draft/submit |
| `app/Services/TeacherEvaluation/MonitoringService.php` | Completion overview/matrix/pending/excuse |
| `app/Services/TeacherEvaluation/ResultService.php` | Compute results |
| `app/Services/TeacherEvaluation/UnitResolver.php` | Teacher → academic unit / AUH scoping |
| `app/Services/TeacherEvaluation/ModerationService.php` | Hide/unhide comments |
| `app/Services/TeacherEvaluation/RemarksService.php` | Bedrock-drafted remarks |
| `app/Services/TeacherEvaluation/ReportService.php` | PDF + Excel |
| `app/Services/TeacherEvaluation/ReleaseService.php` | Release + queue |
| `app/Jobs/SendTeacherEvaluationRelease.php`, `app/Mail/TeacherEvaluationReleasedMail.php`, `resources/views/emails/teacher_evaluation_released.blade.php` | Release delivery |
| `app/Http/Controllers/CID/TeacherEvaluation*Controller.php` | CID/AUH/teacher controllers |
| `app/Http/Controllers/StudentPortal/TeacherEvaluationController.php` | Student portal |
| `resources/js/Pages/StudentPortal/TeacherEvaluation/{Index,Form}.vue`, `resources/js/Pages/StudentPortal/TeacherEvaluationCard.vue` | Student UI |
| `resources/js/Pages/CID/TeacherEvaluation/*.vue` | CID, AUH, teacher UI |
| `database/seeders/TeacherEvaluationPermissionSeeder.php` | Permissions + roles |
| `tests/Support/CreatesTeacherEvaluationFixtures.php`, `tests/Feature/TeacherEvaluation/*Test.php` | Tests |

---

### Task 1: Schema, models, CID-17 seed, fixtures

**Files:**
- Create: `config/teacher_evaluation.php`, `database/data/teacher_evaluation_cid17.php`
- Create: `database/migrations/2026_10_06_100000_create_teacher_evaluation_tables.php`, `database/migrations/2026_10_06_100100_seed_cid17_teacher_evaluation_form.php`
- Create: `app/Models/TeacherEvaluation/{Form,Section,Item,Period,Task,Response,ResponseItem,Result}.php`
- Create: `tests/Support/CreatesTeacherEvaluationFixtures.php`, `tests/Feature/TeacherEvaluation/SchemaTest.php`

**Interfaces:**
- Produces: models above; `config('teacher_evaluation.scale')`, `config('teacher_evaluation.min_respondents_for_comments')`, `config('teacher_evaluation.low_rating_threshold')`; fixture trait methods `sy()`, `term()`, `form()`, `section($name,$level)`, `subject($name,$type,$grade)`, `teacher($name)`, `teach($teacher,$subject,$section)`, `enroll($section,$count)` (returns `int[]` student ids), `period($status)`, `loginAsStudent($studentId)`.

- [ ] **Step 1: Write the failing schema test**

`tests/Feature/TeacherEvaluation/SchemaTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_cid17_form_is_seeded_with_21_items_in_6_sections(): void
    {
        $form = Form::where('code', 'PSHS-00-F-CID-17')->firstOrFail();
        $sections = $form->sections()->with('items')->get();

        $this->assertSame('published', $form->status);
        $this->assertSame([3, 3, 5, 4, 4, 2], $sections->pluck('weight')->all());
        $this->assertSame([3, 3, 5, 4, 4, 2], $sections->map(fn ($s) => $s->items->count())->all());
        $this->assertSame(21, $sections->sum(fn ($s) => $s->items->count()));
    }

    public function test_response_tables_carry_no_student_link_or_timestamps(): void
    {
        foreach (['teacher_eval_responses', 'teacher_eval_response_items'] as $table) {
            $cols = Schema::getColumnListing($table);
            foreach (['student_id', 'user_id', 'task_id', 'created_at', 'updated_at'] as $forbidden) {
                $this->assertNotContains($forbidden, $cols, "$table must not have $forbidden");
            }
        }
        $this->assertNotContains('updated_at', Schema::getColumnListing('teacher_eval_tasks'));
        $this->assertNotContains('response_id', Schema::getColumnListing('teacher_eval_tasks'));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run the test command with `--filter=SchemaTest`. Expected: FAIL (table/model not found).

- [ ] **Step 3: Config and form data**

`config/teacher_evaluation.php`:

```php
<?php

return [
    'min_respondents_for_comments' => 5,
    'low_rating_threshold' => 4.00,
    'scale' => [
        ['score' => 5, 'label' => 'Outstanding', 'hint' => 'Demonstrates the identified quality at all relevant instances'],
        ['score' => 4, 'label' => 'Very Satisfactory', 'hint' => 'Demonstrates the identified quality most of the time whenever relevant'],
        ['score' => 3, 'label' => 'Satisfactory', 'hint' => 'Occasionally demonstrates the identified quality'],
        ['score' => 2, 'label' => 'Fair', 'hint' => 'Highly inconsistent in demonstrating the identified quality'],
        ['score' => 1, 'label' => 'Poor', 'hint' => 'Rarely demonstrates the identified quality'],
    ],
];
```

`database/data/teacher_evaluation_cid17.php`:

```php
<?php

return [
    'code' => 'PSHS-00-F-CID-17',
    'version' => 'Ver02 Rev1',
    'revision_date' => '2023-03-02',
    'sections' => [
        ['number' => 1, 'title' => 'CLARITY OF COURSE OBJECTIVES, CONTENT, AND REQUIREMENTS', 'items' => [
            'Presents learning goals clearly and provides strategic support to achieve them',
            'Creates learning paths to help students plan and manage their learning experience',
            'Explains academic tasks and requirements clearly',
        ]],
        ['number' => 2, 'title' => 'MASTERY OF SUBJECT MATTER', 'items' => [
            'Shows a broad, accurate, and up-to-date knowledge of the subject matter',
            'Relates course to other fields and/or present-day problems and real-life situations',
            'Clarifies misconceptions and confusions in the lessons',
        ]],
        ['number' => 3, 'title' => 'PRESENTATION OF LESSONS', 'items' => [
            'Creates interesting motivational activities and situations to stimulate learning',
            'Uses appropriate and varied strategies to make online or in-person learning engaging',
            'Communicates effectively in oral and written language',
            'Demonstrates proficiency in online or in-person delivery of classes',
            'Models academic integrity',
        ]],
        ['number' => 4, 'title' => 'CLASSROOM MANAGEMENT', 'items' => [
            'Sets and upholds rules for online or in-person class',
            'Meets with the students during the scheduled learning sessions or classes',
            "Gives timely response to students' questions or requests",
            'Respects diverse talents and ways of learning',
        ]],
        ['number' => 5, 'title' => 'STUDENT INVOLVEMENT', 'items' => [
            'Develops student-teacher and student-student meaningful interaction, cooperation and respect',
            'Elicits active and critical reflection',
            'Uses active learning techniques',
            'Provides supplementary learning materials to reinforce mastery of the lessons or to give remediation activities',
        ]],
        ['number' => 6, 'title' => 'ASSESSMENT OF STUDENT PERFORMANCE', 'items' => [
            'Provides enough opportunities for students to improve their class standing',
            'Gives students prompt and meaningful feedback on their performance (test and non-test requirements)',
        ]],
    ],
];
```

- [ ] **Step 4: Migration (tables)**

`database/migrations/2026_10_06_100000_create_teacher_evaluation_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_eval_forms')) {
            Schema::create('teacher_eval_forms', function (Blueprint $t) {
                $t->id();
                $t->string('code', 40);
                $t->string('version', 40);
                $t->date('revision_date')->nullable();
                $t->enum('status', ['draft', 'published'])->default('draft');
                $t->timestamp('locked_at')->nullable();
                $t->timestamps();
                $t->unique(['code', 'version'], 'tef_code_version_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_sections')) {
            Schema::create('teacher_eval_sections', function (Blueprint $t) {
                $t->id();
                $t->foreignId('form_id')->constrained('teacher_eval_forms')->cascadeOnDelete();
                $t->unsignedTinyInteger('number');
                $t->string('title', 200);
                $t->unsignedTinyInteger('weight');
                $t->unsignedTinyInteger('sort_order')->default(0);
                $t->unique(['form_id', 'number'], 'tes_form_number_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_items')) {
            Schema::create('teacher_eval_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('section_id')->constrained('teacher_eval_sections')->cascadeOnDelete();
                $t->unsignedTinyInteger('number');
                $t->string('text', 500);
                $t->unsignedTinyInteger('sort_order')->default(0);
            });
        }

        if (! Schema::hasTable('teacher_eval_periods')) {
            Schema::create('teacher_eval_periods', function (Blueprint $t) {
                $t->id();
                $t->foreignId('school_year_id')->constrained('school_years');
                $t->foreignId('academic_term_id')->constrained('academic_terms');
                $t->foreignId('form_id')->constrained('teacher_eval_forms');
                $t->string('name', 120);
                $t->date('opens_on')->nullable();
                $t->date('closes_on')->nullable();
                $t->enum('status', ['draft', 'open', 'closed', 'finalized'])->default('draft');
                $t->timestamp('opened_at')->nullable();
                $t->unsignedBigInteger('opened_by')->nullable();
                $t->timestamp('closed_at')->nullable();
                $t->unsignedBigInteger('closed_by')->nullable();
                $t->timestamp('finalized_at')->nullable();
                $t->unsignedBigInteger('finalized_by')->nullable();
                $t->timestamps();
            });
        }

        // No timestamps: ordering/timestamps must not let anyone correlate a task to a response.
        if (! Schema::hasTable('teacher_eval_tasks')) {
            Schema::create('teacher_eval_tasks', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedInteger('student_id');
                $t->unsignedBigInteger('load_assignment_id')->nullable();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedInteger('section_id')->nullable();
                $t->unsignedTinyInteger('grade_level');
                $t->enum('status', ['pending', 'in_progress', 'submitted', 'excused'])->default('pending');
                $t->json('draft')->nullable();
                $t->date('submitted_on')->nullable();
                $t->string('excuse_reason', 255)->nullable();
                $t->unique(['period_id', 'student_id', 'load_assignment_id'], 'tet_period_student_load_uq');
                $t->index(['period_id', 'status'], 'tet_period_status_idx');
                $t->index(['period_id', 'teacher_id'], 'tet_period_teacher_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_responses')) {
            Schema::create('teacher_eval_responses', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedInteger('section_id')->nullable();
                $t->unsignedTinyInteger('grade_level');
                $t->text('strengths')->nullable();
                $t->text('suggestions')->nullable();
                $t->boolean('strengths_hidden')->default(false);
                $t->boolean('suggestions_hidden')->default(false);
                $t->unsignedBigInteger('moderated_by')->nullable();
                $t->index(['period_id', 'teacher_id', 'subject_id', 'grade_level'], 'ter_group_idx');
            });
        }

        if (! Schema::hasTable('teacher_eval_response_items')) {
            Schema::create('teacher_eval_response_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('response_id')->constrained('teacher_eval_responses')->cascadeOnDelete();
                $t->unsignedBigInteger('item_id');
                $t->unsignedTinyInteger('score');
                $t->unique(['response_id', 'item_id'], 'teri_response_item_uq');
            });
        }

        if (! Schema::hasTable('teacher_eval_results')) {
            Schema::create('teacher_eval_results', function (Blueprint $t) {
                $t->id();
                $t->foreignId('period_id')->constrained('teacher_eval_periods')->cascadeOnDelete();
                $t->unsignedBigInteger('teacher_id');
                $t->unsignedBigInteger('subject_id');
                $t->unsignedTinyInteger('grade_level');
                $t->unsignedInteger('respondent_count')->default(0);
                $t->unsignedInteger('enrolled_count')->default(0);
                $t->json('item_scores')->nullable();
                $t->json('section_scores')->nullable();
                $t->json('section_breakdown')->nullable();
                $t->decimal('gwa', 6, 4)->nullable();
                $t->boolean('comments_visible_to_teacher')->default(false);
                $t->text('remarks_positive')->nullable();
                $t->text('remarks_suggestions')->nullable();
                $t->enum('remarks_status', ['none', 'draft', 'approved'])->default('none');
                $t->timestamp('released_at')->nullable();
                $t->unsignedBigInteger('released_by')->nullable();
                $t->unsignedSmallInteger('release_version')->default(0);
                $t->timestamps();
                $t->unique(['period_id', 'teacher_id', 'subject_id', 'grade_level'], 'terz_group_uq');
            });
        }
    }

    public function down(): void
    {
        foreach (['results', 'response_items', 'responses', 'tasks', 'periods', 'items', 'sections', 'forms'] as $name) {
            Schema::dropIfExists("teacher_eval_{$name}");
        }
    }
};
```

- [ ] **Step 5: Seed migration (idempotent)**

`database/migrations/2026_10_06_100100_seed_cid17_teacher_evaluation_form.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $def = require database_path('data/teacher_evaluation_cid17.php');

        DB::transaction(function () use ($def) {
            $exists = DB::table('teacher_eval_forms')
                ->where('code', $def['code'])->where('version', $def['version'])->exists();
            if ($exists) {
                return; // resumable: a partial earlier run is never duplicated
            }

            $formId = DB::table('teacher_eval_forms')->insertGetId([
                'code' => $def['code'], 'version' => $def['version'],
                'revision_date' => $def['revision_date'], 'status' => 'published',
                'locked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            $itemNo = 0;
            foreach ($def['sections'] as $i => $section) {
                $sectionId = DB::table('teacher_eval_sections')->insertGetId([
                    'form_id' => $formId, 'number' => $section['number'], 'title' => $section['title'],
                    'weight' => count($section['items']), 'sort_order' => $i,
                ]);
                foreach ($section['items'] as $text) {
                    DB::table('teacher_eval_items')->insert([
                        'section_id' => $sectionId, 'number' => ++$itemNo, 'text' => $text, 'sort_order' => $itemNo,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('teacher_eval_forms')->where('code', 'PSHS-00-F-CID-17')->where('version', 'Ver02 Rev1')->delete();
    }
};
```

- [ ] **Step 6: Models**

`app/Models/TeacherEvaluation/Form.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Form extends Model
{
    protected $table = 'teacher_eval_forms';
    protected $fillable = ['code', 'version', 'revision_date', 'status', 'locked_at'];
    protected $casts = ['revision_date' => 'date:Y-m-d', 'locked_at' => 'datetime'];

    public function sections(): HasMany
    {
        return $this->hasMany(Section::class, 'form_id')->orderBy('sort_order');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}
```

`Section.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Section extends Model
{
    protected $table = 'teacher_eval_sections';
    public $timestamps = false;
    protected $fillable = ['form_id', 'number', 'title', 'weight', 'sort_order'];

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'section_id')->orderBy('sort_order');
    }
}
```

`Item.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $table = 'teacher_eval_items';
    public $timestamps = false;
    protected $fillable = ['section_id', 'number', 'text', 'sort_order'];
}
```

`Period.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Period extends Model
{
    protected $table = 'teacher_eval_periods';
    protected $fillable = [
        'school_year_id', 'academic_term_id', 'form_id', 'name', 'opens_on', 'closes_on', 'status',
        'opened_at', 'opened_by', 'closed_at', 'closed_by', 'finalized_at', 'finalized_by',
    ];
    protected $casts = [
        'opens_on' => 'date:Y-m-d', 'closes_on' => 'date:Y-m-d',
        'opened_at' => 'datetime', 'closed_at' => 'datetime', 'finalized_at' => 'datetime',
    ];

    public function form(): BelongsTo { return $this->belongsTo(Form::class, 'form_id'); }
    public function schoolYear(): BelongsTo { return $this->belongsTo(SchoolYear::class); }
    public function term(): BelongsTo { return $this->belongsTo(AcademicTerm::class, 'academic_term_id'); }
    public function tasks(): HasMany { return $this->hasMany(Task::class, 'period_id'); }
    public function results(): HasMany { return $this->hasMany(Result::class, 'period_id'); }

    public function isOpen(): bool { return $this->status === 'open'; }
}
```

`Task.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\Section as ClassSection;
use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Task extends Model
{
    protected $table = 'teacher_eval_tasks';
    public $timestamps = false;
    protected $fillable = [
        'period_id', 'student_id', 'load_assignment_id', 'teacher_id', 'subject_id', 'section_id',
        'grade_level', 'status', 'draft', 'submitted_on', 'excuse_reason',
    ];
    protected $casts = ['draft' => 'array', 'submitted_on' => 'date:Y-m-d'];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function subject(): BelongsTo { return $this->belongsTo(Subject::class, 'subject_id'); }
    public function section(): BelongsTo { return $this->belongsTo(ClassSection::class, 'section_id'); }

    public function isDone(): bool { return in_array($this->status, ['submitted', 'excused'], true); }
}
```

`Response.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Response extends Model
{
    protected $table = 'teacher_eval_responses';
    public $timestamps = false;
    protected $fillable = [
        'period_id', 'teacher_id', 'subject_id', 'section_id', 'grade_level', 'strengths', 'suggestions',
        'strengths_hidden', 'suggestions_hidden', 'moderated_by',
    ];
    protected $casts = ['strengths_hidden' => 'boolean', 'suggestions_hidden' => 'boolean'];

    public function items(): HasMany { return $this->hasMany(ResponseItem::class, 'response_id'); }
}
```

`ResponseItem.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use Illuminate\Database\Eloquent\Model;

class ResponseItem extends Model
{
    protected $table = 'teacher_eval_response_items';
    public $timestamps = false;
    protected $fillable = ['response_id', 'item_id', 'score'];
}
```

`Result.php`:

```php
<?php

namespace App\Models\TeacherEvaluation;

use App\Models\FacultyLoading\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Result extends Model
{
    protected $table = 'teacher_eval_results';
    protected $fillable = [
        'period_id', 'teacher_id', 'subject_id', 'grade_level', 'respondent_count', 'enrolled_count',
        'item_scores', 'section_scores', 'section_breakdown', 'gwa', 'comments_visible_to_teacher',
        'remarks_positive', 'remarks_suggestions', 'remarks_status', 'released_at', 'released_by', 'release_version',
    ];
    protected $casts = [
        'item_scores' => 'array', 'section_scores' => 'array', 'section_breakdown' => 'array',
        'gwa' => 'float', 'comments_visible_to_teacher' => 'boolean', 'released_at' => 'datetime',
    ];

    public function period(): BelongsTo { return $this->belongsTo(Period::class, 'period_id'); }
    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }
    public function subject(): BelongsTo { return $this->belongsTo(Subject::class, 'subject_id'); }

    public function isReleased(): bool { return $this->released_at !== null; }
}
```

- [ ] **Step 7: Fixture trait**

`tests/Support/CreatesTeacherEvaluationFixtures.php`:

```php
<?php

namespace Tests\Support;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Registrar\StudentEnrollment;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait CreatesTeacherEvaluationFixtures
{
    protected function sy(): SchoolYear
    {
        return SchoolYear::firstOrCreate(['name' => '2025-2026'], [
            'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active',
        ]);
    }

    protected function term(): AcademicTerm
    {
        return AcademicTerm::firstOrCreate(
            ['school_year_id' => $this->sy()->id, 'term_type' => '2nd_semester'],
            ['name' => '2nd Semester', 'start_date' => '2026-01-05', 'end_date' => '2026-05-30', 'is_current' => true],
        );
    }

    protected function form(): Form
    {
        return Form::where('code', 'PSHS-00-F-CID-17')->firstOrFail();
    }

    protected function section(string $name = 'Emerald', int $level = 10): Section
    {
        return Section::create([
            'levelid' => $level, 'sectionname' => $name, 'syid' => $this->sy()->id,
            'school_year_id' => $this->sy()->id, 'is_active' => true,
        ]);
    }

    protected function subject(string $name = 'STEM Research 1', string $type = 'lecture', int $grade = 10): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy()->id, 'code' => strtoupper(substr(md5($name.$grade), 0, 6)), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => $type,
            'grade_level' => $grade, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    protected function teacher(string $name = 'Mary Ann Ganzon'): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee']);
    }

    protected function teach(User $teacher, Subject $subject, Section $section): LoadAssignment
    {
        $load = FacultyLoad::firstOrCreate(
            ['user_id' => $teacher->id, 'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id],
            ['teaching_units' => 3, 'total_units' => 3, 'full_load_threshold' => 18, 'load_status' => 'underload'],
        );

        return LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id,
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3,
        ]);
    }

    /** @return int[] student ids */
    protected function enroll(Section $section, int $count, string $status = 'enrolled'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            // `students` is MyISAM (not rolled back between tests), so derive the next id from the table itself.
            $id = max(700000, (int) DB::table('students')->max('id')) + 1;
            DB::table('students')->insert(['id' => $id, 'pisaysystemID' => "PS{$id}", 'firstname' => "First{$id}", 'lastname' => "Last{$id}"]);
            StudentEnrollment::create([
                'student_id' => $id, 'school_year_id' => $this->sy()->id, 'section_id' => $section->id,
                'grade_level' => $section->levelid, 'status' => $status, 'enrollment_date' => now()->toDateString(),
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    protected function period(string $status = 'draft'): Period
    {
        return Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'form_id' => $this->form()->id, 'name' => '2nd Semester Evaluation', 'status' => $status,
            'opens_on' => '2026-03-09', 'closes_on' => '2026-03-11',
        ]);
    }

    protected function loginAsStudent(int $studentId): void
    {
        session(['student_pisaysystemID' => "PS{$studentId}", 'student_grade_level' => 10]);
    }
}
```

- [ ] **Step 8: Run migrations in dev, then the test**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_10_06_100000_create_teacher_evaluation_tables.php && php artisan migrate --path=database/migrations/2026_10_06_100100_seed_cid17_teacher_evaluation_form.php"`
Then the test command with `--filter=SchemaTest`. Expected: PASS (2 tests).

- [ ] **Step 9: Commit**

```bash
git status --short
git add config/teacher_evaluation.php database/data/teacher_evaluation_cid17.php \
  database/migrations/2026_10_06_100000_create_teacher_evaluation_tables.php \
  database/migrations/2026_10_06_100100_seed_cid17_teacher_evaluation_form.php \
  app/Models/TeacherEvaluation tests/Support/CreatesTeacherEvaluationFixtures.php \
  tests/Feature/TeacherEvaluation/SchemaTest.php
git commit -m "feat(teacher-eval): schema, models and CID-17 form seed

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 2: ScoringService (pure math, Ganzon fixture)

**Files:**
- Create: `app/Services/TeacherEvaluation/ScoringService.php`
- Test: `tests/Unit/TeacherEvaluation/ScoringServiceTest.php`

**Interfaces:**
- Consumes: `Form` (Task 1)
- Produces:
  - `sectionsFor(Form $form): array` → `[['id'=>int,'weight'=>int,'item_ids'=>int[]], ...]`
  - `sectionMeans(array $itemMeans, array $sections): array` → `[sectionId => float|null]` (`$itemMeans` is `[itemId => float]`)
  - `gwa(array $sectionMeans, array $sections): ?float`
  - `weightedOverall(array $parts): ?float` where `$parts = [['mean'=>float,'weight'=>int|float], ...]`
  - `round(?float $v): ?float` (2 decimals, half-up)

- [ ] **Step 1: Write the failing test**

`tests/Unit/TeacherEvaluation/ScoringServiceTest.php`:

```php
<?php

namespace Tests\Unit\TeacherEvaluation;

use App\Services\TeacherEvaluation\ScoringService;
use PHPUnit\Framework\TestCase;

class ScoringServiceTest extends TestCase
{
    private function sections(): array
    {
        return [
            ['id' => 1, 'weight' => 3, 'item_ids' => [1, 2, 3]],
            ['id' => 2, 'weight' => 3, 'item_ids' => [4, 5, 6]],
            ['id' => 3, 'weight' => 5, 'item_ids' => [7, 8, 9, 10, 11]],
            ['id' => 4, 'weight' => 4, 'item_ids' => [12, 13, 14, 15]],
            ['id' => 5, 'weight' => 4, 'item_ids' => [16, 17, 18, 19]],
            ['id' => 6, 'weight' => 2, 'item_ids' => [20, 21]],
        ];
    }

    public function test_ganzon_stem_research_1_gwa_matches_the_official_sheet(): void
    {
        $svc = new ScoringService();
        // Section means exactly as printed on the CID result sheet.
        $sectionMeans = [1 => 4.74, 2 => 4.77, 3 => 4.77, 4 => 4.77, 5 => 4.77, 6 => 4.80];

        $this->assertSame(4.77, $svc->round($svc->gwa($sectionMeans, $this->sections())));
    }

    public function test_item_means_roll_up_to_section_means_within_print_rounding(): void
    {
        $svc = new ScoringService();
        $items = [
            1 => 4.75, 2 => 4.73, 3 => 4.75, 4 => 4.77, 5 => 4.78, 6 => 4.78,
            7 => 4.72, 8 => 4.74, 9 => 4.77, 10 => 4.80, 11 => 4.81,
            12 => 4.77, 13 => 4.76, 14 => 4.79, 15 => 4.78,
            16 => 4.81, 17 => 4.79, 18 => 4.76, 19 => 4.73, 20 => 4.81, 21 => 4.79,
        ];

        $means = $svc->sectionMeans($items, $this->sections());

        $this->assertEqualsWithDelta(4.74, $means[1], 0.01);
        $this->assertEqualsWithDelta(4.77, $means[3], 0.01);
        $this->assertEqualsWithDelta(4.80, $means[6], 0.01);
        $this->assertSame(4.77, $svc->round($svc->gwa($means, $this->sections())));
    }

    public function test_gwa_equals_the_mean_of_all_items_because_weights_are_item_counts(): void
    {
        $svc = new ScoringService();
        $items = array_combine(range(1, 21), array_map(fn ($i) => 3 + ($i % 3) * 0.5, range(1, 21)));
        $sections = $this->sections();

        $gwa = $svc->gwa($svc->sectionMeans($items, $sections), $sections);

        $this->assertEqualsWithDelta(array_sum($items) / 21, $gwa, 1e-9);
    }

    public function test_missing_items_and_empty_input_return_null_not_a_division_error(): void
    {
        $svc = new ScoringService();

        $this->assertNull($svc->gwa($svc->sectionMeans([], $this->sections()), $this->sections()));
        $this->assertNull($svc->weightedOverall([]));
        $this->assertNull($svc->round(null));
    }

    public function test_overall_mean_is_respondent_weighted(): void
    {
        $svc = new ScoringService();

        // 4.77 (many respondents) and 4.87 (few) must not average to 4.82.
        $overall = $svc->weightedOverall([['mean' => 4.77, 'weight' => 70], ['mean' => 4.87, 'weight' => 30]]);

        $this->assertSame(4.80, $svc->round($overall));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Test command with `--filter=ScoringServiceTest`. Expected: FAIL (class not found).

- [ ] **Step 3: Implement**

`app/Services/TeacherEvaluation/ScoringService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;

class ScoringService
{
    /** @return array<int, array{id:int, weight:int, item_ids:int[]}> */
    public function sectionsFor(Form $form): array
    {
        return $form->sections()->with('items:id,section_id')->get()->map(fn ($s) => [
            'id' => (int) $s->id,
            'weight' => (int) $s->weight,
            'item_ids' => $s->items->pluck('id')->map(fn ($i) => (int) $i)->all(),
        ])->all();
    }

    /**
     * @param  array<int,float>  $itemMeans  [itemId => mean]
     * @return array<int,float|null>
     */
    public function sectionMeans(array $itemMeans, array $sections): array
    {
        $out = [];
        foreach ($sections as $s) {
            $vals = [];
            foreach ($s['item_ids'] as $id) {
                if (isset($itemMeans[$id])) {
                    $vals[] = (float) $itemMeans[$id];
                }
            }
            $out[$s['id']] = $vals ? array_sum($vals) / count($vals) : null;
        }

        return $out;
    }

    public function gwa(array $sectionMeans, array $sections): ?float
    {
        $num = 0.0;
        $den = 0;
        foreach ($sections as $s) {
            $m = $sectionMeans[$s['id']] ?? null;
            if ($m === null) {
                continue;
            }
            $num += $m * $s['weight'];
            $den += $s['weight'];
        }

        return $den > 0 ? $num / $den : null;
    }

    /** @param array<int, array{mean:float, weight:int|float}> $parts */
    public function weightedOverall(array $parts): ?float
    {
        $num = 0.0;
        $den = 0.0;
        foreach ($parts as $p) {
            $num += $p['mean'] * $p['weight'];
            $den += $p['weight'];
        }

        return $den > 0 ? $num / $den : null;
    }

    public function round(?float $v): ?float
    {
        return $v === null ? null : round($v, 2, PHP_ROUND_HALF_UP);
    }
}
```

- [ ] **Step 4: Run to verify it passes** — `--filter=ScoringServiceTest`. Expected: PASS (5 tests).

- [ ] **Step 5: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/ScoringService.php tests/Unit/TeacherEvaluation/ScoringServiceTest.php
git commit -m "feat(teacher-eval): scoring service with CID-17 weighting

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 3: Permissions, task generation (Open/Sync)

**Files:**
- Create: `database/seeders/TeacherEvaluationPermissionSeeder.php`
- Create: `app/Services/TeacherEvaluation/TaskGenerationService.php`
- Test: `tests/Feature/TeacherEvaluation/TaskGenerationTest.php`

**Interfaces:**
- Consumes: models (Task 1)
- Produces: `TaskGenerationService::generate(Period $period): array{created:int, removed:int, updated:int}`, `TaskGenerationService::emptyAssignments(Period $period): array<array{teacher:?string,subject:?string,section:?string}>`; permissions `cid.teacher-eval.manage`, `cid.teacher-eval.view-unit`, `cid.teacher-eval.view-own`.

- [ ] **Step 1: Write the failing test**

`tests/Feature/TeacherEvaluation/TaskGenerationTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\GradingOption;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\TaskGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class TaskGenerationTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures;

    private function gradingOptionId(): int
    {
        return GradingOption::firstOrCreate(['name' => 'Standard'], ['is_active' => true])->id;
    }

    public function test_generates_one_task_per_enrolled_student_per_teacher_subject(): void
    {
        $section = $this->section('Emerald');
        $students = $this->enroll($section, 3);
        $withdrawn = $this->enroll($section, 1, 'withdrawn');
        $this->teach($this->teacher('A'), $this->subject('Biology 4'), $section);
        $this->teach($this->teacher('B'), $this->subject('STEM Research 1'), $section);
        $period = $this->period();

        $result = app(TaskGenerationService::class)->generate($period);

        $this->assertSame(6, $result['created']);
        $this->assertSame(6, Task::where('period_id', $period->id)->count());
        $this->assertSame(0, Task::whereIn('student_id', $withdrawn)->count());
        $this->assertEqualsCanonicalizing($students, Task::distinct()->pluck('student_id')->all());
    }

    public function test_sync_is_idempotent(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);

        $svc->generate($period);
        $second = $svc->generate($period);

        $this->assertSame(['created' => 0, 'removed' => 0, 'updated' => 0], $second);
        $this->assertSame(2, Task::count());
    }

    public function test_sync_removes_stale_pending_tasks_but_keeps_submitted_ones(): void
    {
        $section = $this->section();
        [$a, $b] = $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        Task::where('student_id', $a)->update(['status' => 'submitted', 'submitted_on' => now()->toDateString()]);
        // Both students withdraw after generation.
        DB::table('student_enrollments')->whereIn('student_id', [$a, $b])->update(['status' => 'withdrawn']);

        $result = $svc->generate($period);

        $this->assertSame(1, $result['removed']);
        $this->assertSame([$a], Task::pluck('student_id')->all());
    }

    public function test_sync_retargets_pending_tasks_when_the_teacher_changes(): void
    {
        $section = $this->section();
        $this->enroll($section, 1);
        $subject = $this->subject();
        $assignment = $this->teach($this->teacher('Old'), $subject, $section);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        $new = $this->teacher('New');
        $assignment->update(['user_id' => $new->id]);
        $result = $svc->generate($period);

        $this->assertSame(1, $result['updated']);
        $this->assertSame($new->id, (int) Task::first()->teacher_id);
    }

    public function test_elective_roster_comes_from_the_class_record_even_when_the_load_section_is_null(): void
    {
        $homeroom = $this->section('Emerald');
        $inElective = $this->enroll($homeroom, 2);
        $this->enroll($homeroom, 2); // classmates NOT in the elective
        $teacher = $this->teacher();
        $elective = $this->subject('AYP Elective', 'elective', 10);

        $assignment = $this->teach($teacher, $elective, $homeroom);
        $assignment->update(['section_id' => null]); // legacy elective load with no section

        $record = ClassRecord::create([
            'subject_id' => $elective->id, 'section_id' => null, 'teacher_id' => $teacher->id,
            'grading_option_id' => $this->gradingOptionId(), 'year_level_section' => 'G-10 Test', 'school_year_id' => $this->sy()->id, 'school_year' => '2025-2026', 'subject_name' => 'AYP Elective',
            'status' => 'draft',
        ]);
        $quarterId = DB::table('class_record_quarters')->insertGetId([
            'class_record_id' => $record->id, 'quarter' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($inElective as $i => $sid) {
            DB::table('class_record_students')->insert([
                'class_record_quarter_id' => $quarterId, 'student_id' => $sid, 'family_name' => 'L', 'given_name' => 'F',
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertEqualsCanonicalizing($inElective, Task::pluck('student_id')->all());
    }

    public function test_assignment_with_no_enrolled_students_creates_nothing(): void
    {
        $this->teach($this->teacher(), $this->subject(), $this->section());

        $result = app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(['created' => 0, 'removed' => 0, 'updated' => 0], $result);
    }

    private function roster($teacher, $subject, $section, array $studentIds): void
    {
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id, 'teacher_id' => $teacher->id,
            'grading_option_id' => $this->gradingOptionId(), 'year_level_section' => 'G-10 Test', 'school_year_id' => $this->sy()->id, 'school_year' => '2025-2026', 'subject_name' => $subject->name, 'status' => 'draft',
        ]);
        $quarterId = DB::table('class_record_quarters')->insertGetId([
            'class_record_id' => $record->id, 'quarter' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($studentIds as $i => $sid) {
            DB::table('class_record_students')->insert([
                'class_record_quarter_id' => $quarterId, 'student_id' => $sid, 'family_name' => 'L', 'given_name' => 'F',
                'sex' => 'M', 'sequence_number' => $i + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_science_core_parallel_classes_only_reach_their_own_roster(): void
    {
        $ids = $this->enroll($this->section('Emerald', 11), 4);
        $subject = $this->subject('Biology 3 Level 2', 'science_core', 11);
        $sci1 = $this->section('SCI-BIO3L2-G11-1', 11);
        $sci2 = $this->section('SCI-BIO3L2-G11-2', 11);
        $one = $this->teacher('Teacher One');
        $two = $this->teacher('Teacher Two');
        $this->teach($one, $subject, $sci1);
        $this->teach($two, $subject, $sci2);
        $this->roster($one, $subject, $sci1, [$ids[0], $ids[1]]);
        $this->roster($two, $subject, $sci2, [$ids[2], $ids[3]]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(4, Task::count());
        $this->assertEqualsCanonicalizing([$ids[0], $ids[1]], Task::where('teacher_id', $one->id)->pluck('student_id')->all());
        $this->assertEqualsCanonicalizing([$ids[2], $ids[3]], Task::where('teacher_id', $two->id)->pluck('student_id')->all());
        $this->assertSame(11, (int) Task::first()->grade_level);
    }

    public function test_one_teacher_with_two_parallel_science_core_classes_never_doubles_a_student_up(): void
    {
        $ids = $this->enroll($this->section('Emerald', 11), 4);
        $subject = $this->subject('Biology 3 Level 2', 'science_core', 11);
        $sci1 = $this->section('SCI-BIO3L2-G11-1', 11);
        $sci2 = $this->section('SCI-BIO3L2-G11-2', 11);
        $teacher = $this->teacher();
        $this->teach($teacher, $subject, $sci1);
        $this->teach($teacher, $subject, $sci2);
        $this->roster($teacher, $subject, $sci1, [$ids[0], $ids[1]]);
        $this->roster($teacher, $subject, $sci2, [$ids[2], $ids[3]]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(4, Task::count());
        $this->assertSame(4, Task::distinct()->count('student_id'));
    }

    public function test_a_student_in_a_homeroom_subject_and_a_science_core_class_gets_a_task_for_each(): void
    {
        $homeroom = $this->section('Emerald', 11);
        [$sid] = $this->enroll($homeroom, 1);
        $this->teach($this->teacher('Homeroom Teacher'), $this->subject('Statistics', 'lecture', 11), $homeroom);
        $subject = $this->subject('Physics 3 Level 2', 'science_core', 11);
        $sci = $this->section('SCI-PHY3L2-G11-1', 11);
        $physics = $this->teacher('Physics Teacher');
        $this->teach($physics, $subject, $sci);
        $this->roster($physics, $subject, $sci, [$sid]);

        app(TaskGenerationService::class)->generate($this->period());

        $this->assertSame(2, Task::where('student_id', $sid)->count());
    }

    public function test_empty_assignments_lists_classes_whose_roster_produced_no_tasks(): void
    {
        $subject = $this->subject('Chemistry 3 Level 2', 'science_core', 11);
        $sci = $this->section('SCI-CHEM3L2-G11-1', 11);
        $this->teach($this->teacher('Chem Teacher'), $subject, $sci); // no class record / roster yet
        $homeroom = $this->section('Emerald');
        $this->enroll($homeroom, 1);
        $this->teach($this->teacher('Regular Teacher'), $this->subject('Biology 4'), $homeroom);
        $period = $this->period();
        $svc = app(TaskGenerationService::class);
        $svc->generate($period);

        $this->assertSame(
            [['teacher' => 'Chem Teacher', 'subject' => 'Chemistry 3 Level 2', 'section' => 'SCI-CHEM3L2-G11-1']],
            $svc->emptyAssignments($period),
        );
    }
}
```


- [ ] **Step 2: Run to verify it fails** — `--filter=TaskGenerationTest`. Expected: FAIL (class not found).

- [ ] **Step 3: Implement**

`app/Services/TeacherEvaluation/TaskGenerationService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\LoadAssignment;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TaskGenerationService
{
    private const OPEN_STATUSES = ['pending', 'in_progress'];

    /** @return array{created:int, removed:int, updated:int} */
    public function generate(Period $period): array
    {
        $assignments = LoadAssignment::query()
            ->where('assignment_type', 'teaching')
            ->where('academic_term_id', $period->academic_term_id)
            ->whereNotNull('subject_id')
            ->whereNotNull('user_id')
            ->with(['subject:id,subject_type', 'section:id,sectionname,levelid'])
            ->get();

        $desired = [];
        foreach ($assignments as $a) {
            foreach ($this->roster($a, $period) as $row) {
                $desired[$row->student_id.'|'.$a->id] = [
                    'period_id' => $period->id,
                    'student_id' => (int) $row->student_id,
                    'load_assignment_id' => $a->id,
                    'teacher_id' => $a->user_id,
                    'subject_id' => $a->subject_id,
                    'section_id' => $a->section_id,
                    'grade_level' => (int) $row->grade_level,
                    'status' => 'pending',
                ];
            }
        }

        $existing = Task::where('period_id', $period->id)
            ->get(['id', 'student_id', 'load_assignment_id', 'teacher_id', 'status'])
            ->keyBy(fn ($t) => $t->student_id.'|'.$t->load_assignment_id);

        $created = 0;
        foreach (array_chunk(array_values(array_diff_key($desired, $existing->all())), 500) as $chunk) {
            Task::insert($chunk);
            $created += count($chunk);
        }

        $stale = $existing->diffKeys($desired)->filter(fn ($t) => in_array($t->status, self::OPEN_STATUSES, true));
        $removed = $stale->count();
        foreach ($stale->pluck('id')->chunk(500) as $ids) {
            Task::whereIn('id', $ids)->delete();
        }

        $updated = 0;
        foreach ($existing->intersectByKeys($desired) as $key => $task) {
            if (in_array($task->status, self::OPEN_STATUSES, true) && (int) $task->teacher_id !== (int) $desired[$key]['teacher_id']) {
                Task::whereKey($task->id)->update([
                    'teacher_id' => $desired[$key]['teacher_id'],
                    'subject_id' => $desired[$key]['subject_id'],
                    'section_id' => $desired[$key]['section_id'],
                ]);
                $updated++;
            }
        }

        return compact('created', 'removed', 'updated');
    }

    /**
     * Teaching loads that produced no tasks (typically an elective / science-core class whose
     * class-record roster is empty). Surfaced in Monitoring so the CID can chase the roster.
     *
     * @return array<int, array{teacher:?string, subject:?string, section:?string}>
     */
    public function emptyAssignments(Period $period): array
    {
        $withTasks = Task::where('period_id', $period->id)->whereNotNull('load_assignment_id')
            ->distinct()->pluck('load_assignment_id')->all();

        return LoadAssignment::query()
            ->where('assignment_type', 'teaching')->where('academic_term_id', $period->academic_term_id)
            ->whereNotNull('subject_id')->whereNotNull('user_id')
            ->whereNotIn('id', $withTasks)
            ->with(['faculty:id,name', 'subject:id,name', 'section:id,sectionname'])->get()
            ->map(fn ($a) => ['teacher' => $a->faculty?->name, 'subject' => $a->subject?->name, 'section' => $a->section?->sectionname])
            ->sortBy(fn ($r) => ($r['teacher'] ?? '').'|'.($r['subject'] ?? ''))->values()->all();
    }

    private function roster(LoadAssignment $a, Period $period): Collection
    {
        $query = DB::table('student_enrollments as se')
            ->where('se.school_year_id', $period->school_year_id)
            ->where('se.status', 'enrolled');

        if ($this->isCrossSection($a)) {
            // Electives / science-core: the teacher's own class-record roster is the source of truth.
            // Science Core has parallel classes of one subject (synthetic SCI-<code>-<n> sections), so when the
            // load has a section the class record must be that section's; only a legacy record whose
            // section_id is still NULL (pre-backfill electives) matches on subject + teacher alone.
            $query->whereIn('se.student_id', function ($sub) use ($a, $period) {
                $sub->select('crs.student_id')
                    ->from('class_record_students as crs')
                    ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
                    ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
                    ->where('cr.subject_id', $a->subject_id)
                    ->where('cr.teacher_id', $a->user_id)
                    ->where('cr.school_year_id', $period->school_year_id)
                    ->when($a->section_id, fn ($q) => $q->where(
                        fn ($w) => $w->where('cr.section_id', $a->section_id)->orWhereNull('cr.section_id')
                    ))
                    ->where('crs.is_active', true)
                    ->whereNotNull('crs.student_id');
            });
        } elseif ($a->section_id) {
            $query->where('se.section_id', $a->section_id);
        } else {
            return collect();
        }

        return $query->select('se.student_id', 'se.grade_level')->distinct()->get();
    }

    private function isCrossSection(LoadAssignment $a): bool
    {
        $name = (string) ($a->section?->sectionname ?? '');

        return in_array($a->subject?->subject_type, ['elective', 'science_core'], true)
            || str_starts_with($name, 'ELEC-')
            || str_starts_with($name, 'SCI-');
    }
}
```

- [ ] **Step 4: Permission seeder**

`database/seeders/TeacherEvaluationPermissionSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Student Evaluation of Teaching Performance permissions.
 *
 * NOTE: production never auto-seeds — run via ECS exec after deploy:
 *   php /var/www/artisan db:seed --class=Database\\Seeders\\TeacherEvaluationPermissionSeeder --force
 */
class TeacherEvaluationPermissionSeeder extends Seeder
{
    private const PERMISSIONS = [
        'cid.teacher-eval.manage' => 'Manage teacher evaluation periods, monitoring, results, moderation and release (CID)',
        'cid.teacher-eval.view-unit' => 'View released teacher evaluation results of teachers in own academic unit (AUH)',
        'cid.teacher-eval.view-own' => 'View own released teacher evaluation results (Faculty)',
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::firstOrCreate(['name' => $name], ['module' => 'CID', 'description' => $description]);
        }

        Role::firstOrCreate(['name' => 'CID Secretary']);

        $this->grant(['Administrator', 'CID Chief', 'CID Secretary'], ['cid.teacher-eval.manage', 'cid.teacher-eval.view-own']);
        $this->grant(['Administrator', 'CID Chief', 'AUH'], ['cid.teacher-eval.view-unit']);
        $this->grant(['Faculty', 'AUH'], ['cid.teacher-eval.view-own']);
    }

    private function grant(array $roleNames, array $permNames): void
    {
        $ids = Permission::whereIn('name', $permNames)->pluck('id')->all();
        foreach ($roleNames as $roleName) {
            Role::where('name', $roleName)->first()?->permissions()->syncWithoutDetaching($ids);
        }
    }
}
```

- [ ] **Step 5: Run tests and seeder**

Test command `--filter=TaskGenerationTest`. Expected: PASS (6). Then run the seeder in dev: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan db:seed --class=Database\\\\Seeders\\\\TeacherEvaluationPermissionSeeder"` and confirm no error.

- [ ] **Step 6: Commit**

```bash
git status --short
git add database/seeders/TeacherEvaluationPermissionSeeder.php app/Services/TeacherEvaluation/TaskGenerationService.php tests/Feature/TeacherEvaluation/TaskGenerationTest.php
git commit -m "feat(teacher-eval): task generation/sync and permissions seeder

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 4: Period lifecycle service, CID periods controller, routes, nav, pages

**Files:**
- Create: `app/Services/TeacherEvaluation/PeriodService.php`, `app/Services/TeacherEvaluation/IncompleteTasksException.php`
- Create: `app/Http/Controllers/CID/TeacherEvaluationPeriodController.php`
- Modify: `routes/cid.php` (append), `resources/js/Layouts/navigation.js` (after the "Competitions & Winnings" item)
- Create: `resources/js/Pages/CID/TeacherEvaluation/Index.vue`, `resources/js/Pages/CID/TeacherEvaluation/Show.vue`
- Test: `tests/Feature/TeacherEvaluation/PeriodLifecycleTest.php`

**Interfaces:**
- Consumes: `TaskGenerationService::generate` (Task 3)
- Produces:
  - `PeriodService::create(array $data): Period` (keys `academic_term_id, form_id, name, opens_on, closes_on`)
  - `PeriodService::open(Period $p, User $by): Period` (draft → open, generates tasks)
  - `PeriodService::sync(Period $p): array` (open only)
  - `PeriodService::incomplete(Period $p): int`
  - `PeriodService::close(Period $p, User $by, bool $force = false): Period` (throws `IncompleteTasksException` with public `int $incomplete`)
  - `PeriodService::reopen(Period $p, User $by): Period`
  - routes `cid.teacher-evaluations.{index,store,show,update,open,close,reopen,sync}`
  - (`finalize` is added in Task 8.)

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/PeriodLifecycleTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\IncompleteTasksException;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class PeriodLifecycleTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function seedClass(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
    }

    public function test_open_generates_tasks_and_marks_the_period_open(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $period = app(PeriodService::class)->create([
            'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2',
        ]);

        app(PeriodService::class)->open($period, $by);

        $this->assertSame('open', $period->fresh()->status);
        $this->assertSame($by->id, (int) $period->fresh()->opened_by);
        $this->assertSame(2, Task::where('period_id', $period->id)->count());
    }

    public function test_a_draft_form_cannot_be_used_for_a_period(): void
    {
        $draft = Form::create(['code' => 'X', 'version' => 'v1', 'status' => 'draft']);

        $this->expectException(\DomainException::class);
        app(PeriodService::class)->create(['academic_term_id' => $this->term()->id, 'form_id' => $draft->id, 'name' => 'Bad']);
    }

    public function test_only_one_period_can_be_open_at_a_time(): void
    {
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $a = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'A']);
        $b = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'B']);
        $svc->open($a, $by);

        $this->expectException(\DomainException::class);
        $svc->open($b, $by);
    }

    public function test_close_is_gated_by_incomplete_tasks_unless_forced(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);

        try {
            $svc->close($period, $by);
            $this->fail('close() should have thrown');
        } catch (IncompleteTasksException $e) {
            $this->assertSame(2, $e->incomplete);
        }
        $this->assertSame('open', $period->fresh()->status);

        $svc->close($period, $by, force: true);
        $this->assertSame('closed', $period->fresh()->status);
    }

    public function test_close_succeeds_when_every_task_is_submitted_or_excused(): void
    {
        $this->seedClass();
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);
        $tasks = Task::where('period_id', $period->id)->get();
        $tasks[0]->update(['status' => 'submitted']);
        $tasks[1]->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $svc->close($period, $by);

        $this->assertSame('closed', $period->fresh()->status);
    }

    public function test_closed_period_can_be_reopened(): void
    {
        $by = $this->employee();
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $by);
        $svc->close($period, $by);

        $svc->reopen($period, $by);

        $this->assertSame('open', $period->fresh()->status);
    }

    public function test_manage_permission_is_required_for_the_endpoints(): void
    {
        $period = $this->period();
        $nobody = $this->viewerWith([]);
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);

        $this->actingAs($nobody)->post(route('cid.teacher-evaluations.open', $period))->assertForbidden();
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.open', $period))->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('open', $period->fresh()->status);
    }

    public function test_close_endpoint_reports_the_incomplete_count(): void
    {
        $this->seedClass();
        $period = $this->period();
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.open', $period))->assertOk();

        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.close', $period))
            ->assertStatus(422)->assertJson(['incomplete' => 2]);
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.close', $period), ['force' => true])->assertOk();
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=PeriodLifecycleTest`. Expected: FAIL.

- [ ] **Step 3: Service**

`app/Services/TeacherEvaluation/IncompleteTasksException.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

class IncompleteTasksException extends \DomainException
{
    public function __construct(public readonly int $incomplete)
    {
        parent::__construct("{$incomplete} evaluation task(s) are still incomplete.");
    }
}
```

`app/Services/TeacherEvaluation/PeriodService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PeriodService
{
    public function __construct(private TaskGenerationService $tasks) {}

    public function create(array $data): Period
    {
        $this->assertPublished((int) $data['form_id']);
        $term = AcademicTerm::findOrFail($data['academic_term_id']);

        return Period::create([
            'school_year_id' => $term->school_year_id,
            'academic_term_id' => $term->id,
            'form_id' => $data['form_id'],
            'name' => $data['name'],
            'opens_on' => $data['opens_on'] ?? null,
            'closes_on' => $data['closes_on'] ?? null,
            'status' => 'draft',
        ]);
    }

    public function update(Period $period, array $data): Period
    {
        if ($period->status === 'finalized') {
            throw new \DomainException('A finalized period cannot be edited.');
        }
        $period->update(array_intersect_key($data, array_flip(['name', 'opens_on', 'closes_on'])));

        return $period;
    }

    public function open(Period $period, User $by): Period
    {
        if ($period->status !== 'draft') {
            throw new \DomainException('Only a draft period can be opened.');
        }
        $this->assertNoOtherOpen($period);

        return DB::transaction(function () use ($period, $by) {
            $this->tasks->generate($period);
            $period->update(['status' => 'open', 'opened_at' => now(), 'opened_by' => $by->id]);

            return $period;
        });
    }

    /** @return array{created:int, removed:int, updated:int} */
    public function sync(Period $period): array
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open period can be synced.');
        }

        return $this->tasks->generate($period);
    }

    public function incomplete(Period $period): int
    {
        return Task::where('period_id', $period->id)->whereIn('status', ['pending', 'in_progress'])->count();
    }

    public function close(Period $period, User $by, bool $force = false): Period
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open period can be closed.');
        }
        $incomplete = $this->incomplete($period);
        if ($incomplete > 0 && ! $force) {
            throw new IncompleteTasksException($incomplete);
        }
        $period->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id]);

        return $period;
    }

    public function reopen(Period $period, User $by): Period
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Only a closed period can be reopened.');
        }
        $this->assertNoOtherOpen($period);
        $period->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

        return $period;
    }

    private function assertPublished(int $formId): void
    {
        if (! Form::whereKey($formId)->where('status', 'published')->exists()) {
            throw new \DomainException('Only a published form can be used for a period.');
        }
    }

    private function assertNoOtherOpen(Period $period): void
    {
        if (Period::where('status', 'open')->where('id', '!=', $period->id)->exists()) {
            throw new \DomainException('Another evaluation period is already open. Close it first.');
        }
    }
}
```

- [ ] **Step 4: Controller**

`app/Http/Controllers/CID/TeacherEvaluationPeriodController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\IncompleteTasksException;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationPeriodController extends Controller
{
    public function __construct(private PeriodService $periods) {}

    public function index()
    {
        $counts = Task::selectRaw("period_id, COUNT(*) as total, SUM(status IN ('submitted','excused')) as done")
            ->groupBy('period_id')->get()->keyBy('period_id');

        return Inertia::render('CID/TeacherEvaluation/Index', [
            'periods' => Period::with(['term:id,name', 'schoolYear:id,name'])->orderByDesc('id')->get()->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'status' => $p->status,
                'term' => $p->term?->name, 'school_year' => $p->schoolYear?->name,
                'opens_on' => $p->opens_on?->toDateString(), 'closes_on' => $p->closes_on?->toDateString(),
                'total' => (int) ($counts[$p->id]->total ?? 0), 'done' => (int) ($counts[$p->id]->done ?? 0),
            ]),
            'terms' => AcademicTerm::with('schoolYear:id,name')->orderByDesc('start_date')->get()
                ->map(fn ($t) => ['id' => $t->id, 'label' => ($t->schoolYear?->name ?? '').' — '.$t->name]),
            'forms' => Form::where('status', 'published')->orderByDesc('id')->get()
                ->map(fn ($f) => ['id' => $f->id, 'label' => "{$f->code} {$f->version}"]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'academic_term_id' => 'required|integer|exists:academic_terms,id',
            'form_id' => 'required|integer|exists:teacher_eval_forms,id',
            'opens_on' => 'nullable|date',
            'closes_on' => 'nullable|date|after_or_equal:opens_on',
        ]);

        try {
            $period = $this->periods->create($data);
        } catch (\DomainException $e) {
            return back()->withErrors(['form_id' => $e->getMessage()]);
        }
        $this->audit('create', $period);

        return redirect()->route('cid.teacher-evaluations.show', $period)->with('success', 'Evaluation period created.');
    }

    public function show(Period $period)
    {
        $period->load(['term:id,name', 'schoolYear:id,name', 'form:id,code,version']);

        return Inertia::render('CID/TeacherEvaluation/Show', [
            'period' => [
                'id' => $period->id, 'name' => $period->name, 'status' => $period->status,
                'term' => $period->term?->name, 'school_year' => $period->schoolYear?->name,
                'form' => $period->form ? "{$period->form->code} {$period->form->version}" : null,
                'opens_on' => $period->opens_on?->toDateString(), 'closes_on' => $period->closes_on?->toDateString(),
            ],
            'counts' => Task::where('period_id', $period->id)->selectRaw('status, COUNT(*) as n')
                ->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function update(Request $request, Period $period)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'opens_on' => 'nullable|date',
            'closes_on' => 'nullable|date|after_or_equal:opens_on',
        ]);

        try {
            $this->periods->update($period, $data);
        } catch (\DomainException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return back()->with('success', 'Period updated.');
    }

    public function open(Request $request, Period $period): JsonResponse
    {
        return $this->run('open', $period, fn () => $this->periods->open($period, $request->user()));
    }

    public function close(Request $request, Period $period): JsonResponse
    {
        return $this->run('close', $period, fn () => $this->periods->close($period, $request->user(), $request->boolean('force')));
    }

    public function reopen(Request $request, Period $period): JsonResponse
    {
        return $this->run('reopen', $period, fn () => $this->periods->reopen($period, $request->user()));
    }

    public function sync(Period $period): JsonResponse
    {
        return $this->run('sync', $period, fn () => $this->periods->sync($period));
    }

    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (IncompleteTasksException $e) {
            return response()->json(['message' => $e->getMessage(), 'incomplete' => $e->incomplete], 422);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit($action, $period);

        return response()->json(['ok' => true]);
    }

    private function audit(string $action, Period $period): void
    {
        AuditLogger::log([
            'action' => "teacher_eval.period.{$action}",
            'auditable_type' => Period::class,
            'auditable_id' => $period->id,
            'new_values' => ['status' => $period->fresh()?->status],
        ]);
    }
}
```

- [ ] **Step 5: Routes**

Append to `routes/cid.php` (add `use App\Http\Controllers\CID\TeacherEvaluationPeriodController;` to the imports at the top):

```php
// Student Evaluation of Teaching Performance (CID-17) — CID workspace.
Route::middleware(['auth', 'permission:cid.teacher-eval.manage'])
    ->prefix('cid/teacher-evaluations')
    ->name('cid.teacher-evaluations.')
    ->group(function () {
        Route::get('/',                   [TeacherEvaluationPeriodController::class, 'index'])->name('index');
        Route::post('/',                  [TeacherEvaluationPeriodController::class, 'store'])->name('store');
        Route::get('/{period}',           [TeacherEvaluationPeriodController::class, 'show'])->name('show')->whereNumber('period');
        Route::put('/{period}',           [TeacherEvaluationPeriodController::class, 'update'])->name('update')->whereNumber('period');
        Route::post('/{period}/open',     [TeacherEvaluationPeriodController::class, 'open'])->name('open')->whereNumber('period');
        Route::post('/{period}/close',    [TeacherEvaluationPeriodController::class, 'close'])->name('close')->whereNumber('period');
        Route::post('/{period}/reopen',   [TeacherEvaluationPeriodController::class, 'reopen'])->name('reopen')->whereNumber('period');
        Route::post('/{period}/sync',     [TeacherEvaluationPeriodController::class, 'sync'])->name('sync')->whereNumber('period');
    });
```

- [ ] **Step 6: Run tests** — `--filter=PeriodLifecycleTest`. Expected: PASS (8).

- [ ] **Step 7: Nav entry**

In `resources/js/Layouts/navigation.js`, after the `Competitions & Winnings` item add:

```js
  {
    label: "Teacher Evaluations",
    routeName: "cid.teacher-evaluations.index",
    href: route("cid.teacher-evaluations.index"),
    icon: ClipboardDocumentCheckIcon,
    permissions: ["cid.teacher-eval.manage"],
  },
```

Add `ClipboardDocumentCheckIcon` to the existing `@heroicons/vue/24/outline` import at the top of the file if it is not already imported. (The AUH "Unit Results" and teacher "My Evaluations" entries are added in Task 12.)

- [ ] **Step 8: Index page**

`resources/js/Pages/CID/TeacherEvaluation/Index.vue`:

```vue
<script setup>
import { ref } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periods: Array, terms: Array, forms: Array })

const showCreate = ref(false)
const form = useForm({
  name: '', academic_term_id: props.terms[0]?.id ?? '', form_id: props.forms[0]?.id ?? '', opens_on: '', closes_on: '',
})

const STATUS = {
  draft: 'bg-slate-100 text-slate-600',
  open: 'bg-emerald-50 text-emerald-700',
  closed: 'bg-amber-50 text-amber-700',
  finalized: 'bg-sky-50 text-sky-700',
}
const pct = (p) => (p.total ? Math.round((p.done / p.total) * 100) : 0)
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—')

function submit() {
  form.post(route('cid.teacher-evaluations.store'), {
    preserveScroll: true,
    onSuccess: () => { showCreate.value = false; form.reset('name', 'opens_on', 'closes_on') },
  })
}
</script>

<template>
  <Head title="Teacher Evaluations" />
  <AdminLayout title="Teacher Evaluations">
    <div class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6">
      <div class="flex items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">Student Evaluation of Teaching Performance</h1>
          <p class="mt-1 text-sm text-slate-500">Schedule evaluation periods, monitor completion, and release results to teachers.</p>
        </div>
        <button class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="showCreate = true">
          <PlusIcon class="h-4 w-4" /> New period
        </button>
      </div>

      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white">
        <Link v-for="p in periods" :key="p.id" :href="route('cid.teacher-evaluations.show', p.id)" class="flex items-center gap-4 p-4 hover:bg-slate-50">
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2">
              <span class="truncate font-medium text-slate-900">{{ p.name }}</span>
              <span class="rounded-full px-2 py-0.5 text-xs font-medium capitalize" :class="STATUS[p.status]">{{ p.status }}</span>
            </div>
            <div class="mt-0.5 text-xs text-slate-500">{{ p.school_year }} · {{ p.term }} · {{ fmt(p.opens_on) }} – {{ fmt(p.closes_on) }}</div>
          </div>
          <div class="w-40 shrink-0">
            <div class="flex justify-between text-xs text-slate-500"><span>Completion</span><span>{{ pct(p) }}%</span></div>
            <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(p) + '%' }" /></div>
          </div>
        </Link>
        <p v-if="!periods.length" class="p-8 text-center text-sm text-slate-500">No evaluation periods yet. Create the first one.</p>
      </div>
    </div>

    <div v-if="showCreate" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="showCreate = false">
      <form class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="submit">
        <h2 class="text-lg font-semibold text-slate-900">New evaluation period</h2>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Name
          <input v-model="form.name" required maxlength="120" placeholder="2nd Semester SY 2025-2026" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Term
          <select v-model="form.academic_term_id" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="t in terms" :key="t.id" :value="t.id">{{ t.label }}</option>
          </select>
        </label>
        <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Evaluation form
          <select v-model="form.form_id" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm normal-case tracking-normal text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option v-for="f in forms" :key="f.id" :value="f.id">{{ f.label }}</option>
          </select>
        </label>
        <div class="grid grid-cols-2 gap-3">
          <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduled start
            <input v-model="form.opens_on" type="date" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Scheduled end
            <input v-model="form.closes_on" type="date" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
        </div>
        <p v-if="form.errors.form_id || form.errors.closes_on" class="text-sm text-rose-600">{{ form.errors.form_id || form.errors.closes_on }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="showCreate = false">Cancel</button>
          <button type="submit" :disabled="form.processing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60">Create</button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 9: Show page shell (Overview tab + lifecycle actions)**

`resources/js/Pages/CID/TeacherEvaluation/Show.vue`:

```vue
<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, counts: Object })

const tab = ref('overview')
const busy = ref(false)
const error = ref('')
const gate = ref(null) // { incomplete: n } when close is blocked

const TABS = [{ key: 'overview', label: 'Overview' }]
const STATUS = {
  draft: 'bg-slate-100 text-slate-600', open: 'bg-emerald-50 text-emerald-700',
  closed: 'bg-amber-50 text-amber-700', finalized: 'bg-sky-50 text-sky-700',
}

const n = (k) => Number(props.counts?.[k] ?? 0)
const total = computed(() => ['pending', 'in_progress', 'submitted', 'excused'].reduce((s, k) => s + n(k), 0))
const done = computed(() => n('submitted') + n('excused'))
const pct = computed(() => (total.value ? Math.round((done.value / total.value) * 100) : 0))
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—')

async function act(name, payload = {}) {
  busy.value = true
  error.value = ''
  try {
    await axios.post(route(`cid.teacher-evaluations.${name}`, props.period.id), payload)
    gate.value = null
    router.reload()
  } catch (e) {
    if (name === 'close' && e.response?.data?.incomplete !== undefined) gate.value = e.response.data
    else error.value = e.response?.data?.message ?? 'Something went wrong.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout :title="period.name">
    <div class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
      <Link :href="route('cid.teacher-evaluations.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700">
        <ArrowLeftIcon class="h-4 w-4" /> All periods
      </Link>

      <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <div class="flex items-center gap-2">
            <h1 class="text-xl font-semibold text-slate-900">{{ period.name }}</h1>
            <span class="rounded-full px-2 py-0.5 text-xs font-medium capitalize" :class="STATUS[period.status]">{{ period.status }}</span>
          </div>
          <p class="mt-1 text-sm text-slate-500">{{ period.school_year }} · {{ period.term }} · {{ period.form }} · Scheduled {{ fmt(period.opens_on) }} – {{ fmt(period.closes_on) }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button v-if="period.status === 'draft'" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="act('open')">Open evaluation</button>
          <button v-if="period.status === 'open'" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="act('sync')">Sync students</button>
          <button v-if="period.status === 'open'" :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="act('close')">Close evaluation</button>
          <button v-if="period.status === 'closed'" :disabled="busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="act('reopen')">Reopen</button>
        </div>
      </div>

      <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

      <nav class="flex gap-1 border-b border-slate-200">
        <button v-for="t in TABS" :key="t.key" class="-mb-px border-b-2 px-4 py-2 text-sm font-medium" :class="tab === t.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'" @click="tab = t.key">{{ t.label }}</button>
      </nav>

      <section v-if="tab === 'overview'" class="space-y-4">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Evaluations</div><div class="mt-1 text-2xl font-semibold text-slate-900">{{ total.toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Submitted</div><div class="mt-1 text-2xl font-semibold text-emerald-700">{{ n('submitted').toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pending</div><div class="mt-1 text-2xl font-semibold text-amber-700">{{ (n('pending') + n('in_progress')).toLocaleString('en-PH') }}</div></div>
          <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Excused</div><div class="mt-1 text-2xl font-semibold text-slate-700">{{ n('excused').toLocaleString('en-PH') }}</div></div>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-4">
          <div class="flex justify-between text-sm text-slate-600"><span>Overall completion</span><span class="font-medium">{{ pct }}%</span></div>
          <div class="mt-2 h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-600 transition-all" :style="{ width: pct + '%' }" /></div>
        </div>
      </section>
    </div>

    <div v-if="gate" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="gate = null">
      <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
        <h2 class="text-lg font-semibold text-slate-900">Some evaluations are incomplete</h2>
        <p class="text-sm text-slate-600">{{ gate.incomplete.toLocaleString('en-PH') }} student evaluation(s) have not been submitted. Closing now leaves them as missed. You can still reopen the period before results are finalized.</p>
        <div class="flex justify-end gap-2">
          <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="gate = null">Keep open</button>
          <button :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="act('close', { force: true })">Close anyway</button>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 10: Build check and commit**

Run the `/build` skill (Vite build) and confirm it succeeds. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/PeriodService.php app/Services/TeacherEvaluation/IncompleteTasksException.php \
  app/Http/Controllers/CID/TeacherEvaluationPeriodController.php routes/cid.php resources/js/Layouts/navigation.js \
  resources/js/Pages/CID/TeacherEvaluation/Index.vue resources/js/Pages/CID/TeacherEvaluation/Show.vue \
  tests/Feature/TeacherEvaluation/PeriodLifecycleTest.php
git commit -m "feat(teacher-eval): period lifecycle, CID periods pages and nav

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 5: Student evaluation backend (list, autosave draft, submit)

**Files:**
- Create: `app/Services/TeacherEvaluation/StudentEvaluationService.php`
- Create: `app/Http/Controllers/StudentPortal/TeacherEvaluationController.php`
- Modify: `routes/web.php` (inside the `student.portal` group, after the `praise-surveys` routes), `app/Http/Controllers/StudentPortal/DashboardController.php`
- Test: `tests/Feature/TeacherEvaluation/StudentEvaluationTest.php`

**Interfaces:**
- Consumes: `PeriodService::open`, models, `config('teacher_evaluation.scale')`
- Produces:
  - `StudentEvaluationService::openPeriod(): ?Period`
  - `::tasksFor(int $studentId, Period $period): Collection<Task>`
  - `::taskFor(int $studentId, int $taskId): Task` (404 when not the student's)
  - `::formPayload(Period $period): array` → `['sections' => [['id','number','title','items'=>[['id','number','text']]]]]`
  - `::saveDraft(Task $task, array $answers, ?string $strengths, ?string $suggestions): void`
  - `::submit(Task $task, array $answers, ?string $strengths, ?string $suggestions): void`
  - `::dashboardCard(int $studentId): ?array` → `['period'=>string,'pending'=>int,'total'=>int]`
  - routes `student-portal.teacher-evaluations.{index,show,draft,submit}`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/StudentEvaluationTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\ResponseItem;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class StudentEvaluationTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private array $students = [];
    private Period $openPeriod;

    private function openPeriodWithStudents(int $count = 2): void
    {
        $section = $this->section();
        $this->students = $this->enroll($section, $count);
        $this->teach($this->teacher(), $this->subject(), $section);
        $svc = app(PeriodService::class);
        $this->openPeriod = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->openPeriod, $this->employee());
    }

    private function fullAnswers(int $score = 5): array
    {
        return Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
    }

    private function taskOf(int $studentId): Task
    {
        return Task::where('student_id', $studentId)->firstOrFail();
    }

    public function test_index_lists_only_the_signed_in_students_tasks(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('period.name', 'Sem 2')->has('tasks', 1)
                ->where('tasks.0.teacher', 'Mary Ann Ganzon')->where('tasks.0.status', 'pending'));
    }

    public function test_index_with_no_open_period_shows_an_empty_state_not_an_error(): void
    {
        $section = $this->section();
        [$student] = $this->enroll($section, 1);
        $this->loginAsStudent($student);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('period', null)->has('tasks', 0));
    }

    public function test_student_with_no_tasks_in_an_open_period_gets_an_empty_list(): void
    {
        $this->openPeriodWithStudents(1);
        $section = $this->section('Ruby');
        [$other] = $this->enroll($section, 1); // enrolled but nobody teaches Ruby
        $this->loginAsStudent($other);

        $this->get(route('student-portal.teacher-evaluations.index'))
            ->assertOk()->assertInertia(fn ($page) => $page->has('tasks', 0));
    }

    public function test_draft_autosave_merges_answers_and_marks_in_progress(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        [$a, $b] = Item::orderBy('id')->limit(2)->pluck('id')->all();

        $this->putJson(route('student-portal.teacher-evaluations.draft', $task), ['answers' => [$a => 4]])->assertOk();
        $this->putJson(route('student-portal.teacher-evaluations.draft', $task), ['answers' => [$b => 5], 'strengths' => 'Funny'])->assertOk();

        $task->refresh();
        $this->assertSame('in_progress', $task->status);
        $this->assertSame(4, $task->draft['answers'][$a]);
        $this->assertSame(5, $task->draft['answers'][$b]);
        $this->assertSame('Funny', $task->draft['strengths']);
    }

    public function test_score_outside_1_to_5_is_rejected(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $itemId = Item::value('id');

        $this->putJson(route('student-portal.teacher-evaluations.draft', $this->taskOf($this->students[0])), ['answers' => [$itemId => 6]])
            ->assertStatus(422);
    }

    public function test_submit_stores_an_anonymous_response_and_locks_the_task(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), [
            'answers' => $this->fullAnswers(5), 'strengths' => 'Explains well', 'suggestions' => '',
        ])->assertOk();

        $task->refresh();
        $this->assertSame('submitted', $task->status);
        $this->assertNull($task->draft);
        $this->assertSame(now()->toDateString(), $task->submitted_on->toDateString());

        $response = Response::firstOrFail();
        $this->assertSame($task->teacher_id, (int) $response->teacher_id);
        $this->assertSame('Explains well', $response->strengths);
        $this->assertNull($response->suggestions);
        $this->assertSame(21, ResponseItem::where('response_id', $response->id)->count());
        foreach (Schema::getColumnListing('teacher_eval_responses') as $col) {
            $this->assertNotEquals($this->students[0], $response->{$col} ?? null, "response.$col must not hold the student id");
        }
    }

    public function test_submit_requires_every_item(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $answers = $this->fullAnswers();
        unset($answers[Item::value('id')]);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->taskOf($this->students[0])), ['answers' => $answers])
            ->assertStatus(422);
        $this->assertSame(0, Response::count());
    }

    public function test_submitting_twice_creates_only_one_response(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        $payload = ['answers' => $this->fullAnswers()];

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), $payload)->assertOk();
        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), $payload)->assertStatus(409);

        $this->assertSame(1, Response::count());
    }

    public function test_submit_after_the_period_closes_is_forbidden(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        app(PeriodService::class)->close($this->openPeriod, $this->employee(), force: true);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $this->taskOf($this->students[0])), ['answers' => $this->fullAnswers()])
            ->assertForbidden();
        $this->assertSame(0, Response::count());
    }

    public function test_an_excused_task_cannot_be_submitted(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $task = $this->taskOf($this->students[0]);
        $task->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $this->postJson(route('student-portal.teacher-evaluations.submit', $task), ['answers' => $this->fullAnswers()])->assertStatus(409);
    }

    public function test_a_student_cannot_touch_another_students_task(): void
    {
        $this->openPeriodWithStudents();
        $this->loginAsStudent($this->students[0]);
        $theirs = $this->taskOf($this->students[1]);

        $this->get(route('student-portal.teacher-evaluations.show', $theirs))->assertNotFound();
        $this->putJson(route('student-portal.teacher-evaluations.draft', $theirs), ['answers' => []])->assertNotFound();
        $this->postJson(route('student-portal.teacher-evaluations.submit', $theirs), ['answers' => $this->fullAnswers()])->assertNotFound();
    }

    public function test_dashboard_card_counts_pending_tasks(): void
    {
        $this->openPeriodWithStudents();
        $card = app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->dashboardCard($this->students[0]);

        $this->assertSame(['period' => 'Sem 2', 'pending' => 1, 'total' => 1], $card);
        $this->assertNull(app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->dashboardCard(999999999));
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=StudentEvaluationTest`. Expected: FAIL (route not defined).

- [ ] **Step 3: Service**

`app/Services/TeacherEvaluation/StudentEvaluationService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\ResponseItem;
use App\Models\TeacherEvaluation\Section;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentEvaluationService
{
    private const MAX_COMMENT = 2000;

    public function openPeriod(): ?Period
    {
        return Period::where('status', 'open')->first();
    }

    public function tasksFor(int $studentId, Period $period): Collection
    {
        return Task::where('period_id', $period->id)->where('student_id', $studentId)
            ->with(['teacher:id,name', 'subject:id,name'])->get()
            ->sortBy(fn ($t) => $t->subject?->name)->values();
    }

    public function taskFor(int $studentId, int $taskId): Task
    {
        return Task::where('student_id', $studentId)->with(['period', 'teacher:id,name', 'subject:id,name'])->findOrFail($taskId);
    }

    public function formPayload(Period $period): array
    {
        return [
            'sections' => Section::where('form_id', $period->form_id)->orderBy('sort_order')->with('items')->get()
                ->map(fn ($s) => [
                    'id' => $s->id, 'number' => $s->number, 'title' => $s->title,
                    'items' => $s->items->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'text' => $i->text])->values(),
                ])->values()->all(),
        ];
    }

    public function saveDraft(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        DB::transaction(function () use ($task, $answers, $strengths, $suggestions) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $period = Period::findOrFail($locked->period_id);
            $this->assertWritable($locked, $period);

            $draft = $locked->draft ?? [];
            $merged = $this->cleanAnswers($period, $draft['answers'] ?? []) + [];
            foreach ($this->cleanAnswers($period, $answers) as $itemId => $score) {
                $merged[$itemId] = $score;
            }

            $locked->update([
                'status' => 'in_progress',
                'draft' => [
                    'answers' => $merged,
                    'strengths' => $strengths !== null ? $this->cleanText($strengths) : ($draft['strengths'] ?? null),
                    'suggestions' => $suggestions !== null ? $this->cleanText($suggestions) : ($draft['suggestions'] ?? null),
                ],
            ]);
        });
    }

    public function submit(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        DB::transaction(function () use ($task, $answers, $strengths, $suggestions) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $period = Period::findOrFail($locked->period_id);
            $this->assertWritable($locked, $period);

            $draft = $locked->draft ?? [];
            $merged = $this->cleanAnswers($period, $draft['answers'] ?? []);
            foreach ($this->cleanAnswers($period, $answers) as $itemId => $score) {
                $merged[$itemId] = $score;
            }
            if (array_diff($this->itemIds($period), array_keys($merged))) {
                abort(422, 'Please rate every item before submitting.');
            }

            $response = Response::create([
                'period_id' => $locked->period_id,
                'teacher_id' => $locked->teacher_id,
                'subject_id' => $locked->subject_id,
                'section_id' => $locked->section_id,
                'grade_level' => $locked->grade_level,
                'strengths' => $this->cleanText($strengths ?? ($draft['strengths'] ?? null)),
                'suggestions' => $this->cleanText($suggestions ?? ($draft['suggestions'] ?? null)),
            ]);
            ResponseItem::insert(collect($merged)->map(fn ($score, $itemId) => [
                'response_id' => $response->id, 'item_id' => $itemId, 'score' => $score,
            ])->values()->all());

            $locked->update(['status' => 'submitted', 'draft' => null, 'submitted_on' => now()->toDateString()]);
        });
    }

    /** @return array{period:string, pending:int, total:int}|null */
    public function dashboardCard(int $studentId): ?array
    {
        $period = $this->openPeriod();
        if (! $period) {
            return null;
        }
        $tasks = $this->tasksFor($studentId, $period);
        if ($tasks->isEmpty()) {
            return null;
        }

        return [
            'period' => $period->name,
            'pending' => $tasks->whereIn('status', ['pending', 'in_progress'])->count(),
            'total' => $tasks->count(),
        ];
    }

    private function assertWritable(Task $task, Period $period): void
    {
        abort_unless($period->status === 'open', 403, 'This evaluation period is closed.');
        abort_if(in_array($task->status, ['submitted', 'excused'], true), 409, 'This evaluation is already complete.');
    }

    /** @return int[] */
    private function itemIds(Period $period): array
    {
        return Item::whereIn('section_id', Section::where('form_id', $period->form_id)->pluck('id'))->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,int> item_id => score; aborts 422 on an unknown item or an out-of-range score */
    private function cleanAnswers(Period $period, array $answers): array
    {
        $allowed = array_flip($this->itemIds($period));
        $out = [];
        foreach ($answers as $itemId => $score) {
            $itemId = (int) $itemId;
            if (! isset($allowed[$itemId]) || ! is_numeric($score) || (int) $score < 1 || (int) $score > 5) {
                abort(422, 'Invalid rating.');
            }
            $out[$itemId] = (int) $score;
        }

        return $out;
    }

    private function cleanText(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, self::MAX_COMMENT);
    }
}
```

- [ ] **Step 4: Controller**

`app/Http/Controllers/StudentPortal/TeacherEvaluationController.php`:

```php
<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationController extends Controller
{
    public function __construct(private StudentEvaluationService $service) {}

    private function studentId(): int
    {
        $id = Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');
        abort_unless($id, 403);

        return (int) $id;
    }

    public function index()
    {
        $studentId = $this->studentId();
        $period = $this->service->openPeriod();

        return Inertia::render('StudentPortal/TeacherEvaluation/Index', [
            'period' => $period ? [
                'id' => $period->id, 'name' => $period->name,
                'opens_on' => $period->opens_on?->toDateString(), 'closes_on' => $period->closes_on?->toDateString(),
            ] : null,
            'tasks' => $period
                ? $this->service->tasksFor($studentId, $period)->map(fn ($t) => [
                    'id' => $t->id, 'teacher' => $t->teacher?->name, 'subject' => $t->subject?->name, 'status' => $t->status,
                ])->values()
                : [],
        ]);
    }

    public function show(int $task)
    {
        $model = $this->service->taskFor($this->studentId(), $task);
        if ($model->period->status !== 'open' || $model->isDone()) {
            return redirect()->route('student-portal.teacher-evaluations.index');
        }

        return Inertia::render('StudentPortal/TeacherEvaluation/Form', [
            'task' => ['id' => $model->id, 'teacher' => $model->teacher?->name, 'subject' => $model->subject?->name, 'status' => $model->status],
            'period' => ['name' => $model->period->name],
            'form' => $this->service->formPayload($model->period),
            'scale' => config('teacher_evaluation.scale'),
            'draft' => [
                'answers' => (object) ($model->draft['answers'] ?? []),
                'strengths' => $model->draft['strengths'] ?? '',
                'suggestions' => $model->draft['suggestions'] ?? '',
            ],
        ]);
    }

    public function draft(Request $request, int $task): JsonResponse
    {
        $data = $this->validated($request);
        $this->service->saveDraft($this->service->taskFor($this->studentId(), $task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, int $task): JsonResponse
    {
        $data = $this->validated($request);
        $this->service->submit($this->service->taskFor($this->studentId(), $task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'answers' => 'nullable|array',
            'answers.*' => 'nullable|integer|between:1,5',
            'strengths' => 'nullable|string|max:2000',
            'suggestions' => 'nullable|string|max:2000',
        ]);
    }
}
```

- [ ] **Step 5: Routes and dashboard prop**

In `routes/web.php`, inside the `Route::middleware('student.portal')->group(function () {` block, after the three `praise-surveys` routes add:

```php
        Route::get('/teacher-evaluations',                [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'index'])->name('teacher-evaluations.index');
        Route::get('/teacher-evaluations/{task}',         [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'show'])->name('teacher-evaluations.show')->whereNumber('task');
        Route::put('/teacher-evaluations/{task}/draft',   [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'draft'])->name('teacher-evaluations.draft')->whereNumber('task');
        Route::post('/teacher-evaluations/{task}/submit', [\App\Http\Controllers\StudentPortal\TeacherEvaluationController::class, 'submit'])->name('teacher-evaluations.submit')->whereNumber('task');
```

Replace `DashboardController::index` with:

```php
    public function index(PortalDashboardService $service, \App\Services\TeacherEvaluation\StudentEvaluationService $evaluations)
    {
        $overview = $service->overview(
            session('student_pisaysystemID'),
            (int) session('student_grade_level'),
        );

        $studentId = \App\Models\Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');

        return Inertia::render('StudentPortal/Dashboard', $overview + [
            'teacher_evaluation' => $studentId ? $evaluations->dashboardCard((int) $studentId) : null,
        ]);
    }
```

- [ ] **Step 6: Run tests** — `--filter=StudentEvaluationTest`. Expected: PASS (11). Also run `--filter=PraiseSurveyControllerTest` to confirm the portal group still works.

- [ ] **Step 7: Commit**

```bash
git status --short
git add app/Services/TeacherEvaluation/StudentEvaluationService.php app/Http/Controllers/StudentPortal/TeacherEvaluationController.php \
  app/Http/Controllers/StudentPortal/DashboardController.php routes/web.php tests/Feature/TeacherEvaluation/StudentEvaluationTest.php
git commit -m "feat(teacher-eval): student evaluation backend with anonymous submit

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 6: Student portal UI (list, rating wizard, dashboard card)

**Files:**
- Create: `resources/js/Pages/StudentPortal/TeacherEvaluation/Index.vue`, `resources/js/Pages/StudentPortal/TeacherEvaluation/Form.vue`, `resources/js/Pages/StudentPortal/TeacherEvaluationCard.vue`
- Modify: `resources/js/Pages/StudentPortal/Dashboard.vue` (add prop + render the card above the "Student banner")

**Interfaces:**
- Consumes: Inertia props from Task 5 — Index: `period|null`, `tasks[{id,teacher,subject,status}]`; Form: `task`, `period`, `form.sections[{id,number,title,items[{id,number,text}]}]`, `scale[{score,label,hint}]`, `draft{answers,strengths,suggestions}`; routes `student-portal.teacher-evaluations.{index,show,draft,submit}`.
- Produces: the three pages. No new backend.

- [ ] **Step 1: Index page**

`resources/js/Pages/StudentPortal/TeacherEvaluation/Index.vue`:

```vue
<script setup>
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { CheckCircleIcon, ClockIcon, ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ period: Object, tasks: Array })

const total = computed(() => props.tasks.length)
const done = computed(() => props.tasks.filter((t) => t.status === 'submitted' || t.status === 'excused').length)
const pct = computed(() => (total.value ? Math.round((done.value / total.value) * 100) : 0))
const fmt = (d) => (d ? new Date(d).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' }) : null)

const CHIP = {
  pending: ['Not started', 'bg-slate-100 text-slate-600'],
  in_progress: ['In progress', 'bg-amber-50 text-amber-700'],
  submitted: ['Submitted', 'bg-emerald-50 text-emerald-700'],
  excused: ['Excused', 'bg-slate-100 text-slate-500'],
}
</script>

<template>
  <Head title="Teacher Evaluation" />
  <StudentPortalLayout title="Teacher Evaluation">
    <div class="mx-auto max-w-2xl space-y-6 py-6 px-4">
      <template v-if="period">
        <header>
          <p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">Teacher Evaluation</p>
          <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ period.name }}</h1>
          <p v-if="period.opens_on" class="mt-1 text-sm text-slate-500">
            Scheduled {{ fmt(period.opens_on) }}<span v-if="period.closes_on"> – {{ fmt(period.closes_on) }}</span>
          </p>
        </header>

        <div v-if="total" class="rounded-2xl border border-slate-200 bg-white p-5">
          <div class="flex items-baseline justify-between">
            <span class="text-sm text-slate-600">{{ done }} of {{ total }} teachers evaluated</span>
            <span class="text-sm font-semibold text-indigo-600">{{ pct }}%</span>
          </div>
          <div class="mt-3 h-2 rounded-full bg-slate-100">
            <div class="h-2 rounded-full transition-all duration-500" :class="pct === 100 ? 'bg-emerald-500' : 'bg-indigo-500'" :style="{ width: pct + '%' }" />
          </div>
          <p v-if="pct === 100" class="mt-3 text-sm text-emerald-700">All done. Thank you for your honest feedback.</p>
        </div>

        <ul class="space-y-3">
          <li v-for="t in tasks" :key="t.id">
            <component
              :is="t.status === 'submitted' || t.status === 'excused' ? 'div' : Link"
              :href="t.status === 'submitted' || t.status === 'excused' ? undefined : route('student-portal.teacher-evaluations.show', t.id)"
              class="flex items-center gap-4 rounded-2xl border border-slate-200 bg-white p-4"
              :class="t.status === 'submitted' || t.status === 'excused' ? 'opacity-80' : 'hover:border-indigo-300'"
            >
              <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full" :class="t.status === 'submitted' ? 'bg-emerald-50 text-emerald-600' : 'bg-indigo-50 text-indigo-600'">
                <CheckCircleIcon v-if="t.status === 'submitted'" class="h-6 w-6" />
                <ClockIcon v-else-if="t.status === 'in_progress'" class="h-6 w-6" />
                <ClipboardDocumentCheckIcon v-else class="h-6 w-6" />
              </div>
              <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-slate-900">{{ t.teacher }}</p>
                <p class="truncate text-sm text-slate-500">{{ t.subject }}</p>
              </div>
              <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-medium" :class="CHIP[t.status][1]">{{ CHIP[t.status][0] }}</span>
            </component>
          </li>
        </ul>
        <p v-if="!tasks.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">
          You have no teachers to evaluate in this period.
        </p>
      </template>

      <div v-else class="rounded-2xl border border-dashed border-slate-300 p-10 text-center">
        <p class="font-medium text-slate-800">No evaluation is open right now</p>
        <p class="mt-1 text-sm text-slate-500">The CID will open the evaluation when your class is scheduled.</p>
      </div>
    </div>
  </StudentPortalLayout>
</template>
```

- [ ] **Step 2: Rating wizard**

`resources/js/Pages/StudentPortal/TeacherEvaluation/Form.vue`:

```vue
<script setup>
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import { ArrowLeftIcon, ArrowRightIcon, CheckIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ task: Object, period: Object, form: Object, scale: Array, draft: Object })

const answers = reactive({ ...(props.draft.answers ?? {}) })
const strengths = ref(props.draft.strengths ?? '')
const suggestions = ref(props.draft.suggestions ?? '')
const saving = ref('idle') // idle | saving | saved | error
const submitting = ref(false)
const error = ref('')

const steps = computed(() => [
  { key: 'intro', label: 'Start' },
  ...props.form.sections.map((s) => ({ key: `s${s.id}`, label: `Section ${s.number}`, section: s })),
  { key: 'comments', label: 'Comments' },
  { key: 'review', label: 'Review' },
])

function firstIncompleteStep() {
  if (!Object.keys(answers).length) return 0
  const i = props.form.sections.findIndex((s) => s.items.some((it) => !answers[it.id]))
  return i === -1 ? props.form.sections.length + 1 : i + 1
}

const stepIndex = ref(firstIncompleteStep())
const current = computed(() => steps.value[stepIndex.value])
const items = computed(() => current.value.section?.items ?? [])
const activeItem = ref(0)

const sectionDone = (s) => s.items.every((it) => answers[it.id])
const allItems = computed(() => props.form.sections.flatMap((s) => s.items))
const unanswered = computed(() => allItems.value.filter((it) => !answers[it.id]))
const allDone = computed(() => unanswered.value.length === 0)
const canNext = computed(() => !current.value.section || sectionDone(current.value.section))
const labelFor = (score) => props.scale.find((s) => s.score === score)?.label

function resetActive() {
  const i = items.value.findIndex((it) => !answers[it.id])
  activeItem.value = i === -1 ? 0 : i
}
resetActive()

function go(i) {
  stepIndex.value = Math.max(0, Math.min(steps.value.length - 1, i))
  resetActive()
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
const next = () => canNext.value && go(stepIndex.value + 1)
const back = () => go(stepIndex.value - 1)

function rate(item, score) {
  answers[item.id] = score
  if (activeItem.value < items.value.length - 1) activeItem.value += 1
}

function onKey(e) {
  if (!current.value.section || ['TEXTAREA', 'INPUT'].includes(e.target.tagName)) return
  if (/^[1-5]$/.test(e.key)) {
    e.preventDefault()
    rate(items.value[activeItem.value], Number(e.key))
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    activeItem.value = Math.min(activeItem.value + 1, items.value.length - 1)
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    activeItem.value = Math.max(activeItem.value - 1, 0)
  } else if (e.key === 'Enter' && canNext.value) {
    next()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey); clearTimeout(timer) })

let timer = null
function bail(e) {
  if ([403, 409].includes(e.response?.status)) router.visit(route('student-portal.teacher-evaluations.index'))
}
watch([answers, strengths, suggestions], () => {
  clearTimeout(timer)
  saving.value = 'saving'
  timer = setTimeout(async () => {
    try {
      await axios.put(route('student-portal.teacher-evaluations.draft', props.task.id), {
        answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
      })
      saving.value = 'saved'
    } catch (e) {
      saving.value = 'error'
      bail(e)
    }
  }, 700)
}, { deep: true })

async function submit() {
  if (!allDone.value || submitting.value) return
  submitting.value = true
  error.value = ''
  try {
    await axios.post(route('student-portal.teacher-evaluations.submit', props.task.id), {
      answers: { ...answers }, strengths: strengths.value, suggestions: suggestions.value,
    })
    router.visit(route('student-portal.teacher-evaluations.index'))
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not submit. Please try again.'
    submitting.value = false
    bail(e)
  }
}
</script>

<template>
  <Head :title="`Evaluate ${task.teacher}`" />
  <StudentPortalLayout title="Teacher Evaluation">
    <div class="mx-auto max-w-2xl space-y-5 py-6 px-4">
      <div class="flex items-center justify-between text-sm">
        <Link :href="route('student-portal.teacher-evaluations.index')" class="inline-flex items-center gap-1 text-slate-500 hover:text-slate-700">
          <ArrowLeftIcon class="h-4 w-4" /> My teachers
        </Link>
        <span class="text-xs" :class="saving === 'error' ? 'text-rose-600' : 'text-slate-400'">
          {{ saving === 'saving' ? 'Saving…' : saving === 'saved' ? 'Saved' : saving === 'error' ? 'Could not save — check your connection' : '' }}
        </span>
      </div>

      <div>
        <p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">{{ period.name }}</p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ task.teacher }}</h1>
        <p class="text-sm text-slate-500">{{ task.subject }}</p>
      </div>

      <div class="flex gap-1.5" aria-label="Progress">
        <button v-for="(s, i) in steps" :key="s.key" type="button" :title="s.label" :disabled="i >= stepIndex"
          class="h-1.5 flex-1 rounded-full transition-colors" :class="i < stepIndex ? 'bg-indigo-500' : i === stepIndex ? 'bg-indigo-300' : 'bg-slate-200'"
          @click="i < stepIndex && go(i)" />
      </div>

      <!-- Intro -->
      <section v-if="current.key === 'intro'" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-6">
        <div class="flex items-start gap-3 rounded-xl bg-indigo-50 p-4 text-sm text-indigo-900">
          <LockClosedIcon class="mt-0.5 h-5 w-5 shrink-0" />
          <p>Your answers are <strong>anonymous</strong>. Your teacher and the CID will never see who gave which rating or comment. Please be fair and honest.</p>
        </div>
        <p class="text-sm text-slate-600">Rate the teacher on what best describes them <strong>most of the time</strong>.</p>
        <ul class="space-y-2">
          <li v-for="s in scale" :key="s.score" class="flex items-start gap-3 text-sm">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 font-semibold text-slate-700">{{ s.score }}</span>
            <span><span class="font-medium text-slate-800">{{ s.label }}</span><span class="text-slate-500"> — {{ s.hint }}</span></span>
          </li>
        </ul>
        <p class="text-xs text-slate-400">Tip: press 1–5 on your keyboard to rate, and Enter to continue.</p>
      </section>

      <!-- Section -->
      <section v-else-if="current.section" class="space-y-3">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Section {{ current.section.number }} of {{ form.sections.length }}</p>
          <h2 class="mt-1 text-lg font-semibold text-slate-900">{{ current.section.title }}</h2>
        </div>
        <div v-for="(it, idx) in items" :key="it.id" class="rounded-2xl border bg-white p-4 transition-colors"
          :class="idx === activeItem ? 'border-indigo-300 ring-2 ring-indigo-100' : 'border-slate-200'" @click="activeItem = idx">
          <p class="text-sm font-medium text-slate-800"><span class="text-slate-400">{{ it.number }}.</span> {{ it.text }}</p>
          <div class="mt-3 grid grid-cols-5 gap-2">
            <button v-for="s in scale.slice().sort((a, b) => b.score - a.score)" :key="s.score" type="button"
              class="rounded-xl border py-2.5 text-center transition-colors"
              :class="answers[it.id] === s.score ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-indigo-300'"
              @click.stop="rate(it, s.score)">
              <span class="block text-base font-semibold">{{ s.score }}</span>
              <span class="hidden text-[10px] leading-tight sm:block" :class="answers[it.id] === s.score ? 'text-indigo-100' : 'text-slate-400'">{{ s.label }}</span>
            </button>
          </div>
          <p v-if="answers[it.id]" class="mt-2 text-xs text-slate-500 sm:hidden">{{ labelFor(answers[it.id]) }}</p>
        </div>
      </section>

      <!-- Comments -->
      <section v-else-if="current.key === 'comments'" class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-semibold text-slate-900">Your comments</h2>
        <label class="block text-sm font-medium text-slate-700">Identify the strong points of the teacher
          <textarea v-model="strengths" rows="4" maxlength="2000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <label class="block text-sm font-medium text-slate-700">What suggestions can you make to improve the teaching of the course?
          <textarea v-model="suggestions" rows="4" maxlength="2000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
        <p class="text-xs text-slate-400">Optional, but helpful. Please keep comments respectful and about the teaching.</p>
      </section>

      <!-- Review -->
      <section v-else class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6">
        <h2 class="text-lg font-semibold text-slate-900">Review and submit</h2>
        <ul class="divide-y divide-slate-100 text-sm">
          <li v-for="(s, i) in form.sections" :key="s.id" class="flex items-center justify-between py-2">
            <span class="text-slate-700">Section {{ s.number }} — {{ s.title }}</span>
            <button v-if="!sectionDone(s)" type="button" class="text-xs font-medium text-amber-700 underline" @click="go(i + 1)">Incomplete — fix</button>
            <CheckIcon v-else class="h-5 w-5 text-emerald-600" />
          </li>
        </ul>
        <p class="flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-xs text-slate-500">
          <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0" /> Once submitted you cannot change this evaluation. It stays anonymous.
        </p>
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
      </section>

      <div class="flex items-center justify-between pt-2">
        <button v-if="stepIndex > 0" type="button" class="inline-flex items-center gap-1 rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="back">
          <ArrowLeftIcon class="h-4 w-4" /> Back
        </button>
        <span v-else />
        <button v-if="current.key !== 'review'" type="button" :disabled="!canNext" class="inline-flex items-center gap-1 rounded-lg bg-indigo-600 px-5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="next">
          {{ current.key === 'intro' ? 'Begin' : 'Continue' }} <ArrowRightIcon class="h-4 w-4" />
        </button>
        <button v-else type="button" :disabled="!allDone || submitting" class="rounded-lg bg-indigo-600 px-5 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="submit">
          {{ submitting ? 'Submitting…' : 'Submit evaluation' }}
        </button>
      </div>
    </div>
  </StudentPortalLayout>
</template>
```

- [ ] **Step 3: Dashboard card**

`resources/js/Pages/StudentPortal/TeacherEvaluationCard.vue`:

```vue
<script setup>
import { Link } from '@inertiajs/vue3'
import { ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'

defineProps({ card: Object })
</script>

<template>
  <Link v-if="card" :href="route('student-portal.teacher-evaluations.index')"
    class="flex items-center gap-4 rounded-2xl border bg-white p-5 shadow-sm transition-colors"
    :class="card.pending > 0 ? 'border-indigo-200 hover:border-indigo-300' : 'border-slate-200'">
    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-indigo-600">
      <ClipboardDocumentCheckIcon class="h-6 w-6" />
    </div>
    <div class="min-w-0 flex-1">
      <p class="font-semibold text-slate-800">Teacher Evaluation is open</p>
      <p class="text-sm text-slate-500">
        {{ card.pending > 0 ? `${card.pending} of ${card.total} teachers still to evaluate` : 'You have evaluated all your teachers. Thank you!' }}
      </p>
    </div>
    <span v-if="card.pending > 0" class="shrink-0 rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white">Continue</span>
  </Link>
</template>
```

In `resources/js/Pages/StudentPortal/Dashboard.vue`: add `import TeacherEvaluationCard from '@/Pages/StudentPortal/TeacherEvaluationCard.vue'` to the imports, add `teacher_evaluation: Object,` to the `defineProps({...})` object, and insert `<TeacherEvaluationCard :card="teacher_evaluation" />` as the first child of `<div class="space-y-6">` (immediately above the `<!-- Student banner -->` comment).

- [ ] **Step 4: Build and verify**

Run the `/build` skill; confirm the Vite build succeeds. Browser verification: dev student login is Google-only, so **do not forge a session**. Ask the owner to sign in at `http://localhost:8080/student-portal` with a test student whose section has a teaching load, after opening a period from `/cid/teacher-evaluations`, then walk through one evaluation (keyboard 1–5, refresh mid-way to confirm the draft restores, submit). Check the browser console is clean.

- [ ] **Step 5: Commit**

```bash
git status --short
git add resources/js/Pages/StudentPortal/TeacherEvaluation/Index.vue resources/js/Pages/StudentPortal/TeacherEvaluation/Form.vue \
  resources/js/Pages/StudentPortal/TeacherEvaluationCard.vue resources/js/Pages/StudentPortal/Dashboard.vue
git commit -m "feat(teacher-eval): student portal evaluation pages and dashboard card

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 7: CID monitoring (overview, matrix, pending students, excuse)

**Files:**
- Create: `app/Services/TeacherEvaluation/MonitoringService.php`, `app/Http/Controllers/CID/TeacherEvaluationMonitoringController.php`
- Modify: `routes/cid.php` (inside the `cid/teacher-evaluations` group), `resources/js/Pages/CID/TeacherEvaluation/Show.vue`
- Create: `resources/js/Pages/CID/TeacherEvaluation/Partials/MonitoringTab.vue`
- Test: `tests/Feature/TeacherEvaluation/MonitoringTest.php`

**Interfaces:**
- Consumes: `Task`, `Period` (Task 1), `PeriodService::open` (Task 4)
- Produces:
  - `MonitoringService::overview(Period): array{counts:array, by_grade:array, by_day:array}`
  - `::matrix(Period): array` rows `{teacher_id,teacher,subject_id,subject,section_id,section,grade_level,total,submitted,excused,pending}`
  - `::pendingStudents(Period): array` rows `{student_id,name,pisay_id,grade_level,section,tasks:[{task_id,teacher,subject,status}]}`
  - `::excuse(Task, string $reason): void`, `::unexcuse(Task): void`, `::excuseStudent(Period, int $studentId, string $reason): int`
  - routes `cid.teacher-evaluations.monitoring`, `.tasks.excuse`, `.tasks.unexcuse`, `.students.excuse`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/MonitoringTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private array $students;

    protected function setUp(): void
    {
        parent::setUp();
        $section = $this->section('Emerald');
        $this->students = $this->enroll($section, 3);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $this->teach($this->teacher('Darrell Abando'), $this->subject('Biology 1'), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->period, $this->employee());
    }

    public function test_overview_counts_statuses_by_grade_and_by_day(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);
        Task::where('student_id', $this->students[1])->where('subject_id', '>', 0)->limit(1)->update(['status' => 'excused', 'excuse_reason' => 'Absent']);

        $o = app(MonitoringService::class)->overview($this->period);

        $this->assertSame(6, array_sum($o['counts']));
        $this->assertSame(2, (int) $o['counts']['submitted']);
        $this->assertSame([['grade_level' => 10, 'total' => 6, 'done' => 3]], $o['by_grade']);
        $this->assertSame([['day' => '2026-03-09', 'count' => 2]], $o['by_day']);
    }

    public function test_matrix_has_one_row_per_teacher_subject_section(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);

        $rows = collect(app(MonitoringService::class)->matrix($this->period));

        $this->assertCount(2, $rows);
        $row = $rows->firstWhere('teacher', 'Mary Ann Ganzon');
        $this->assertSame(3, $row['total']);
        $this->assertSame(1, $row['submitted']);
        $this->assertSame(2, $row['pending']);
        $this->assertSame('Emerald', $row['section']);
    }

    public function test_pending_students_lists_only_students_with_open_tasks_grouped_by_student(): void
    {
        Task::where('student_id', $this->students[0])->update(['status' => 'submitted', 'submitted_on' => '2026-03-09']);

        $pending = collect(app(MonitoringService::class)->pendingStudents($this->period));

        $this->assertCount(2, $pending);
        $this->assertNotContains($this->students[0], $pending->pluck('student_id')->all());
        $this->assertCount(2, $pending->first()['tasks']);
        $this->assertSame('Emerald', $pending->first()['section']);
    }

    public function test_excuse_requires_a_reason_and_cannot_touch_submitted_tasks(): void
    {
        $svc = app(MonitoringService::class);
        $task = Task::where('student_id', $this->students[0])->first();

        $svc->excuse($task, 'Absent during the session');
        $this->assertSame('excused', $task->fresh()->status);

        $svc->unexcuse($task->fresh());
        $this->assertSame('pending', $task->fresh()->status);

        try {
            $svc->excuse($task->fresh(), '   ');
            $this->fail('blank reason should be rejected');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $task->update(['status' => 'submitted']);
        $this->expectException(\DomainException::class);
        $svc->excuse($task->fresh(), 'Too late');
    }

    public function test_excuse_student_excuses_all_their_open_tasks(): void
    {
        $count = app(MonitoringService::class)->excuseStudent($this->period, $this->students[1], 'Withdrew mid-period');

        $this->assertSame(2, $count);
        $this->assertSame(2, Task::where('student_id', $this->students[1])->where('status', 'excused')->count());
    }

    public function test_excuse_is_blocked_once_the_period_is_finalized(): void
    {
        $this->period->update(['status' => 'finalized']);

        $this->expectException(\DomainException::class);
        app(MonitoringService::class)->excuse(Task::first(), 'Late excuse');
    }

    public function test_monitoring_endpoint_requires_the_manage_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.monitoring', $this->period))->assertForbidden();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->getJson(route('cid.teacher-evaluations.monitoring', $this->period))
            ->assertOk()->assertJsonStructure(['overview' => ['counts', 'by_grade', 'by_day'], 'matrix', 'pending', 'empty_assignments']);
    }

    public function test_task_must_belong_to_the_period_in_the_url(): void
    {
        $other = $this->period();
        $task = Task::first();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.tasks.excuse', [$other, $task]), ['reason' => 'x'])
            ->assertNotFound();
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=MonitoringTest`. Expected: FAIL.

- [ ] **Step 3: Service**

`app/Services/TeacherEvaluation/MonitoringService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MonitoringService
{
    private const OPEN = ['pending', 'in_progress'];

    public function overview(Period $period): array
    {
        $base = fn () => Task::where('period_id', $period->id);

        return [
            'counts' => $base()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')
                ->map(fn ($n) => (int) $n)->all(),
            'by_grade' => $base()->selectRaw("grade_level, COUNT(*) as total, SUM(status IN ('submitted','excused')) as done")
                ->groupBy('grade_level')->orderBy('grade_level')->get()
                ->map(fn ($r) => ['grade_level' => (int) $r->grade_level, 'total' => (int) $r->total, 'done' => (int) $r->done])->all(),
            'by_day' => $base()->where('status', 'submitted')->whereNotNull('submitted_on')
                ->selectRaw('submitted_on as day, COUNT(*) as n')->groupBy('submitted_on')->orderBy('submitted_on')->get()
                ->map(fn ($r) => ['day' => Carbon::parse($r->day)->toDateString(), 'count' => (int) $r->n])->all(),
        ];
    }

    public function matrix(Period $period): array
    {
        return DB::table('teacher_eval_tasks as t')
            ->join('users as u', 'u.id', '=', 't.teacher_id')
            ->join('subjects as s', 's.id', '=', 't.subject_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 't.section_id')
            ->where('t.period_id', $period->id)
            ->groupBy('t.teacher_id', 't.subject_id', 't.section_id', 't.grade_level', 'u.name', 's.name', 'sec.sectionname')
            ->selectRaw("t.teacher_id, u.name as teacher, t.subject_id, s.name as subject, t.section_id, sec.sectionname as section,
                t.grade_level, COUNT(*) as total, SUM(t.status = 'submitted') as submitted,
                SUM(t.status = 'excused') as excused, SUM(t.status IN ('pending','in_progress')) as pending")
            ->orderBy('u.name')->orderBy('s.name')->get()
            ->map(fn ($r) => [
                'teacher_id' => (int) $r->teacher_id, 'teacher' => $r->teacher,
                'subject_id' => (int) $r->subject_id, 'subject' => $r->subject,
                'section_id' => $r->section_id ? (int) $r->section_id : null, 'section' => $r->section,
                'grade_level' => (int) $r->grade_level, 'total' => (int) $r->total,
                'submitted' => (int) $r->submitted, 'excused' => (int) $r->excused, 'pending' => (int) $r->pending,
            ])->all();
    }

    public function pendingStudents(Period $period): array
    {
        $rows = DB::table('teacher_eval_tasks as t')
            ->join('students as st', 'st.id', '=', 't.student_id')
            ->join('users as u', 'u.id', '=', 't.teacher_id')
            ->join('subjects as s', 's.id', '=', 't.subject_id')
            ->leftJoin('student_enrollments as se', function ($j) use ($period) {
                $j->on('se.student_id', '=', 't.student_id')
                    ->where('se.school_year_id', $period->school_year_id)->where('se.status', 'enrolled');
            })
            ->leftJoin('sections as hs', 'hs.id', '=', 'se.section_id')
            ->where('t.period_id', $period->id)->whereIn('t.status', self::OPEN)
            ->select('t.id as task_id', 't.student_id', 'st.firstname', 'st.lastname', 'st.pisaysystemID as pisay_id',
                't.grade_level', 'hs.sectionname as section', 'u.name as teacher', 's.name as subject', 't.status')
            ->orderBy('t.grade_level')->orderBy('hs.sectionname')->orderBy('st.lastname')->orderBy('st.firstname')
            ->get();

        return $rows->groupBy('student_id')->map(function ($group) {
            $first = $group->first();

            return [
                'student_id' => (int) $first->student_id,
                'name' => "{$first->lastname}, {$first->firstname}",
                'pisay_id' => $first->pisay_id,
                'grade_level' => (int) $first->grade_level,
                'section' => $first->section,
                'tasks' => $group->map(fn ($r) => [
                    'task_id' => (int) $r->task_id, 'teacher' => $r->teacher, 'subject' => $r->subject, 'status' => $r->status,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    public function excuse(Task $task, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('A reason is required to excuse an evaluation.');
        }
        $this->assertEditable($task);
        if ($task->status === 'submitted') {
            throw new \DomainException('A submitted evaluation cannot be excused.');
        }
        $task->update(['status' => 'excused', 'excuse_reason' => mb_substr($reason, 0, 255), 'draft' => null]);
    }

    public function unexcuse(Task $task): void
    {
        $this->assertEditable($task);
        if ($task->status !== 'excused') {
            throw new \DomainException('Only an excused evaluation can be restored.');
        }
        $task->update(['status' => 'pending', 'excuse_reason' => null]);
    }

    public function excuseStudent(Period $period, int $studentId, string $reason): int
    {
        $tasks = Task::where('period_id', $period->id)->where('student_id', $studentId)->whereIn('status', self::OPEN)->get();
        foreach ($tasks as $task) {
            $this->excuse($task, $reason);
        }

        return $tasks->count();
    }

    private function assertEditable(Task $task): void
    {
        $task->loadMissing('period');
        if ($task->period->status === 'finalized') {
            throw new \DomainException('Results are finalized; tasks can no longer be changed.');
        }
    }
}
```

- [ ] **Step 4: Controller and routes**

`app/Http/Controllers/CID/TeacherEvaluationMonitoringController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\TaskGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationMonitoringController extends Controller
{
    public function __construct(private MonitoringService $monitoring, private TaskGenerationService $tasks) {}

    public function data(Period $period): JsonResponse
    {
        return response()->json([
            'overview' => $this->monitoring->overview($period),
            'matrix' => $this->monitoring->matrix($period),
            'pending' => $this->monitoring->pendingStudents($period),
            'empty_assignments' => $this->tasks->emptyAssignments($period),
        ]);
    }

    public function excuse(Request $request, Period $period, Task $task): JsonResponse
    {
        abort_unless($task->period_id === $period->id, 404);
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return $this->run('excuse', $period, fn () => $this->monitoring->excuse($task, $reason), ['task_id' => $task->id]);
    }

    public function unexcuse(Period $period, Task $task): JsonResponse
    {
        abort_unless($task->period_id === $period->id, 404);

        return $this->run('unexcuse', $period, fn () => $this->monitoring->unexcuse($task), ['task_id' => $task->id]);
    }

    public function excuseStudent(Request $request, Period $period, int $student): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return $this->run('excuse_student', $period, fn () => $this->monitoring->excuseStudent($period, $student, $reason), ['student_id' => $student]);
    }

    private function run(string $action, Period $period, callable $fn, array $meta): JsonResponse
    {
        try {
            $fn();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log([
            'action' => "teacher_eval.monitoring.{$action}", 'auditable_type' => Period::class,
            'auditable_id' => $period->id, 'new_values' => $meta,
        ]);

        return response()->json(['ok' => true]);
    }
}
```

In `routes/cid.php`, add `use App\Http\Controllers\CID\TeacherEvaluationMonitoringController;` and inside the existing `cid/teacher-evaluations` group append:

```php
        Route::get('/{period}/monitoring',                      [TeacherEvaluationMonitoringController::class, 'data'])->name('monitoring')->whereNumber('period');
        Route::post('/{period}/tasks/{task}/excuse',            [TeacherEvaluationMonitoringController::class, 'excuse'])->name('tasks.excuse')->whereNumber(['period', 'task']);
        Route::post('/{period}/tasks/{task}/unexcuse',          [TeacherEvaluationMonitoringController::class, 'unexcuse'])->name('tasks.unexcuse')->whereNumber(['period', 'task']);
        Route::post('/{period}/students/{student}/excuse',      [TeacherEvaluationMonitoringController::class, 'excuseStudent'])->name('students.excuse')->whereNumber(['period', 'student']);
```

- [ ] **Step 5: Run tests** — `--filter=MonitoringTest`. Expected: PASS (8).

- [ ] **Step 6: Monitoring tab UI**

`resources/js/Pages/CID/TeacherEvaluation/Partials/MonitoringTab.vue`:

```vue
<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const loading = ref(true)
const data = ref({ overview: { counts: {}, by_grade: [], by_day: [] }, matrix: [], pending: [], empty_assignments: [] })
const view = ref('pending') // pending | matrix
const search = ref('')
const grade = ref('')
const page = ref(1)
const excusing = ref(null) // { student } | { task }
const reason = ref('')
const error = ref('')

const editable = computed(() => ['open', 'closed'].includes(props.period.status))

async function load() {
  loading.value = true
  const { data: d } = await axios.get(route('cid.teacher-evaluations.monitoring', props.period.id))
  data.value = d
  loading.value = false
}
onMounted(load)

const pct = (done, total) => (total ? Math.round((done / total) * 100) : 0)

const pending = computed(() => data.value.pending.filter((s) =>
  (!grade.value || s.grade_level === Number(grade.value)) &&
  (!search.value || `${s.name} ${s.pisay_id} ${s.section ?? ''}`.toLowerCase().includes(search.value.toLowerCase()))))
const matrix = computed(() => data.value.matrix.filter((r) =>
  (!grade.value || r.grade_level === Number(grade.value)) &&
  (!search.value || `${r.teacher} ${r.subject} ${r.section ?? ''}`.toLowerCase().includes(search.value.toLowerCase()))))

const list = computed(() => (view.value === 'pending' ? pending.value : matrix.value))
const totalPages = computed(() => Math.max(1, Math.ceil(list.value.length / PER_PAGE)))
const displayed = computed(() => list.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([view, search, grade], () => { page.value = 1 })

const grades = computed(() => data.value.overview.by_grade.map((g) => g.grade_level))
const maxDay = computed(() => Math.max(1, ...data.value.overview.by_day.map((d) => d.count)))
const fmtDay = (d) => new Date(d).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })

async function confirmExcuse() {
  error.value = ''
  try {
    if (excusing.value.student) {
      await axios.post(route('cid.teacher-evaluations.students.excuse', [props.period.id, excusing.value.student.student_id]), { reason: reason.value })
    } else {
      await axios.post(route('cid.teacher-evaluations.tasks.excuse', [props.period.id, excusing.value.task.task_id]), { reason: reason.value })
    }
    excusing.value = null
    reason.value = ''
    await load()
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not excuse.'
  }
}
</script>

<template>
  <div class="space-y-5">
    <div v-if="data.empty_assignments.length" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
      <p class="font-medium">{{ data.empty_assignments.length }} class(es) have no students to evaluate</p>
      <p class="mt-0.5 text-amber-800">Electives and Science Core follow the teacher's class-record roster. Ask the teacher to complete the roster, then use “Sync students”.</p>
      <ul class="mt-2 space-y-0.5">
        <li v-for="(a, i) in data.empty_assignments" :key="i">{{ a.teacher }} — {{ a.subject }}<span v-if="a.section" class="text-amber-700"> ({{ a.section }})</span></li>
      </ul>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
      <div class="rounded-xl border border-slate-200 bg-white p-4">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Completion by grade level</h3>
        <ul class="mt-3 space-y-3">
          <li v-for="g in data.overview.by_grade" :key="g.grade_level">
            <div class="flex justify-between text-sm text-slate-600"><span>Grade {{ g.grade_level }}</span><span>{{ g.done }} / {{ g.total }} · {{ pct(g.done, g.total) }}%</span></div>
            <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(g.done, g.total) + '%' }" /></div>
          </li>
          <li v-if="!data.overview.by_grade.length" class="text-sm text-slate-500">No tasks yet.</li>
        </ul>
      </div>
      <div class="rounded-xl border border-slate-200 bg-white p-4">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Submissions per day</h3>
        <div class="mt-3 flex h-24 items-end gap-2">
          <div v-for="d in data.overview.by_day" :key="d.day" class="flex flex-1 flex-col items-center gap-1">
            <div class="w-full rounded-t bg-indigo-500" :style="{ height: Math.max(4, (d.count / maxDay) * 80) + 'px' }" :title="d.count + ' submitted'" />
            <span class="text-[10px] text-slate-400">{{ fmtDay(d.day) }}</span>
          </div>
          <p v-if="!data.overview.by_day.length" class="text-sm text-slate-500">No submissions yet.</p>
        </div>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
      <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 text-sm">
        <button class="rounded-md px-3 py-1.5" :class="view === 'pending' ? 'bg-indigo-600 text-white' : 'text-slate-600'" @click="view = 'pending'">Pending students ({{ data.pending.length }})</button>
        <button class="rounded-md px-3 py-1.5" :class="view === 'matrix' ? 'bg-indigo-600 text-white' : 'text-slate-600'" @click="view = 'matrix'">By teacher</button>
      </div>
      <input v-model="search" placeholder="Search…" class="w-56 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <select v-model="grade" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option value="">All grades</option>
        <option v-for="g in grades" :key="g" :value="g">Grade {{ g }}</option>
      </select>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
      <table v-else-if="view === 'pending'" class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Student</th><th class="px-4 py-3">Section</th><th class="px-4 py-3">Teachers still to evaluate</th><th class="px-4 py-3" /></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in displayed" :key="s.student_id">
            <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ s.name }}</div><div class="text-xs text-slate-400">{{ s.pisay_id }}</div></td>
            <td class="px-4 py-3 text-slate-600">G{{ s.grade_level }} {{ s.section }}</td>
            <td class="px-4 py-3 text-slate-600"><span v-for="t in s.tasks" :key="t.task_id" class="mr-1.5 inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ t.teacher }} · {{ t.subject }}</span></td>
            <td class="px-4 py-3 text-right"><button v-if="editable" class="text-xs font-medium text-slate-500 underline hover:text-slate-700" @click="excusing = { student: s }">Excuse</button></td>
          </tr>
        </tbody>
      </table>
      <table v-else class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
          <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Section</th><th class="px-4 py-3">Progress</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in displayed" :key="`${r.teacher_id}-${r.subject_id}-${r.section_id}`">
            <td class="px-4 py-3 font-medium text-slate-800">{{ r.teacher }}</td>
            <td class="px-4 py-3 text-slate-600">{{ r.subject }}</td>
            <td class="px-4 py-3 text-slate-600">G{{ r.grade_level }} {{ r.section }}</td>
            <td class="px-4 py-3">
              <div class="flex items-center gap-3"><div class="h-1.5 w-28 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-600" :style="{ width: pct(r.submitted + r.excused, r.total) + '%' }" /></div>
                <span class="text-xs text-slate-500">{{ r.submitted + r.excused }} / {{ r.total }}</span></div>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-if="!loading && !list.length" class="p-6 text-center text-sm text-slate-500">Nothing to show.</p>
    </div>

    <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
      <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
      <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
      <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
    </div>

    <div v-if="excusing" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="excusing = null">
      <form class="w-full max-w-sm space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="confirmExcuse">
        <h2 class="text-lg font-semibold text-slate-900">Excuse evaluation</h2>
        <p class="text-sm text-slate-600">Excused evaluations count as done (e.g. absent, withdrawn, exempt).</p>
        <input v-model="reason" required maxlength="255" placeholder="Reason" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="excusing = null">Cancel</button>
          <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Excuse</button>
        </div>
      </form>
    </div>
  </div>
</template>
```

In `Show.vue`: add `import MonitoringTab from './Partials/MonitoringTab.vue'`; change `TABS` to `[{ key: 'overview', label: 'Overview' }, { key: 'monitoring', label: 'Monitoring' }]`; add `<MonitoringTab v-else-if="tab === 'monitoring'" :period="period" :key="period.status" />` directly after the Overview `<section>`; and change that section's directive from `v-if` to remain `v-if="tab === 'overview'"`.

- [ ] **Step 7: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/MonitoringService.php app/Http/Controllers/CID/TeacherEvaluationMonitoringController.php \
  routes/cid.php resources/js/Pages/CID/TeacherEvaluation/Show.vue resources/js/Pages/CID/TeacherEvaluation/Partials/MonitoringTab.vue \
  tests/Feature/TeacherEvaluation/MonitoringTest.php
git commit -m "feat(teacher-eval): CID monitoring (completion, pending students, excuse)

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 8: Results computation, unit resolver, finalize, Results tab

**Files:**
- Create: `app/Services/TeacherEvaluation/ResultService.php`, `app/Services/TeacherEvaluation/UnitResolver.php`
- Create: `app/Http/Controllers/CID/TeacherEvaluationResultController.php`
- Modify: `app/Services/TeacherEvaluation/PeriodService.php` (constructor + `finalize`), `app/Http/Controllers/CID/TeacherEvaluationPeriodController.php` (`finalize` action), `routes/cid.php`, `resources/js/Pages/CID/TeacherEvaluation/Show.vue`
- Create: `resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue`
- Test: `tests/Feature/TeacherEvaluation/ResultServiceTest.php`

**Interfaces:**
- Consumes: `ScoringService` (Task 2), `StudentEvaluationService::submit`, `MonitoringService::excuse`, `PeriodService`
- Produces:
  - `ResultService::compute(Period $period): int` (upserts one `Result` per teacher × subject × grade level; skips released rows; creates no row for a group with zero responses)
  - `ResultService::rollup(iterable $results): array{overall: ?float, sections: array<int,?float>}` (respondent-weighted)
  - `UnitResolver::unitFor(User $teacher): ?AcademicUnit`, `UnitResolver::isInUnitOf(User $head, User $teacher): bool`
  - `PeriodService::finalize(Period $period, User $by): Period` (closed → finalized; computes results)
  - `Result.section_breakdown` = `[['section_id'=>?int,'section'=>?string,'respondents'=>int,'mean'=>float], ...]`
  - routes `cid.teacher-evaluations.finalize`, `cid.teacher-evaluations.results`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/ResultServiceTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\ResultService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ResultServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function openPeriod(): Period
    {
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($period, $this->employee());

        return $period;
    }

    private function answer(int $studentId, int $score, ?string $strengths = null): void
    {
        $task = Task::where('student_id', $studentId)->firstOrFail();
        $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
        app(StudentEvaluationService::class)->submit($task, $answers, $strengths, null);
    }

    public function test_compute_builds_one_result_with_item_section_and_gwa_means(): void
    {
        $section = $this->section();
        [$a, $b, $absent] = $this->enroll($section, 3);
        $teacher = $this->teacher();
        $this->teach($teacher, $this->subject(), $section);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        $this->answer($b, 4);
        app(MonitoringService::class)->excuse(Task::where('student_id', $absent)->first(), 'Absent');
        $svc = app(PeriodService::class);
        $svc->close($period, $this->employee());

        $svc->finalize($period, $this->employee());

        $result = Result::firstOrFail();
        $this->assertSame($teacher->id, (int) $result->teacher_id);
        $this->assertSame(2, $result->respondent_count);
        $this->assertSame(2, $result->enrolled_count); // excused student is not counted as enrolled
        $this->assertEqualsWithDelta(4.5, $result->gwa, 1e-6);
        $this->assertCount(21, $result->item_scores);
        $this->assertCount(6, array_filter($result->section_scores, fn ($m) => abs($m - 4.5) < 1e-6));
        $this->assertSame('finalized', $period->fresh()->status);
    }

    public function test_sections_are_pooled_into_one_result_with_a_breakdown(): void
    {
        $teacher = $this->teacher();
        $subject = $this->subject();
        $s1 = $this->section('Emerald');
        $s2 = $this->section('Ruby');
        [$a] = $this->enroll($s1, 1);
        [$b] = $this->enroll($s2, 1);
        $this->teach($teacher, $subject, $s1);
        $this->teach($teacher, $subject, $s2);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        $this->answer($b, 3);

        app(ResultService::class)->compute($period);

        $this->assertSame(1, Result::count());
        $result = Result::first();
        $this->assertSame(2, $result->respondent_count);
        $this->assertEqualsWithDelta(4.0, $result->gwa, 1e-6);
        $this->assertEqualsCanonicalizing(['Emerald', 'Ruby'], array_column($result->section_breakdown, 'section'));
    }

    public function test_comments_are_only_visible_to_teachers_at_or_above_the_minimum_respondents(): void
    {
        $section = $this->section();
        $students = $this->enroll($section, 5);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();
        foreach (array_slice($students, 0, 4) as $id) {
            $this->answer($id, 5, 'Great');
        }

        app(ResultService::class)->compute($period);
        $this->assertFalse(Result::first()->comments_visible_to_teacher);

        $this->answer($students[4], 5, 'Great');
        app(ResultService::class)->compute($period);
        $this->assertTrue(Result::first()->comments_visible_to_teacher);
    }

    public function test_a_teacher_with_no_responses_gets_no_result_row(): void
    {
        $section = $this->section();
        $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();

        $this->assertSame(0, app(ResultService::class)->compute($period));
        $this->assertSame(0, Result::count());
    }

    public function test_released_results_are_frozen_against_recompute(): void
    {
        $section = $this->section();
        [$a, $b] = $this->enroll($section, 2);
        $this->teach($this->teacher(), $this->subject(), $section);
        $period = $this->openPeriod();
        $this->answer($a, 5);
        app(ResultService::class)->compute($period);
        Result::first()->update(['released_at' => now(), 'release_version' => 1]);

        $this->answer($b, 1);
        app(ResultService::class)->compute($period);

        $this->assertSame(1, Result::first()->respondent_count);
        $this->assertEqualsWithDelta(5.0, Result::first()->gwa, 1e-6);
    }

    public function test_rollup_is_respondent_weighted(): void
    {
        $results = [
            new Result(['gwa' => 4.77, 'respondent_count' => 70, 'section_scores' => [1 => 4.70]]),
            new Result(['gwa' => 4.87, 'respondent_count' => 30, 'section_scores' => [1 => 4.90]]),
        ];

        $rollup = app(ResultService::class)->rollup($results);

        $this->assertEqualsWithDelta(4.80, $rollup['overall'], 0.005);
        $this->assertEqualsWithDelta(4.76, $rollup['sections'][1], 0.005);
    }

    public function test_finalize_requires_a_closed_period(): void
    {
        $period = $this->openPeriod();

        $this->expectException(\DomainException::class);
        app(PeriodService::class)->finalize($period, $this->employee());
    }

    public function test_unit_resolver_finds_the_unit_and_scopes_the_auh(): void
    {
        $auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'BIOCHEM', 'name' => 'Biology and Chemistry Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        $inUnit = $this->employee(['academic_unit_id' => $unit->id]);
        $outside = $this->employee();
        $resolver = app(UnitResolver::class);

        $this->assertSame('Biology and Chemistry Unit', $resolver->unitFor($inUnit)?->name);
        $this->assertSame('BIOCHEM', $resolver->unitFor($auh)?->code);
        $this->assertTrue($resolver->isInUnitOf($auh, $inUnit));
        $this->assertFalse($resolver->isInUnitOf($auh, $outside));
        $this->assertNull($resolver->unitFor($outside));
    }

    public function test_results_endpoint_lists_flags_and_requires_permission(): void
    {
        $section = $this->section();
        [$a] = $this->enroll($section, 1);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $period = $this->openPeriod();
        $this->answer($a, 3, 'ok');
        $svc = app(PeriodService::class);
        $svc->close($period, $this->employee());
        $svc->finalize($period, $this->employee());

        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.results', $period))->assertForbidden();

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->getJson(route('cid.teacher-evaluations.results', $period))
            ->assertOk()
            ->assertJsonPath('results.0.teacher', 'Mary Ann Ganzon')
            ->assertJsonPath('results.0.gwa', 3)
            ->assertJsonPath('results.0.low', true)
            ->assertJsonPath('results.0.small', true)
            ->assertJsonPath('results.0.released', false);
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=ResultServiceTest`. Expected: FAIL.

- [ ] **Step 3: ResultService**

`app/Services/TeacherEvaluation/ResultService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ResultService
{
    public function __construct(private ScoringService $scoring) {}

    public function compute(Period $period): int
    {
        $sections = $this->scoring->sectionsFor($period->form);
        $min = (int) config('teacher_evaluation.min_respondents_for_comments');
        $groups = Response::where('period_id', $period->id)
            ->groupBy('teacher_id', 'subject_id', 'grade_level')
            ->get(['teacher_id', 'subject_id', 'grade_level']);

        $count = 0;
        foreach ($groups as $g) {
            $key = [
                'period_id' => $period->id, 'teacher_id' => $g->teacher_id,
                'subject_id' => $g->subject_id, 'grade_level' => $g->grade_level,
            ];
            if (Result::where($key)->whereNotNull('released_at')->exists()) {
                continue; // released results are frozen
            }

            $respondents = $this->responses($key)->count('r.id');
            $itemMeans = $this->responses($key)
                ->join('teacher_eval_response_items as ri', 'ri.response_id', '=', 'r.id')
                ->groupBy('ri.item_id')->selectRaw('ri.item_id, AVG(ri.score) as mean')
                ->pluck('mean', 'item_id')->map(fn ($m) => (float) $m)->all();
            $sectionMeans = $this->scoring->sectionMeans($itemMeans, $sections);

            $breakdown = $this->responses($key)
                ->join('teacher_eval_response_items as ri', 'ri.response_id', '=', 'r.id')
                ->leftJoin('sections as sec', 'sec.id', '=', 'r.section_id')
                ->groupBy('r.section_id', 'sec.sectionname')
                ->selectRaw('r.section_id, sec.sectionname as section, COUNT(DISTINCT r.id) as respondents, AVG(ri.score) as mean')
                ->orderBy('sec.sectionname')->get()
                ->map(fn ($r) => [
                    'section_id' => $r->section_id ? (int) $r->section_id : null, 'section' => $r->section,
                    'respondents' => (int) $r->respondents, 'mean' => (float) $r->mean,
                ])->all();

            $enrolled = Task::where('period_id', $period->id)->where('teacher_id', $g->teacher_id)
                ->where('subject_id', $g->subject_id)->where('grade_level', $g->grade_level)
                ->where('status', '!=', 'excused')->count();

            Result::updateOrCreate($key, [
                'respondent_count' => $respondents,
                'enrolled_count' => $enrolled,
                'item_scores' => $itemMeans,
                'section_scores' => $sectionMeans,
                'section_breakdown' => $breakdown,
                'gwa' => $this->scoring->gwa($sectionMeans, $sections),
                'comments_visible_to_teacher' => $respondents >= $min,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Respondent-weighted overall mean and per-section means across a teacher's results.
     *
     * @param  iterable<Result>  $results
     * @return array{overall: ?float, sections: array<int, ?float>}
     */
    public function rollup(iterable $results): array
    {
        $parts = [];
        $sectionParts = [];
        foreach ($results as $r) {
            if ($r->gwa === null) {
                continue;
            }
            $parts[] = ['mean' => (float) $r->gwa, 'weight' => (int) $r->respondent_count];
            foreach (($r->section_scores ?? []) as $sectionId => $mean) {
                if ($mean !== null) {
                    $sectionParts[$sectionId][] = ['mean' => (float) $mean, 'weight' => (int) $r->respondent_count];
                }
            }
        }

        return [
            'overall' => $this->scoring->weightedOverall($parts),
            'sections' => array_map(fn ($p) => $this->scoring->weightedOverall($p), $sectionParts),
        ];
    }

    private function responses(array $key): Builder
    {
        return DB::table('teacher_eval_responses as r')
            ->where('r.period_id', $key['period_id'])->where('r.teacher_id', $key['teacher_id'])
            ->where('r.subject_id', $key['subject_id'])->where('r.grade_level', $key['grade_level']);
    }
}
```

- [ ] **Step 4: UnitResolver**

`app/Services/TeacherEvaluation/UnitResolver.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\PerformanceManagement\IPCRWorkflowService;

/**
 * Teacher → academic unit. Wraps the resolver IPCR/DTR/Leave already use
 * (IPCRWorkflowService::academicUnitHeadFor); never reads subjects.academic_unit_id (not synced).
 */
class UnitResolver
{
    /** @var array<int, ?AcademicUnit> */
    private array $memo = [];

    public function __construct(private IPCRWorkflowService $workflow) {}

    public function unitFor(User $teacher): ?AcademicUnit
    {
        if (array_key_exists($teacher->id, $this->memo)) {
            return $this->memo[$teacher->id];
        }

        // Callers often eager-load a partial user (id,name); the resolver needs academic_unit_id / office_id.
        $full = array_key_exists('academic_unit_id', $teacher->getAttributes()) ? $teacher : (User::find($teacher->id) ?? $teacher);

        $syId = SchoolYear::where('is_current', true)->value('id');
        $units = fn () => AcademicUnit::active()->where('school_year_id', $syId);

        // A teacher who heads a unit belongs to it.
        $unit = $units()->where('head_user_id', $teacher->id)->first();
        if (! $unit) {
            $head = $this->workflow->academicUnitHeadFor($full);
            $unit = $head ? $units()->where('head_user_id', $head->id)->first() : null;
        }

        return $this->memo[$teacher->id] = $unit;
    }

    public function isInUnitOf(User $head, User $teacher): bool
    {
        $unit = $this->unitFor($teacher);

        return $unit !== null && (int) $unit->head_user_id === (int) $head->id;
    }
}
```

- [ ] **Step 5: PeriodService.finalize**

In `PeriodService`, change the constructor to `public function __construct(private TaskGenerationService $tasks, private ResultService $results) {}` and add:

```php
    public function finalize(Period $period, User $by): Period
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Close the evaluation before finalizing results.');
        }

        return DB::transaction(function () use ($period, $by) {
            $this->results->compute($period);
            $period->update(['status' => 'finalized', 'finalized_at' => now(), 'finalized_by' => $by->id]);

            return $period;
        });
    }
```

In `TeacherEvaluationPeriodController` add:

```php
    public function finalize(Request $request, Period $period): JsonResponse
    {
        return $this->run('finalize', $period, fn () => $this->periods->finalize($period, $request->user()));
    }
```

- [ ] **Step 6: Results controller and routes**

`app/Http/Controllers/CID/TeacherEvaluationResultController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ScoringService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Http\JsonResponse;

class TeacherEvaluationResultController extends Controller
{
    public function __construct(private ScoringService $scoring, private UnitResolver $units) {}

    public function index(Period $period): JsonResponse
    {
        $low = (float) config('teacher_evaluation.low_rating_threshold');
        $min = (int) config('teacher_evaluation.min_respondents_for_comments');

        $results = Result::with(['teacher:id,name', 'subject:id,name'])->where('period_id', $period->id)->get()
            ->sortBy(fn ($r) => ($r->teacher?->name ?? '').'|'.($r->subject?->name ?? ''))->values()
            ->map(fn ($r) => [
                'id' => $r->id,
                'teacher_id' => (int) $r->teacher_id,
                'teacher' => $r->teacher?->name,
                'subject' => $r->subject?->name,
                'unit' => $r->teacher ? $this->units->unitFor($r->teacher)?->name : null,
                'grade_level' => (int) $r->grade_level,
                'respondents' => (int) $r->respondent_count,
                'enrolled' => (int) $r->enrolled_count,
                'gwa' => $this->scoring->round($r->gwa),
                'low' => $r->gwa !== null && $r->gwa < $low,
                'small' => $r->respondent_count < $min,
                'remarks_status' => $r->remarks_status,
                'released' => $r->isReleased(),
                'released_at' => $r->released_at?->toIso8601String(),
                'release_version' => (int) $r->release_version,
            ])->all();

        return response()->json(['results' => $results]);
    }
}
```

In `routes/cid.php` add `use App\Http\Controllers\CID\TeacherEvaluationResultController;` and inside the group:

```php
        Route::post('/{period}/finalize', [TeacherEvaluationPeriodController::class, 'finalize'])->name('finalize')->whereNumber('period');
        Route::get('/{period}/results',   [TeacherEvaluationResultController::class, 'index'])->name('results')->whereNumber('period');
```

- [ ] **Step 7: Run tests** — `--filter=ResultServiceTest` then `--filter=PeriodLifecycleTest`. Expected: PASS (9 + 8).

- [ ] **Step 8: Results tab UI and finalize button**

`resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue` (the review drawer and release controls are added in Tasks 9 and 11):

```vue
<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'

const props = defineProps({ period: Object })
const PER_PAGE = 15

const rows = ref([])
const loading = ref(true)
const search = ref('')
const unit = ref('')
const page = ref(1)

async function load() {
  loading.value = true
  const { data } = await axios.get(route('cid.teacher-evaluations.results', props.period.id))
  rows.value = data.results
  loading.value = false
}
onMounted(load)
defineExpose({ load })

const units = computed(() => [...new Set(rows.value.map((r) => r.unit).filter(Boolean))].sort())
const filtered = computed(() => rows.value.filter((r) =>
  (!unit.value || r.unit === unit.value) &&
  (!search.value || `${r.teacher} ${r.subject}`.toLowerCase().includes(search.value.toLowerCase()))))
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([search, unit], () => { page.value = 1 })

const fmt = (n) => Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
</script>

<template>
  <div class="space-y-4">
    <p v-if="period.status !== 'finalized'" class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
      Results are computed when the period is finalized. Close the evaluation, then choose “Finalize results”.
    </p>
    <template v-else>
      <div class="flex flex-wrap gap-3">
        <input v-model="search" placeholder="Search teacher or subject…" class="w-64 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <select v-model="unit" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="">All units</option>
          <option v-for="u in units" :key="u" :value="u">{{ u }}</option>
        </select>
      </div>

      <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <p v-if="loading" class="p-6 text-sm text-slate-500">Loading…</p>
        <table v-else class="w-full text-sm">
          <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <tr><th class="px-4 py-3">Teacher</th><th class="px-4 py-3">Subject</th><th class="px-4 py-3">Grade</th><th class="px-4 py-3">Respondents</th><th class="px-4 py-3 text-right">GWA</th><th class="px-4 py-3">Status</th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in displayed" :key="r.id">
              <td class="px-4 py-3"><div class="font-medium text-slate-800">{{ r.teacher }}</div><div class="text-xs text-slate-400">{{ r.unit }}</div></td>
              <td class="px-4 py-3 text-slate-600">{{ r.subject }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.grade_level }}</td>
              <td class="px-4 py-3 text-slate-600">{{ r.respondents }} / {{ r.enrolled }}
                <span v-if="r.small" class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700" title="Comments are hidden from the teacher below the minimum respondents">small class</span></td>
              <td class="px-4 py-3 text-right font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</td>
              <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="r.released ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ r.released ? `Released v${r.release_version}` : 'Not released' }}</span></td>
            </tr>
          </tbody>
        </table>
        <p v-if="!loading && !filtered.length" class="p-6 text-center text-sm text-slate-500">No results.</p>
      </div>

      <div v-if="totalPages > 1" class="flex items-center justify-end gap-2 text-sm">
        <button :disabled="page === 1" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page--">Previous</button>
        <span class="text-slate-500">Page {{ page }} of {{ totalPages }}</span>
        <button :disabled="page === totalPages" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 disabled:opacity-40" @click="page++">Next</button>
      </div>
    </template>
  </div>
</template>
```

In `Show.vue`: import `ResultsTab from './Partials/ResultsTab.vue'`; add `{ key: 'results', label: 'Results' }` to `TABS`; add `<ResultsTab v-else-if="tab === 'results'" :period="period" :key="period.status" />` after the Monitoring tab line; and add this button beside the Reopen button:

```vue
          <button v-if="period.status === 'closed'" :disabled="busy" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="act('finalize')">Finalize results</button>
```

- [ ] **Step 9: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/ResultService.php app/Services/TeacherEvaluation/UnitResolver.php \
  app/Services/TeacherEvaluation/PeriodService.php app/Http/Controllers/CID/TeacherEvaluationResultController.php \
  app/Http/Controllers/CID/TeacherEvaluationPeriodController.php routes/cid.php \
  resources/js/Pages/CID/TeacherEvaluation/Show.vue resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue \
  tests/Feature/TeacherEvaluation/ResultServiceTest.php
git commit -m "feat(teacher-eval): results computation, unit resolver and finalize

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 9: Comment moderation, AI-drafted remarks, result review drawer

**Files:**
- Create: `app/Services/TeacherEvaluation/ModerationService.php`, `app/Services/TeacherEvaluation/RemarksService.php`
- Modify: `app/Services/TeacherEvaluation/ResultService.php` (add `sheet`), `app/Http/Controllers/CID/TeacherEvaluationResultController.php`, `routes/cid.php`
- Create: `resources/js/Pages/CID/TeacherEvaluation/Partials/ResultDrawer.vue`; Modify: `resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue`
- Test: `tests/Feature/TeacherEvaluation/ModerationRemarksTest.php`

**Interfaces:**
- Consumes: `Result`, `Response` (Task 1), `ResultService` (Task 8), `DynaBedrockClientFactory::make(): BedrockRuntimeClient`
- Produces:
  - `ModerationService::comments(Result): array{strengths: array<array{response_id:int,text:string,hidden:bool}>, suggestions: same}` (shuffled by result id; no section/student info)
  - `ModerationService::visibleComments(Result): array{strengths: string[], suggestions: string[]}` (hidden ones removed)
  - `ModerationService::teacherComments(Result): array{strengths: string[], suggestions: string[]}` (empty when `!comments_visible_to_teacher`)
  - `ModerationService::setHidden(Result $result, int $responseId, string $field, bool $hidden, User $by): void`
  - `RemarksService::draft(Result): Result` (throws `\RuntimeException` when Bedrock fails), `::save(Result, ?string $positive, ?string $suggestions): void`, `::approve(Result): void`
  - `ResultService::sheet(Result): array` → `{result_id, teacher, subject, grade_level, respondents, enrolled, gwa, sections:[{id,number,title,weight,mean,items:[{id,number,text,mean}]}], breakdown:[{section_id,section,respondents,mean}]}` (all means rounded to 2 decimals)
  - routes `cid.teacher-evaluations.results.{show,comments,remarks.draft,remarks.save,remarks.approve}`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/ModerationRemarksTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\TeacherEvaluation\ModerationService;
use App\Services\TeacherEvaluation\PeriodService;
use App\Services\TeacherEvaluation\RemarksService;
use App\Services\TeacherEvaluation\ResultService;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ModerationRemarksTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private Result $result;

    /** 5 respondents so the teacher-visibility minimum is met. */
    protected function setUp(): void
    {
        parent::setUp();
        $section = $this->section();
        $students = $this->enroll($section, 5);
        $this->teach($this->teacher('Mary Ann Ganzon'), $this->subject('STEM Research 1'), $section);
        $svc = app(PeriodService::class);
        $this->period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => 'Sem 2']);
        $svc->open($this->period, $this->employee());

        $comments = [
            ['Very funny and clear', 'More icebreakers'],
            ['Explains well', null],
            ['Rude comment about her looks', null],
            [null, 'Slow down a bit'],
            ['Helpful', null],
        ];
        foreach ($students as $i => $sid) {
            $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => 4])->all();
            app(StudentEvaluationService::class)->submit(Task::where('student_id', $sid)->first(), $answers, $comments[$i][0], $comments[$i][1]);
        }
        $svc->close($this->period, $this->employee());
        $svc->finalize($this->period, $this->employee());
        $this->result = Result::firstOrFail();
    }

    private function fakeBedrock(array $input, ?array &$captured = null): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->once()->with(Mockery::on(function ($args) use (&$captured) {
            $captured = $args;

            return true;
        }))->andReturn(['output' => ['message' => ['content' => [['toolUse' => ['input' => $input]]]]]]);
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);
    }

    public function test_comments_list_flags_hidden_and_carries_no_student_or_section_info(): void
    {
        $svc = app(ModerationService::class);
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        $svc->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());

        $c = $svc->comments($this->result);

        $this->assertCount(4, $c['strengths']);
        $this->assertCount(2, $c['suggestions']);
        $this->assertSame(['response_id', 'text', 'hidden'], array_keys($c['strengths'][0]));
        $this->assertSame(1, collect($c['strengths'])->where('hidden', true)->count());
    }

    public function test_hidden_comments_are_excluded_from_visible_and_teacher_views(): void
    {
        $svc = app(ModerationService::class);
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        $svc->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());

        $this->assertNotContains('Rude comment about her looks', $svc->visibleComments($this->result)['strengths']);
        $this->assertContains('Helpful', $svc->teacherComments($this->result)['strengths']);

        $this->result->update(['comments_visible_to_teacher' => false]);
        $this->assertSame(['strengths' => [], 'suggestions' => []], $svc->teacherComments($this->result->fresh()));
    }

    public function test_a_response_outside_the_result_group_cannot_be_moderated(): void
    {
        $other = Response::create([
            'period_id' => $this->period->id, 'teacher_id' => 999999, 'subject_id' => 1, 'grade_level' => 10,
            'strengths' => 'Elsewhere',
        ]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(ModerationService::class)->setHidden($this->result, $other->id, 'strengths', true, $this->employee());
    }

    public function test_draft_sends_only_visible_comments_and_stores_a_draft(): void
    {
        $rude = Response::where('strengths', 'Rude comment about her looks')->first();
        app(ModerationService::class)->setHidden($this->result, $rude->id, 'strengths', true, $this->employee());
        $this->fakeBedrock(['positive_remarks' => 'Students find lessons clear and engaging.', 'suggestions' => 'Consider more icebreakers.'], $captured);

        $result = app(RemarksService::class)->draft($this->result);

        $prompt = json_encode($captured['messages']);
        $this->assertStringContainsString('Explains well', $prompt);
        $this->assertStringNotContainsString('Rude comment', $prompt);
        $this->assertSame('draft', $result->remarks_status);
        $this->assertSame('Students find lessons clear and engaging.', $result->remarks_positive);
        $this->assertSame('Consider more icebreakers.', $result->remarks_suggestions);
    }

    public function test_draft_with_no_visible_comments_skips_the_model(): void
    {
        Response::query()->update(['strengths_hidden' => true, 'suggestions_hidden' => true]);
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldNotReceive('make');
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $result = app(RemarksService::class)->draft($this->result);

        $this->assertSame('none', $result->remarks_status);
        $this->assertNull($result->remarks_positive);
    }

    public function test_bedrock_failure_raises_and_leaves_the_result_untouched(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->andThrow(new \RuntimeException('throttled'));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        try {
            app(RemarksService::class)->draft($this->result);
            $this->fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertSame('none', $this->result->fresh()->remarks_status);
    }

    public function test_save_then_approve_flow(): void
    {
        $svc = app(RemarksService::class);

        $svc->save($this->result, 'Clear and engaging.', 'Add icebreakers.');
        $this->assertSame('draft', $this->result->fresh()->remarks_status);

        $svc->approve($this->result->fresh());
        $this->assertSame('approved', $this->result->fresh()->remarks_status);

        $svc->save($this->result->fresh(), 'Edited after approval.', null);
        $this->assertSame('draft', $this->result->fresh()->remarks_status);
    }

    public function test_approve_requires_some_remarks_text(): void
    {
        $this->expectException(\DomainException::class);
        app(RemarksService::class)->approve($this->result);
    }

    public function test_sheet_returns_rounded_item_and_section_means(): void
    {
        $sheet = app(ResultService::class)->sheet($this->result);

        $this->assertSame('Mary Ann Ganzon', $sheet['teacher']);
        $this->assertSame(4.0, $sheet['gwa']);
        $this->assertCount(6, $sheet['sections']);
        $this->assertCount(3, $sheet['sections'][0]['items']);
        $this->assertSame(4.0, $sheet['sections'][2]['items'][4]['mean']);
        $this->assertSame(5, $sheet['breakdown'][0]['respondents']);
    }

    public function test_review_endpoints_require_the_manage_permission_and_the_right_period(): void
    {
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);

        $this->actingAs($this->viewerWith([]))->getJson(route('cid.teacher-evaluations.results.show', [$this->period, $this->result]))->assertForbidden();
        $this->actingAs($cid)->getJson(route('cid.teacher-evaluations.results.show', [$this->period, $this->result]))
            ->assertOk()->assertJsonStructure(['sheet', 'comments' => ['strengths', 'suggestions'], 'remarks' => ['positive', 'suggestions', 'status'], 'small', 'released']);

        $other = $this->period();
        $this->actingAs($cid)->getJson(route('cid.teacher-evaluations.results.show', [$other, $this->result]))->assertNotFound();
    }

    public function test_moderate_endpoint_hides_a_comment(): void
    {
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $response = Response::where('strengths', 'Helpful')->first();

        $this->actingAs($cid)->postJson(route('cid.teacher-evaluations.results.comments', [$this->period, $this->result, $response]), [
            'field' => 'strengths', 'hidden' => true,
        ])->assertOk();

        $this->assertTrue((bool) $response->fresh()->strengths_hidden);
    }

    public function test_draft_endpoint_returns_502_when_the_model_is_unavailable(): void
    {
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->andThrow(new \RuntimeException('boom'));
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.results.remarks.draft', [$this->period, $this->result]))
            ->assertStatus(502);
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=ModerationRemarksTest`. Expected: FAIL.

- [ ] **Step 3: ModerationService**

`app/Services/TeacherEvaluation/ModerationService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ModerationService
{
    private const FIELDS = ['strengths', 'suggestions'];

    /** @return array{strengths: array, suggestions: array} CID view: everything, hidden flagged. */
    public function comments(Result $result): array
    {
        $rows = $this->group($result)->get(['id', 'strengths', 'suggestions', 'strengths_hidden', 'suggestions_hidden'])
            ->shuffle($result->id); // seeded: stable per result, unrelated to submission order

        $out = ['strengths' => [], 'suggestions' => []];
        foreach ($rows as $r) {
            foreach (self::FIELDS as $field) {
                if ($r->{$field} !== null && $r->{$field} !== '') {
                    $out[$field][] = ['response_id' => (int) $r->id, 'text' => $r->{$field}, 'hidden' => (bool) $r->{$field.'_hidden'}];
                }
            }
        }

        return $out;
    }

    /** @return array{strengths: string[], suggestions: string[]} */
    public function visibleComments(Result $result): array
    {
        $all = $this->comments($result);

        return [
            'strengths' => collect($all['strengths'])->where('hidden', false)->pluck('text')->values()->all(),
            'suggestions' => collect($all['suggestions'])->where('hidden', false)->pluck('text')->values()->all(),
        ];
    }

    /** @return array{strengths: string[], suggestions: string[]} What a teacher/AUH/PDF may show. */
    public function teacherComments(Result $result): array
    {
        return $result->comments_visible_to_teacher
            ? $this->visibleComments($result)
            : ['strengths' => [], 'suggestions' => []];
    }

    public function setHidden(Result $result, int $responseId, string $field, bool $hidden, User $by): void
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new \InvalidArgumentException('Unknown comment field.');
        }
        $response = $this->group($result)->findOrFail($responseId);
        $response->update([$field.'_hidden' => $hidden, 'moderated_by' => $by->id]);
    }

    private function group(Result $result): Builder
    {
        return Response::query()
            ->where('period_id', $result->period_id)->where('teacher_id', $result->teacher_id)
            ->where('subject_id', $result->subject_id)->where('grade_level', $result->grade_level);
    }
}
```

- [ ] **Step 4: RemarksService**

`app/Services/TeacherEvaluation/RemarksService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Result;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;

class RemarksService
{
    private const TOOL = 'record_remarks';
    private const MAX_COMMENTS = 150;
    private const MAX_COMMENT_CHARS = 400;

    private const SYSTEM_PROMPT = <<<'TXT'
You summarize anonymous student feedback about one teacher for the school's Curriculum and Instruction Division.
Write two short formal paragraphs: "positive_remarks" (strengths students consistently mention) and "suggestions" (improvement themes).
Student comments may be in English, Filipino or Bisaya; always write in clear, formal English.
Rules: base every statement only on the comments; never quote a student word for word; never mention or guess any student's identity;
do not invent facts; ignore insulting or non-substantive comments; keep each paragraph under 90 words;
if there are no improvement suggestions, return an empty string for "suggestions".
TXT;

    public function __construct(private DynaBedrockClientFactory $bedrock, private ModerationService $moderation) {}

    public function draft(Result $result): Result
    {
        $comments = $this->moderation->visibleComments($result);
        if (! $comments['strengths'] && ! $comments['suggestions']) {
            $result->update(['remarks_positive' => null, 'remarks_suggestions' => null, 'remarks_status' => 'none']);

            return $result;
        }

        try {
            $response = $this->bedrock->make()->converse([
                'modelId' => config('services.bedrock.inference_profile_id'),
                'system' => [['text' => self::SYSTEM_PROMPT]],
                'messages' => [['role' => 'user', 'content' => [['text' => $this->prompt($comments)]]]],
                'toolConfig' => [
                    'tools' => [['toolSpec' => [
                        'name' => self::TOOL,
                        'description' => 'Record the consolidated remarks for the teacher.',
                        'inputSchema' => ['json' => [
                            'type' => 'object',
                            'properties' => [
                                'positive_remarks' => ['type' => 'string'],
                                'suggestions' => ['type' => 'string'],
                            ],
                            'required' => ['positive_remarks', 'suggestions'],
                        ]],
                    ]]],
                    'toolChoice' => ['tool' => ['name' => self::TOOL]],
                ],
                'inferenceConfig' => ['maxTokens' => 1024, 'temperature' => 0.2],
            ]);
        } catch (\Throwable $e) {
            logger()->error('Teacher evaluation remarks draft failed', ['result_id' => $result->id, 'error' => $e->getMessage()]);
            throw new \RuntimeException('Remarks drafting is unavailable right now. You can write the remarks manually.', 0, $e);
        }

        $input = [];
        foreach ($response['output']['message']['content'] ?? [] as $block) {
            if (isset($block['toolUse']['input'])) {
                $input = (array) $block['toolUse']['input'];
                break;
            }
        }

        $result->update([
            'remarks_positive' => $this->clean($input['positive_remarks'] ?? null),
            'remarks_suggestions' => $this->clean($input['suggestions'] ?? null),
            'remarks_status' => 'draft',
        ]);

        return $result;
    }

    public function save(Result $result, ?string $positive, ?string $suggestions): void
    {
        $result->update([
            'remarks_positive' => $this->clean($positive),
            'remarks_suggestions' => $this->clean($suggestions),
            'remarks_status' => 'draft',
        ]);
    }

    public function approve(Result $result): void
    {
        if ($result->remarks_positive === null && $result->remarks_suggestions === null) {
            throw new \DomainException('Write or draft the remarks before approving them.');
        }
        $result->update(['remarks_status' => 'approved']);
    }

    private function prompt(array $comments): string
    {
        $block = fn (array $list) => collect($list)->take(self::MAX_COMMENTS)
            ->map(fn ($c) => '- '.mb_substr(str_replace(["\r", "\n"], ' ', $c), 0, self::MAX_COMMENT_CHARS))->implode("\n");

        return "<strengths>\n{$block($comments['strengths'])}\n</strengths>\n\n<suggestions>\n{$block($comments['suggestions'])}\n</suggestions>";
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
```

- [ ] **Step 5: ResultService::sheet**

Add to `ResultService`:

```php
    /** One CID-17 result sheet: item/section means rounded to 2 decimals. */
    public function sheet(Result $result): array
    {
        $result->loadMissing(['teacher:id,name', 'subject:id,name']);
        $form = $result->period()->first()->form()->with('sections.items')->first();
        $items = $result->item_scores ?? [];
        $sections = $result->section_scores ?? [];

        return [
            'result_id' => $result->id,
            'teacher' => $result->teacher?->name,
            'subject' => $result->subject?->name,
            'grade_level' => (int) $result->grade_level,
            'respondents' => (int) $result->respondent_count,
            'enrolled' => (int) $result->enrolled_count,
            'gwa' => $this->scoring->round($result->gwa),
            'sections' => $form->sections->map(fn ($s) => [
                'id' => $s->id, 'number' => $s->number, 'title' => $s->title, 'weight' => (int) $s->weight,
                'mean' => $this->scoring->round($sections[$s->id] ?? null),
                'items' => $s->items->map(fn ($i) => [
                    'id' => $i->id, 'number' => $i->number, 'text' => $i->text,
                    'mean' => $this->scoring->round($items[$i->id] ?? null),
                ])->values()->all(),
            ])->values()->all(),
            'breakdown' => collect($result->section_breakdown ?? [])->map(fn ($b) => [
                'section_id' => $b['section_id'], 'section' => $b['section'],
                'respondents' => $b['respondents'], 'mean' => $this->scoring->round($b['mean']),
            ])->all(),
        ];
    }
```

- [ ] **Step 6: Controller methods and routes**

Add to `TeacherEvaluationResultController` (add constructor deps `ResultService $results, ModerationService $moderation, RemarksService $remarks`, and imports for `Request`, `Response`, `AuditLogger`):

```php
    public function show(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);

        return response()->json([
            'sheet' => $this->results->sheet($result),
            'comments' => $this->moderation->comments($result),
            'remarks' => [
                'positive' => $result->remarks_positive,
                'suggestions' => $result->remarks_suggestions,
                'status' => $result->remarks_status,
            ],
            'small' => $result->respondent_count < (int) config('teacher_evaluation.min_respondents_for_comments'),
            'released' => ['at' => $result->released_at?->toIso8601String(), 'version' => (int) $result->release_version],
        ]);
    }

    public function moderate(Request $request, Period $period, Result $result, int $response): JsonResponse
    {
        $this->scoped($period, $result);
        $data = $request->validate(['field' => 'required|in:strengths,suggestions', 'hidden' => 'required|boolean']);
        $this->moderation->setHidden($result, $response, $data['field'], (bool) $data['hidden'], $request->user());
        AuditLogger::log([
            'action' => 'teacher_eval.comment.'.($data['hidden'] ? 'hide' : 'unhide'), 'auditable_type' => Result::class,
            'auditable_id' => $result->id, 'new_values' => ['response_id' => $response, 'field' => $data['field']],
        ]);

        return response()->json(['ok' => true]);
    }

    public function draftRemarks(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        try {
            $this->remarks->draft($result);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['positive' => $result->remarks_positive, 'suggestions' => $result->remarks_suggestions, 'status' => $result->remarks_status]);
    }

    public function saveRemarks(Request $request, Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        $data = $request->validate(['remarks_positive' => 'nullable|string|max:4000', 'remarks_suggestions' => 'nullable|string|max:4000']);
        $this->remarks->save($result, $data['remarks_positive'] ?? null, $data['remarks_suggestions'] ?? null);

        return response()->json(['status' => $result->fresh()->remarks_status]);
    }

    public function approveRemarks(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        try {
            $this->remarks->approve($result);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => 'teacher_eval.remarks.approve', 'auditable_type' => Result::class, 'auditable_id' => $result->id]);

        return response()->json(['status' => 'approved']);
    }

    private function scoped(Period $period, Result $result): void
    {
        abort_unless($result->period_id === $period->id, 404);
    }
```

`$response` in `moderate` is the route segment `{response}` resolved as a plain int (no implicit binding because of the `int` type-hint). In `routes/cid.php`, inside the group:

```php
        Route::get('/{period}/results/{result}',                      [TeacherEvaluationResultController::class, 'show'])->name('results.show')->whereNumber(['period', 'result']);
        Route::post('/{period}/results/{result}/comments/{response}', [TeacherEvaluationResultController::class, 'moderate'])->name('results.comments')->whereNumber(['period', 'result', 'response']);
        Route::post('/{period}/results/{result}/remarks/draft',       [TeacherEvaluationResultController::class, 'draftRemarks'])->name('results.remarks.draft')->whereNumber(['period', 'result']);
        Route::put('/{period}/results/{result}/remarks',              [TeacherEvaluationResultController::class, 'saveRemarks'])->name('results.remarks.save')->whereNumber(['period', 'result']);
        Route::post('/{period}/results/{result}/remarks/approve',     [TeacherEvaluationResultController::class, 'approveRemarks'])->name('results.remarks.approve')->whereNumber(['period', 'result']);
```

The test passes an Eloquent `Response` model to `route(..., [$period, $result, $response])`; Laravel uses its route key (`id`), so it resolves to the integer segment.

- [ ] **Step 7: Run tests** — `--filter=ModerationRemarksTest` and `--filter=ResultServiceTest`. Expected: PASS (12 + 9).

- [ ] **Step 8: Review drawer UI**

`resources/js/Pages/CID/TeacherEvaluation/Partials/ResultDrawer.vue`:

```vue
<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { XMarkIcon, EyeSlashIcon, EyeIcon, SparklesIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periodId: Number, resultId: Number })
const emit = defineEmits(['close', 'changed'])

const data = ref(null)
const positive = ref('')
const suggestions = ref('')
const busy = ref('')
const error = ref('')

const url = (name, extra = []) => route(`cid.teacher-evaluations.${name}`, [props.periodId, props.resultId, ...extra])
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

async function load() {
  const { data: d } = await axios.get(url('results.show'))
  data.value = d
  positive.value = d.remarks.positive ?? ''
  suggestions.value = d.remarks.suggestions ?? ''
}
onMounted(load)

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); await load(); emit('changed') }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}

const toggle = (field, c) => call('mod', () => axios.post(url('results.comments', [c.response_id]), { field, hidden: !c.hidden }))
const draft = () => call('draft', () => axios.post(url('results.remarks.draft')))
const save = () => call('save', () => axios.put(url('results.remarks.save'), { remarks_positive: positive.value, remarks_suggestions: suggestions.value }))
const approve = () => call('approve', async () => {
  await axios.put(url('results.remarks.save'), { remarks_positive: positive.value, remarks_suggestions: suggestions.value })
  await axios.post(url('results.remarks.approve'))
})

const STATUS = computed(() => ({ none: 'No remarks', draft: 'Draft', approved: 'Approved' }[data.value?.remarks.status]))
</script>

<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" @click.self="emit('close')">
    <aside class="flex h-full w-full max-w-2xl flex-col overflow-y-auto bg-white shadow-2xl">
      <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
        <div v-if="data">
          <h2 class="text-lg font-semibold text-slate-900">{{ data.sheet.teacher }}</h2>
          <p class="text-sm text-slate-500">{{ data.sheet.subject }} · Grade {{ data.sheet.grade_level }} · {{ data.sheet.respondents }} of {{ data.sheet.enrolled }} respondents</p>
        </div>
        <div class="flex items-center gap-3">
          <div v-if="data" class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">GWA</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(data.sheet.gwa) }}</div></div>
          <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
        </div>
      </header>

      <div v-if="!data" class="p-6 text-sm text-slate-500">Loading…</div>
      <div v-else class="space-y-8 p-5">
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

        <section class="space-y-4">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Ratings</h3>
          <div v-for="s in data.sheet.sections" :key="s.id" class="rounded-xl border border-slate-200">
            <div class="flex items-center justify-between bg-slate-50 px-4 py-2.5 text-sm"><span class="font-medium text-slate-800">{{ s.number }}. {{ s.title }}</span><span class="font-semibold text-slate-900">{{ fmt(s.mean) }}</span></div>
            <ul class="divide-y divide-slate-100">
              <li v-for="i in s.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
                <span class="flex-1 text-slate-600">{{ i.number }}. {{ i.text }}</span>
                <div class="h-1.5 w-20 shrink-0 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: ((i.mean ?? 0) / 5) * 100 + '%' }" /></div>
                <span class="w-10 shrink-0 text-right text-slate-800">{{ fmt(i.mean) }}</span>
              </li>
            </ul>
          </div>
        </section>

        <section class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Comments</h3>
            <span v-if="data.small" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">Small class — comments are hidden from the teacher</span>
          </div>
          <div v-for="(label, field) in { strengths: 'Strong points', suggestions: 'Suggestions' }" :key="field">
            <h4 class="mb-2 text-sm font-medium text-slate-800">{{ label }} ({{ data.comments[field].length }})</h4>
            <ul class="space-y-1.5">
              <li v-for="c in data.comments[field]" :key="c.response_id" class="flex items-start gap-2 rounded-lg border px-3 py-2 text-sm" :class="c.hidden ? 'border-slate-200 bg-slate-50 text-slate-400 line-through' : 'border-slate-200 bg-white text-slate-700'">
                <span class="flex-1 whitespace-pre-line">{{ c.text }}</span>
                <button :disabled="busy === 'mod'" class="shrink-0 rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" :title="c.hidden ? 'Show to teacher' : 'Hide from teacher'" @click="toggle(field, c)">
                  <EyeIcon v-if="c.hidden" class="h-4 w-4" /><EyeSlashIcon v-else class="h-4 w-4" />
                </button>
              </li>
              <li v-if="!data.comments[field].length" class="text-sm text-slate-400">None.</li>
            </ul>
          </div>
        </section>

        <section class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Consolidated remarks <span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 normal-case tracking-normal text-slate-600">{{ STATUS }}</span></h3>
            <button :disabled="!!busy" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="draft">
              <SparklesIcon class="h-4 w-4" /> {{ busy === 'draft' ? 'Drafting…' : 'Draft from comments' }}
            </button>
          </div>
          <label class="block text-sm font-medium text-slate-700">Positive remarks
            <textarea v-model="positive" rows="4" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <label class="block text-sm font-medium text-slate-700">Suggestions to improve teaching
            <textarea v-model="suggestions" rows="4" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <p class="text-xs text-slate-400">Drafts are written by AI from the visible comments. Review and edit before approving.</p>
          <div class="flex justify-end gap-2">
            <button :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="save">Save draft</button>
            <button :disabled="!!busy || (!positive && !suggestions)" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="approve">Approve remarks</button>
          </div>
        </section>
      </div>
    </aside>
  </div>
</template>
```

In `ResultsTab.vue`: add `import ResultDrawer from './ResultDrawer.vue'`, a `const selected = ref(null)`, make each `<tr>` clickable (`class="cursor-pointer hover:bg-slate-50" @click="selected = r.id"`), add a "Remarks" column cell `{{ r.remarks_status }}` styled as a chip, and render at the end of the root `<div>`:

```vue
    <ResultDrawer v-if="selected" :period-id="period.id" :result-id="selected" @close="selected = null" @changed="load" />
```

- [ ] **Step 9: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/ModerationService.php app/Services/TeacherEvaluation/RemarksService.php \
  app/Services/TeacherEvaluation/ResultService.php app/Http/Controllers/CID/TeacherEvaluationResultController.php routes/cid.php \
  resources/js/Pages/CID/TeacherEvaluation/Partials/ResultDrawer.vue resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue \
  tests/Feature/TeacherEvaluation/ModerationRemarksTest.php
git commit -m "feat(teacher-eval): comment moderation, AI-drafted remarks and review drawer

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 10: Reports (result sheet, teacher summary, consolidated, completion — PDF + Excel)

**Files:**
- Create: `app/Services/TeacherEvaluation/ReportService.php`, `app/Http/Controllers/CID/TeacherEvaluationReportController.php`
- Create: `resources/views/teacher-evaluation/pdf/{result,summary,consolidated,completion}.blade.php`
- Modify: `routes/cid.php`, `tests/Support/CreatesTeacherEvaluationFixtures.php` (new helpers), `resources/js/Pages/CID/TeacherEvaluation/Show.vue` (export buttons)
- Test: `tests/Feature/TeacherEvaluation/ReportServiceTest.php`

**Interfaces:**
- Consumes: `ResultService::sheet/rollup`, `ModerationService::visibleComments/teacherComments`, `UnitResolver`, `MonitoringService::matrix/overview`, `ScoringService::round`
- Produces:
  - `ReportService::dateRange(Period): string` (e.g. `March 9–11, 2026`)
  - `::resultSheetData(Result, bool $forTeacher): array` → sheet + `period`, `comments{strengths[],suggestions[]}`, `comments_withheld`, `remarks{positive,suggestions}|null`
  - `::teacherSummaryData(Period, User $teacher, bool $releasedOnly): array` → `{teacher, period, rows[{subject,grade_level,respondents,gwa}], overall, remarks[{subject,positive,suggestions}]}`
  - `::consolidatedData(Period, ?User $head, bool $releasedOnly): array` → `{period, sections[{id,number,title}], units[{name, rows[{teacher,grade_level,subject,respondents,sections:[?float x6],gwa,low,positive,suggestions}]}]}`
  - `::resultSheetPdf(Result, bool $forTeacher): string`, `::teacherPacketPdf(Period, User $teacher, bool $forTeacher = true): string`, `::consolidatedPdf(Period, ?User $head, bool $releasedOnly): string`, `::consolidatedXlsx(...)`, `::summaryXlsx(Period, ?User $head, bool $releasedOnly): string`, `::completionPdf(Period): string`, `::completionXlsx(Period): string` (all return raw bytes)
  - routes `cid.teacher-evaluations.reports.{result,summary,consolidated,summary-xlsx,completion}`
  - Fixture helpers: `classFor(string $teacherName, string $subjectName, int $students): array{0:User,1:int[]}`, `openedPeriod(): Period`, `respondAll(array $studentIds, int $score = 4, array $comments = []): void` (`$comments` = `[[strengths, suggestions], ...]` by student index), `finalizePeriod(Period): void`

- [ ] **Step 1: Add fixture helpers**

Append to `tests/Support/CreatesTeacherEvaluationFixtures.php` (add imports `App\Models\TeacherEvaluation\Item`, `App\Models\TeacherEvaluation\Task`, `App\Services\TeacherEvaluation\PeriodService`, `App\Services\TeacherEvaluation\StudentEvaluationService`):

```php
    /** @return array{0: User, 1: int[]} teacher and the enrolled student ids of their new section */
    protected function classFor(string $teacherName, string $subjectName, int $students): array
    {
        $section = $this->section('Sec'.uniqid());
        $ids = $this->enroll($section, $students);
        $teacher = $this->teacher($teacherName);
        $this->teach($teacher, $this->subject($subjectName), $section);

        return [$teacher, $ids];
    }

    protected function openedPeriod(): Period
    {
        $svc = app(PeriodService::class);
        $period = $svc->create(['academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id, 'name' => '2nd Semester Evaluation',
            'opens_on' => '2026-03-09', 'closes_on' => '2026-03-11']);
        $svc->open($period, User::factory()->create(['account_type' => 'employee', 'status' => 'active']));

        return $period;
    }

    protected function respondAll(array $studentIds, int $score = 4, array $comments = []): void
    {
        $answers = Item::pluck('id')->mapWithKeys(fn ($id) => [$id => $score])->all();
        foreach ($studentIds as $i => $studentId) {
            app(StudentEvaluationService::class)->submit(
                Task::where('student_id', $studentId)->firstOrFail(), $answers,
                $comments[$i][0] ?? null, $comments[$i][1] ?? null,
            );
        }
    }

    protected function finalizePeriod(Period $period): void
    {
        $by = User::factory()->create(['account_type' => 'employee', 'status' => 'active']);
        $svc = app(PeriodService::class);
        $svc->close($period, $by, force: true);
        $svc->finalize($period, $by);
    }
```

- [ ] **Step 2: Write the failing tests**

`tests/Feature/TeacherEvaluation/ReportServiceTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\AuditLog;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReportServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny and clear', 'More icebreakers'], ['Helpful', null]]);
        $this->respondAll($a, 3, [['Nice', null], [null, 'Be louder']]);
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    public function test_date_range_formats_same_month_and_cross_month_ranges(): void
    {
        $svc = app(ReportService::class);

        $this->assertSame('March 9–11, 2026', $svc->dateRange($this->period));
        $this->period->update(['opens_on' => '2026-03-30', 'closes_on' => '2026-04-02']);
        $this->assertSame('March 30, 2026 – April 2, 2026', $svc->dateRange($this->period->fresh()));
        $this->period->update(['opens_on' => null, 'closes_on' => null]);
        $this->assertSame('', $svc->dateRange($this->period->fresh()));
    }

    public function test_result_sheet_shows_comments_to_cid_but_withholds_them_from_small_class_teachers(): void
    {
        $svc = app(ReportService::class);
        $big = $this->resultOf('Mary Ann Ganzon');   // 5 respondents
        $small = $this->resultOf('Darrell Abando');  // 2 respondents

        $this->assertContains('Funny and clear', $svc->resultSheetData($big, true)['comments']['strengths']);
        $this->assertFalse($svc->resultSheetData($big, true)['comments_withheld']);

        $this->assertContains('Nice', $svc->resultSheetData($small, false)['comments']['strengths']);
        $teacherView = $svc->resultSheetData($small, true);
        $this->assertSame([], $teacherView['comments']['strengths']);
        $this->assertTrue($teacherView['comments_withheld']);
    }

    public function test_remarks_appear_only_when_approved(): void
    {
        $svc = app(ReportService::class);
        $r = $this->resultOf('Mary Ann Ganzon');
        $r->update(['remarks_positive' => 'Clear lessons.', 'remarks_suggestions' => 'More icebreakers.', 'remarks_status' => 'draft']);
        $this->assertNull($svc->resultSheetData($r->fresh(), true)['remarks']);

        $r->update(['remarks_status' => 'approved']);
        $this->assertSame('Clear lessons.', $svc->resultSheetData($r->fresh(), true)['remarks']['positive']);
    }

    public function test_teacher_summary_respects_the_released_only_flag(): void
    {
        $svc = app(ReportService::class);

        $this->assertSame([], $svc->teacherSummaryData($this->period, $this->ganzon, true)['rows']);

        $this->resultOf('Mary Ann Ganzon')->update(['released_at' => now(), 'release_version' => 1]);
        $data = $svc->teacherSummaryData($this->period, $this->ganzon, true);

        $this->assertCount(1, $data['rows']);
        $this->assertSame('STEM Research 1', $data['rows'][0]['subject']);
        $this->assertSame(5.0, $data['rows'][0]['gwa']);
        $this->assertSame(5.0, $data['overall']);
    }

    public function test_consolidated_groups_by_unit_flags_low_ratings_and_scopes_the_auh(): void
    {
        $auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'RES', 'name' => 'Engineering and Research Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $auh->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $this->ganzon->id)->update(['academic_unit_id' => $unit->id]);
        $svc = app(ReportService::class);

        $cid = $svc->consolidatedData($this->period, null, false);
        $names = collect($cid['units'])->pluck('name')->all();
        $this->assertContains('Engineering and Research Unit', $names);
        $this->assertContains('Unassigned', $names);
        $low = collect($cid['units'])->flatMap(fn ($u) => $u['rows'])->firstWhere('teacher', 'Darrell Abando');
        $this->assertTrue($low['low']);   // 3.00 < 4.00
        $this->assertCount(6, $low['sections']);

        // AUH sees only own unit and only released results.
        $this->assertSame([], $svc->consolidatedData($this->period, $auh, true)['units']);
        $this->resultOf('Mary Ann Ganzon')->update(['released_at' => now(), 'release_version' => 1]);
        $this->resultOf('Darrell Abando')->update(['released_at' => now(), 'release_version' => 1]);
        $scoped = $svc->consolidatedData($this->period, $auh, true);
        $this->assertSame(['Engineering and Research Unit'], collect($scoped['units'])->pluck('name')->all());
        $this->assertSame('Mary Ann Ganzon', $scoped['units'][0]['rows'][0]['teacher']);
    }

    public function test_pdf_and_excel_outputs_are_real_files(): void
    {
        $svc = app(ReportService::class);
        $r = $this->resultOf('Mary Ann Ganzon');

        $this->assertStringStartsWith('%PDF', $svc->resultSheetPdf($r, false));
        $this->assertStringStartsWith('%PDF', $svc->teacherPacketPdf($this->period, $this->ganzon, false));
        $this->assertStringStartsWith('%PDF', $svc->consolidatedPdf($this->period, null, false));
        $this->assertStringStartsWith('%PDF', $svc->completionPdf($this->period));
        foreach ([$svc->consolidatedXlsx($this->period, null, false), $svc->summaryXlsx($this->period, null, false), $svc->completionXlsx($this->period)] as $xlsx) {
            $this->assertStringStartsWith('PK', $xlsx);
        }
    }

    public function test_report_endpoints_require_permission_and_write_an_audit_entry(): void
    {
        $r = $this->resultOf('Mary Ann Ganzon');
        $url = route('cid.teacher-evaluations.reports.result', [$this->period, $r]);

        $this->actingAs($this->viewerWith([]))->get($url)->assertForbidden();

        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($cid)->get(route('cid.teacher-evaluations.reports.consolidated', [$this->period, 'xlsx']))->assertOk();
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.report.result')->exists());
    }
}
```

- [ ] **Step 3: Run to verify it fails** — `--filter=ReportServiceTest`. Expected: FAIL.

- [ ] **Step 4: ReportService**

`app/Services/TeacherEvaluation/ReportService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Support\Carbon;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportService
{
    public function __construct(
        private ResultService $results,
        private ModerationService $moderation,
        private ScoringService $scoring,
        private UnitResolver $units,
        private MonitoringService $monitoring,
    ) {}

    // ── Data ────────────────────────────────────────────────────────────────

    public function dateRange(Period $period): string
    {
        if (! $period->opens_on || ! $period->closes_on) {
            return '';
        }
        $a = Carbon::parse($period->opens_on);
        $b = Carbon::parse($period->closes_on);
        if ($a->isSameDay($b)) {
            return $a->format('F j, Y');
        }

        return $a->isSameMonth($b)
            ? $a->format('F j').'–'.$b->format('j, Y')
            : $a->format('F j, Y').' – '.$b->format('F j, Y');
    }

    public function resultSheetData(Result $result, bool $forTeacher): array
    {
        $result->loadMissing('period');

        return $this->results->sheet($result) + [
            'period' => ['name' => $result->period->name, 'range' => $this->dateRange($result->period)],
            'comments' => $forTeacher ? $this->moderation->teacherComments($result) : $this->moderation->visibleComments($result),
            'comments_withheld' => $forTeacher && ! $result->comments_visible_to_teacher,
            'remarks' => $result->remarks_status === 'approved'
                ? ['positive' => $result->remarks_positive, 'suggestions' => $result->remarks_suggestions]
                : null,
        ];
    }

    public function teacherSummaryData(Period $period, User $teacher, bool $releasedOnly): array
    {
        $results = Result::with('subject:id,name')->where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->when($releasedOnly, fn ($q) => $q->whereNotNull('released_at'))->get()
            ->sortBy(fn ($r) => $r->subject?->name)->values();

        return [
            'teacher' => $teacher->name,
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period)],
            'rows' => $results->map(fn ($r) => [
                'subject' => $r->subject?->name, 'grade_level' => (int) $r->grade_level,
                'respondents' => (int) $r->respondent_count, 'gwa' => $this->scoring->round($r->gwa),
            ])->all(),
            'overall' => $this->scoring->round($this->results->rollup($results)['overall']),
            'remarks' => $results->where('remarks_status', 'approved')->map(fn ($r) => [
                'subject' => $r->subject?->name, 'positive' => $r->remarks_positive, 'suggestions' => $r->remarks_suggestions,
            ])->values()->all(),
        ];
    }

    public function consolidatedData(Period $period, ?User $head, bool $releasedOnly): array
    {
        $low = (float) config('teacher_evaluation.low_rating_threshold');
        $sections = $period->form->sections()->get(['id', 'number', 'title']);

        $results = Result::with(['teacher:id,name', 'subject:id,name'])->where('period_id', $period->id)
            ->when($releasedOnly, fn ($q) => $q->whereNotNull('released_at'))->get()
            ->filter(fn ($r) => $r->teacher && (! $head || $this->units->isInUnitOf($head, $r->teacher)));

        $units = $results->groupBy(fn ($r) => $this->units->unitFor($r->teacher)?->name ?? 'Unassigned')
            ->map(fn ($group, $name) => [
                'name' => $name,
                'rows' => $group->sortBy(fn ($r) => $r->teacher->name.'|'.$r->subject?->name)->values()->map(fn ($r) => [
                    'teacher' => $r->teacher->name,
                    'grade_level' => (int) $r->grade_level,
                    'subject' => $r->subject?->name,
                    'respondents' => (int) $r->respondent_count,
                    'sections' => $sections->map(fn ($s) => $this->scoring->round($r->section_scores[$s->id] ?? null))->all(),
                    'gwa' => $this->scoring->round($r->gwa),
                    'low' => $r->gwa !== null && $r->gwa < $low,
                    'positive' => $r->remarks_status === 'approved' ? $r->remarks_positive : null,
                    'suggestions' => $r->remarks_status === 'approved' ? $r->remarks_suggestions : null,
                ])->all(),
            ])->sortBy(fn ($u) => $u['name'] === 'Unassigned' ? 'zzz' : $u['name'])->values()->all();

        return [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period), 'school_year' => $period->schoolYear?->name],
            'sections' => $sections->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'title' => $s->title])->all(),
            'units' => $units,
        ];
    }

    public function completionData(Period $period): array
    {
        return [
            'period' => ['name' => $period->name, 'range' => $this->dateRange($period)],
            'overview' => $this->monitoring->overview($period),
            'matrix' => $this->monitoring->matrix($period),
        ];
    }

    // ── PDF ─────────────────────────────────────────────────────────────────

    public function resultSheetPdf(Result $result, bool $forTeacher): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.result', ['d' => $this->resultSheetData($result, $forTeacher)])->render()]);
    }

    public function teacherPacketPdf(Period $period, User $teacher, bool $forTeacher = true): string
    {
        $pages = [view('teacher-evaluation.pdf.summary', ['d' => $this->teacherSummaryData($period, $teacher, $forTeacher)])->render()];
        $results = Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->when($forTeacher, fn ($q) => $q->whereNotNull('released_at'))->with('subject:id,name')->get()
            ->sortBy(fn ($r) => $r->subject?->name);
        foreach ($results as $r) {
            $pages[] = view('teacher-evaluation.pdf.result', ['d' => $this->resultSheetData($r, $forTeacher)])->render();
        }

        return $this->pdf($pages);
    }

    public function consolidatedPdf(Period $period, ?User $head, bool $releasedOnly): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.consolidated', [
            'd' => $this->consolidatedData($period, $head, $releasedOnly),
        ])->render()], 'L');
    }

    public function completionPdf(Period $period): string
    {
        return $this->pdf([view('teacher-evaluation.pdf.completion', ['d' => $this->completionData($period)])->render()]);
    }

    /** @param string[] $pages */
    private function pdf(array $pages, string $orientation = 'P'): string
    {
        $landscape = $orientation === 'L';
        $width = $landscape ? 297 : 210;
        $header = public_path($landscape ? 'images/report_header_landscape.jpg' : 'images/report_header.jpeg');
        $footer = public_path($landscape ? 'images/report_footer_landscape.jpg' : 'images/report_footer.jpeg');
        $hInfo = @getimagesize($header);
        $fInfo = @getimagesize($footer);

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => $orientation,
            'tempDir' => sys_get_temp_dir(),
            'margin_left' => 10, 'margin_right' => 10,
            'margin_top' => $hInfo ? round(($hInfo[1] / $hInfo[0]) * $width) + 3 : 35,
            'margin_bottom' => $fInfo ? round(($fInfo[1] / $fInfo[0]) * $width) + 3 : 25,
            'margin_header' => 0, 'margin_footer' => 0,
        ]);
        if ($hInfo) {
            $mpdf->SetHTMLHeader('<img src="'.$header.'" style="width:100%;display:block;">');
        }
        if ($fInfo) {
            $mpdf->SetHTMLFooter('<img src="'.$footer.'" style="width:100%;display:block;">');
        }
        $mpdf->WriteHTML(implode('<pagebreak />', $pages));

        return $mpdf->Output('', 'S');
    }

    // ── Excel ───────────────────────────────────────────────────────────────

    public function consolidatedXlsx(Period $period, ?User $head, bool $releasedOnly): string
    {
        $d = $this->consolidatedData($period, $head, $releasedOnly);
        $headers = array_merge(['Unit', 'Teacher', 'Grade', 'Subject', 'Respondents'],
            array_map(fn ($s) => 'Section '.$s['number'], $d['sections']), ['GWA', 'Positive remarks', 'Suggestions']);
        $rows = [];
        foreach ($d['units'] as $u) {
            foreach ($u['rows'] as $r) {
                $rows[] = array_merge([$u['name'], $r['teacher'], $r['grade_level'], $r['subject'], $r['respondents']], $r['sections'], [$r['gwa'], $r['positive'], $r['suggestions']]);
            }
        }

        return $this->xlsx('Consolidated', $headers, $rows);
    }

    public function summaryXlsx(Period $period, ?User $head, bool $releasedOnly): string
    {
        $rows = [];
        foreach ($this->consolidatedData($period, $head, $releasedOnly)['units'] as $u) {
            foreach ($u['rows'] as $r) {
                $rows[] = [$u['name'], $r['teacher'], $r['subject'], $r['grade_level'], $r['respondents'], $r['gwa']];
            }
        }

        return $this->xlsx('Summary', ['Unit', 'Teacher', 'Subject', 'Grade', 'Respondents', 'GWA'], $rows);
    }

    public function completionXlsx(Period $period): string
    {
        $rows = array_map(fn ($r) => [$r['teacher'], $r['subject'], $r['section'], $r['grade_level'], $r['total'], $r['submitted'], $r['excused'], $r['pending']],
            $this->monitoring->matrix($period));

        return $this->xlsx('Completion', ['Teacher', 'Subject', 'Section', 'Grade', 'Total', 'Submitted', 'Excused', 'Pending'], $rows);
    }

    private function xlsx(string $title, array $headers, array $rows): string
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr($title, 0, 31));
        $ws->fromArray($headers, null, 'A1');
        if ($rows) {
            $ws->fromArray($rows, null, 'A2');
        }
        $last = $ws->getHighestColumn();
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true);
        foreach (range('A', $last) as $col) {
            $ws->getColumnDimension($col)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'tev');
        (new Xlsx($book))->save($path);
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
```

- [ ] **Step 5: PDF views (plain print layout, no purple/indigo)**

`resources/views/teacher-evaluation/pdf/result.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div style="text-align:center;">CAMPUS: CARAGA REGION IN BUTUAN CITY</div>
  <div style="text-align:center; font-weight:bold; margin:6px 0;">RESULT OF TEACHING PERFORMANCE EVALUATION BY STUDENTS</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border:1px solid #333; border-collapse:collapse;">
    <tr><td style="border:1px solid #333;">Name of Faculty: <b>{{ $d['teacher'] }}</b></td><td style="border:1px solid #333;">Date: {{ $d['period']['range'] }}</td></tr>
    <tr><td style="border:1px solid #333;">Subject: <b>{{ $d['subject'] }}</b></td><td style="border:1px solid #333;">Grade Level: {{ $d['grade_level'] }} &nbsp; Respondents: {{ $d['respondents'] }}</td></tr>
  </table>
  <p style="margin:6px 0 2px 0;">Rating scale: 5 — Outstanding · 4 — Very Satisfactory · 3 — Satisfactory · 2 — Fair · 1 — Poor</p>
  <table width="100%" cellspacing="0" cellpadding="3" style="border:1px solid #333; border-collapse:collapse;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>QUALITIES</b></td><td width="70" align="center" style="border:1px solid #333;"><b>RATING</b></td></tr>
    @foreach ($d['sections'] as $s)
      <tr><td colspan="2" align="center" style="border:1px solid #333;"><b>Section {{ $s['number'] }}</b><br><b>{{ $s['title'] }}</b></td></tr>
      @foreach ($s['items'] as $i)
        <tr><td style="border:1px solid #333;">{{ $i['number'] }}. {{ $i['text'] }}</td><td align="center" style="border:1px solid #333;">{{ number_format($i['mean'] ?? 0, 2) }}</td></tr>
      @endforeach
      <tr><td align="right" style="border:1px solid #333;"><i>Section {{ $s['number'] }} Average:</i></td><td align="center" style="border:1px solid #333;"><i>{{ number_format($s['mean'] ?? 0, 2) }}</i></td></tr>
    @endforeach
    <tr><td align="right" style="border:1px solid #333;"><b>GWA:</b></td><td align="center" style="border:1px solid #333;"><b>{{ number_format($d['gwa'] ?? 0, 2) }}</b></td></tr>
  </table>

  @if ($d['remarks'])
    <p style="margin:10px 0 2px 0;"><b>Summary of remarks</b></p>
    @if ($d['remarks']['positive'])<p style="margin:0 0 4px 0;"><b>Strengths:</b> {{ $d['remarks']['positive'] }}</p>@endif
    @if ($d['remarks']['suggestions'])<p style="margin:0;"><b>Suggestions:</b> {{ $d['remarks']['suggestions'] }}</p>@endif
  @endif

  <pagebreak />
  <p style="margin:0 0 4px 0;"><b>Identify the strong points of the teacher:</b></p>
  @if ($d['comments_withheld'])
    <p style="color:#555;">Individual comments are not shown because fewer than {{ config('teacher_evaluation.min_respondents_for_comments') }} students evaluated this subject.</p>
  @else
    @forelse ($d['comments']['strengths'] as $c)<div style="border-bottom:1px solid #ddd; padding:2px 0;">{{ $c }}</div>@empty<p>—</p>@endforelse
    <p style="margin:12px 0 4px 0;"><b>What suggestions can you make to improve the teaching of the course?</b></p>
    @forelse ($d['comments']['suggestions'] as $c)<div style="border-bottom:1px solid #ddd; padding:2px 0;">{{ $c }}</div>@empty<p>—</p>@endforelse
  @endif
</div>
```

`resources/views/teacher-evaluation/pdf/summary.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #111;">
  <div style="font-weight:bold; font-size:11pt;">SUMMARY RESULT OF TEACHER’S PERFORMANCE RATING SCALE</div>
  <p style="margin:4px 0;"><b>RATING PERIOD:</b> {{ $d['period']['name'] }} @if($d['period']['range']) ({{ $d['period']['range'] }}) @endif</p>
  <p style="margin:4px 0;"><b>TEACHER:</b> {{ $d['teacher'] }}</p>
  <p style="margin:4px 0 10px 0;"><b>SUBJECTS HANDLED:</b> {{ collect($d['rows'])->map(fn ($r) => $r['subject'])->implode(', ') }}</p>
  @foreach ($d['rows'] as $r)
    <table width="100%" cellspacing="0" cellpadding="5" style="border-collapse:collapse; margin-bottom:8px;">
      <tr><td colspan="2" style="border-bottom:2px solid #333;"><b>{{ $r['subject'] }}</b> (Grade {{ $r['grade_level'] }}, {{ $r['respondents'] }} respondents)</td></tr>
      <tr><td style="border:1px solid #333; background:#f3f3f3;" align="right"><b>MEAN TOTAL</b></td><td width="120" style="border:1px solid #333; background:#f3f3f3;" align="center"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td></tr>
    </table>
  @endforeach
  <table width="100%" cellspacing="0" cellpadding="6" style="border-collapse:collapse; margin-top:14px;">
    <tr><td style="border:2px solid #333; background:#f3f3f3;" align="center"><b>OVERALL MEAN</b></td><td width="120" style="border:2px solid #333; background:#f3f3f3;" align="center"><b>{{ number_format($d['overall'] ?? 0, 2) }}</b></td></tr>
  </table>
  @foreach ($d['remarks'] as $m)
    <p style="margin:12px 0 2px 0;"><b>{{ $m['subject'] }} — remarks</b></p>
    @if ($m['positive'])<p style="margin:0 0 3px 0;"><b>Strengths:</b> {{ $m['positive'] }}</p>@endif
    @if ($m['suggestions'])<p style="margin:0;"><b>Suggestions:</b> {{ $m['suggestions'] }}</p>@endif
  @endforeach
</div>
```

`resources/views/teacher-evaluation/pdf/consolidated.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 7.5pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">CONSOLIDATED SUMMARY REPORT</div>
  <div style="text-align:center; font-weight:bold;">{{ $d['period']['name'] }} @if($d['period']['school_year']) — SY {{ $d['period']['school_year'] }} @endif</div>
  <div style="text-align:center; margin-bottom:6px;">As of {{ now()->format('F j, Y') }}</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
    <tr style="background:#eee;">
      <td style="border:1px solid #333;" align="center"><b>Name of Teacher</b></td>
      <td style="border:1px solid #333;" align="center"><b>Grade</b></td>
      <td style="border:1px solid #333;" align="center"><b>Subject</b></td>
      @foreach ($d['sections'] as $s)<td style="border:1px solid #333;" align="center" width="38"><b>Sec {{ $s['number'] }}</b></td>@endforeach
      <td style="border:1px solid #333;" align="center" width="42"><b>GWA</b></td>
      <td style="border:1px solid #333;" align="center"><b>Positive Remarks</b></td>
      <td style="border:1px solid #333;" align="center"><b>Suggestion to improve teaching</b></td>
    </tr>
    @foreach ($d['units'] as $u)
      <tr><td colspan="{{ 6 + count($d['sections']) }}" style="border:1px solid #333; background:#f6e9e9;"><b>{{ strtoupper($u['name']) }}</b></td></tr>
      @foreach ($u['rows'] as $r)
        <tr>
          <td style="border:1px solid #333;">{{ $r['teacher'] }}</td>
          <td style="border:1px solid #333;" align="center">{{ $r['grade_level'] }}</td>
          <td style="border:1px solid #333;">{{ $r['subject'] }}</td>
          @foreach ($r['sections'] as $m)<td style="border:1px solid #333;" align="center">{{ $m === null ? '—' : number_format($m, 2) }}</td>@endforeach
          <td style="border:1px solid #333; @if($r['low']) background:#fbdcdc; @endif" align="center"><b>{{ number_format($r['gwa'] ?? 0, 2) }}</b></td>
          <td style="border:1px solid #333;">{{ $r['positive'] }}</td>
          <td style="border:1px solid #333;">{{ $r['suggestions'] }}</td>
        </tr>
      @endforeach
    @endforeach
  </table>
  <p style="margin-top:6px; color:#555;">Shaded GWA: below {{ number_format(config('teacher_evaluation.low_rating_threshold'), 2) }}.</p>
</div>
```

`resources/views/teacher-evaluation/pdf/completion.blade.php`:

```blade
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #111;">
  <div style="text-align:center; font-weight:bold; font-size:10pt;">TEACHER EVALUATION — COMPLETION REPORT</div>
  <div style="text-align:center; margin-bottom:8px;">{{ $d['period']['name'] }} @if($d['period']['range']) · {{ $d['period']['range'] }} @endif</div>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse; margin-bottom:10px;">
    <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Grade level</b></td><td style="border:1px solid #333;" align="center"><b>Done</b></td><td style="border:1px solid #333;" align="center"><b>Total</b></td></tr>
    @foreach ($d['overview']['by_grade'] as $g)
      <tr><td style="border:1px solid #333;">Grade {{ $g['grade_level'] }}</td><td style="border:1px solid #333;" align="center">{{ $g['done'] }}</td><td style="border:1px solid #333;" align="center">{{ $g['total'] }}</td></tr>
    @endforeach
  </table>
  <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
    <tr style="background:#eee;">
      <td style="border:1px solid #333;"><b>Teacher</b></td><td style="border:1px solid #333;"><b>Subject</b></td><td style="border:1px solid #333;"><b>Section</b></td>
      <td style="border:1px solid #333;" align="center"><b>Submitted</b></td><td style="border:1px solid #333;" align="center"><b>Excused</b></td><td style="border:1px solid #333;" align="center"><b>Pending</b></td><td style="border:1px solid #333;" align="center"><b>Total</b></td>
    </tr>
    @foreach ($d['matrix'] as $r)
      <tr>
        <td style="border:1px solid #333;">{{ $r['teacher'] }}</td><td style="border:1px solid #333;">{{ $r['subject'] }}</td><td style="border:1px solid #333;">G{{ $r['grade_level'] }} {{ $r['section'] }}</td>
        <td style="border:1px solid #333;" align="center">{{ $r['submitted'] }}</td><td style="border:1px solid #333;" align="center">{{ $r['excused'] }}</td>
        <td style="border:1px solid #333; @if($r['pending'] > 0) background:#fdf2d6; @endif" align="center">{{ $r['pending'] }}</td><td style="border:1px solid #333;" align="center">{{ $r['total'] }}</td>
      </tr>
    @endforeach
  </table>
</div>
```

- [ ] **Step 6: Controller and routes**

`app/Http/Controllers/CID/TeacherEvaluationReportController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class TeacherEvaluationReportController extends Controller
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(private ReportService $reports) {}

    public function result(Period $period, Result $result): Response
    {
        abort_unless($result->period_id === $period->id, 404);

        return $this->pdf('result', $period, $this->reports->resultSheetPdf($result, false), 'evaluation-result-'.$result->id);
    }

    public function summary(Period $period, User $teacher): Response
    {
        return $this->pdf('summary', $period, $this->reports->teacherPacketPdf($period, $teacher, false), 'evaluation-'.Str::slug($teacher->name));
    }

    public function consolidated(Period $period, string $format): Response
    {
        return $format === 'xlsx'
            ? $this->xlsx('consolidated', $period, $this->reports->consolidatedXlsx($period, null, false), 'consolidated-evaluation')
            : $this->pdf('consolidated', $period, $this->reports->consolidatedPdf($period, null, false), 'consolidated-evaluation');
    }

    public function summaryXlsx(Period $period): Response
    {
        return $this->xlsx('summary-xlsx', $period, $this->reports->summaryXlsx($period, null, false), 'evaluation-summary');
    }

    public function completion(Period $period, string $format): Response
    {
        return $format === 'xlsx'
            ? $this->xlsx('completion', $period, $this->reports->completionXlsx($period), 'evaluation-completion')
            : $this->pdf('completion', $period, $this->reports->completionPdf($period), 'evaluation-completion');
    }

    private function pdf(string $kind, Period $period, string $bytes, string $name): Response
    {
        $this->audit($kind, $period);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""]);
    }

    private function xlsx(string $kind, Period $period, string $bytes, string $name): Response
    {
        $this->audit($kind, $period);

        return response($bytes, 200, ['Content-Type' => self::XLSX, 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\""]);
    }

    private function audit(string $kind, Period $period): void
    {
        AuditLogger::log(['action' => "teacher_eval.report.{$kind}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);
    }
}
```

In `routes/cid.php` add the import and inside the group:

```php
        Route::get('/{period}/reports/result/{result}',            [TeacherEvaluationReportController::class, 'result'])->name('reports.result')->whereNumber(['period', 'result']);
        Route::get('/{period}/reports/summary/{teacher}',          [TeacherEvaluationReportController::class, 'summary'])->name('reports.summary')->whereNumber(['period', 'teacher']);
        Route::get('/{period}/reports/consolidated/{format}',      [TeacherEvaluationReportController::class, 'consolidated'])->name('reports.consolidated')->whereNumber('period')->where('format', 'pdf|xlsx');
        Route::get('/{period}/reports/summary-xlsx',               [TeacherEvaluationReportController::class, 'summaryXlsx'])->name('reports.summary-xlsx')->whereNumber('period');
        Route::get('/{period}/reports/completion/{format}',        [TeacherEvaluationReportController::class, 'completion'])->name('reports.completion')->whereNumber('period')->where('format', 'pdf|xlsx');
```

- [ ] **Step 7: Export buttons and run tests**

In `Show.vue`, add (visible when `period.status !== 'draft'`) an "Export" row beneath the header with plain anchors: completion PDF/Excel for any non-draft period, and — only when `period.status === 'finalized'` — consolidated PDF/Excel and summary Excel:

```vue
      <div v-if="period.status !== 'draft'" class="flex flex-wrap gap-2 text-sm">
        <a :href="route('cid.teacher-evaluations.reports.completion', [period.id, 'pdf'])" target="_blank" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Completion PDF</a>
        <a :href="route('cid.teacher-evaluations.reports.completion', [period.id, 'xlsx'])" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Completion Excel</a>
        <template v-if="period.status === 'finalized'">
          <a :href="route('cid.teacher-evaluations.reports.consolidated', [period.id, 'pdf'])" target="_blank" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Consolidated PDF</a>
          <a :href="route('cid.teacher-evaluations.reports.consolidated', [period.id, 'xlsx'])" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Consolidated Excel</a>
          <a :href="route('cid.teacher-evaluations.reports.summary-xlsx', period.id)" class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-slate-700 hover:bg-slate-50">Summary Excel</a>
        </template>
      </div>
```

Also add, in `ResultDrawer.vue`'s header, a link `<a :href="route('cid.teacher-evaluations.reports.result', [periodId, resultId])" target="_blank" class="text-sm text-slate-500 underline">Result sheet PDF</a>`.

Run `--filter=ReportServiceTest`. Expected: PASS (7). Open the generated consolidated and result PDFs once (save bytes from tinker or hit the endpoint in the browser) and check the letterhead renders and no table overflows the page.

- [ ] **Step 8: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/ReportService.php app/Http/Controllers/CID/TeacherEvaluationReportController.php \
  resources/views/teacher-evaluation routes/cid.php tests/Support/CreatesTeacherEvaluationFixtures.php \
  resources/js/Pages/CID/TeacherEvaluation/Show.vue resources/js/Pages/CID/TeacherEvaluation/Partials/ResultDrawer.vue \
  tests/Feature/TeacherEvaluation/ReportServiceTest.php
git commit -m "feat(teacher-eval): result, summary, consolidated and completion reports

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 11: Release (in-app + email with PDF), release controls

**Files:**
- Create: `app/Services/TeacherEvaluation/ReleaseService.php`, `app/Jobs/SendTeacherEvaluationRelease.php`, `app/Mail/TeacherEvaluationReleasedMail.php`, `resources/views/emails/teacher_evaluation_released.blade.php`
- Create: `app/Http/Controllers/CID/TeacherEvaluationReleaseController.php`
- Modify: `app/Http/Controllers/CID/TeacherEvaluationResultController.php` (add `needs_remarks` to `index`), `routes/cid.php`, `resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue`
- Test: `tests/Feature/TeacherEvaluation/ReleaseTest.php`

**Interfaces:**
- Consumes: `ModerationService::visibleComments`, `ReportService::teacherPacketPdf` (Task 10), `NotificationService::notifyUser(User,string $requestType,string $referenceNo,string $newStatus,string $url,?string $remarks)`, `AuditLogger::log`
- Produces:
  - `ReleaseService::release(Period $period, array $resultIds, User $by): array{released:int, blocked:array<int,string>}` (`blocked` maps result id → reason)
  - `ReleaseService::needsRemarks(Result): bool` (true when the result has visible comments and its remarks are not approved)
  - `SendTeacherEvaluationRelease(int $periodId, int $teacherId)` queued job
  - `TeacherEvaluationReleasedMail(Period $period, User $teacher, string $pdf, int $version)`
  - route `cid.teacher-evaluations.release` (POST `{result_ids: int[]}` or `{all: true}`)
  - The teacher-facing URL used in the notification and email is `/my-evaluations/{periodId}` (named route `my-evaluations.show` is created in Task 12).

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/ReleaseTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Mail\TeacherEvaluationReleasedMail;
use App\Models\AuditLog;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class ReleaseTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny', null], ['Clear', null]]);
        $this->respondAll($a, 3); // no comments at all
        $this->finalizePeriod($this->period);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function by()
    {
        return $this->employee();
    }

    public function test_release_marks_results_bumps_the_version_and_queues_one_job_per_teacher(): void
    {
        Bus::fake();
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $ganzon->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $by = $this->by();

        $out = app(ReleaseService::class)->release($this->period, Result::pluck('id')->all(), $by);

        $this->assertSame(2, $out['released']);
        $this->assertSame([], $out['blocked']);
        $this->assertSame(1, $ganzon->fresh()->release_version);
        $this->assertSame($by->id, (int) $ganzon->fresh()->released_by);
        Bus::assertDispatchedTimes(SendTeacherEvaluationRelease::class, 2);
    }

    public function test_results_with_visible_comments_need_approved_remarks(): void
    {
        Bus::fake();
        $svc = app(ReleaseService::class);
        $ganzon = $this->resultOf('Mary Ann Ganzon');

        $out = $svc->release($this->period, [$ganzon->id], $this->by());
        $this->assertSame(0, $out['released']);
        $this->assertArrayHasKey($ganzon->id, $out['blocked']);
        $this->assertNull($ganzon->fresh()->released_at);

        $ganzon->update(['remarks_positive' => 'Clear.', 'remarks_status' => 'approved']);
        $this->assertSame(1, $svc->release($this->period, [$ganzon->id], $this->by())['released']);
    }

    public function test_a_result_with_no_visible_comments_needs_no_remarks(): void
    {
        Bus::fake();

        $out = app(ReleaseService::class)->release($this->period, [$this->resultOf('Darrell Abando')->id], $this->by());

        $this->assertSame(1, $out['released']);
    }

    public function test_release_requires_a_finalized_period(): void
    {
        $this->period->update(['status' => 'closed']);

        $this->expectException(\DomainException::class);
        app(ReleaseService::class)->release($this->period, [$this->resultOf('Darrell Abando')->id], $this->by());
    }

    public function test_results_of_another_period_cannot_be_released_through_this_one(): void
    {
        Bus::fake();
        $other = Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id, 'form_id' => $this->form()->id,
            'name' => 'Other', 'status' => 'finalized',
        ]);

        $out = app(ReleaseService::class)->release($other, [$this->resultOf('Darrell Abando')->id], $this->by());

        $this->assertSame(0, $out['released']);
    }

    public function test_re_release_bumps_the_version_again(): void
    {
        Bus::fake();
        $abando = $this->resultOf('Darrell Abando');
        $svc = app(ReleaseService::class);

        $svc->release($this->period, [$abando->id], $this->by());
        $svc->release($this->period, [$abando->id], $this->by());

        $this->assertSame(2, $abando->fresh()->release_version);
        Bus::assertDispatchedTimes(SendTeacherEvaluationRelease::class, 2);
    }

    public function test_the_job_stores_the_pdf_notifies_in_app_and_emails_the_teacher(): void
    {
        Mail::fake();
        Storage::fake('s3');
        $abando = $this->resultOf('Darrell Abando');
        $abando->update(['released_at' => now(), 'release_version' => 1]);

        (new SendTeacherEvaluationRelease($this->period->id, $this->abando->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        Storage::disk('s3')->assertExists("teacher-evaluations/{$this->period->id}/{$this->abando->id}/results-v1.pdf");
        Mail::assertSent(TeacherEvaluationReleasedMail::class, fn ($m) => $m->hasTo($this->abando->email));
        $this->assertSame(1, $this->abando->notifications()->count());
        $this->assertStringContainsString("/my-evaluations/{$this->period->id}", json_encode($this->abando->notifications()->first()->data));
    }

    public function test_a_mail_failure_does_not_stop_the_in_app_notification(): void
    {
        Storage::fake('s3');
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->resultOf('Darrell Abando')->update(['released_at' => now(), 'release_version' => 1]);

        (new SendTeacherEvaluationRelease($this->period->id, $this->abando->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        $this->assertSame(1, $this->abando->notifications()->count());
    }

    public function test_the_job_does_nothing_for_a_teacher_with_nothing_released(): void
    {
        Mail::fake();
        Storage::fake('s3');

        (new SendTeacherEvaluationRelease($this->period->id, $this->ganzon->id))->handle(app(\App\Services\TeacherEvaluation\ReportService::class));

        Mail::assertNothingSent();
        $this->assertSame(0, $this->ganzon->notifications()->count());
    }

    public function test_release_endpoint_requires_permission_audits_and_reports_blocked_results(): void
    {
        Bus::fake();
        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $url = route('cid.teacher-evaluations.release', $this->period);

        $this->actingAs($this->viewerWith([]))->postJson($url, ['all' => true])->assertForbidden();

        $this->actingAs($cid)->postJson($url, ['all' => true])
            ->assertOk()->assertJsonPath('released', 1)->assertJsonPath("blocked.{$ganzon->id}", fn ($v) => is_string($v));
        $this->assertTrue(AuditLog::where('action', 'teacher_eval.release')->exists());
    }

    public function test_release_endpoint_validates_the_selection(): void
    {
        $this->actingAs($this->viewerWith(['cid.teacher-eval.manage']))
            ->postJson(route('cid.teacher-evaluations.release', $this->period), [])
            ->assertStatus(422);
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=ReleaseTest`. Expected: FAIL.

- [ ] **Step 3: ReleaseService**

`app/Services/TeacherEvaluation/ReleaseService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Jobs\SendTeacherEvaluationRelease;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;

class ReleaseService
{
    public function __construct(private ModerationService $moderation) {}

    /** @return array{released:int, blocked:array<int,string>} */
    public function release(Period $period, array $resultIds, User $by): array
    {
        if ($period->status !== 'finalized') {
            throw new \DomainException('Finalize the results before releasing them.');
        }

        $released = [];
        $blocked = [];
        foreach (Result::where('period_id', $period->id)->whereIn('id', $resultIds)->get() as $result) {
            if ($this->needsRemarks($result)) {
                $blocked[$result->id] = 'Approve the consolidated remarks before releasing this result.';
                continue;
            }
            $result->update([
                'released_at' => now(), 'released_by' => $by->id, 'release_version' => (int) $result->release_version + 1,
            ]);
            $released[] = $result;
        }

        foreach (collect($released)->pluck('teacher_id')->unique() as $teacherId) {
            dispatch(new SendTeacherEvaluationRelease($period->id, (int) $teacherId));
        }

        if ($released) {
            AuditLogger::log([
                'action' => 'teacher_eval.release', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
                'new_values' => ['result_ids' => collect($released)->pluck('id')->all()],
            ]);
        }

        return ['released' => count($released), 'blocked' => $blocked];
    }

    public function needsRemarks(Result $result): bool
    {
        if ($result->remarks_status === 'approved') {
            return false;
        }
        $comments = $this->moderation->visibleComments($result);

        return (bool) ($comments['strengths'] || $comments['suggestions']);
    }
}
```

- [ ] **Step 4: Job, mailable, email view**

`app/Jobs/SendTeacherEvaluationRelease.php`:

```php
<?php

namespace App\Jobs;

use App\Mail\TeacherEvaluationReleasedMail;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/** One job per teacher so a failure for one teacher never blocks the others. */
class SendTeacherEvaluationRelease implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $periodId, public int $teacherId) {}

    public function handle(ReportService $reports): void
    {
        $period = Period::findOrFail($this->periodId);
        $teacher = User::findOrFail($this->teacherId);
        $version = (int) Result::where('period_id', $period->id)->where('teacher_id', $teacher->id)
            ->whereNotNull('released_at')->max('release_version');
        if ($version === 0) {
            return; // nothing released for this teacher
        }

        $pdf = $reports->teacherPacketPdf($period, $teacher, true);
        Storage::disk('s3')->put("teacher-evaluations/{$period->id}/{$teacher->id}/results-v{$version}.pdf", $pdf);

        NotificationService::notifyUser(
            $teacher, 'Teacher Evaluation', $period->name, 'Results released',
            url("/my-evaluations/{$period->id}"),
        );

        if ($teacher->email) {
            try {
                Mail::to($teacher->email)->send(new TeacherEvaluationReleasedMail($period, $teacher, $pdf, $version));
            } catch (\Throwable $e) {
                logger()->error('Teacher evaluation email failed', ['teacher_id' => $teacher->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
```

`app/Mail/TeacherEvaluationReleasedMail.php`:

```php
<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Str;

class TeacherEvaluationReleasedMail extends Mailable
{
    public function __construct(
        public Period $period,
        public User $teacher,
        public string $pdf,
        public int $version,
    ) {}

    public function build(): static
    {
        return $this
            ->subject("[CID] Student Evaluation of Teaching Performance — {$this->period->name}")
            ->view('emails.teacher_evaluation_released')
            ->with([
                'teacher' => $this->teacher,
                'period' => $this->period,
                'version' => $this->version,
                'url' => url("/my-evaluations/{$this->period->id}"),
            ])
            ->attachData($this->pdf, 'Teaching-Performance-Evaluation-'.Str::slug($this->teacher->name).'.pdf', ['mime' => 'application/pdf']);
    }
}
```

`resources/views/emails/teacher_evaluation_released.blade.php`:

```blade
@extends('emails.layouts.base')

@section('header-title')Teaching Performance Evaluation@endsection
@section('header-subtitle','Philippine Science High School – Caraga Region Campus')

@section('content')
<p class="greeting">Dear <strong>{{ $teacher->name }}</strong>,</p>
<p class="lead">The results of the student evaluation of your teaching performance for <strong>{{ $period->name }}</strong> have been released by the Curriculum and Instruction Division. A copy is attached to this email as a PDF.</p>

<table class="details" role="presentation">
    <tr><td class="lbl">Evaluation period</td><td class="val">{{ $period->name }}</td></tr>
    <tr><td class="lbl">Version</td><td class="val">{{ $version }}</td></tr>
</table>

<div class="callout callout-blue">
    <div class="callout-title">Confidential</div>
    This document is for you, your Academic Unit Head and the CID only. Student responses are anonymous.
    You can also view your results in Atlas under <strong>My Evaluations</strong>:
    <a href="{{ $url }}">{{ $url }}</a>
</div>
@endsection
```


- [ ] **Step 5: Release controller, results-index flag, route**

`app/Http/Controllers/CID/TeacherEvaluationReleaseController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationReleaseController extends Controller
{
    public function __construct(private ReleaseService $release) {}

    public function store(Request $request, Period $period): JsonResponse
    {
        $data = $request->validate([
            'all' => 'sometimes|boolean',
            'result_ids' => 'required_without:all|array|min:1',
            'result_ids.*' => 'integer',
        ]);

        $ids = $request->boolean('all')
            ? Result::where('period_id', $period->id)->pluck('id')->all()
            : $data['result_ids'];

        try {
            return response()->json($this->release->release($period, $ids, $request->user()));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
```

In `TeacherEvaluationResultController::index` inject `ReleaseService $release` in the constructor and add to each row: `'needs_remarks' => $this->release->needsRemarks($r),`.

In `routes/cid.php` add the import and, inside the group:

```php
        Route::post('/{period}/release', [TeacherEvaluationReleaseController::class, 'store'])->name('release')->whereNumber('period');
```

- [ ] **Step 6: Run tests** — `--filter=ReleaseTest`, then `--filter=ResultServiceTest`. Expected: PASS (10, 9).

- [ ] **Step 7: Release controls in the Results tab**

In `ResultsTab.vue` add: a leading checkbox column (disabled when `r.needs_remarks`), a header checkbox that toggles all selectable rows in `filtered`, a `selectedIds` ref, and a toolbar above the table:

```vue
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-3"><!-- existing search + unit filter --></div>
        <div class="flex items-center gap-2">
          <button :disabled="!selectedIds.length || releasing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="confirmRelease = true">
            Release selected ({{ selectedIds.length }})
          </button>
        </div>
      </div>
      <p v-if="notice" class="rounded-lg px-4 py-3 text-sm" :class="notice.kind === 'ok' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'">{{ notice.text }}</p>

      <div v-if="confirmRelease" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="confirmRelease = false">
        <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
          <h2 class="text-lg font-semibold text-slate-900">Release {{ selectedIds.length }} result(s)?</h2>
          <p class="text-sm text-slate-600">Each teacher is notified in Atlas and receives an email with their PDF. Their Academic Unit Head can then see the results. You can release again after changing comments or remarks; teachers get a new version.</p>
          <div class="flex justify-end gap-2">
            <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="confirmRelease = false">Cancel</button>
            <button :disabled="releasing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="release">Release</button>
          </div>
        </div>
      </div>
```

and in `<script setup>`:

```js
const selectedIds = ref([])
const confirmRelease = ref(false)
const releasing = ref(false)
const notice = ref(null)

const selectable = computed(() => filtered.value.filter((r) => !r.needs_remarks))
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every((r) => selectedIds.value.includes(r.id)))
function toggleAll() {
  selectedIds.value = allSelected.value ? [] : selectable.value.map((r) => r.id)
}

async function release() {
  releasing.value = true
  try {
    const { data } = await axios.post(route('cid.teacher-evaluations.release', props.period.id), { result_ids: selectedIds.value })
    const blocked = Object.keys(data.blocked).length
    notice.value = { kind: blocked ? 'warn' : 'ok', text: `Released ${data.released} result(s).${blocked ? ` ${blocked} need approved remarks first.` : ''}` }
    selectedIds.value = []
    confirmRelease.value = false
    await load()
  } catch (e) {
    notice.value = { kind: 'warn', text: e.response?.data?.message ?? 'Release failed.' }
    confirmRelease.value = false
  } finally {
    releasing.value = false
  }
}
```

Rows with `needs_remarks` show a small "Approve remarks" chip in the Remarks column so the CID knows why the checkbox is disabled; the drawer (row click) is where remarks are approved.

- [ ] **Step 8: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/ReleaseService.php app/Jobs/SendTeacherEvaluationRelease.php app/Mail/TeacherEvaluationReleasedMail.php \
  resources/views/emails/teacher_evaluation_released.blade.php app/Http/Controllers/CID/TeacherEvaluationReleaseController.php \
  app/Http/Controllers/CID/TeacherEvaluationResultController.php routes/cid.php \
  resources/js/Pages/CID/TeacherEvaluation/Partials/ResultsTab.vue tests/Feature/TeacherEvaluation/ReleaseTest.php
git commit -m "feat(teacher-eval): release results in-app and by email with PDF

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 12: Teacher "My Evaluations" and AUH "Unit Results"

**Files:**
- Create: `app/Http/Controllers/CID/MyTeacherEvaluationController.php`, `app/Http/Controllers/CID/UnitTeacherEvaluationController.php`
- Modify: `app/Services/TeacherEvaluation/ReportService.php` (add `result_id` to consolidated rows), `routes/cid.php`, `resources/js/Layouts/navigation.js`
- Create: `resources/js/Pages/CID/TeacherEvaluation/MyEvaluations.vue`, `resources/js/Pages/CID/TeacherEvaluation/MyEvaluation.vue`, `resources/js/Pages/CID/TeacherEvaluation/UnitResults.vue`
- Test: `tests/Feature/TeacherEvaluation/TeacherViewsTest.php`

**Interfaces:**
- Consumes: `ReportService::resultSheetData/teacherSummaryData/teacherPacketPdf/consolidatedData/consolidatedPdf/resultSheetPdf` (Task 10), `UnitResolver::isInUnitOf` (Task 8), `ScoringService`
- Produces: routes `my-evaluations.{index,show,pdf}` (permission `cid.teacher-eval.view-own`) and `unit-evaluations.{index,show,result,consolidated}` (permission `cid.teacher-eval.view-unit`). Teacher and AUH only ever see **released** results; teacher views use the small-class comment rule.
  - `my-evaluations.show` Inertia props: `period{id,name,range}`, `summary` (teacherSummaryData), `sheets[]` (resultSheetData, forTeacher=true)
  - `unit-evaluations.show` Inertia props: `periods[]`, `selected{id,name}`, `data` (consolidatedData), `unit_mean`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/TeacherViewsTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicUnit;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class TeacherViewsTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private Period $period;
    private $ganzon;
    private $abando;
    private $auh;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->ganzon, $g] = $this->classFor('Mary Ann Ganzon', 'STEM Research 1', 5);
        [$this->abando, $a] = $this->classFor('Darrell Abando', 'Biology 1', 2);
        $this->period = $this->openedPeriod();
        $this->respondAll($g, 5, [['Funny', 'More icebreakers'], ['Clear', null]]);
        $this->respondAll($a, 3, [['Nice', null], ['Okay', null]]);
        $this->finalizePeriod($this->period);

        $this->auh = $this->employee(['name' => 'Unit Head']);
        $unit = AcademicUnit::create([
            'school_year_id' => $this->sy()->id, 'code' => 'RES', 'name' => 'Research Unit',
            'unit_type' => 'junior_high', 'head_user_id' => $this->auh->id, 'is_active' => true,
        ]);
        DB::table('users')->where('id', $this->ganzon->id)->update(['academic_unit_id' => $unit->id]);
    }

    private function resultOf(string $teacherName): Result
    {
        return Result::whereHas('teacher', fn ($q) => $q->where('name', $teacherName))->firstOrFail();
    }

    private function release(string $teacherName, bool $approvedRemarks = true): void
    {
        $this->result($teacherName)->update([
            'released_at' => now(), 'release_version' => 1,
            'remarks_positive' => 'Clear lessons.', 'remarks_status' => $approvedRemarks ? 'approved' : 'draft',
        ]);
    }

    private function asTeacher($user)
    {
        return $this->actingAs($this->grantTo($user, ['cid.teacher-eval.view-own']));
    }

    private function grantTo($user, array $permissions)
    {
        $role = \App\Models\Role::create(['name' => 'T '.uniqid()]);
        foreach ($permissions as $p) {
            $role->permissions()->attach(\App\Models\Permission::firstOrCreate(['name' => $p], ['module' => 'CID', 'description' => $p]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    public function test_my_evaluations_lists_only_periods_with_released_results_for_that_teacher(): void
    {
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('periods', 0));

        $this->release('Mary Ann Ganzon');
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->has('periods', 1)->where('periods.0.name', '2nd Semester Evaluation')->where('periods.0.overall', 5));

        $this->asTeacher($this->abando)->get(route('my-evaluations.index'))
            ->assertInertia(fn ($p) => $p->has('periods', 0));
    }

    public function test_my_evaluation_is_404_until_something_is_released(): void
    {
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))->assertNotFound();
        $this->asTeacher($this->ganzon)->get(route('my-evaluations.pdf', $this->period))->assertNotFound();
    }

    public function test_my_evaluation_shows_comments_and_approved_remarks_for_a_class_above_the_minimum(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('sheets.0.subject', 'STEM Research 1')
                ->where('sheets.0.comments_withheld', false)
                ->where('sheets.0.remarks.positive', 'Clear lessons.')
                ->has('sheets.0.comments.strengths', 2));
    }

    public function test_small_class_comments_and_unapproved_remarks_are_withheld_from_the_teacher(): void
    {
        $this->release('Darrell Abando', approvedRemarks: false);

        $this->asTeacher($this->abando)->get(route('my-evaluations.show', $this->period))
            ->assertInertia(fn ($p) => $p->where('sheets.0.comments_withheld', true)
                ->has('sheets.0.comments.strengths', 0)->where('sheets.0.remarks', null));
    }

    public function test_a_teacher_never_sees_another_teachers_results(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->abando)->get(route('my-evaluations.show', $this->period))->assertNotFound();
    }

    public function test_teacher_pdf_downloads_the_released_packet(): void
    {
        $this->release('Mary Ann Ganzon');

        $this->asTeacher($this->ganzon)->get(route('my-evaluations.pdf', $this->period))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_my_evaluations_requires_the_view_own_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('my-evaluations.index'))->assertForbidden();
    }

    public function test_auh_sees_only_released_results_of_teachers_in_their_unit(): void
    {
        $this->release('Mary Ann Ganzon');
        $this->release('Darrell Abando'); // not in the AUH's unit
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);

        $this->actingAs($auh)->get(route('unit-evaluations.show', $this->period))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('selected.name', '2nd Semester Evaluation')
                ->has('data.units', 1)->where('data.units.0.name', 'Research Unit')
                ->has('data.units.0.rows', 1)->where('data.units.0.rows.0.teacher', 'Mary Ann Ganzon')
                ->where('unit_mean', 5));
    }

    public function test_auh_cannot_open_results_outside_their_unit_or_unreleased_ones(): void
    {
        $auh = $this->grantTo($this->auh, ['cid.teacher-eval.view-unit']);
        $ganzon = $this->resultOf('Mary Ann Ganzon');
        $abando = $this->resultOf('Darrell Abando');

        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $ganzon]))->assertNotFound(); // unreleased
        $this->release('Mary Ann Ganzon');
        $this->release('Darrell Abando');
        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $ganzon]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($auh)->get(route('unit-evaluations.result', [$this->period, $abando]))->assertForbidden(); // other unit
    }

    public function test_unit_evaluations_requires_the_view_unit_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('unit-evaluations.index'))->assertForbidden();
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=TeacherViewsTest`. Expected: FAIL.

- [ ] **Step 3: ReportService tweak**

In `ReportService::consolidatedData`, add `'result_id' => $r->id,` as the first key of each row array (next to `'teacher'`).

- [ ] **Step 4: Teacher controller**

`app/Http/Controllers/CID/MyTeacherEvaluationController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;

class MyTeacherEvaluationController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $periods = Period::whereHas('results', fn ($q) => $q->where('teacher_id', $user->id)->whereNotNull('released_at'))
            ->orderByDesc('id')->get()
            ->map(function (Period $p) use ($user) {
                $summary = $this->reports->teacherSummaryData($p, $user, true);

                return [
                    'id' => $p->id, 'name' => $p->name, 'range' => $this->reports->dateRange($p),
                    'overall' => $summary['overall'], 'subjects' => count($summary['rows']),
                ];
            })->values();

        return Inertia::render('CID/TeacherEvaluation/MyEvaluations', ['periods' => $periods]);
    }

    public function show(Request $request, Period $period)
    {
        $user = $request->user();
        $results = $this->released($period, $user->id);

        return Inertia::render('CID/TeacherEvaluation/MyEvaluation', [
            'period' => ['id' => $period->id, 'name' => $period->name, 'range' => $this->reports->dateRange($period)],
            'summary' => $this->reports->teacherSummaryData($period, $user, true),
            'sheets' => $results->map(fn ($r) => $this->reports->resultSheetData($r, true))->values(),
        ]);
    }

    public function pdf(Request $request, Period $period): Response
    {
        $user = $request->user();
        $this->released($period, $user->id);
        AuditLogger::log(['action' => 'teacher_eval.report.own_packet', 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response($this->reports->teacherPacketPdf($period, $user, true), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="teaching-performance-evaluation.pdf"',
        ]);
    }

    private function released(Period $period, int $teacherId)
    {
        $results = Result::where('period_id', $period->id)->where('teacher_id', $teacherId)
            ->whereNotNull('released_at')->with('subject:id,name')->get()->sortBy(fn ($r) => $r->subject?->name);
        abort_if($results->isEmpty(), 404);

        return $results;
    }
}
```

- [ ] **Step 5: AUH controller**

`app/Http/Controllers/CID/UnitTeacherEvaluationController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ReportService;
use App\Services\TeacherEvaluation\ScoringService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;

class UnitTeacherEvaluationController extends Controller
{
    public function __construct(
        private ReportService $reports,
        private UnitResolver $units,
        private ScoringService $scoring,
    ) {}

    public function index()
    {
        return Inertia::render('CID/TeacherEvaluation/UnitResults', [
            'periods' => $this->periods(), 'selected' => null, 'data' => null, 'unit_mean' => null,
        ]);
    }

    public function show(Request $request, Period $period)
    {
        $data = $this->reports->consolidatedData($period, $request->user(), true);
        $rows = collect($data['units'])->flatMap(fn ($u) => $u['rows']);

        return Inertia::render('CID/TeacherEvaluation/UnitResults', [
            'periods' => $this->periods(),
            'selected' => ['id' => $period->id, 'name' => $period->name],
            'data' => $data,
            'unit_mean' => $this->scoring->round($this->scoring->weightedOverall(
                $rows->filter(fn ($r) => $r['gwa'] !== null)->map(fn ($r) => ['mean' => $r['gwa'], 'weight' => $r['respondents']])->all()
            )),
        ]);
    }

    public function result(Request $request, Period $period, Result $result): Response
    {
        abort_unless($result->period_id === $period->id && $result->isReleased(), 404);
        $result->loadMissing('teacher');
        abort_unless($result->teacher && $this->units->isInUnitOf($request->user(), $result->teacher), 403);
        $this->audit('unit_result', $period);

        return $this->pdf($this->reports->resultSheetPdf($result, true), 'evaluation-result-'.$result->id);
    }

    public function consolidated(Request $request, Period $period): Response
    {
        $this->audit('unit_consolidated', $period);

        return $this->pdf($this->reports->consolidatedPdf($period, $request->user(), true), 'unit-evaluation-summary');
    }

    private function periods()
    {
        return Period::whereHas('results', fn ($q) => $q->whereNotNull('released_at'))->orderByDesc('id')->get(['id', 'name']);
    }

    private function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""]);
    }

    private function audit(string $kind, Period $period): void
    {
        AuditLogger::log(['action' => "teacher_eval.report.{$kind}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);
    }
}
```

- [ ] **Step 6: Routes and nav**

In `routes/cid.php` add imports for both controllers and:

```php
// Teachers: own released results. AUHs: released results of their unit.
Route::middleware(['auth', 'permission:cid.teacher-eval.view-own'])
    ->prefix('my-evaluations')->name('my-evaluations.')
    ->group(function () {
        Route::get('/',                [MyTeacherEvaluationController::class, 'index'])->name('index');
        Route::get('/{period}',        [MyTeacherEvaluationController::class, 'show'])->name('show')->whereNumber('period');
        Route::get('/{period}/pdf',    [MyTeacherEvaluationController::class, 'pdf'])->name('pdf')->whereNumber('period');
    });

Route::middleware(['auth', 'permission:cid.teacher-eval.view-unit'])
    ->prefix('unit-evaluations')->name('unit-evaluations.')
    ->group(function () {
        Route::get('/',                                [UnitTeacherEvaluationController::class, 'index'])->name('index');
        Route::get('/{period}',                        [UnitTeacherEvaluationController::class, 'show'])->name('show')->whereNumber('period');
        Route::get('/{period}/results/{result}/pdf',   [UnitTeacherEvaluationController::class, 'result'])->name('result')->whereNumber(['period', 'result']);
        Route::get('/{period}/consolidated/pdf',       [UnitTeacherEvaluationController::class, 'consolidated'])->name('consolidated')->whereNumber('period');
    });
```

In `resources/js/Layouts/navigation.js`, after the "Teacher Evaluations" item add (importing `StarIcon` from `@heroicons/vue/24/outline` if missing):

```js
  {
    label: "My Evaluations",
    routeName: "my-evaluations.index",
    href: route("my-evaluations.index"),
    icon: StarIcon,
    permissions: ["cid.teacher-eval.view-own"],
  },

  {
    label: "Unit Evaluation Results",
    routeName: "unit-evaluations.index",
    href: route("unit-evaluations.index"),
    icon: ClipboardDocumentCheckIcon,
    permissions: ["cid.teacher-eval.view-unit"],
  },
```

- [ ] **Step 7: Run tests** — `--filter=TeacherViewsTest`, then `--filter=ReportServiceTest`. Expected: PASS (10, 7).

- [ ] **Step 8: Pages**

`resources/js/Pages/CID/TeacherEvaluation/MyEvaluations.vue`:

```vue
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ periods: Array })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
</script>

<template>
  <Head title="My Evaluations" />
  <AdminLayout title="My Evaluations">
    <div class="mx-auto max-w-3xl space-y-6 p-4 sm:p-6">
      <div>
        <h1 class="text-xl font-semibold text-slate-900">My Teaching Performance Evaluations</h1>
        <p class="mt-1 text-sm text-slate-500">Results released by the CID from student evaluations. Student responses are anonymous.</p>
      </div>
      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white">
        <Link v-for="p in periods" :key="p.id" :href="route('my-evaluations.show', p.id)" class="flex items-center gap-4 p-4 hover:bg-slate-50">
          <div class="min-w-0 flex-1">
            <p class="truncate font-medium text-slate-900">{{ p.name }}</p>
            <p class="text-xs text-slate-500">{{ p.range }} · {{ p.subjects }} subject{{ p.subjects === 1 ? '' : 's' }}</p>
          </div>
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">Overall mean</div><div class="text-xl font-semibold text-slate-900">{{ fmt(p.overall) }}</div></div>
        </Link>
        <p v-if="!periods.length" class="p-8 text-center text-sm text-slate-500">No evaluation results have been released to you yet.</p>
      </div>
    </div>
  </AdminLayout>
</template>
```

`resources/js/Pages/CID/TeacherEvaluation/MyEvaluation.vue`:

```vue
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon, ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

defineProps({ period: Object, summary: Object, sheets: Array })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
</script>

<template>
  <Head :title="period.name" />
  <AdminLayout title="My Evaluations">
    <div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6">
      <Link :href="route('my-evaluations.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All evaluations</Link>

      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">{{ period.name }}</h1>
          <p class="text-sm text-slate-500">{{ period.range }}</p>
        </div>
        <div class="flex items-center gap-4">
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">Overall mean</div><div class="text-3xl font-semibold text-slate-900">{{ fmt(summary.overall) }}</div></div>
          <a :href="route('my-evaluations.pdf', period.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700"><ArrowDownTrayIcon class="h-4 w-4" /> PDF</a>
        </div>
      </div>

      <article v-for="s in sheets" :key="s.result_id" class="space-y-5 rounded-xl border border-slate-200 bg-white p-5">
        <header class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ s.subject }}</h2>
            <p class="text-sm text-slate-500">Grade {{ s.grade_level }} · {{ s.respondents }} respondent{{ s.respondents === 1 ? '' : 's' }}</p>
          </div>
          <div class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">GWA</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(s.gwa) }}</div></div>
        </header>

        <div v-for="sec in s.sections" :key="sec.id" class="rounded-lg border border-slate-200">
          <div class="flex items-center justify-between bg-slate-50 px-4 py-2 text-sm"><span class="font-medium text-slate-800">{{ sec.number }}. {{ sec.title }}</span><span class="font-semibold">{{ fmt(sec.mean) }}</span></div>
          <ul class="divide-y divide-slate-100">
            <li v-for="i in sec.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
              <span class="flex-1 text-slate-600">{{ i.number }}. {{ i.text }}</span>
              <div class="h-1.5 w-20 shrink-0 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: ((i.mean ?? 0) / 5) * 100 + '%' }" /></div>
              <span class="w-10 shrink-0 text-right text-slate-800">{{ fmt(i.mean) }}</span>
            </li>
          </ul>
        </div>

        <div v-if="s.remarks" class="space-y-2 rounded-lg bg-slate-50 p-4 text-sm text-slate-700">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Summary of remarks</h3>
          <p v-if="s.remarks.positive"><span class="font-medium">Strengths:</span> {{ s.remarks.positive }}</p>
          <p v-if="s.remarks.suggestions"><span class="font-medium">Suggestions:</span> {{ s.remarks.suggestions }}</p>
        </div>

        <div v-if="s.comments_withheld" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Individual comments are not shown because too few students evaluated this subject to keep responses anonymous.</div>
        <div v-else class="grid gap-4 sm:grid-cols-2">
          <div><h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Strong points</h3>
            <ul class="space-y-1.5 text-sm text-slate-700"><li v-for="(c, i) in s.comments.strengths" :key="i" class="rounded-lg border border-slate-200 px-3 py-2">{{ c }}</li><li v-if="!s.comments.strengths.length" class="text-slate-400">None.</li></ul></div>
          <div><h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Suggestions</h3>
            <ul class="space-y-1.5 text-sm text-slate-700"><li v-for="(c, i) in s.comments.suggestions" :key="i" class="rounded-lg border border-slate-200 px-3 py-2">{{ c }}</li><li v-if="!s.comments.suggestions.length" class="text-slate-400">None.</li></ul></div>
        </div>
      </article>
    </div>
  </AdminLayout>
</template>
```

`resources/js/Pages/CID/TeacherEvaluation/UnitResults.vue`:

```vue
<script setup>
import { router } from '@inertiajs/vue3'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periods: Array, selected: Object, data: Object, unit_mean: Number })
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))
const choose = (e) => e.target.value && router.get(route('unit-evaluations.show', e.target.value))
</script>

<template>
  <Head title="Unit Evaluation Results" />
  <AdminLayout title="Unit Evaluation Results">
    <div class="mx-auto max-w-6xl space-y-6 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">Unit Evaluation Results</h1>
          <p class="mt-1 text-sm text-slate-500">Released student evaluations of the teachers in your academic unit.</p>
        </div>
        <select class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" :value="selected?.id ?? ''" @change="choose">
          <option value="" disabled>Choose a period…</option>
          <option v-for="p in periods" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
      </div>

      <p v-if="!selected" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">Choose an evaluation period to see your unit's released results.</p>

      <template v-else>
        <div class="flex items-center justify-between rounded-xl border border-slate-200 bg-white p-4">
          <div><div class="text-xs font-semibold uppercase tracking-wide text-slate-500">Unit mean</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(unit_mean) }}</div></div>
          <a :href="route('unit-evaluations.consolidated', selected.id)" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50"><ArrowDownTrayIcon class="h-4 w-4" /> Unit summary PDF</a>
        </div>

        <div v-for="u in data.units" :key="u.name" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
          <div class="bg-slate-50 px-4 py-2.5 text-sm font-semibold text-slate-800">{{ u.name }}</div>
          <table class="w-full text-sm">
            <thead class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-2">Teacher</th><th class="px-4 py-2">Subject</th><th class="px-4 py-2">Grade</th><th class="px-4 py-2">Respondents</th><th class="px-4 py-2 text-right">GWA</th><th class="px-4 py-2" /></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="r in u.rows" :key="r.result_id">
                <td class="px-4 py-2.5 font-medium text-slate-800">{{ r.teacher }}</td><td class="px-4 py-2.5 text-slate-600">{{ r.subject }}</td>
                <td class="px-4 py-2.5 text-slate-600">{{ r.grade_level }}</td><td class="px-4 py-2.5 text-slate-600">{{ r.respondents }}</td>
                <td class="px-4 py-2.5 text-right font-semibold" :class="r.low ? 'text-rose-600' : 'text-slate-900'">{{ fmt(r.gwa) }}</td>
                <td class="px-4 py-2.5 text-right"><a :href="route('unit-evaluations.result', [selected.id, r.result_id])" target="_blank" class="text-xs font-medium text-indigo-600 hover:underline">Result sheet</a></td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="!data.units.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">No results for your unit have been released for this period.</p>
      </template>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 9: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Http/Controllers/CID/MyTeacherEvaluationController.php app/Http/Controllers/CID/UnitTeacherEvaluationController.php \
  app/Services/TeacherEvaluation/ReportService.php routes/cid.php resources/js/Layouts/navigation.js \
  resources/js/Pages/CID/TeacherEvaluation/MyEvaluations.vue resources/js/Pages/CID/TeacherEvaluation/MyEvaluation.vue \
  resources/js/Pages/CID/TeacherEvaluation/UnitResults.vue tests/Feature/TeacherEvaluation/TeacherViewsTest.php
git commit -m "feat(teacher-eval): teacher My Evaluations and AUH unit results

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 13: Forms (view, clone to draft, edit, publish)

**Files:**
- Create: `app/Services/TeacherEvaluation/FormService.php`, `app/Http/Controllers/CID/TeacherEvaluationFormController.php`
- Modify: `routes/cid.php`, `resources/js/Pages/CID/TeacherEvaluation/Index.vue` (link to Forms)
- Create: `resources/js/Pages/CID/TeacherEvaluation/Forms/Index.vue`, `resources/js/Pages/CID/TeacherEvaluation/Forms/Show.vue`
- Test: `tests/Feature/TeacherEvaluation/FormServiceTest.php`

**Interfaces:**
- Consumes: `Form`, `Section`, `Item` (Task 1)
- Produces:
  - `FormService::cloneAsDraft(Form $source, string $version): Form`
  - `::updateSection(Form $form, int $sectionId, string $title): void`, `::updateItem(Form $form, int $itemId, string $text): void`
  - `::addItem(Form $form, int $sectionId, string $text): Item`, `::removeItem(Form $form, int $itemId): void` (draft only; renumbers items 1..n across the form; section `weight` = its item count)
  - `::publish(Form $form): Form`
  - routes `cid.teacher-evaluation-forms.{index,show,clone,section,item.update,item.add,item.remove,publish}`

- [ ] **Step 1: Write the failing tests**

`tests/Feature/TeacherEvaluation/FormServiceTest.php`:

```php
<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Item;
use App\Services\TeacherEvaluation\FormService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FormServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function draft(): Form
    {
        return app(FormService::class)->cloneAsDraft($this->form(), 'Ver03 Rev0');
    }

    public function test_clone_copies_the_structure_as_an_unpublished_draft(): void
    {
        $draft = $this->draft();

        $this->assertSame('draft', $draft->status);
        $this->assertSame('PSHS-00-F-CID-17', $draft->code);
        $this->assertSame([3, 3, 5, 4, 4, 2], $draft->sections()->pluck('weight')->all());
        $this->assertSame(21, Item::whereIn('section_id', $draft->sections()->pluck('id'))->count());
        $this->assertNotEquals($this->form()->sections()->first()->id, $draft->sections()->first()->id);
    }

    public function test_clone_rejects_a_duplicate_version(): void
    {
        $this->expectException(\DomainException::class);
        app(FormService::class)->cloneAsDraft($this->form(), 'Ver02 Rev1');
    }

    public function test_published_forms_are_immutable(): void
    {
        $svc = app(FormService::class);
        $form = $this->form();
        $itemId = $form->sections()->first()->items()->first()->id;

        $this->expectException(\DomainException::class);
        $svc->updateItem($form, $itemId, 'Changed');
    }

    public function test_edit_texts_and_titles_on_a_draft(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $section = $draft->sections()->first();
        $item = $section->items()->first();

        $svc->updateItem($draft, $item->id, 'Presents learning goals clearly');
        $svc->updateSection($draft, $section->id, 'CLARITY');

        $this->assertSame('Presents learning goals clearly', $item->fresh()->text);
        $this->assertSame('CLARITY', $section->fresh()->title);
    }

    public function test_add_and_remove_items_recompute_weights_and_renumber(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $first = $draft->sections()->first();

        $svc->addItem($draft, $first->id, 'A brand new item');
        $this->assertSame(4, $first->fresh()->weight);
        $numbers = Item::whereIn('section_id', $draft->sections()->pluck('id'))->orderBy('sort_order')->pluck('number')->all();
        $this->assertSame(range(1, 22), $numbers);

        $svc->removeItem($draft, $first->items()->orderByDesc('sort_order')->first()->id);
        $this->assertSame(3, $first->fresh()->weight);
        $this->assertSame(range(1, 21), Item::whereIn('section_id', $draft->sections()->pluck('id'))->orderBy('sort_order')->pluck('number')->all());
    }

    public function test_a_section_cannot_lose_its_last_item(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $last = $draft->sections()->get()->last();
        $svc->removeItem($draft, $last->items()->first()->id);

        $this->expectException(\DomainException::class);
        $svc->removeItem($draft, $last->items()->first()->id);
    }

    public function test_an_item_from_another_form_cannot_be_edited_through_this_one(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $foreign = $this->form()->sections()->first()->items()->first();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $svc->updateItem($draft, $foreign->id, 'Nope');
    }

    public function test_publish_locks_the_form_and_makes_it_selectable_for_periods(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();

        $svc->publish($draft);

        $this->assertSame('published', $draft->fresh()->status);
        $this->assertNotNull($draft->fresh()->locked_at);
        $this->expectException(\DomainException::class);
        $svc->updateItem($draft->fresh(), $draft->sections()->first()->items()->first()->id, 'Too late');
    }

    public function test_endpoints_require_the_manage_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('cid.teacher-evaluation-forms.index'))->assertForbidden();

        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->get(route('cid.teacher-evaluation-forms.index'))->assertOk();
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluation-forms.clone', $this->form()), ['version' => 'Ver03 Rev0'])->assertOk();
        $this->assertTrue(Form::where('version', 'Ver03 Rev0')->exists());
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `--filter=FormServiceTest`. Expected: FAIL.

- [ ] **Step 3: FormService**

`app/Services/TeacherEvaluation/FormService.php`:

```php
<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Section;
use Illuminate\Support\Facades\DB;

class FormService
{
    public function cloneAsDraft(Form $source, string $version): Form
    {
        $version = trim($version);
        if ($version === '' || Form::where('code', $source->code)->where('version', $version)->exists()) {
            throw new \DomainException('Choose a version name that does not exist yet.');
        }

        return DB::transaction(function () use ($source, $version) {
            $copy = Form::create(['code' => $source->code, 'version' => $version, 'revision_date' => now()->toDateString(), 'status' => 'draft']);
            foreach ($source->sections()->with('items')->get() as $section) {
                $newSection = Section::create([
                    'form_id' => $copy->id, 'number' => $section->number, 'title' => $section->title,
                    'weight' => $section->weight, 'sort_order' => $section->sort_order,
                ]);
                foreach ($section->items as $item) {
                    Item::create(['section_id' => $newSection->id, 'number' => $item->number, 'text' => $item->text, 'sort_order' => $item->sort_order]);
                }
            }

            return $copy;
        });
    }

    public function updateSection(Form $form, int $sectionId, string $title): void
    {
        $this->assertDraft($form);
        Section::where('form_id', $form->id)->findOrFail($sectionId)->update(['title' => $this->required($title)]);
    }

    public function updateItem(Form $form, int $itemId, string $text): void
    {
        $this->assertDraft($form);
        $this->itemOf($form, $itemId)->update(['text' => $this->required($text)]);
    }

    public function addItem(Form $form, int $sectionId, string $text): Item
    {
        $this->assertDraft($form);
        $section = Section::where('form_id', $form->id)->findOrFail($sectionId);

        return DB::transaction(function () use ($form, $section, $text) {
            $last = $section->items()->max('sort_order') ?? 0;
            // Park the new item just after the section's last one, then renumber the whole form.
            Item::where('section_id', '!=', $section->id)
                ->whereIn('section_id', Section::where('form_id', $form->id)->pluck('id'))
                ->where('sort_order', '>', $last)->increment('sort_order');
            $item = Item::create(['section_id' => $section->id, 'number' => 0, 'text' => $this->required($text), 'sort_order' => $last + 1]);
            $this->renumber($form);

            return $item->fresh();
        });
    }

    public function removeItem(Form $form, int $itemId): void
    {
        $this->assertDraft($form);
        $item = $this->itemOf($form, $itemId);
        if (Item::where('section_id', $item->section_id)->count() <= 1) {
            throw new \DomainException('A section needs at least one item.');
        }
        DB::transaction(function () use ($form, $item) {
            $item->delete();
            $this->renumber($form);
        });
    }

    public function publish(Form $form): Form
    {
        $this->assertDraft($form);
        foreach ($form->sections()->withCount('items')->get() as $section) {
            if ($section->items_count < 1) {
                throw new \DomainException("Section {$section->number} has no items.");
            }
        }
        $form->update(['status' => 'published', 'locked_at' => now()]);

        return $form;
    }

    /** Items numbered 1..n in form order; each section's weight equals its item count. */
    private function renumber(Form $form): void
    {
        $n = 0;
        foreach ($form->sections()->get() as $section) {
            $items = $section->items()->orderBy('sort_order')->orderBy('id')->get();
            foreach ($items as $item) {
                $item->update(['number' => ++$n, 'sort_order' => $n]);
            }
            $section->update(['weight' => $items->count()]);
        }
    }

    private function itemOf(Form $form, int $itemId): Item
    {
        return Item::whereIn('section_id', Section::where('form_id', $form->id)->pluck('id'))->findOrFail($itemId);
    }

    private function assertDraft(Form $form): void
    {
        if ($form->status !== 'draft') {
            throw new \DomainException('Published forms cannot be edited. Clone it to a new draft first.');
        }
    }

    private function required(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new \DomainException('Text cannot be empty.');
        }

        return mb_substr($value, 0, 500);
    }
}
```

- [ ] **Step 4: Controller and routes**

`app/Http/Controllers/CID/TeacherEvaluationFormController.php`:

```php
<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\FormService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationFormController extends Controller
{
    public function __construct(private FormService $forms) {}

    public function index()
    {
        $used = Period::pluck('form_id')->unique()->all();

        return Inertia::render('CID/TeacherEvaluation/Forms/Index', [
            'forms' => Form::withCount('sections')->orderByDesc('id')->get()->map(fn ($f) => [
                'id' => $f->id, 'code' => $f->code, 'version' => $f->version, 'status' => $f->status,
                'revision_date' => $f->revision_date?->toDateString(), 'in_use' => in_array($f->id, $used, true),
            ]),
        ]);
    }

    public function show(Form $form)
    {
        return Inertia::render('CID/TeacherEvaluation/Forms/Show', [
            'form' => ['id' => $form->id, 'code' => $form->code, 'version' => $form->version, 'status' => $form->status],
            'sections' => $form->sections()->with('items')->get()->map(fn ($s) => [
                'id' => $s->id, 'number' => $s->number, 'title' => $s->title, 'weight' => $s->weight,
                'items' => $s->items->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'text' => $i->text])->values(),
            ])->values(),
        ]);
    }

    public function clone(Request $request, Form $form): JsonResponse
    {
        $version = $request->validate(['version' => 'required|string|max:40'])['version'];

        return $this->run('clone', $form, fn () => ['id' => $this->forms->cloneAsDraft($form, $version)->id]);
    }

    public function section(Request $request, Form $form, int $section): JsonResponse
    {
        $title = $request->validate(['title' => 'required|string|max:200'])['title'];

        return $this->run('section', $form, fn () => $this->forms->updateSection($form, $section, $title));
    }

    public function updateItem(Request $request, Form $form, int $item): JsonResponse
    {
        $text = $request->validate(['text' => 'required|string|max:500'])['text'];

        return $this->run('item_update', $form, fn () => $this->forms->updateItem($form, $item, $text));
    }

    public function addItem(Request $request, Form $form, int $section): JsonResponse
    {
        $text = $request->validate(['text' => 'required|string|max:500'])['text'];

        return $this->run('item_add', $form, fn () => $this->forms->addItem($form, $section, $text));
    }

    public function removeItem(Form $form, int $item): JsonResponse
    {
        return $this->run('item_remove', $form, fn () => $this->forms->removeItem($form, $item));
    }

    public function publish(Form $form): JsonResponse
    {
        return $this->run('publish', $form, fn () => $this->forms->publish($form));
    }

    private function run(string $action, Form $form, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.form.{$action}", 'auditable_type' => Form::class, 'auditable_id' => $form->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
```

In `routes/cid.php` add the import and:

```php
Route::middleware(['auth', 'permission:cid.teacher-eval.manage'])
    ->prefix('cid/teacher-evaluation-forms')->name('cid.teacher-evaluation-forms.')
    ->group(function () {
        Route::get('/',                          [TeacherEvaluationFormController::class, 'index'])->name('index');
        Route::get('/{form}',                    [TeacherEvaluationFormController::class, 'show'])->name('show')->whereNumber('form');
        Route::post('/{form}/clone',             [TeacherEvaluationFormController::class, 'clone'])->name('clone')->whereNumber('form');
        Route::put('/{form}/sections/{section}', [TeacherEvaluationFormController::class, 'section'])->name('section')->whereNumber(['form', 'section']);
        Route::put('/{form}/items/{item}',       [TeacherEvaluationFormController::class, 'updateItem'])->name('item.update')->whereNumber(['form', 'item']);
        Route::post('/{form}/sections/{section}/items', [TeacherEvaluationFormController::class, 'addItem'])->name('item.add')->whereNumber(['form', 'section']);
        Route::delete('/{form}/items/{item}',    [TeacherEvaluationFormController::class, 'removeItem'])->name('item.remove')->whereNumber(['form', 'item']);
        Route::post('/{form}/publish',           [TeacherEvaluationFormController::class, 'publish'])->name('publish')->whereNumber('form');
    });
```

- [ ] **Step 5: Run tests** — `--filter=FormServiceTest`. Expected: PASS (9).

- [ ] **Step 6: Pages**

`resources/js/Pages/CID/TeacherEvaluation/Forms/Index.vue`:

```vue
<script setup>
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ forms: Array })

const cloning = ref(null)
const version = ref('')
const error = ref('')

async function clone() {
  error.value = ''
  try {
    const { data } = await axios.post(route('cid.teacher-evaluation-forms.clone', cloning.value.id), { version: version.value })
    router.visit(route('cid.teacher-evaluation-forms.show', data.id))
  } catch (e) {
    error.value = e.response?.data?.message ?? e.response?.data?.errors?.version?.[0] ?? 'Could not clone.'
  }
}
</script>

<template>
  <Head title="Evaluation Forms" />
  <AdminLayout title="Evaluation Forms">
    <div class="mx-auto max-w-3xl space-y-6 p-4 sm:p-6">
      <div class="flex items-end justify-between">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">Evaluation forms</h1>
          <p class="mt-1 text-sm text-slate-500">Published forms are locked. Clone one to a draft to change questions.</p>
        </div>
        <Link :href="route('cid.teacher-evaluations.index')" class="text-sm text-slate-500 underline">Back to periods</Link>
      </div>
      <div class="divide-y divide-slate-100 overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div v-for="f in forms" :key="f.id" class="flex items-center gap-4 p-4">
          <Link :href="route('cid.teacher-evaluation-forms.show', f.id)" class="min-w-0 flex-1">
            <p class="font-medium text-slate-900">{{ f.code }} · {{ f.version }}</p>
            <p class="text-xs text-slate-500">{{ f.status }}<span v-if="f.in_use"> · used by a period</span></p>
          </Link>
          <button class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50" @click="cloning = f; version = ''">Clone to draft</button>
        </div>
      </div>
    </div>

    <div v-if="cloning" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" @click.self="cloning = null">
      <form class="w-full max-w-sm space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="clone">
        <h2 class="text-lg font-semibold text-slate-900">Clone {{ cloning.version }}</h2>
        <input v-model="version" required maxlength="40" placeholder="New version, e.g. Ver03 Rev0" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="cloning = null">Cancel</button>
          <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Clone</button>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>
```

`resources/js/Pages/CID/TeacherEvaluation/Forms/Show.vue`:

```vue
<script setup>
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { TrashIcon, PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ form: Object, sections: Array })
const editable = computed(() => props.form.status === 'draft')
const error = ref('')
const adding = ref({}) // sectionId -> text

async function call(fn) {
  error.value = ''
  try { await fn(); router.reload({ preserveScroll: true }) }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
}
const saveSection = (s, e) => e.target.value.trim() !== s.title && call(() => axios.put(route('cid.teacher-evaluation-forms.section', [props.form.id, s.id]), { title: e.target.value }))
const saveItem = (i, e) => e.target.value.trim() !== i.text && call(() => axios.put(route('cid.teacher-evaluation-forms.item.update', [props.form.id, i.id]), { text: e.target.value }))
const removeItem = (i) => call(() => axios.delete(route('cid.teacher-evaluation-forms.item.remove', [props.form.id, i.id])))
const addItem = (s) => call(async () => {
  await axios.post(route('cid.teacher-evaluation-forms.item.add', [props.form.id, s.id]), { text: adding.value[s.id] })
  adding.value[s.id] = ''
})
const publish = () => call(() => axios.post(route('cid.teacher-evaluation-forms.publish', props.form.id)))
</script>

<template>
  <Head :title="`${form.code} ${form.version}`" />
  <AdminLayout title="Evaluation Forms">
    <div class="mx-auto max-w-3xl space-y-6 p-4 sm:p-6">
      <Link :href="route('cid.teacher-evaluation-forms.index')" class="text-sm text-slate-500 underline">All forms</Link>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-slate-900">{{ form.code }} · {{ form.version }}</h1>
          <p class="text-sm text-slate-500">{{ editable ? 'Draft — editable. Section weight equals its number of items.' : 'Published — locked.' }}</p>
        </div>
        <button v-if="editable" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="publish">Publish form</button>
      </div>
      <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

      <div v-for="s in sections" :key="s.id" class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div class="flex items-center gap-3 bg-slate-50 px-4 py-2.5">
          <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Section {{ s.number }}</span>
          <input v-if="editable" :value="s.title" class="flex-1 rounded border border-transparent bg-transparent px-2 py-1 text-sm font-medium text-slate-800 hover:border-slate-200 focus:border-indigo-400 focus:outline-none" @change="saveSection(s, $event)" />
          <span v-else class="flex-1 text-sm font-medium text-slate-800">{{ s.title }}</span>
          <span class="text-xs text-slate-500">weight {{ s.weight }}</span>
        </div>
        <ul class="divide-y divide-slate-100">
          <li v-for="i in s.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
            <span class="w-6 text-slate-400">{{ i.number }}.</span>
            <input v-if="editable" :value="i.text" class="flex-1 rounded border border-transparent px-2 py-1 text-slate-700 hover:border-slate-200 focus:border-indigo-400 focus:outline-none" @change="saveItem(i, $event)" />
            <span v-else class="flex-1 text-slate-700">{{ i.text }}</span>
            <button v-if="editable" class="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-rose-600" title="Remove item" @click="removeItem(i)"><TrashIcon class="h-4 w-4" /></button>
          </li>
        </ul>
        <form v-if="editable" class="flex items-center gap-2 border-t border-slate-100 px-4 py-2" @submit.prevent="addItem(s)">
          <input v-model="adding[s.id]" placeholder="Add an item to this section…" class="flex-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <button type="submit" :disabled="!adding[s.id]" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50"><PlusIcon class="h-4 w-4" /> Add</button>
        </form>
      </div>
    </div>
  </AdminLayout>
</template>
```

In `resources/js/Pages/CID/TeacherEvaluation/Index.vue`, add beside the "New period" button: `<Link :href="route('cid.teacher-evaluation-forms.index')" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Forms</Link>` (wrap both buttons in a `<div class="flex gap-2">`).

- [ ] **Step 7: Build and commit**

Run `/build`. Then:

```bash
git status --short
git add app/Services/TeacherEvaluation/FormService.php app/Http/Controllers/CID/TeacherEvaluationFormController.php routes/cid.php \
  resources/js/Pages/CID/TeacherEvaluation/Index.vue resources/js/Pages/CID/TeacherEvaluation/Forms/Index.vue \
  resources/js/Pages/CID/TeacherEvaluation/Forms/Show.vue tests/Feature/TeacherEvaluation/FormServiceTest.php
git commit -m "feat(teacher-eval): evaluation form versions (clone, edit draft, publish)

Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01BSuvABTjqeH3SeHEMmACqZ"
```

---

### Task 14: Whole-module verification and hand-off notes

**Files:** none new (fixes only if verification finds problems).

- [ ] **Step 1: Run the whole module's tests together**

Run the test command with `--filter=TeacherEvaluation` (all of `tests/Feature/TeacherEvaluation/*` and `tests/Unit/TeacherEvaluation/*`). Expected: all PASS (≈ 2 + 5 + 6 + 8 + 11 + 8 + 9 + 12 + 7 + 10 + 10 + 9 tests).

- [ ] **Step 2: Regression checks on neighbours I touched**

Run: `--filter=PraiseSurveyControllerTest`, `--filter=WithdrawnStudentAccessTest` (student portal group + dashboard controller), and `--filter=ClassRecord` (the roster logic is read-only here, but confirm nothing shifted). Expected: PASS. If a pre-existing unrelated test fails (the notes list 5 stale WAT-deadline tests), confirm it fails identically on a clean checkout of `HEAD~N` before ignoring it.

- [ ] **Step 3: Lint and build**

Run the `/lint` skill (PHP syntax check on every modified file) and `/build`. Expected: clean.

- [ ] **Step 4: End-to-end walk-through with the owner (dev, real browser)**

Dev student login is Google-only, so do not forge sessions. With the owner signed in as a CID user and, separately, a test student:
1. `/cid/teacher-evaluations` → New period (term, form CID-17) → Open evaluation. Confirm tasks exist in Monitoring.
2. Student: dashboard card → evaluate one teacher using keys 1–5, refresh mid-way (draft restores), submit; confirm the list shows it submitted and the submit button cannot be reused.
3. CID: Monitoring shows the student progress; Excuse a task; Close (gate shows incomplete count) → Close anyway → Finalize results.
4. Results tab → open a result → hide a comment → Draft from comments (AI; if Bedrock is unreachable in dev, write remarks manually) → Approve → Release.
5. Teacher account: bell notification + My Evaluations page + PDF. **Use the log mailer (`MAIL_MAILER=log`) — dev `.env` sends real mail.**
6. AUH account: Unit Evaluation Results shows only their unit; consolidated PDF opens with the letterhead.
7. Check `docker compose logs` / browser console for errors; take screenshots of the student wizard (mobile width and desktop) and the results drawer.

- [ ] **Step 5: Hand-off notes (do not deploy)**

Record, in the final report to the owner, what must happen at deploy time (per project rules, deploy only when told; merge `devoct2026` → `main` is the owner's call):
- Both migrations run automatically in the pre-deploy task (additive; the CID-17 form seeds itself).
- After deploy, run the permission seeder once via ECS exec: `php /var/www/artisan db:seed --class=Database\\Seeders\\TeacherEvaluationPermissionSeeder --force` (creates the `CID Secretary` role if missing — the owner must assign it to the secretary account).
- Worker must be running for release emails (queue); the release job writes the PDF to S3 `teacher-evaluations/{period}/{teacher}/results-v{n}.pdf`.
- A version bump re-emails all employees; decide at release time.
- Open items still to confirm with the owner: respondent-weighted overall mean vs. the CID's real spreadsheet; low-rating highlight threshold (`config/teacher_evaluation.php`, default 4.00); sidebar placement.
- Plan B (Steps 4–6: post-evaluation conference, improvement plan, monitoring, filing R-13-CID-206 with HRMU copy) is still to be planned.

- [ ] **Step 6: Save a project memory** (`project_teacher_evaluation_module.md` + one index line in `MEMORY.md`) describing the module, the anonymity design, the elective-roster rule (class-record roster by subject+teacher, NULL-section tolerant), deploy notes, and open items. Do not commit memory files into the repo.

---

## Self-Review (spec coverage)

| Spec requirement | Task |
|---|---|
| Periods, manual open/close, schedule dates, one open at a time | 4 |
| Form versioning, CID-17 seeded, clone/edit/publish, locked when published | 1, 13 |
| Task generation incl. electives, Sync, withdrawals, teacher changes | 3 |
| Student wizard, autosave, keyboard, anonymity notice, submit lock | 5, 6 |
| No student link / no timestamps on responses | 1 (schema test), 5 |
| CID monitoring: overview, matrix, pending list, excuse, close gate | 4, 7 |
| Results: scoring (weights 3/3/5/4/4/2), pooled sections, respondent-weighted overall | 2, 8 |
| Small-class comment safeguard | 8, 9, 10, 12 |
| Comment moderation | 9 |
| AI-drafted remarks, CID-approved | 9 |
| Reports: result sheet, teacher summary, consolidated, completion; PDF + Excel; audit log | 10 |
| Release in-app + email with PDF, versioned re-release, frozen scores | 8, 11 |
| Teacher "My Evaluations", AUH unit results after release | 12 |
| Permissions, CID Secretary | 3 |
| Plan B (Steps 4–6) | out of scope here (separate plan) |

Deviation from the spec text, by layout only: the spec lists separate *Comments / Remarks / Release* tabs; this plan puts all three in the Results tab's review drawer plus a bulk-release toolbar. Behavior is identical.
