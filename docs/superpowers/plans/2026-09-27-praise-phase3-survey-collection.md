# PRAISE Phase 3 (In-App Survey Collection) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace manual entry for Teaching Excellence's Teaching Effectiveness/Ethics sub-criteria and KaGADlingan's 3 criteria with real in-app survey distribution and collection, without changing any weight or scoring formula.

**Architecture:** A student's survey submission becomes an ordinary row in the existing `praise_criterion_scores` table via a new `rater_student_id` column (parallel to the existing `rater_id`), so every scoring computation Phase 1/2 already built keeps working unmodified. A new roster table (`praise_survey_rosters`) tracks who's eligible to respond to which criterion, separately from who has responded (derivable from score-row existence). A new question bank (`praise_survey_questions`) holds a seeded 5-item Likert battery per survey-collected criterion.

**Tech Stack:** Laravel 12 / PHP 8.3 (container CLI) / Vue 3 `<script setup>` / Inertia.js 2 / MySQL 8.0.

**Spec:** `docs/superpowers/specs/2026-09-27-praise-phase3-survey-collection-design.md`

## Global Constraints

- Every migration in this plan is additive (new nullable columns, new tables) — no destructive/expand-contract split needed. Making `praise_criterion_scores.rater_id` nullable is a *widening* of an existing constraint (removing NOT NULL), which is safe for blue-green: old code that always sets `rater_id` keeps working exactly as before, and old code never checks for null there since it never needed to.
- **`students` is a legacy `ENGINE=MyISAM` table** (confirmed in `database/migrations/2026_06_03_000000_create_students_table.php`). MySQL cannot create a real foreign-key constraint referencing a MyISAM table. Every new column that references `students.id` in this plan (`praise_criterion_scores.rater_student_id`, `praise_survey_rosters.student_id`) is therefore a **plain nullable `unsignedInteger` column with no `->constrained()`/cascade** — exactly matching the established precedent in `App\Models\Registrar\StudentEnrollment::student_id` (see that model's own comment: "no FK constraint (MyISAM table)"). `students.id` is `int` (not `bigint`), so these are `unsignedInteger`, not `unsignedBigInteger`.
- `Student` (`app/Models/Student.php`) has `protected $guarded = ['*']` — read-only by convention. Test fixtures create student rows via `DB::table('students')->insert([...])` with an explicit random `id`, never `Student::create()`. This mirrors the existing pattern in `tests/Feature/StudentPortal/QuizAttemptStartTest.php`.
- A Student Portal session is faked in tests with `session(['student_pisaysystemID' => $value])` before the request — no `actingAs()` call, since `StudentPortalMiddleware` only checks `$request->session()->has('student_pisaysystemID')`. See `tests/Feature/StudentPortal/QuizAttemptStartTest.php` for the exact pattern this plan's tests follow.
- Run tests via `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=<Filter>"` from the `/Users/junlou/bugsaymis-docker` host directory.
- **Privacy is enforced in the controller, not just the frontend template.** `PraiseNominationController::show()` currently eager-loads `criterionScores.rater` and sends the *entire* `PraiseNomination` object (with all relations) as an Inertia prop — meaning every individual rater's identity and score is already present in the raw JSON payload sent to the browser today, even though Phase 1/2's `Show.vue` template never renders it. Task 10 closes this gap explicitly: once student-sourced rows exist, they must never appear in that payload at all, not merely be un-rendered.
- **Design decisions this plan locks in that the spec left implicit:**
  1. **`PraiseNomination.period` → `SchoolYear` resolution** (spec §8): implemented as `SchoolYear::where('name', $nomination->period)->first()`, falling back to `null` (roster auto-derivation becomes unavailable, HR is shown a school-year picker instead) when there's no exact match. No fuzzy/partial matching is attempted — `period` values used throughout Phase 1/2 tests and real usage are short strings like "CY 2026" that don't necessarily match a `SchoolYear.name` like "2025-2026" format at all; exact-match-or-manual-picker is the honest, unsurprising behavior rather than guessing.
  2. **Cross-section roster resolution** replicates `App\Services\ClassRecord\ClassRecordRosterService::isCrossSection()`/`gradeLevels()`'s exact logic (subject_type in `elective`/`science_core`, or section name prefixed `ELEC-`/`SCI-`) directly against a `LoadAssignment`'s `subject`/`section` relations, since that service's methods take a `ClassRecord` object, not a `LoadAssignment` — the logic is replicated, not reused via a shared call, because the input types differ.
  3. **A teacher's "students" is the union of `StudentEnrollment` rows (status `enrolled`) across every `teaching`-type `LoadAssignment` for that teacher in the resolved school year**, deduplicated by student id, matching the plan's own recommended Path A from research (assignment-driven, matches `ClassRecordController::myTeachingLoad()`'s existing pattern) rather than reading `ClassRecord`/`ClassRecordStudent` (which under-counts — a `ClassRecord` isn't guaranteed to exist for every teaching assignment).
  4. **Likert-to-percentage conversion**: `(avg - 1) / 4 * 100`, so a 1 maps to 0 and a 5 maps to 100 — spec §6's formula, applied identically regardless of respondent type (student or staff).
  5. **KaGADlingan's `all_respondents` participation rule requires at least one roster row to exist** — an empty roster (nobody named yet) is never "complete"; this matches the intuitive reading of "all respondents have responded" (vacuously true is the wrong answer for a workflow gate) and mirrors Phase 2's `manualEntryCriteriaComplete()`'s existing "must have at least one score" floor for the no-`participation_rule` case.
  6. **Two criteria get the auto-derive-then-edit roster flow: Teaching Effectiveness and Ethics' student side.** Both draw from "the nominee's students," the same population — the HR UI reuses the identical `suggestStudentRoster()` step (same nominee, same school year) for both, tagging the suggestion with `rater_source = 'student'` only for Ethics (since that criterion's completeness/scoring depends on the tag, unlike Teaching Effectiveness which has no `rater_source` concept). Ethics' teacher/AUH side and every KaGADlingan criterion have no derivable pool and are always added manually.

---

### Task 1: Migration — Phase 3 schema additions

**Files:**
- Create: `database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php`
- Modify: `tests/Feature/Rewards/PraiseSchemaTest.php`

**Interfaces:**
- Produces: `praise_criterion_scores.rater_id` nullable, `praise_criterion_scores.rater_student_id` (nullable unsignedInteger, no FK), `praise_criterion_scores.item_scores` (nullable json); new unique constraint `praise_scores_student_unique` on `(nomination_id, criterion_id, rater_student_id)`; new tables `praise_survey_questions` (including an `audience` column distinguishing Ethics' two question sets — `'student'`/`'teacher_auh'`/null for every non-Ethics criterion, which only ever has one set), `praise_survey_rosters`. All later tasks build on these.

- [ ] **Step 1: Write the failing schema tests**

Add to `tests/Feature/Rewards/PraiseSchemaTest.php`:

```php
    public function test_praise_criterion_scores_have_phase_3_survey_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['rater_student_id', 'item_scores']));
    }

    public function test_rater_id_is_nullable_on_praise_criterion_scores(): void
    {
        $type = DB::table('praise_award_types')->insertGetId([
            'code' => 'RATER-NULL-TEST', 'name' => 'Rater Null Test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $criterion = DB::table('praise_award_criteria')->insertGetId([
            'award_type_id' => $type, 'label' => 'A', 'weight' => 100, 'sort_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Nominator', 'email' => 'schema-rater-null@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $type, 'nominated_by' => $userId, 'narrative_fields' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = DB::table('praise_criterion_scores')->insertGetId([
            'nomination_id' => $nominationId, 'criterion_id' => $criterion, 'rater_id' => null,
            'rater_student_id' => 555, 'score' => 88, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_criterion_scores', ['id' => $id, 'rater_id' => null, 'rater_student_id' => 555]);
    }

    public function test_praise_survey_questions_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_survey_questions', ['criterion_id', 'label', 'sort_order', 'audience']));
    }

    public function test_praise_survey_rosters_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_survey_rosters', [
            'nomination_id', 'criterion_id', 'respondent_type', 'student_id', 'user_id', 'rater_source', 'added_by',
        ]));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: the 4 new tests FAIL.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->unsignedInteger('rater_student_id')->nullable()->after('rater_id');
            $table->json('item_scores')->nullable()->after('score');
            $table->unique(['nomination_id', 'criterion_id', 'rater_student_id'], 'praise_scores_student_unique');
        });

        DB::statement('ALTER TABLE praise_criterion_scores MODIFY rater_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE praise_criterion_scores DROP FOREIGN KEY praise_criterion_scores_rater_id_foreign');
        DB::statement('ALTER TABLE praise_criterion_scores ADD CONSTRAINT praise_criterion_scores_rater_id_foreign FOREIGN KEY (rater_id) REFERENCES users (id) ON DELETE CASCADE');

        Schema::create('praise_survey_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->string('label');
            $table->string('audience')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['criterion_id', 'audience', 'sort_order']);
        });

        Schema::create('praise_survey_rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->enum('respondent_type', ['student', 'user']);
            $table->unsignedInteger('student_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('rater_source')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['nomination_id', 'criterion_id', 'student_id'], 'praise_survey_roster_student_unique');
            $table->unique(['nomination_id', 'criterion_id', 'user_id'], 'praise_survey_roster_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('praise_survey_rosters');
        Schema::dropIfExists('praise_survey_questions');

        DB::statement('ALTER TABLE praise_criterion_scores DROP FOREIGN KEY praise_criterion_scores_rater_id_foreign');
        DB::statement('ALTER TABLE praise_criterion_scores MODIFY rater_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE praise_criterion_scores ADD CONSTRAINT praise_criterion_scores_rater_id_foreign FOREIGN KEY (rater_id) REFERENCES users (id) ON DELETE CASCADE');

        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->dropUnique('praise_scores_student_unique');
            $table->dropColumn(['rater_student_id', 'item_scores']);
        });
    }
};
```

Note: `MODIFY ... NULL` on a column that has a foreign key requires dropping and re-adding the FK in MySQL (a plain `Blueprint::nullable()` change via `doctrine/dbal` isn't available in this project — confirmed no `doctrine/dbal` dependency in `composer.json`), hence the explicit `DB::statement()` calls rather than `$table->foreignId('rater_id')->nullable()->change()`.

- [ ] **Step 4: Run migration in dev, then run the tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && php artisan migrate --path=database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php"`
Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: all 13 tests PASS (9 existing + 4 new).

- [ ] **Step 5: Lint and commit**

```bash
php -l database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php
git add database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php tests/Feature/Rewards/PraiseSchemaTest.php
git commit -m "feat(rewards): add PRAISE Phase 3 survey schema (nullable rater_id, rater_student_id, survey questions/rosters)"
```

---

### Task 2: Models — `PraiseSurveyQuestion`, `PraiseSurveyRoster`, and `PraiseCriterionScore`/`PraiseAwardCriterion` updates

**Files:**
- Create: `app/Models/PraiseSurveyQuestion.php`
- Create: `app/Models/PraiseSurveyRoster.php`
- Modify: `app/Models/PraiseCriterionScore.php`, `app/Models/PraiseAwardCriterion.php`
- Modify: `tests/Feature/Rewards/PraiseModelTest.php`

**Interfaces:**
- Consumes: Task 1's columns/tables.
- Produces: `PraiseCriterionScore::raterStudent()` relation (belongsTo Student via plain `student_id` lookup, no FK), `.fillable` includes `rater_student_id`/`item_scores`; `PraiseSurveyQuestion` model with `criterion()`; `PraiseSurveyRoster` model with `nomination()`/`criterion()`/`student()`/`user()`/`hasResponded()`/`questionsAudience()`; `PraiseAwardCriterion::participationRule(): ?array`. Tasks 4–9 use all of these.

- [ ] **Step 1: Write the failing model tests**

Add to `tests/Feature/Rewards/PraiseModelTest.php`:

```php
    public function test_criterion_score_can_be_scored_by_a_student_instead_of_a_user(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-STUDENT-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        $score = \App\Models\PraiseCriterionScore::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id,
            'rater_student_id' => $studentId, 'score' => 84, 'item_scores' => ['q1' => 4, 'q2' => 4],
        ]);

        $this->assertNull($score->rater_id);
        $this->assertSame($studentId, $score->rater_student_id);
        $this->assertSame(['q1' => 4, 'q2' => 4], $score->item_scores);
    }

    public function test_criterion_reports_participation_rule_from_sub_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PR-MT', 'name' => 'Teaching']);
        $percentage = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $allRespondents = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 2,
            'sub_criteria' => ['participation_rule' => ['type' => 'all_respondents']],
        ]);
        $default = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Plain', 'weight' => 55, 'sort_order' => 3]);

        $this->assertSame(['type' => 'percentage', 'value' => 10], $percentage->participationRule());
        $this->assertSame(['type' => 'all_respondents'], $allRespondents->participationRule());
        $this->assertNull($default->participationRule());
    }

    public function test_praise_survey_question_belongs_to_a_criterion_and_can_carry_an_audience_tag(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-Q-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);

        $question = \App\Models\PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => 'Explains lessons clearly', 'sort_order' => 1]);
        $ethicsQuestion = \App\Models\PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => 'Is honest', 'audience' => 'teacher_auh', 'sort_order' => 1]);

        $this->assertTrue($question->criterion->is($criterion));
        $this->assertNull($question->audience);
        $this->assertSame('teacher_auh', $ethicsQuestion->audience);
    }

    public function test_praise_survey_roster_relates_to_nomination_criterion_student_and_user(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-R-MT', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);
        $addedBy = User::factory()->create();

        $roster = \App\Models\PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student',
            'student_id' => $studentId, 'added_by' => $addedBy->id,
        ]);

        $this->assertTrue($roster->nomination->is($nomination));
        $this->assertTrue($roster->criterion->is($criterion));
        $this->assertSame($studentId, $roster->student_id);
        $this->assertTrue($roster->addedBy->is($addedBy));
        $this->assertSame('student', $roster->questionsAudience());

        $staffRoster = \App\Models\PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user',
            'user_id' => $addedBy->id, 'rater_source' => 'teacher_auh',
        ]);
        $this->assertSame('teacher_auh', $staffRoster->questionsAudience());
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: the 4 new tests FAIL.

- [ ] **Step 3: Update `PraiseCriterionScore.php` and `PraiseAwardCriterion.php`**

Replace `app/Models/PraiseCriterionScore.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCriterionScore extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'rater_id', 'rater_student_id', 'score', 'item_scores', 'remarks', 'rater_source'];

    protected $casts = ['score' => 'decimal:2', 'item_scores' => 'array'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }

    public function rater()
    {
        return $this->belongsTo(User::class, 'rater_id');
    }

    public function raterStudent()
    {
        return $this->belongsTo(Student::class, 'rater_student_id');
    }
}
```

Add to `app/Models/PraiseAwardCriterion.php` (after `parentLabel()`):

```php
    public function participationRule(): ?array
    {
        return $this->sub_criteria['participation_rule'] ?? null;
    }
```

- [ ] **Step 4: Create `PraiseSurveyQuestion.php` and `PraiseSurveyRoster.php`**

Create `app/Models/PraiseSurveyQuestion.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSurveyQuestion extends Model
{
    protected $fillable = ['criterion_id', 'label', 'audience', 'sort_order'];

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }
}
```

Create `app/Models/PraiseSurveyRoster.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSurveyRoster extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'respondent_type', 'student_id', 'user_id', 'rater_source', 'added_by'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function criterion()
    {
        return $this->belongsTo(PraiseAwardCriterion::class, 'criterion_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function hasResponded(): bool
    {
        $query = PraiseCriterionScore::where('nomination_id', $this->nomination_id)->where('criterion_id', $this->criterion_id);

        return $this->respondent_type === 'student'
            ? $query->where('rater_student_id', $this->student_id)->exists()
            : $query->where('rater_id', $this->user_id)->exists();
    }

    /**
     * Which PraiseSurveyQuestion::audience value applies to this roster row's respondent:
     * 'student' for a student roster row, the roster's own rater_source for a staff row
     * (e.g. 'teacher_auh' for Ethics), or null for a staff row with no rater_source
     * (KaGADlingan's single untagged question set).
     */
    public function questionsAudience(): ?string
    {
        return $this->respondent_type === 'student' ? 'student' : $this->rater_source;
    }
}
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: all 13 tests PASS (9 existing + 4 new).

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Models/PraiseCriterionScore.php app/Models/PraiseAwardCriterion.php app/Models/PraiseSurveyQuestion.php app/Models/PraiseSurveyRoster.php
git add app/Models/PraiseCriterionScore.php app/Models/PraiseAwardCriterion.php app/Models/PraiseSurveyQuestion.php app/Models/PraiseSurveyRoster.php tests/Feature/Rewards/PraiseModelTest.php
git commit -m "feat(rewards): add PraiseSurveyQuestion/PraiseSurveyRoster models, student-rater support on PraiseCriterionScore"
```

---

### Task 3: Seeder — participation rules and survey question bank

**Files:**
- Modify: `database/seeders/PraiseAwardTypeSeeder.php`
- Create: `database/seeders/PraiseSurveyQuestionSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Create: `tests/Feature/Rewards/PraiseSurveyQuestionSeederTest.php`
- Modify: `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`

**Interfaces:**
- Consumes: `PraiseAwardCriterion::participationRule()` (Task 2).
- Produces: Teaching Effectiveness and KaGADlingan's 3 criteria carry a `participation_rule`; 6 question sets (~30 questions) seeded. Task 4's scoring logic and Tasks 7–9's survey UIs depend on both.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`:

```php
    public function test_teaching_effectiveness_has_a_ten_percent_participation_rule(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $criterion = $type->criteria->firstWhere('label', 'Teaching Effectiveness');

        $this->assertSame(['type' => 'percentage', 'value' => 10], $criterion->participationRule());
    }

    public function test_kagadlingan_manual_entry_criteria_require_all_respondents(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        $manualEntryCriteria = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry');

        $this->assertCount(3, $manualEntryCriteria);
        foreach ($manualEntryCriteria as $criterion) {
            $this->assertSame(['type' => 'all_respondents'], $criterion->participationRule());
        }
    }
```

Create `tests/Feature/Rewards/PraiseSurveyQuestionSeederTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use Database\Seeders\PraiseAwardTypeSeeder;
use Database\Seeders\PraiseSurveyQuestionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseSurveyQuestionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_five_questions_for_each_survey_collected_criterion(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();

        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $teachingEffectiveness = $teaching->criteria->firstWhere('label', 'Teaching Effectiveness');
        $ethics = $teaching->criteria->firstWhere('label', 'Ethics and Integrity');

        $this->assertCount(5, $teachingEffectiveness->fresh()->surveyQuestions ?? $teachingEffectiveness->fresh()->questions()->get());

        $kagadlingan = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        foreach ($kagadlingan->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry') as $criterion) {
            $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $criterion->id)->count());
        }

        // Ethics has two question sets tagged separately for student vs teacher_auh (10 total, not 5).
        $this->assertSame(10, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->count());
        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->where('audience', 'student')->count());
        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $ethics->id)->where('audience', 'teacher_auh')->count());
    }

    public function test_seeder_is_idempotent(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();
        (new PraiseSurveyQuestionSeeder())->run();

        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $teachingEffectiveness = $teaching->criteria->firstWhere('label', 'Teaching Effectiveness');

        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $teachingEffectiveness->id)->count());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter='PraiseAwardTypeSeederTest|PraiseSurveyQuestionSeederTest'"`
Expected: FAIL — `participationRule()` returns null; `PraiseSurveyQuestionSeeder` doesn't exist.

- [ ] **Step 3: Add `participation_rule` to Teaching Effectiveness and KaGADlingan's criteria**

In `database/seeders/PraiseAwardTypeSeeder.php`, update the `OUTSTANDING-L2-TEACH` definition's `Teaching Effectiveness` entry:

```php
                    ['label' => 'Teaching Effectiveness', 'weight' => 15, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'manual_entry',
                        'participation_rule' => ['type' => 'percentage', 'value' => 10],
                    ]],
```

(Only the `sub_criteria` array changes — add the `participation_rule` key alongside the existing `parent_label`/`scoring_method`/`entry_mode` keys already there.)

And update the `KAGADLINGAN` definition's 3 `manual_entry` criteria:

```php
                'criteria' => [
                    ['label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                    ['label' => 'Effectiveness of Implementation', 'weight' => 25],
                    ['label' => 'Level of Participation and Collaboration', 'weight' => 20, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                    ['label' => 'Sustainability and Institutionalization', 'weight' => 25, 'sub_criteria' => [
                        'entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents'],
                    ]],
                ],
```

- [ ] **Step 4: Create `PraiseSurveyQuestionSeeder`**

Create `database/seeders/PraiseSurveyQuestionSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Models\PraiseAwardType;
use App\Models\PraiseSurveyQuestion;
use Illuminate\Database\Seeder;

class PraiseSurveyQuestionSeeder extends Seeder
{
    public function run(): void
    {
        $teaching = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->first();
        if ($teaching) {
            $this->seedFor($teaching->criteria->firstWhere('label', 'Teaching Effectiveness'), [
                'Explains lessons clearly',
                'Is well-prepared for class',
                'Is approachable for questions',
                'Gives fair assessments',
                'Manages class time well',
            ], 'student');

            $ethics = $teaching->criteria->firstWhere('label', 'Ethics and Integrity');
            $this->seedFor($ethics, [
                'Treats all students fairly',
                'Is honest and transparent',
                'Respects student rights and dignity',
                'Models ethical behavior',
                'Handles conflicts of interest appropriately',
            ], 'student');
            $this->seedFor($ethics, [
                'Demonstrates integrity in professional dealings',
                'Is honest and transparent with colleagues',
                "Respects colleagues' rights and dignity",
                'Models ethical behavior professionally',
                'Handles conflicts of interest appropriately',
            ], 'teacher_auh');
        }

        $kagadlingan = PraiseAwardType::where('code', 'KAGADLINGAN')->first();
        if ($kagadlingan) {
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Relevance to GAD Mandate'), [
                'Activities align with the GAD mandate',
                'Addresses a genuine gender/development need',
                'Is grounded in accurate gender analysis',
                'Involves appropriate stakeholders',
                'Is documented and traceable to a GAD plan',
            ]);
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Level of Participation and Collaboration'), [
                'Engages diverse participants',
                'Fosters genuine collaboration across offices/units',
                'Is inclusive of marginalized groups',
                'Sustains stakeholder engagement over time',
                'Is responsive to participant feedback',
            ]);
            $this->seedFor($kagadlingan->criteria->firstWhere('label', 'Sustainability and Institutionalization'), [
                'Is likely to continue beyond the current cycle',
                'Has institutional/policy backing',
                'Has identified resources for continuation',
                'Has been integrated into regular office operations',
                'Has a plan for continued monitoring',
            ]);
        }
    }

    private function seedFor($criterion, array $labels, ?string $audience = null): void
    {
        if (! $criterion) {
            return;
        }

        // $audience distinguishes Ethics' two question sets (student vs teacher_auh) sharing
        // one criterion_id. Idempotency is keyed on (criterion_id, label, audience) so the two
        // sets' near-identical labels never collide with each other.
        foreach ($labels as $index => $label) {
            PraiseSurveyQuestion::firstOrCreate(
                ['criterion_id' => $criterion->id, 'label' => $label, 'audience' => $audience],
                ['sort_order' => $index + 1]
            );
        }
    }
}
```

Register in `database/seeders/DatabaseSeeder.php`, immediately after `$this->call(PraiseAwardTypeSeeder::class);`:

```php
        $this->call(PraiseSurveyQuestionSeeder::class);
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter='PraiseAwardTypeSeederTest|PraiseSurveyQuestionSeederTest'"`
Expected: all tests PASS (16 in `PraiseAwardTypeSeederTest` + 2 new in `PraiseSurveyQuestionSeederTest`).

Note: the `PraiseSurveyQuestionSeederTest`'s first assertion line has a defensive `?? $teachingEffectiveness->fresh()->questions()->get()` fallback — Task 2 didn't define a `questions()` relation on `PraiseAwardCriterion` (only `PraiseSurveyQuestion::criterion()` exists, the inverse). Fix the test to use the straightforward form instead once running it reveals the property doesn't exist:

```php
        $this->assertSame(5, \App\Models\PraiseSurveyQuestion::where('criterion_id', $teachingEffectiveness->id)->count());
```

(Replace the `assertCount(5, ...)` line with this — same assertion, without depending on a relation this plan never defines.)

- [ ] **Step 6: Lint and commit**

```bash
php -l database/seeders/PraiseAwardTypeSeeder.php database/seeders/PraiseSurveyQuestionSeeder.php database/seeders/DatabaseSeeder.php
git add database/seeders/PraiseAwardTypeSeeder.php database/seeders/PraiseSurveyQuestionSeeder.php database/seeders/DatabaseSeeder.php tests/Feature/Rewards/PraiseAwardTypeSeederTest.php tests/Feature/Rewards/PraiseSurveyQuestionSeederTest.php
git commit -m "feat(rewards): seed participation rules and the survey question bank"
```

---

### Task 4: `PraiseScoringService` — participation-rule-aware completeness

**Files:**
- Modify: `app/Services/Rewards/PraiseScoringService.php`
- Modify: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Consumes: `PraiseAwardCriterion::participationRule()` (Task 2), `PraiseSurveyRoster` (Task 2).
- Produces: `manualEntryCriteriaComplete()` now branches on `participation_rule`; new `PraiseScoringService::rosterProgress(PraiseNomination $nomination, PraiseAwardCriterion $criterion): array` returning `['total' => int, 'responded' => int]`, used by Task 4's own logic and Task 7's HR-facing roster view.

- [ ] **Step 1: Write the failing unit tests**

Add to `tests/Unit/Rewards/PraiseScoringServiceTest.php` (add `use App\Models\PraiseSurveyRoster;` to imports):

```php
    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert([
            'id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student',
        ]);

        return $studentId;
    }

    public function test_roster_progress_reports_total_and_responded_counts(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-ROSTER-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $student1 = $this->seedStudent();
        $student2 = $this->seedStudent();
        $student3 = $this->seedStudent();
        foreach ([$student1, $student2, $student3] as $sid) {
            PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $sid]);
        }
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $student1, 'score' => 80]);

        $progress = $this->service()->rosterProgress($nomination, $criterion);

        $this->assertSame(3, $progress['total']);
        $this->assertSame(1, $progress['responded']);
    }

    public function test_manual_entry_complete_with_percentage_rule_needs_at_least_ten_percent(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PCT-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $studentIds = [];
        foreach (range(1, 20) as $i) {
            $sid = $this->seedStudent();
            $studentIds[] = $sid;
            PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $sid]);
        }

        // 1/20 = 5%, below the 10% floor.
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $studentIds[0], 'score' => 80]);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        // 2/20 = 10%, meets the floor.
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_student_id' => $studentIds[1], 'score' => 90]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_complete_with_all_respondents_rule_needs_everyone(): void
    {
        $type = PraiseAwardType::create(['code' => 'KAGAD-ALL-TEST', 'name' => 'KaGADlingan']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();
        PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $rater1->id]);
        PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $rater2->id]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater1->id, 'score' => 80]);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater2->id, 'score' => 90]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_complete_with_all_respondents_rule_is_false_with_an_empty_roster(): void
    {
        $type = PraiseAwardType::create(['code' => 'KAGAD-EMPTY-TEST', 'name' => 'KaGADlingan']);
        PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: the 4 new tests FAIL (`rosterProgress()` doesn't exist; `manualEntryCriteriaComplete()` doesn't yet consult `participation_rule`).

- [ ] **Step 3: Add `rosterProgress()` and update `manualEntryCriteriaComplete()`**

Add `use App\Models\PraiseSurveyRoster;` to `app/Services/Rewards/PraiseScoringService.php`'s imports, then add:

```php
    public function rosterProgress(PraiseNomination $nomination, PraiseAwardCriterion $criterion): array
    {
        $roster = PraiseSurveyRoster::where('nomination_id', $nomination->id)->where('criterion_id', $criterion->id)->get();

        $responded = $roster->filter(fn ($row) => $row->hasResponded())->count();

        return ['total' => $roster->count(), 'responded' => $responded];
    }
```

Replace `manualEntryCriteriaComplete()`:

```php
    public function manualEntryCriteriaComplete(PraiseNomination $nomination): bool
    {
        $manualEntryCriteria = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry');

        foreach ($manualEntryCriteria as $criterion) {
            $rule = $criterion->participationRule();

            if ($rule !== null) {
                $progress = $this->rosterProgress($nomination, $criterion);

                if ($rule['type'] === 'all_respondents') {
                    if ($progress['total'] === 0 || $progress['responded'] < $progress['total']) {
                        return false;
                    }
                    continue;
                }

                if ($rule['type'] === 'percentage') {
                    $needed = (int) ceil($progress['total'] * ($rule['value'] / 100));
                    if ($progress['total'] === 0 || $progress['responded'] < $needed) {
                        return false;
                    }
                    continue;
                }
            }

            if ($criterion->scoringMethod() === 'weighted_source_average') {
                if ($this->sourceAverage($nomination, $criterion->id, 'student') === null
                    || $this->sourceAverage($nomination, $criterion->id, 'teacher_auh') === null) {
                    return false;
                }

                continue;
            }

            if (! $nomination->criterionScores()->where('criterion_id', $criterion->id)->exists()) {
                return false;
            }
        }

        return true;
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: all tests PASS (20 existing + 4 new = 24). Confirm the pre-existing `manual_entry` tests (weighted_source_average completeness, plain "at least one score") are unaffected — they use criteria with no `participation_rule`, so the new branch is skipped entirely for them.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseScoringService.php
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "feat(rewards): make manualEntryCriteriaComplete participation-rule-aware for survey-collected criteria"
```

---

### Task 5: `PraiseSurveyRosterService` — auto-derive and manually manage rosters

**Files:**
- Create: `app/Services/Rewards/PraiseSurveyRosterService.php`
- Create: `tests/Unit/Rewards/PraiseSurveyRosterServiceTest.php`

**Interfaces:**
- Consumes: `App\Models\FacultyLoading\LoadAssignment`, `App\Models\Registrar\StudentEnrollment`, `App\Models\FacultyLoading\SchoolYear`.
- Produces: `PraiseSurveyRosterService::suggestStudentRoster(User $nominee, SchoolYear $schoolYear): array` (array of student IDs); `addRespondent(PraiseNomination, PraiseAwardCriterion, array $data, User $addedBy): PraiseSurveyRoster`; `removeRespondent(PraiseSurveyRoster $roster): void`; `resolveSchoolYear(PraiseNomination $nomination): ?SchoolYear`. Task 7's controller calls all of these.

- [ ] **Step 1: Write the failing unit tests**

Create `tests/Unit/Rewards/PraiseSurveyRosterServiceTest.php`:

```php
<?php

namespace Tests\Unit\Rewards;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Subject;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;
use App\Services\Rewards\PraiseSurveyRosterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyRosterServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseSurveyRosterService
    {
        return app(PraiseSurveyRosterService::class);
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        return $studentId;
    }

    // load_assignments.faculty_load_id AND academic_term_id are both required with no default
    // -- discovered running this task's tests. faculty_loads also requires an academic_terms
    // row (one FacultyLoad per teacher+term, reused across every LoadAssignment for that
    // teacher in a test).
    private function facultyLoadFor(User $teacher, SchoolYear $sy): array
    {
        $term = AcademicTerm::create([
            'school_year_id' => $sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => $sy->start_date, 'end_date' => $sy->end_date, 'is_current' => true,
        ]);

        $facultyLoad = FacultyLoad::create([
            'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'academic_term_id' => $term->id,
        ]);

        return ['faculty_load_id' => $facultyLoad->id, 'academic_term_id' => $term->id];
    }

    public function test_resolve_school_year_matches_nomination_period_by_exact_name(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $type = PraiseAwardType::create(['code' => 'SY-RESOLVE-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026']);

        $resolved = $this->service()->resolveSchoolYear($nomination);

        $this->assertTrue($resolved->is($sy));
    }

    public function test_resolve_school_year_returns_null_when_no_exact_match(): void
    {
        SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $type = PraiseAwardType::create(['code' => 'SY-RESOLVE-TEST2', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY 2026']);

        $this->assertNull($this->service()->resolveSchoolYear($nomination));
    }

    public function test_suggest_student_roster_unions_students_across_all_teaching_sections(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $sectionA = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $sectionB = Section::create(['levelid' => 8, 'sectionname' => 'Ruby', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subjectA = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $subjectB = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8B', 'name' => 'Science 8 (Ruby)', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);

        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subjectA->id, 'section_id' => $sectionA->id, 'load_units' => 3]);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subjectB->id, 'section_id' => $sectionB->id, 'load_units' => 3]);

        $studentA = $this->seedStudent();
        $studentB = $this->seedStudent();
        $droppedStudent = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentA, 'school_year_id' => $sy->id, 'section_id' => $sectionA->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $studentB, 'school_year_id' => $sy->id, 'section_id' => $sectionB->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $droppedStudent, 'school_year_id' => $sy->id, 'section_id' => $sectionA->id, 'grade_level' => 8, 'status' => 'dropped', 'enrollment_date' => now()->toDateString()]);

        $roster = $this->service()->suggestStudentRoster($teacher, $sy);

        $this->assertEqualsCanonicalizing([$studentA, $studentB], $roster);
    }

    public function test_suggest_student_roster_handles_cross_section_elective_by_grade_level(): void
    {
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $elective = Subject::create(['school_year_id' => $sy->id, 'code' => 'ELEC1', 'name' => 'Robotics Elective', 'credit_units' => 2, 'lecture_hours' => 2, 'load_units' => 2, 'subject_type' => 'elective', 'grade_level' => 11, 'sessions_per_week' => 2, 'minutes_per_session' => 60, 'is_active' => true]);

        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $elective->id, 'section_id' => null, 'load_units' => 2]);

        $grade11Student = $this->seedStudent();
        $grade12Student = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $grade11Student, 'school_year_id' => $sy->id, 'section_id' => null, 'grade_level' => 11, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);
        StudentEnrollment::create(['student_id' => $grade12Student, 'school_year_id' => $sy->id, 'section_id' => null, 'grade_level' => 12, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $roster = $this->service()->suggestStudentRoster($teacher, $sy);

        $this->assertSame([$grade11Student], $roster);
    }

    public function test_add_and_remove_respondent(): void
    {
        $type = PraiseAwardType::create(['code' => 'ROSTER-ADD-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $admin = User::factory()->create();
        $studentId = $this->seedStudent();

        $roster = $this->service()->addRespondent($nomination, $criterion, ['respondent_type' => 'student', 'student_id' => $studentId], $admin);

        $this->assertDatabaseHas('praise_survey_rosters', ['id' => $roster->id, 'student_id' => $studentId, 'added_by' => $admin->id]);

        $this->service()->removeRespondent($roster);

        $this->assertDatabaseMissing('praise_survey_rosters', ['id' => $roster->id]);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyRosterServiceTest"`
Expected: FAIL — the class doesn't exist.

- [ ] **Step 3: Create `PraiseSurveyRosterService`**

Create `app/Services/Rewards/PraiseSurveyRosterService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\Registrar\StudentEnrollment;
use App\Models\User;

class PraiseSurveyRosterService
{
    public function resolveSchoolYear(PraiseNomination $nomination): ?SchoolYear
    {
        if (! $nomination->period) {
            return null;
        }

        return SchoolYear::where('name', $nomination->period)->first();
    }

    /**
     * @return int[] distinct student IDs
     */
    public function suggestStudentRoster(User $teacher, SchoolYear $schoolYear): array
    {
        $assignments = LoadAssignment::where('user_id', $teacher->id)
            ->where('school_year_id', $schoolYear->id)
            ->where('assignment_type', 'teaching')
            ->whereNotNull('subject_id')
            ->with(['subject', 'section'])
            ->get();

        $studentIds = collect();

        foreach ($assignments as $assignment) {
            $subjectType = $assignment->subject?->subject_type;
            $sectionName = (string) ($assignment->section?->sectionname ?? '');
            $isCrossSection = in_array($subjectType, ['elective', 'science_core'], true)
                || str_starts_with($sectionName, 'ELEC-')
                || str_starts_with($sectionName, 'SCI-');

            if ($isCrossSection) {
                $subjectGrade = (int) ($assignment->subject?->grade_level ?? 0);
                $grades = $subjectType === 'elective' && $subjectGrade === 0 ? [11, 12] : [$subjectGrade];
                $grades = array_filter($grades, fn ($g) => $g > 0);

                if (empty($grades)) {
                    continue;
                }

                $ids = StudentEnrollment::active()
                    ->forSchoolYear($schoolYear->id)
                    ->whereIn('grade_level', $grades)
                    ->pluck('student_id');
            } elseif ($assignment->section_id) {
                $ids = StudentEnrollment::active()
                    ->forSchoolYear($schoolYear->id)
                    ->forSection($assignment->section_id)
                    ->pluck('student_id');
            } else {
                continue;
            }

            $studentIds = $studentIds->merge($ids);
        }

        return $studentIds->unique()->values()->all();
    }

    public function addRespondent(PraiseNomination $nomination, PraiseAwardCriterion $criterion, array $data, User $addedBy): PraiseSurveyRoster
    {
        return PraiseSurveyRoster::create([
            'nomination_id' => $nomination->id,
            'criterion_id' => $criterion->id,
            'respondent_type' => $data['respondent_type'],
            'student_id' => $data['student_id'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'rater_source' => $data['rater_source'] ?? null,
            'added_by' => $addedBy->id,
        ]);
    }

    public function removeRespondent(PraiseSurveyRoster $roster): void
    {
        $roster->delete();
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyRosterServiceTest"`
Expected: all 5 tests PASS.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseSurveyRosterService.php
git add app/Services/Rewards/PraiseSurveyRosterService.php tests/Unit/Rewards/PraiseSurveyRosterServiceTest.php
git commit -m "feat(rewards): add PraiseSurveyRosterService for auto-derived and manual survey rosters"
```

---

### Task 6: `PraiseWorkflowService::recordSurveyResponse()` — record a submission and re-check completion

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php`
- Create: `tests/Feature/Rewards/PraiseSurveyResponseTest.php`

**Interfaces:**
- Consumes: `PraiseSurveyRoster` (Task 2), `PraiseScoringService::manualEntryCriteriaComplete()` (Task 4).
- Produces: `PraiseWorkflowService::recordSurveyResponse(PraiseSurveyRoster $roster, array $itemScores, ?string $remarks = null): PraiseCriterionScore`, `normalizeLikertAverage(array $itemScores): float`. Tasks 8–9's controllers call `recordSurveyResponse()` directly.

**Also fixes a real gap found while designing this task:** `RecognitionLog.actor_id` is a NOT-NULL foreign key to `users` — a student cannot be attributed there, which is not just a schema mismatch but the *correct* privacy behavior anyway (a reviewer-visible nomination history log should never name a specific student). This task makes `actor_id` nullable so a student-triggered status transition can still be logged, with no actor named.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseSurveyResponseTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyResponseTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        return $studentId;
    }

    public function test_normalize_likert_average_maps_one_to_five_scale_onto_zero_to_one_hundred(): void
    {
        $this->assertSame(0.0, $this->workflow()->normalizeLikertAverage([1, 1, 1]));
        $this->assertSame(100.0, $this->workflow()->normalizeLikertAverage([5, 5, 5]));
        $this->assertSame(50.0, $this->workflow()->normalizeLikertAverage([3, 3, 3]));
    }

    public function test_student_survey_response_creates_a_score_row_with_no_rater_id(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-RESP-TEST', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $score = $this->workflow()->recordSurveyResponse($roster, [4, 5, 4, 5, 4]);

        $this->assertNull($score->rater_id);
        $this->assertSame($studentId, $score->rater_student_id);
        $this->assertSame([4, 5, 4, 5, 4], $score->item_scores);
        $this->assertEqualsWithDelta(85.0, (float) $score->score, 0.5);
    }

    public function test_student_survey_response_can_advance_nomination_to_evaluated_with_no_named_actor_in_the_log(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-ADVANCE-TEST', 'name' => 'Teaching', 'min_evaluators' => 0]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $this->workflow()->recordSurveyResponse($roster, [5, 5, 5, 5, 5]);

        $fresh = $nomination->fresh();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $fresh->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'evaluated', 'actor_id' => null]);
    }

    public function test_staff_survey_response_logs_the_responding_user_as_actor_when_it_advances_the_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-STAFF-TEST', 'name' => 'Teaching', 'min_evaluators' => 0]);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics and Integrity', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $auh = User::factory()->create();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $auh->id, 'rater_source' => 'teacher_auh']);

        $this->workflow()->recordSurveyResponse($roster, [4, 4, 4, 4, 4]);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'evaluated', 'actor_id' => $auh->id]);
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $auh->id, 'rater_source' => 'teacher_auh']);
    }

    public function test_cannot_respond_to_a_survey_for_a_nomination_that_is_not_open_for_evaluation(): void
    {
        $type = PraiseAwardType::create(['code' => 'SURVEY-CLOSED-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Teaching Effectiveness', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);
        $studentId = $this->seedStudent();
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $studentId]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->workflow()->recordSurveyResponse($roster, [4, 4, 4, 4, 4]);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyResponseTest"`
Expected: FAIL — `recordSurveyResponse()`/`normalizeLikertAverage()` don't exist.

- [ ] **Step 3: Make `RecognitionLog.actor_id` nullable**

Add to Task 1's migration file (`database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php`) — append inside `up()`, after the `praise_survey_rosters` table creation:

```php
        DB::statement('ALTER TABLE recognition_logs MODIFY actor_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE recognition_logs DROP FOREIGN KEY recognition_logs_actor_id_foreign');
        DB::statement('ALTER TABLE recognition_logs ADD CONSTRAINT recognition_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE');
```

And to `down()`, before the `praise_criterion_scores` rollback block:

```php
        DB::statement('ALTER TABLE recognition_logs DROP FOREIGN KEY recognition_logs_actor_id_foreign');
        DB::statement('ALTER TABLE recognition_logs MODIFY actor_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE recognition_logs ADD CONSTRAINT recognition_logs_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE CASCADE');
```

Since Task 1 already ran and committed in an earlier step of this same plan's execution, re-run it: if this step is reached after Task 1's migration already executed against the dev database, create a **second** small migration instead — `database/migrations/2026_09_27_000002_make_recognition_logs_actor_id_nullable.php` — with just these three `up()` statements and their `down()` inverse, rather than editing an already-migrated file. (If executing this plan fresh in one pass, folding it into Task 1's migration as shown above is equally correct — pick whichever matches whether Task 1 has already been migrated in this worktree.)

- [ ] **Step 4: Update `PraiseCriterionScore` model's `nomination`/`RecognitionLog` model — no model change needed**

`App\Models\RecognitionLog` already casts `actor_id` as a plain nullable-safe `belongsTo` — no model changes required, only the schema.

- [ ] **Step 5: Update `PraiseWorkflowService`**

In `app/Services/Rewards/PraiseWorkflowService.php`, replace the `log()` method's signature and body:

```php
    private function log(PraiseNomination $nomination, ?User $actor, string $action, ?string $notes, string $statusSnapshot): void
    {
        RecognitionLog::create([
            'nomination_id' => $nomination->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'notes' => $notes,
            'status_snapshot' => $statusSnapshot,
        ]);
    }
```

Extract the shared advance-to-evaluated logic out of `recordEvaluation()` into a new private method, and update `recordEvaluation()`'s transaction tail to use it. Replace the end of `recordEvaluation()`'s `DB::transaction()` closure (from `$nomination->refresh();` to the closing `return $nomination->fresh();`) with:

```php
            $nomination->refresh();
            if (! $this->maybeAdvanceToEvaluated($nomination, $rater)) {
                $this->log($nomination, $rater, 'evaluation_submitted', 'Evaluation recorded; not yet complete', $nomination->status);
            }

            return $nomination->fresh();
        });
    }

    private function maybeAdvanceToEvaluated(PraiseNomination $nomination, ?User $actor): bool
    {
        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            return false;
        }

        $awardType = $nomination->awardType;
        $manualEntryReady = $this->scoring->manualEntryCriteriaComplete($nomination);

        $quorumMet = $awardType->hasRaterComposition()
            ? $this->scoring->ratersMeetingComposition($nomination)['met']
            : $this->scoring->distinctRatersWhoScoredAllCriteria($nomination) >= $awardType->min_evaluators;

        if ($quorumMet && $manualEntryReady) {
            $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED]);
            $this->log($nomination, $actor, 'evaluated', 'Quorum and required manual entries complete', PraiseNomination::STATUS_EVALUATED);

            return true;
        }

        return false;
    }

    public function recordSurveyResponse(PraiseSurveyRoster $roster, array $itemScores, ?string $remarks = null): PraiseCriterionScore
    {
        $nomination = $roster->nomination;

        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            throw ValidationException::withMessages(['status' => 'This nomination is not open for evaluation.']);
        }

        return DB::transaction(function () use ($roster, $itemScores, $remarks) {
            $score = PraiseCriterionScore::updateOrCreate(
                [
                    'nomination_id' => $roster->nomination_id,
                    'criterion_id' => $roster->criterion_id,
                    'rater_id' => $roster->respondent_type === 'user' ? $roster->user_id : null,
                    'rater_student_id' => $roster->respondent_type === 'student' ? $roster->student_id : null,
                ],
                [
                    'item_scores' => $itemScores,
                    'score' => $this->normalizeLikertAverage($itemScores),
                    'rater_source' => $roster->rater_source,
                    'remarks' => $remarks,
                ]
            );

            $nomination = $roster->nomination()->first();
            $actor = $roster->respondent_type === 'user' ? $roster->user()->first() : null;
            $this->maybeAdvanceToEvaluated($nomination, $actor);

            return $score;
        });
    }

    public function normalizeLikertAverage(array $itemScores): float
    {
        if (empty($itemScores)) {
            return 0.0;
        }

        $avg = array_sum($itemScores) / count($itemScores);

        return round((($avg - 1) / 4) * 100, 2);
```

(The last method's closing brace was already the file's closing brace before `storeDocuments()` — leave `storeDocuments()`/`log()`'s original position otherwise unchanged; only `log()`'s signature changes as shown in this step's first snippet.)

Add `use App\Models\PraiseSurveyRoster;` to the file's imports.

- [ ] **Step 6: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter='PraiseSurveyResponseTest|PraiseEvaluationTest'"`
Expected: all `PraiseSurveyResponseTest` tests PASS (5), and all existing `PraiseEvaluationTest` tests still PASS (10) — confirming the `recordEvaluation()` refactor didn't change its observable behavior.

- [ ] **Step 7: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseWorkflowService.php
git add app/Services/Rewards/PraiseWorkflowService.php tests/Feature/Rewards/PraiseSurveyResponseTest.php database/migrations/2026_09_27_000001_add_praise_phase3_survey_columns.php
git commit -m "feat(rewards): record survey responses through PraiseWorkflowService, make recognition_logs.actor_id nullable"
```

---

### Task 7: `PraiseSurveyRosterController` — HR-facing roster review and management

**Files:**
- Create: `app/Http/Controllers/Rewards/PraiseSurveyRosterController.php`
- Create: `tests/Feature/Rewards/PraiseSurveyRosterControllerTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `PraiseSurveyRosterService` (Task 5), `PraiseScoringService::rosterProgress()` (Task 4).
- Produces: `rewards.surveys.index` (GET, per-nomination survey criteria overview + suggested roster), `rewards.surveys.respondents.store` (POST, add one respondent), `rewards.survey-rosters.destroy` (DELETE, remove one respondent). Task 11's Vue page consumes these.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseSurveyRosterControllerTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyRosterControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function seedStudent(): int
    {
        $studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);

        return $studentId;
    }

    private function facultyLoadFor(User $teacher, SchoolYear $sy): array
    {
        $term = AcademicTerm::create([
            'school_year_id' => $sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => $sy->start_date, 'end_date' => $sy->end_date, 'is_current' => true,
        ]);

        $facultyLoad = FacultyLoad::create([
            'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'academic_term_id' => $term->id,
        ]);

        return ['faculty_load_id' => $facultyLoad->id, 'academic_term_id' => $term->id];
    }

    public function test_index_shows_suggested_roster_for_teaching_effectiveness(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $section = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subject = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3]);
        $studentId = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => $section->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH', 'name' => 'Teaching']);
        $criterion = $type->criteria()->create(['label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1, 'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]]]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $teacher->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026', 'status' => PraiseNomination::STATUS_SCREENED_PASS]);

        $response = $this->actingAs($hr)->get(route('rewards.surveys.index', $nomination));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('criteria.0.criterion.id', $criterion->id)
            ->where('criteria.0.suggested_student_ids.0', $studentId)
        );
    }

    public function test_ethics_criterion_is_included_with_a_student_tagged_suggested_roster(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $teacher = User::factory()->create();
        $section = Section::create(['levelid' => 8, 'sectionname' => 'Emerald', 'syid' => $sy->id, 'school_year_id' => $sy->id, 'is_active' => true]);
        $subject = Subject::create(['school_year_id' => $sy->id, 'code' => 'SCI8', 'name' => 'Science 8', 'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture', 'grade_level' => 8, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true]);
        $fl = $this->facultyLoadFor($teacher, $sy);
        LoadAssignment::create(['faculty_load_id' => $fl['faculty_load_id'], 'academic_term_id' => $fl['academic_term_id'], 'user_id' => $teacher->id, 'school_year_id' => $sy->id, 'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3]);
        $studentId = $this->seedStudent();
        StudentEnrollment::create(['student_id' => $studentId, 'school_year_id' => $sy->id, 'section_id' => $section->id, 'grade_level' => 8, 'status' => 'enrolled', 'enrollment_date' => now()->toDateString()]);

        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH-2', 'name' => 'Teaching']);
        $ethics = $type->criteria()->create(['label' => 'Ethics and Integrity', 'weight' => 5, 'sort_order' => 1, 'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry']]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $teacher->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => '2025-2026', 'status' => PraiseNomination::STATUS_SCREENED_PASS]);

        $response = $this->actingAs($hr)->get(route('rewards.surveys.index', $nomination));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('criteria.0.criterion.id', $ethics->id)
            ->where('criteria.0.suggested_student_ids.0', $studentId)
            ->where('criteria.0.suggested_rater_source', 'student')
        );
    }

    public function test_can_add_a_named_respondent(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN', 'name' => 'KaGADlingan']);
        $criterion = $type->criteria()->create(['label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1, 'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']]]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS]);
        $respondent = User::factory()->create();

        $response = $this->actingAs($hr)->post(route('rewards.surveys.respondents.store', [$nomination, $criterion]), [
            'respondent_type' => 'user', 'user_id' => $respondent->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_survey_rosters', ['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'user_id' => $respondent->id, 'added_by' => $hr->id]);
    }

    public function test_can_remove_a_respondent(): void
    {
        $hr = $this->userWithPermission('rewards.evaluate');
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN2', 'name' => 'KaGADlingan']);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => User::factory()->create()->id]);

        $response = $this->actingAs($hr)->delete(route('rewards.survey-rosters.destroy', $roster));

        $response->assertRedirect();
        $this->assertDatabaseMissing('praise_survey_rosters', ['id' => $roster->id]);
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        $staff = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN3', 'name' => 'KaGADlingan']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $response = $this->actingAs($staff)->get(route('rewards.surveys.index', $nomination));

        $response->assertForbidden();
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyRosterControllerTest"`
Expected: FAIL — routes/controller don't exist.

- [ ] **Step 3: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseSurveyRosterController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use App\Services\Rewards\PraiseScoringService;
use App\Services\Rewards\PraiseSurveyRosterService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseSurveyRosterController extends Controller
{
    public function __construct(
        private PraiseSurveyRosterService $rosterService,
        private PraiseScoringService $scoring,
    ) {
    }

    public function index(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $praiseNomination->loadMissing(['awardType.criteria', 'nominee']);
        $schoolYear = $this->rosterService->resolveSchoolYear($praiseNomination);

        // Every manual_entry criterion needs roster management here -- not just the ones
        // carrying a participation_rule. Ethics has none (its completeness check is the
        // unchanged Phase 2 "both sources present" rule) but its roster (both the student
        // side and the teacher/AUH side) is still curated on this same page.
        $criteria = $praiseNomination->awardType->criteria
            ->filter(fn ($c) => $c->entryMode() === 'manual_entry')
            ->map(function (PraiseAwardCriterion $criterion) use ($praiseNomination, $schoolYear) {
                $roster = PraiseSurveyRoster::where('nomination_id', $praiseNomination->id)
                    ->where('criterion_id', $criterion->id)
                    ->with(['student', 'user'])
                    ->get();

                // Auto-derive applies to Teaching Effectiveness (untagged) and to Ethics'
                // student side specifically (tagged 'student' so an added row lands on the
                // right side of the 60/40 blend) -- both draw from the same nominee+school
                // year student population per spec §5.2. Ethics' teacher/AUH side and every
                // KaGADlingan criterion have no derivable pool and are always added manually.
                $suggested = [];
                $suggestedRaterSource = null;
                $isTeachingEffectiveness = $criterion->label === 'Teaching Effectiveness';
                $isEthics = $criterion->scoringMethod() === 'weighted_source_average';

                if (($isTeachingEffectiveness || $isEthics) && $schoolYear && $praiseNomination->nominee) {
                    $suggested = $this->rosterService->suggestStudentRoster($praiseNomination->nominee, $schoolYear);
                    $suggestedRaterSource = $isEthics ? 'student' : null;
                }

                return [
                    'criterion' => $criterion,
                    'roster' => $roster,
                    'progress' => $this->scoring->rosterProgress($praiseNomination, $criterion),
                    'suggested_student_ids' => $suggested,
                    'suggested_rater_source' => $suggestedRaterSource,
                ];
            })
            ->values();

        return Inertia::render('Rewards/Surveys/Index', [
            'nomination' => $praiseNomination,
            'criteria' => $criteria,
            'school_year_resolved' => (bool) $schoolYear,
        ]);
    }

    public function storeRespondent(Request $request, PraiseNomination $praiseNomination, PraiseAwardCriterion $criterion)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'respondent_type' => 'required|in:student,user',
            'student_id' => 'required_if:respondent_type,student|nullable|integer',
            'user_id' => 'required_if:respondent_type,user|nullable|exists:users,id',
            'rater_source' => 'nullable|string|max:100',
        ]);

        $this->rosterService->addRespondent($praiseNomination, $criterion, $data, $request->user());

        return back()->with('success', 'Respondent added.');
    }

    public function destroyRespondent(PraiseSurveyRoster $praiseSurveyRoster)
    {
        $this->authorize('rewards.evaluate');

        $this->rosterService->removeRespondent($praiseSurveyRoster);

        return back()->with('success', 'Respondent removed.');
    }
}
```

- [ ] **Step 4: Add routes**

In `routes/web.php`, inside the `rewards.` prefix group, immediately after the `Evaluation Panel` section:

```php
    // ── Survey Rosters (Phase 3) ──────────────────────────────────────────────
    Route::get('/nominations/{praiseNomination}/surveys', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'index'])
        ->name('surveys.index');
    Route::post('/nominations/{praiseNomination}/surveys/{criterion}/respondents', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'storeRespondent'])
        ->name('surveys.respondents.store');
    Route::delete('/survey-rosters/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\PraiseSurveyRosterController::class, 'destroyRespondent'])
        ->name('survey-rosters.destroy');
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyRosterControllerTest"`
Expected: all 5 tests PASS.

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseSurveyRosterController.php
git add app/Http/Controllers/Rewards/PraiseSurveyRosterController.php tests/Feature/Rewards/PraiseSurveyRosterControllerTest.php routes/web.php
git commit -m "feat(rewards): add HR-facing survey roster review and management controller"
```

---

### Task 8: Student Portal survey controller

**Files:**
- Create: `app/Http/Controllers/StudentPortal/PraiseSurveyController.php`
- Create: `tests/Feature/StudentPortal/PraiseSurveyControllerTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `PraiseWorkflowService::recordSurveyResponse()` (Task 6), `PraiseSurveyRoster::questionsAudience()` (Task 2).
- Produces: `student-portal.praise-surveys.index` (GET, list pending), `student-portal.praise-surveys.show` (GET, one survey's form), `student-portal.praise-surveys.submit` (POST). No later task depends on these — this is a leaf.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/StudentPortal/PraiseSurveyControllerTest.php`:

```php
<?php

namespace Tests\Feature\StudentPortal;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PraiseSurveyControllerTest extends TestCase
{
    use RefreshDatabase;

    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->studentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $this->studentId, 'pisaysystemID' => "PS{$this->studentId}", 'firstname' => 'Test', 'lastname' => 'Student']);
        session(['student_pisaysystemID' => "PS{$this->studentId}"]);
    }

    private function pendingRoster(): array
    {
        $type = PraiseAwardType::create(['code' => 'OUTSTANDING-L2-TEACH', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $criterion = $type->criteria()->create([
            'label' => 'Teaching Effectiveness', 'weight' => 15, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'percentage', 'value' => 10]],
        ]);
        foreach (['Explains lessons clearly', 'Is well-prepared for class', 'Is approachable for questions', 'Gives fair assessments', 'Manages class time well'] as $i => $label) {
            PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => $label, 'audience' => 'student', 'sort_order' => $i + 1]);
        }
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $roster = PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'student', 'student_id' => $this->studentId]);

        return [$roster, $criterion, $nomination];
    }

    public function test_requires_a_student_portal_session(): void
    {
        session()->forget('student_pisaysystemID');

        $response = $this->get(route('student-portal.praise-surveys.index'));

        $response->assertRedirect(route('student-portal.login'));
    }

    public function test_index_lists_only_this_students_pending_surveys(): void
    {
        [$roster] = $this->pendingRoster();
        $otherStudentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $otherStudentId, 'pisaysystemID' => "PS{$otherStudentId}", 'firstname' => 'Other', 'lastname' => 'Student']);
        PraiseSurveyRoster::create(['nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'respondent_type' => 'student', 'student_id' => $otherStudentId]);

        $response = $this->get(route('student-portal.praise-surveys.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('surveys', 1)->where('surveys.0.id', $roster->id));
    }

    public function test_show_returns_the_correct_audience_questions(): void
    {
        [$roster, $criterion] = $this->pendingRoster();

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('questions', 5));
    }

    public function test_cannot_view_another_students_survey(): void
    {
        [$roster] = $this->pendingRoster();
        $otherStudentId = random_int(1000000, 9999999);
        DB::table('students')->insert(['id' => $otherStudentId, 'pisaysystemID' => "PS{$otherStudentId}", 'firstname' => 'Other', 'lastname' => 'Student']);
        session(['student_pisaysystemID' => "PS{$otherStudentId}"]);

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertNotFound();
    }

    public function test_submit_records_a_response_and_removes_it_from_pending(): void
    {
        [$roster] = $this->pendingRoster();

        $response = $this->post(route('student-portal.praise-surveys.submit', $roster), [
            'item_scores' => [4, 5, 4, 5, 4],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_criterion_scores', [
            'nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'rater_student_id' => $this->studentId,
        ]);

        $index = $this->get(route('student-portal.praise-surveys.index'));
        $index->assertInertia(fn ($page) => $page->has('surveys', 0));
    }

    public function test_cannot_submit_twice(): void
    {
        [$roster] = $this->pendingRoster();
        $this->post(route('student-portal.praise-surveys.submit', $roster), ['item_scores' => [4, 4, 4, 4, 4]]);

        $response = $this->get(route('student-portal.praise-surveys.show', $roster));

        $response->assertNotFound();
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyControllerTest"`
Expected: FAIL — routes/controller don't exist.

- [ ] **Step 3: Create the controller**

Create `app/Http/Controllers/StudentPortal/PraiseSurveyController.php`:

```php
<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\Student;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class PraiseSurveyController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    private function currentStudent(): Student
    {
        return Student::where('pisaysystemID', session('student_pisaysystemID'))->firstOrFail();
    }

    public function index()
    {
        $student = $this->currentStudent();

        $surveys = PraiseSurveyRoster::where('respondent_type', 'student')
            ->where('student_id', $student->id)
            ->with('criterion.awardType')
            ->get()
            ->reject(fn ($roster) => $roster->hasResponded())
            ->values();

        return Inertia::render('StudentPortal/PraiseSurveys/Index', ['surveys' => $surveys]);
    }

    private function findOwnPendingRoster(int $rosterId): PraiseSurveyRoster
    {
        $student = $this->currentStudent();

        $roster = PraiseSurveyRoster::where('id', $rosterId)
            ->where('respondent_type', 'student')
            ->where('student_id', $student->id)
            ->with('criterion.awardType')
            ->first();

        abort_if(! $roster || $roster->hasResponded(), Response::HTTP_NOT_FOUND);

        return $roster;
    }

    public function show(int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($praiseSurveyRoster);

        $questions = PraiseSurveyQuestion::where('criterion_id', $roster->criterion_id)
            ->where('audience', $roster->questionsAudience())
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('StudentPortal/PraiseSurveys/Show', ['roster' => $roster, 'questions' => $questions]);
    }

    public function submit(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($praiseSurveyRoster);

        $data = $request->validate([
            'item_scores' => 'required|array|min:1',
            'item_scores.*' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $this->workflow->recordSurveyResponse($roster, $data['item_scores'], $data['remarks'] ?? null);

        return redirect()->route('student-portal.praise-surveys.index')->with('success', 'Thank you for completing this survey.');
    }
}
```

- [ ] **Step 4: Add routes**

In `routes/web.php`, inside the Student Portal's `Route::middleware('student.portal')->group(...)` block, after the `sos.trigger` route:

```php
        Route::get('/praise-surveys', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'index'])->name('praise-surveys.index');
        Route::get('/praise-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'show'])->name('praise-surveys.show');
        Route::post('/praise-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\StudentPortal\PraiseSurveyController::class, 'submit'])->name('praise-surveys.submit');
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSurveyControllerTest"`
Expected: all 6 tests PASS.

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Http/Controllers/StudentPortal/PraiseSurveyController.php
git add app/Http/Controllers/StudentPortal/PraiseSurveyController.php tests/Feature/StudentPortal/PraiseSurveyControllerTest.php routes/web.php
git commit -m "feat(rewards): add Student Portal PRAISE survey listing and submission"
```

---

### Task 9: Staff "My PRAISE Surveys" controller

**Files:**
- Create: `app/Http/Controllers/Rewards/MySurveysController.php`
- Create: `tests/Feature/Rewards/MySurveysControllerTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `PraiseWorkflowService::recordSurveyResponse()` (Task 6).
- Produces: `rewards.my-surveys.index`, `rewards.my-surveys.show`, `rewards.my-surveys.submit`. Leaf task.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/MySurveysControllerTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MySurveysControllerTest extends TestCase
{
    use RefreshDatabase;

    private function pendingRoster(User $respondent): PraiseSurveyRoster
    {
        $type = PraiseAwardType::create(['code' => 'KAGADLINGAN-' . uniqid(), 'name' => 'KaGADlingan', 'min_evaluators' => 1]);
        $criterion = $type->criteria()->create([
            'label' => 'Relevance to GAD Mandate', 'weight' => 100, 'sort_order' => 1,
            'sub_criteria' => ['entry_mode' => 'manual_entry', 'participation_rule' => ['type' => 'all_respondents']],
        ]);
        foreach (range(1, 5) as $i) {
            PraiseSurveyQuestion::create(['criterion_id' => $criterion->id, 'label' => "Q{$i}", 'sort_order' => $i]);
        }
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        return PraiseSurveyRoster::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'respondent_type' => 'user', 'user_id' => $respondent->id]);
    }

    public function test_index_lists_only_this_users_pending_surveys(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster($me);
        $this->pendingRoster(User::factory()->create());

        $response = $this->actingAs($me)->get(route('rewards.my-surveys.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('surveys', 1)->where('surveys.0.id', $roster->id));
    }

    public function test_cannot_view_another_users_survey(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster(User::factory()->create());

        $response = $this->actingAs($me)->get(route('rewards.my-surveys.show', $roster));

        $response->assertNotFound();
    }

    public function test_submit_records_a_response(): void
    {
        $me = User::factory()->create();
        $roster = $this->pendingRoster($me);

        $response = $this->actingAs($me)->post(route('rewards.my-surveys.submit', $roster), ['item_scores' => [5, 5, 5, 5, 5]]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $roster->nomination_id, 'criterion_id' => $roster->criterion_id, 'rater_id' => $me->id]);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=MySurveysControllerTest"`
Expected: FAIL — routes/controller don't exist.

- [ ] **Step 3: Create the controller**

Create `app/Http/Controllers/Rewards/MySurveysController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseSurveyQuestion;
use App\Models\PraiseSurveyRoster;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MySurveysController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index(Request $request)
    {
        $surveys = PraiseSurveyRoster::where('respondent_type', 'user')
            ->where('user_id', $request->user()->id)
            ->with('criterion.awardType')
            ->get()
            ->reject(fn ($roster) => $roster->hasResponded())
            ->values();

        return Inertia::render('Rewards/MySurveys/Index', ['surveys' => $surveys]);
    }

    private function findOwnPendingRoster(Request $request, int $rosterId): PraiseSurveyRoster
    {
        $roster = PraiseSurveyRoster::where('id', $rosterId)
            ->where('respondent_type', 'user')
            ->where('user_id', $request->user()->id)
            ->with('criterion.awardType')
            ->first();

        abort_if(! $roster || $roster->hasResponded(), Response::HTTP_NOT_FOUND);

        return $roster;
    }

    public function show(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($request, $praiseSurveyRoster);

        $questions = PraiseSurveyQuestion::where('criterion_id', $roster->criterion_id)
            ->where('audience', $roster->questionsAudience())
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('Rewards/MySurveys/Show', ['roster' => $roster, 'questions' => $questions]);
    }

    public function submit(Request $request, int $praiseSurveyRoster)
    {
        $roster = $this->findOwnPendingRoster($request, $praiseSurveyRoster);

        $data = $request->validate([
            'item_scores' => 'required|array|min:1',
            'item_scores.*' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:2000',
        ]);

        $this->workflow->recordSurveyResponse($roster, $data['item_scores'], $data['remarks'] ?? null);

        return redirect()->route('rewards.my-surveys.index')->with('success', 'Survey submitted.');
    }
}
```

- [ ] **Step 4: Add routes**

In `routes/web.php`, inside the `rewards.` prefix group, immediately after Task 7's survey-roster routes:

```php
    // ── My Surveys (staff respondents) ────────────────────────────────────────
    Route::get('/my-surveys', [\App\Http\Controllers\Rewards\MySurveysController::class, 'index'])->name('my-surveys.index');
    Route::get('/my-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\MySurveysController::class, 'show'])->name('my-surveys.show');
    Route::post('/my-surveys/{praiseSurveyRoster}', [\App\Http\Controllers\Rewards\MySurveysController::class, 'submit'])->name('my-surveys.submit');
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=MySurveysControllerTest"`
Expected: all 3 tests PASS.

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/MySurveysController.php
git add app/Http/Controllers/Rewards/MySurveysController.php tests/Feature/Rewards/MySurveysControllerTest.php routes/web.php
git commit -m "feat(rewards): add staff-facing My PRAISE Surveys listing and submission"
```

---

### Task 10: Close the privacy gap in `PraiseNominationController::show()`

**Files:**
- Modify: `app/Http/Controllers/Rewards/PraiseNominationController.php`
- Modify: `tests/Feature/Rewards/PraiseNominationTest.php`

**Interfaces:**
- Consumes: `praise_criterion_scores.rater_student_id` (Task 1).
- Produces: nothing consumed by later tasks — this is the privacy-boundary enforcement point named in the spec and in this plan's Global Constraints.

`PraiseNominationController::show()` eager-loads `criterionScores.rater` and sends the entire nomination object as an Inertia prop. Once student-sourced rows exist (Task 1 onward), that payload would include a student's `rater_student_id` and raw `item_scores` verbatim — nobody's `Show.vue` template currently renders it, but the raw JSON reaching the browser is not fixed by an unused template: it must never be sent at all.

- [ ] **Step 1: Write the failing test**

Add to `tests/Feature/Rewards/PraiseNominationTest.php`:

```php
    public function test_show_never_exposes_a_students_individual_survey_score(): void
    {
        $viewer = $this->userWithPermission('rewards.view', 'HR');
        $type = PraiseAwardType::create(['code' => 'PRIVACY-TEST', 'name' => 'Teaching']);
        $criterion = $type->criteria()->create(['label' => 'Teaching Effectiveness', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);
        $studentId = random_int(1000000, 9999999);
        \Illuminate\Support\Facades\DB::table('students')->insert(['id' => $studentId, 'pisaysystemID' => "PS{$studentId}", 'firstname' => 'Priv', 'lastname' => 'Student']);
        \App\Models\PraiseCriterionScore::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id,
            'rater_student_id' => $studentId, 'score' => 90, 'item_scores' => [5, 5, 5, 5, 4],
        ]);

        $response = $this->actingAs($viewer)->get(route('rewards.nominations.show', $nomination));

        $response->assertOk();
        $response->assertInertia(function ($page) use ($studentId) {
            $json = json_encode($page->toArray());
            $this->assertStringNotContainsString((string) $studentId, $json);
            $this->assertStringNotContainsString('rater_student_id', $json);
        });
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: the new test FAILS — `criterion_scores` in the Inertia payload currently includes the student-sourced row verbatim (`rater_student_id` and the raw `item_scores` array both appear in the serialized JSON).

- [ ] **Step 3: Strip student-sourced rows before rendering**

Replace `PraiseNominationController::show()`:

```php
    public function show(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $praiseNomination->load([
            'awardType.criteria', 'nominee', 'nominator',
            'criterionScores.criterion', 'criterionScores.rater',
            'reward', 'logs.actor',
        ]);

        // Never expose an individual student's survey score/comment to a reviewer -- only
        // the aggregate (criterion_averages/weighted_total below) reflects survey-collected
        // criteria. Staff-sourced rows (rater_id set) are unaffected and remain fully
        // attributed, matching how committee scoring has always displayed.
        $praiseNomination->setRelation(
            'criterionScores',
            $praiseNomination->criterionScores->whereNull('rater_student_id')->values()
        );

        $scoring = app(\App\Services\Rewards\PraiseScoringService::class);
        $praiseNomination->criterion_averages = $scoring->criterionAverages($praiseNomination);
        $praiseNomination->weighted_total = $praiseNomination->awardType->scoring_mode === 'scored'
            ? $scoring->weightedTotal($praiseNomination)
            : null;

        return Inertia::render('Rewards/Nominations/Show', ['nomination' => $praiseNomination]);
    }
```

Note: `criterion_averages`/`weighted_total` are computed from `$scoring->criterionAverages($praiseNomination)`, which queries `$nomination->criterionScores()` **fresh from the database** (a new query, not the in-memory relation just filtered above) — so the aggregate figures still correctly include student-sourced scores in their average/weighted total. Only the *raw per-row listing* sent to the frontend is filtered; the aggregate math is untouched and already correct.

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: all tests PASS, including the new privacy test.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseNominationController.php
git add app/Http/Controllers/Rewards/PraiseNominationController.php tests/Feature/Rewards/PraiseNominationTest.php
git commit -m "fix(rewards): never expose a student's individual survey score in the nomination Show payload"
```

---

### Task 11: Frontend — HR survey roster review page

No backend tests apply to this task. Verify by reading the component logic carefully against Task 7's controller props.

**Files:**
- Create: `resources/js/Pages/Rewards/Surveys/Index.vue`
- Modify: `resources/js/Pages/Rewards/Nominations/Show.vue` (add a link to the survey roster page when the award type has survey-collected criteria)

**Interfaces:**
- Consumes: Task 7's `rewards.surveys.index`/`rewards.surveys.respondents.store`/`rewards.survey-rosters.destroy` routes and their exact prop shapes.

- [ ] **Step 1: Create `resources/js/Pages/Rewards/Surveys/Index.vue`**

```vue
<script setup>
import { ref } from 'vue'
import { Head, useForm, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nomination: Object, criteria: Array, school_year_resolved: Boolean })

const addForms = {}
function addForm(criterionId) {
  if (!addForms[criterionId]) {
    addForms[criterionId] = useForm({ respondent_type: 'user', student_id: '', user_id: '', rater_source: '' })
  }
  return addForms[criterionId]
}

function addRespondent(criterionId) {
  addForm(criterionId).post(route('rewards.surveys.respondents.store', [props.nomination.id, criterionId]), {
    preserveScroll: true,
    onSuccess: () => { addForm(criterionId).reset() },
  })
}

function addSuggested(criterionId, studentId, raterSource) {
  useForm({ respondent_type: 'student', student_id: studentId, rater_source: raterSource }).post(
    route('rewards.surveys.respondents.store', [props.nomination.id, criterionId]),
    { preserveScroll: true }
  )
}

function removeRespondent(rosterId) {
  router.delete(route('rewards.survey-rosters.destroy', rosterId), { preserveScroll: true })
}
</script>

<template>
  <Head title="Survey Rosters" />
  <AdminLayout title="PRAISE Survey Rosters">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-6">
      <h1 class="text-xl font-semibold text-slate-800">Survey Rosters — {{ nomination.award_type.name }}</h1>

      <div v-for="entry in criteria" :key="entry.criterion.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="flex items-center justify-between mb-3">
          <h2 class="text-sm font-semibold text-slate-700">{{ entry.criterion.label }}</h2>
          <span class="text-xs text-slate-500">{{ entry.progress.responded }}/{{ entry.progress.total }} responded</span>
        </div>

        <div v-if="entry.suggested_student_ids.length" class="mb-4 bg-slate-50 rounded p-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Suggested roster ({{ entry.suggested_student_ids.length }} students)</p>
          <button
            v-for="sid in entry.suggested_student_ids.filter(id => !entry.roster.some(r => r.student_id === id))"
            :key="sid"
            type="button"
            @click="addSuggested(entry.criterion.id, sid, entry.suggested_rater_source)"
            class="text-xs bg-white border border-slate-200 rounded px-2 py-1 mr-1 mb-1 hover:bg-indigo-50"
          >
            + Student #{{ sid }}
          </button>
        </div>

        <ul class="text-sm text-slate-600 space-y-1 mb-3">
          <li v-for="row in entry.roster" :key="row.id" class="flex items-center justify-between">
            <span>
              <span v-if="row.respondent_type === 'student'">Student #{{ row.student_id }}</span>
              <span v-else>{{ row.user?.name }}<template v-if="row.rater_source"> ({{ row.rater_source.replace('_', ' ') }})</template></span>
            </span>
            <button type="button" @click="removeRespondent(row.id)" class="text-slate-400 hover:text-red-600 text-xs">Remove</button>
          </li>
        </ul>

        <div class="flex gap-2 border-t border-slate-100 pt-3">
          <input v-model.number="addForm(entry.criterion.id).user_id" type="number" placeholder="User ID" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-28" />
          <input v-model="addForm(entry.criterion.id).rater_source" placeholder="rater_source (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-40" />
          <button type="button" @click="addRespondent(entry.criterion.id)" class="bg-indigo-600 hover:bg-indigo-700 text-white px-3 py-2 rounded-lg text-sm font-medium">Add User</button>
        </div>
      </div>

      <p v-if="!criteria.length" class="text-sm text-slate-500">This award type has no survey-collected criteria.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Link from the nomination Show page**

In `resources/js/Pages/Rewards/Nominations/Show.vue`, add near the existing "Download PDF" link:

```vue
        <a :href="route('rewards.surveys.index', nomination.id)" class="inline-block mt-3 ml-4 text-sm text-indigo-600 hover:text-indigo-700 font-medium">
          Manage Survey Rosters
        </a>
```

- [ ] **Step 3: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase3-survey-collection && npm run build 2>&1 | tail -40` (real `npm`/`node` on the host, per Phase 2's precedent — the `php` container has no npm; run `npm install --no-audit --no-fund` first if `node_modules` isn't present in this worktree, and `git checkout -- package-lock.json` afterward if the install touches its `name` field, same as Phase 2).
Expected: clean build.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Rewards/Surveys/Index.vue resources/js/Pages/Rewards/Nominations/Show.vue
git commit -m "feat(rewards): add HR survey roster review page"
```

---

### Task 12: Frontend — Student Portal survey pages

No backend tests apply. Verify by reading against Task 8's controller prop shapes.

**Files:**
- Create: `resources/js/Pages/StudentPortal/PraiseSurveys/Index.vue`
- Create: `resources/js/Pages/StudentPortal/PraiseSurveys/Show.vue`

**Interfaces:**
- Consumes: Task 8's `student-portal.praise-surveys.index`/`.show`/`.submit` routes.

- [ ] **Step 1: Create `Index.vue`**

```vue
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'

defineProps({ surveys: Array })
</script>

<template>
  <Head title="PRAISE Surveys" />
  <StudentPortalLayout title="PRAISE Surveys">
    <div class="max-w-lg mx-auto py-6 px-4 space-y-4">
      <h1 class="text-lg font-semibold text-slate-800">Pending Surveys</h1>
      <p class="text-sm text-slate-500">Your responses are confidential -- only the overall average is ever shown to reviewers, never your individual answers.</p>

      <Link
        v-for="s in surveys"
        :key="s.id"
        :href="route('student-portal.praise-surveys.show', s.id)"
        class="block bg-white rounded-lg border border-slate-200 p-4 hover:border-indigo-300"
      >
        <div class="font-medium text-slate-800">{{ s.criterion.label }}</div>
        <div class="text-xs text-slate-500">{{ s.criterion.award_type.name }}</div>
      </Link>

      <p v-if="!surveys.length" class="text-sm text-slate-500">No pending surveys right now.</p>
    </div>
  </StudentPortalLayout>
</template>
```

- [ ] **Step 2: Create `Show.vue`**

```vue
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'

const props = defineProps({ roster: Object, questions: Array })

const form = useForm({
  item_scores: props.questions.map(() => null),
  remarks: '',
})

function submit() {
  form.post(route('student-portal.praise-surveys.submit', props.roster.id))
}
</script>

<template>
  <Head title="Complete Survey" />
  <StudentPortalLayout title="Complete Survey">
    <div class="max-w-lg mx-auto py-6 px-4">
      <h1 class="text-lg font-semibold text-slate-800 mb-1">{{ roster.criterion.label }}</h1>
      <p class="text-sm text-slate-500 mb-6">Rate each statement from 1 (strongly disagree) to 5 (strongly agree). Your answers are confidential.</p>

      <form @submit.prevent="submit" class="space-y-5 bg-white rounded-lg border border-slate-200 p-6">
        <div v-for="(q, i) in questions" :key="q.id">
          <p class="text-sm font-medium text-slate-700 mb-2">{{ q.label }}</p>
          <div class="flex gap-2">
            <button
              v-for="value in [1, 2, 3, 4, 5]"
              :key="value"
              type="button"
              @click="form.item_scores[i] = value"
              :class="['w-10 h-10 rounded-lg border text-sm font-medium', form.item_scores[i] === value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-slate-200 text-slate-600']"
            >
              {{ value }}
            </button>
          </div>
        </div>

        <div>
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Comments (optional)</label>
          <textarea v-model="form.remarks" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
        </div>

        <div v-if="Object.keys(form.errors).length" class="text-sm text-red-600 space-y-1">
          <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
        </div>

        <button
          type="submit"
          :disabled="form.processing || form.item_scores.includes(null)"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50"
        >
          Submit
        </button>
      </form>
    </div>
  </StudentPortalLayout>
</template>
```

- [ ] **Step 3: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase3-survey-collection && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/StudentPortal/PraiseSurveys
git commit -m "feat(rewards): add Student Portal PRAISE survey pages"
```

---

### Task 13: Frontend — Staff "My PRAISE Surveys" pages

No backend tests apply. Verify by reading against Task 9's controller prop shapes.

**Files:**
- Create: `resources/js/Pages/Rewards/MySurveys/Index.vue`
- Create: `resources/js/Pages/Rewards/MySurveys/Show.vue`
- Modify: `resources/js/Layouts/navigation.js` (add a "My PRAISE Surveys" link)

**Interfaces:**
- Consumes: Task 9's `rewards.my-surveys.index`/`.show`/`.submit` routes.

- [ ] **Step 1: Create `Index.vue`**

```vue
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

defineProps({ surveys: Array })
</script>

<template>
  <Head title="My PRAISE Surveys" />
  <AdminLayout title="My PRAISE Surveys">
    <div class="max-w-lg mx-auto py-6 px-4 space-y-4">
      <h1 class="text-lg font-semibold text-slate-800">Pending Surveys</h1>

      <Link
        v-for="s in surveys"
        :key="s.id"
        :href="route('rewards.my-surveys.show', s.id)"
        class="block bg-white rounded-lg border border-slate-200 p-4 hover:border-indigo-300"
      >
        <div class="font-medium text-slate-800">{{ s.criterion.label }}</div>
        <div class="text-xs text-slate-500">{{ s.criterion.award_type.name }}</div>
      </Link>

      <p v-if="!surveys.length" class="text-sm text-slate-500">No pending surveys right now.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Create `Show.vue`**

Same form pattern as Task 12's Student Portal `Show.vue`, wrapped in `AdminLayout` instead of `StudentPortalLayout` and posting to `rewards.my-surveys.submit`:

```vue
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ roster: Object, questions: Array })

const form = useForm({
  item_scores: props.questions.map(() => null),
  remarks: '',
})

function submit() {
  form.post(route('rewards.my-surveys.submit', props.roster.id))
}
</script>

<template>
  <Head title="Complete Survey" />
  <AdminLayout title="Complete Survey">
    <div class="max-w-lg mx-auto py-6 px-4">
      <h1 class="text-lg font-semibold text-slate-800 mb-1">{{ roster.criterion.label }}</h1>
      <p class="text-sm text-slate-500 mb-6">Rate each statement from 1 (strongly disagree) to 5 (strongly agree).</p>

      <form @submit.prevent="submit" class="space-y-5 bg-white rounded-lg border border-slate-200 p-6">
        <div v-for="(q, i) in questions" :key="q.id">
          <p class="text-sm font-medium text-slate-700 mb-2">{{ q.label }}</p>
          <div class="flex gap-2">
            <button
              v-for="value in [1, 2, 3, 4, 5]"
              :key="value"
              type="button"
              @click="form.item_scores[i] = value"
              :class="['w-10 h-10 rounded-lg border text-sm font-medium', form.item_scores[i] === value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white border-slate-200 text-slate-600']"
            >
              {{ value }}
            </button>
          </div>
        </div>

        <div>
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Comments (optional)</label>
          <textarea v-model="form.remarks" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
        </div>

        <div v-if="Object.keys(form.errors).length" class="text-sm text-red-600 space-y-1">
          <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
        </div>

        <button
          type="submit"
          :disabled="form.processing || form.item_scores.includes(null)"
          class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50"
        >
          Submit
        </button>
      </form>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 3: Add a sidebar link**

In `resources/js/Layouts/navigation.js`, find the existing "PRAISE Committee" entry added during Phase 2 and add a sibling entry immediately after it:

```js
  { label: 'My PRAISE Surveys', route: 'rewards.my-surveys.index', icon: ClipboardDocumentCheckIcon },
```

(Match whatever icon-import convention the existing "PRAISE Committee" entry in this file already uses — import the same way if it isn't already imported.)

- [ ] **Step 4: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase3-survey-collection && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Pages/Rewards/MySurveys resources/js/Layouts/navigation.js
git commit -m "feat(rewards): add staff-facing My PRAISE Surveys pages"
```

---

### Task 14: Full regression and finishing the branch

- [ ] **Step 1: Run the complete Praise + StudentPortal-scoped regression**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter='Praise|MySurveysController'"`
Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase3-survey-collection && OTEL_SDK_DISABLED=true php artisan test --filter=StudentPortal"`
Expected: all PASS. Investigate and fix any failure before proceeding — do not skip to Step 2 with red tests. The second run's filter is broader (all of `StudentPortal`, not just this phase's new test) since Task 8 modifies shared route-group territory (the `student.portal` middleware group) — worth confirming no pre-existing Student Portal test regressed.

- [ ] **Step 2: Frontend build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase3-survey-collection && npm run build 2>&1 | tail -40`
Expected: clean build, no errors.

- [ ] **Step 3: Invoke the finishing-a-development-branch skill**

Announce and use `superpowers:finishing-a-development-branch`. Base branch is `main`. This worktree is at `.worktrees/praise-phase3-survey-collection` (created via `git worktree add`, not under `.claude/worktrees` or a native tool — cleanup in that skill's Step 6 applies the `.worktrees/` path rule).

Given the shared primary checkout may be busy with another session's work (as it was during Phase 2's finish), prefer merging via a **temporary isolated worktree for `main`** rather than switching the shared checkout's branch — check `git worktree list` and the primary checkout's `git status`/`git branch --show-current` first, and only touch the shared checkout directly if it is confirmed idle (clean status, on `main` already, or explicitly confirmed with the user).

Present the standard 3-option menu and follow whichever the user chooses.