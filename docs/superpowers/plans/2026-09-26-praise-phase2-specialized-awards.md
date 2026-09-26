# PRAISE Phase 2 (Specialized Awards) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add the 6 specialized PRAISE award types (STI-Patents, STI-Innovations, Publication, Research Impact, Community Impact, KaGADlingan) and upgrade Outstanding Employee Level 2 (Teaching) to its full official rubric, on top of Phase 1's foundation.

**Architecture:** Additive schema (new nullable columns on the 4 existing Phase 1 tables, no new tables). A new `classification` scoring mode and award-type-scoped specialist committee seats extend `PraiseWorkflowService`/`PraiseScoringService` rather than forking them. Award-specific structured data lives in a new `praise_nominations.extra_fields` JSON column, validated per award type by a small dedicated service. Teaching Excellence's nested sub-criteria are implemented as flat leaf rows in `praise_award_criteria` (so each still has its own `criterion_id` for `praise_criterion_scores`), with the existing unused `sub_criteria` JSON column repurposed to carry each leaf's `parent_label`, `scoring_method`, and `entry_mode`.

**Tech Stack:** Laravel 12 / PHP 8.3 (container CLI) / Vue 3 `<script setup>` / Inertia.js 2 / MySQL 8.0 / mPDF 8.

**Spec:** `docs/superpowers/specs/2026-09-23-praise-phase2-specialized-awards-design.md`

## Global Constraints

- Every migration in this plan is additive (new nullable columns, or widening an enum to add a new allowed value without removing existing ones) — no destructive/expand-contract split is needed.
- All new Eloquent JSON columns (`rater_composition`, `classification_rule`, `extra_fields`, `sub_criteria` reuse) are cast to `array`.
- `Storage::disk('s3')` for any file handling; base64 JSON for uploads — unchanged from Phase 1, no new file upload surfaces are added in this phase.
- **MySQL JSON key-order gotcha (found during Task 4/5 execution):** MySQL's JSON column storage reorders object members internally (by key length, then lexicographically for ties) — it does not preserve insertion order. Any test asserting equality on a multi-key associative array read back from a JSON-cast column (`rater_composition`, `classification_rule`, `sub_criteria`, `extra_fields`) must use `assertEquals`, not `assertSame`, or the assertion is flaky/order-dependent. `assertSame` on a 2-key array can pass by coincidence if the shorter key happens to already sort first; it is not a reliable signal.
- Reuse Phase 1's test conventions exactly: `RefreshDatabase`, `userWithPermission()`/`userWithRole()` helper patterns already in each test file, `PraiseAwardType::create()` / `$type->criteria()->create()` inline fixtures (no factories exist for these models — don't add any).
- Run tests via `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=<Filter>"` from the `/Users/junlou/bugsaymis-docker` host directory. `OTEL_SDK_DISABLED=true` suppresses noisy (harmless) OpenTelemetry export-failure output in this dev environment.
- After deleting/renaming any class file, run `composer dump-autoload --optimize --ignore-platform-reqs` in the worktree before the next test run (Phase 1 lesson — not expected to be needed in this phase since no files are deleted, but watch for it).
- **Design decisions this plan locks in that the spec left implicit** (documented here so there is no ambiguity for whoever implements each task):
  1. **Sub-criteria are flat rows, not nested JSON children.** Each of Teaching Excellence's 12 sub-criteria (§6 of the spec) becomes its own `praise_award_criteria` row with `weight` = its own weight-within-100. The `sub_criteria` JSON column on that row holds `{"parent_label": "...", "scoring_method": "...", "entry_mode": "..."}` — metadata about that one leaf row, not an array of children. This lets every existing Phase 1 mechanism that operates on `awardType->criteria` (weighted totals, quorum, PDF rendering) work unchanged for the 9 sub-criteria whose `scoring_method` is the default `rater_average`.
  2. **`entry_mode` (`'committee_rated'` default, or `'manual_entry'`) is a new per-criterion concept**, needed because Teaching Excellence and KaGADlingan mix criteria scored by a rotating pool of committee raters with criteria scored once by a single authorized user entering a pre-computed value (survey average or point-lookup selection). `committee_rated` criteria count toward the existing distinct-raters quorum; `manual_entry` criteria are checked separately for completeness (see #4) and don't need multiple raters.
  3. **`rank_normalized`'s "raw total"** (spec §6.2) is defined as that nomination's **average** raw rater score for the criterion (via the existing `criterionAverages()`), not a sum — consistent with how every other scoring method in this system already treats multi-rater input.
  4. **`point_lookup`'s 1–5 point value** is normalized to a percentage of the fixed max (5, Doctorate) before being weighted: `(point_value / 5) * 100`, then combined with the criterion's weight exactly like a `rater_average` percentage would be. The value is stored as an ordinary `praise_criterion_scores.score` row (rater_id = whoever made the selection), keeping it inside the existing table rather than adding a new one.
  5. **`weighted_source_average`'s two groups** are distinguished by the new `praise_criterion_scores.rater_source` column (`'student'` / `'teacher_auh'`); the blended value is `avg(student) * 0.60 + avg(teacher_auh) * 0.40`.
  6. **KaGADlingan's "3 of 4 criteria manual-entry survey-sourced"** (spec §7): committee-rated criterion = **Effectiveness of Implementation** (25%); manual-entry = Relevance to GAD Mandate (30%), Level of Participation and Collaboration (20%), Sustainability and Institutionalization (25%).
  7. **Exact criterion labels** for STI-Patents, STI-Innovations, Publication, and KaGADlingan are not given verbatim in the spec (only weights are). This plan uses descriptive labels consistent with each award's known theme and the weight breakdown in spec §7. These are ordinary seeded data — a PRAISE-committee admin can rename them post-seed via the existing `rewards.types.update` UI without any code change, the same way any Phase 1 award type's criteria are editable today.
  8. **`min_years_employed = 2`** for all 6 new award types, matching the majority of Phase 1's award types (no qualification threshold is specified for these 6 in the spec).
  9. **Community Impact's dedicated Vue form is not built** — its `extra_fields` are genuinely distinct so it gets a dedicated sub-component (Task 14), but **KaGADlingan reuses Phase 1's existing generic nomination form path** since spec §5 gives it zero `extra_fields` (identical shape to Phase 1's simple awards) — building a byte-for-byte duplicate page for it would contradict the plan's DRY/YAGNI mandate for no functional gain.

---

### Task 1: Migration — Phase 2 schema additions

**Files:**
- Create: `database/migrations/2026_09_26_000001_add_praise_phase2_specialized_awards_columns.php`
- Modify: `tests/Feature/Rewards/PraiseSchemaTest.php`

**Interfaces:**
- Produces: `praise_committee_members.award_type_id` (nullable FK → `praise_award_types`, cascade), `praise_committee_members.specialist_role` (nullable string); `praise_award_types.scoring_mode` enum extended with `'classification'`, `praise_award_types.rater_composition` (nullable json), `praise_award_types.classification_rule` (nullable json); `praise_nominations.extra_fields` (nullable json); `praise_criterion_scores.rater_source` (nullable string). All later tasks read/write these columns directly.

- [ ] **Step 1: Write the failing schema test**

Add to `tests/Feature/Rewards/PraiseSchemaTest.php` (inside the existing class, after `test_new_praise_tables_exist_with_expected_columns`):

```php
    public function test_praise_committee_members_have_specialist_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_committee_members', ['award_type_id', 'specialist_role']));
    }

    public function test_praise_award_types_have_phase_2_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_award_types', ['rater_composition', 'classification_rule']));
    }

    public function test_scoring_mode_accepts_classification(): void
    {
        $id = DB::table('praise_award_types')->insertGetId([
            'code' => 'CLASS-SCHEMA-TEST', 'name' => 'Classification Test', 'scoring_mode' => 'classification',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_award_types', ['id' => $id, 'scoring_mode' => 'classification']);
    }

    public function test_praise_nominations_have_extra_fields_column(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_nominations', ['extra_fields']));
    }

    public function test_praise_criterion_scores_have_rater_source_column(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['rater_source']));
    }
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: the 5 new tests FAIL (columns/enum value don't exist yet); the 4 existing tests still PASS.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_09_26_000001_add_praise_phase2_specialized_awards_columns.php`:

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
        Schema::table('praise_committee_members', function (Blueprint $table) {
            $table->foreignId('award_type_id')->nullable()->after('user_id')
                ->constrained('praise_award_types')->cascadeOnDelete();
            $table->string('specialist_role')->nullable()->after('award_type_id');
        });

        DB::statement("ALTER TABLE praise_award_types MODIFY scoring_mode ENUM('scored', 'eligibility_only', 'classification') NOT NULL DEFAULT 'scored'");

        Schema::table('praise_award_types', function (Blueprint $table) {
            $table->json('rater_composition')->nullable()->after('min_evaluators');
            $table->json('classification_rule')->nullable()->after('rater_composition');
        });

        Schema::table('praise_nominations', function (Blueprint $table) {
            $table->json('extra_fields')->nullable()->after('qualification_snapshot');
        });

        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->string('rater_source')->nullable()->after('score');
        });
    }

    public function down(): void
    {
        Schema::table('praise_criterion_scores', function (Blueprint $table) {
            $table->dropColumn('rater_source');
        });

        Schema::table('praise_nominations', function (Blueprint $table) {
            $table->dropColumn('extra_fields');
        });

        Schema::table('praise_award_types', function (Blueprint $table) {
            $table->dropColumn(['rater_composition', 'classification_rule']);
        });

        DB::statement("ALTER TABLE praise_award_types MODIFY scoring_mode ENUM('scored', 'eligibility_only') NOT NULL DEFAULT 'scored'");

        Schema::table('praise_committee_members', function (Blueprint $table) {
            $table->dropForeign(['award_type_id']);
            $table->dropColumn(['award_type_id', 'specialist_role']);
        });
    }
};
```

- [ ] **Step 4: Run migration in dev, then run the tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && php artisan migrate --path=database/migrations/2026_09_26_000001_add_praise_phase2_specialized_awards_columns.php"`
Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: all 9 tests PASS (RefreshDatabase re-runs every migration for the test DB regardless of the dev-DB migrate above; the dev migrate just confirms the migration is valid SQL against real MySQL 8.0).

- [ ] **Step 5: Lint and commit**

```bash
php -l database/migrations/2026_09_26_000001_add_praise_phase2_specialized_awards_columns.php
git add database/migrations/2026_09_26_000001_add_praise_phase2_specialized_awards_columns.php tests/Feature/Rewards/PraiseSchemaTest.php
git commit -m "feat(rewards): add PRAISE Phase 2 schema columns for specialized awards"
```

---

### Task 2: Models — Phase 2 field, relation, and helper additions

**Files:**
- Modify: `app/Models/PraiseCommitteeMember.php`, `app/Models/PraiseAwardType.php`, `app/Models/PraiseNomination.php`, `app/Models/PraiseCriterionScore.php`, `app/Models/PraiseAwardCriterion.php`, `app/Models/User.php`
- Modify: `tests/Feature/Rewards/PraiseModelTest.php`

**Interfaces:**
- Consumes: Task 1's columns.
- Produces: `PraiseAwardType::SCORING_CLASSIFICATION`, `PraiseAwardType::isClassification(): bool`, `PraiseAwardType::hasRaterComposition(): bool`; `PraiseCommitteeMember::awardType()`, `PraiseCommitteeMember::activeSpecialistsFor(int $awardTypeId, ?string $specialistRole = null, ?string $date = null)`; `PraiseAwardCriterion::scoringMethod(): string`, `PraiseAwardCriterion::entryMode(): string`, `PraiseAwardCriterion::parentLabel(): ?string`; `User::isPraiseSpecialistFor(int $awardTypeId, ?string $specialistRole = null): bool`. All later tasks call these.

- [ ] **Step 1: Write the failing model tests**

Add to `tests/Feature/Rewards/PraiseModelTest.php` (add `use App\Models\PraiseAwardCriterion;` is already imported):

```php
    public function test_committee_member_can_be_scoped_to_a_specialist_seat(): void
    {
        $type = PraiseAwardType::create(['code' => 'STI-INNOVATIONS-MT', 'name' => 'STI Innovations']);
        $user = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'STI Specialist',
            'award_type_id' => $type->id, 'specialist_role' => 'end_user',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($user->isPraiseSpecialistFor($type->id, 'end_user'));
        $this->assertFalse($user->isPraiseSpecialistFor($type->id, 'tech_specialist'));
        $this->assertFalse($user->isPraiseCommitteeMember('campus'));
    }

    public function test_award_type_reports_classification_and_rater_composition(): void
    {
        $classified = PraiseAwardType::create([
            'code' => 'RESEARCH-IMPACT-MT', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher']]],
        ]);
        $composed = PraiseAwardType::create([
            'code' => 'STI-INNOVATIONS-MT2', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);

        $this->assertTrue($classified->isClassification());
        $this->assertFalse($classified->hasRaterComposition());
        $this->assertTrue($composed->hasRaterComposition());
        $this->assertFalse($composed->isClassification());
    }

    public function test_criterion_reports_scoring_method_and_entry_mode_from_sub_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MT', 'name' => 'Teaching']);
        $default = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Plain', 'weight' => 50, 'sort_order' => 1]);
        $leaf = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated'],
        ]);

        $this->assertSame('rater_average', $default->scoringMethod());
        $this->assertSame('committee_rated', $default->entryMode());
        $this->assertNull($default->parentLabel());
        $this->assertSame('rank_normalized', $leaf->scoringMethod());
        $this->assertSame('Professional and Personal Qualities', $leaf->parentLabel());
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: the 3 new tests FAIL (methods don't exist).

- [ ] **Step 3: Update `PraiseCommitteeMember.php`**

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCommitteeMember extends Model
{
    protected $fillable = [
        'user_id', 'level', 'seat', 'award_type_id', 'specialist_role',
        'is_chairperson', 'is_secretariat', 'active_from', 'active_until',
    ];

    protected $casts = [
        'is_chairperson' => 'boolean',
        'is_secretariat' => 'boolean',
        'active_from' => 'date:Y-m-d',
        'active_until' => 'date:Y-m-d',
    ];

    protected $attributes = ['level' => 'campus'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public static function activeAt(string $level, ?string $date = null)
    {
        $date ??= now()->toDateString();

        return static::where('level', $level)
            ->whereNull('award_type_id')
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });
    }

    public static function activeSpecialistsFor(int $awardTypeId, ?string $specialistRole = null, ?string $date = null)
    {
        $date ??= now()->toDateString();

        $query = static::where('award_type_id', $awardTypeId)
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });

        if ($specialistRole !== null) {
            $query->where('specialist_role', $specialistRole);
        }

        return $query;
    }
}
```

- [ ] **Step 4: Update `PraiseAwardType.php`**

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PraiseAwardType extends Model
{
    use SoftDeletes;

    public const SCORING_SCORED = 'scored';
    public const SCORING_ELIGIBILITY_ONLY = 'eligibility_only';
    public const SCORING_CLASSIFICATION = 'classification';

    protected $fillable = [
        'code', 'name', 'official_form_no', 'level', 'category', 'scoring_mode',
        'min_years_employed', 'min_vs_rating_periods', 'requires_clearance',
        'min_evaluators', 'rater_composition', 'classification_rule',
        'campus_cash_prize_max', 'campus_incentive_note',
        'is_active', 'created_by',
    ];

    protected $casts = [
        'requires_clearance' => 'boolean',
        'is_active' => 'boolean',
        'campus_cash_prize_max' => 'decimal:2',
        'rater_composition' => 'array',
        'classification_rule' => 'array',
    ];

    protected $attributes = [
        'level' => 'campus',
        'category' => 'individual',
        'scoring_mode' => self::SCORING_SCORED,
        'requires_clearance' => true,
        'min_evaluators' => 1,
        'is_active' => true,
    ];

    public function criteria()
    {
        return $this->hasMany(PraiseAwardCriterion::class, 'award_type_id')->orderBy('sort_order');
    }

    public function nominations()
    {
        return $this->hasMany(PraiseNomination::class, 'award_type_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isEligibilityOnly(): bool
    {
        return $this->scoring_mode === self::SCORING_ELIGIBILITY_ONLY;
    }

    public function isClassification(): bool
    {
        return $this->scoring_mode === self::SCORING_CLASSIFICATION;
    }

    public function hasRaterComposition(): bool
    {
        return ! empty($this->rater_composition);
    }
}
```

- [ ] **Step 5: Update `PraiseNomination.php`, `PraiseCriterionScore.php`, `PraiseAwardCriterion.php`**

`PraiseNomination.php` — change `$fillable` and `$casts`:

```php
    protected $fillable = [
        'award_type_id', 'level', 'nominee_id', 'nominated_by', 'team_members',
        'narrative_fields', 'supporting_documents', 'qualification_snapshot', 'extra_fields',
        'status', 'period', 'remarks', 'pdf_path',
    ];

    protected $casts = [
        'team_members' => 'array',
        'narrative_fields' => 'array',
        'supporting_documents' => 'array',
        'qualification_snapshot' => 'array',
        'extra_fields' => 'array',
    ];
```

`PraiseCriterionScore.php` — change `$fillable`:

```php
    protected $fillable = ['nomination_id', 'criterion_id', 'rater_id', 'score', 'remarks', 'rater_source'];
```

`PraiseAwardCriterion.php` — add three methods (file becomes):

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseAwardCriterion extends Model
{
    protected $fillable = ['award_type_id', 'label', 'description', 'weight', 'sort_order', 'sub_criteria'];

    protected $casts = [
        'weight' => 'decimal:2',
        'sub_criteria' => 'array',
    ];

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public function scores()
    {
        return $this->hasMany(PraiseCriterionScore::class, 'criterion_id');
    }

    public function scoringMethod(): string
    {
        return $this->sub_criteria['scoring_method'] ?? 'rater_average';
    }

    public function entryMode(): string
    {
        return $this->sub_criteria['entry_mode'] ?? 'committee_rated';
    }

    public function parentLabel(): ?string
    {
        return $this->sub_criteria['parent_label'] ?? null;
    }
}
```

- [ ] **Step 6: Add `User::isPraiseSpecialistFor()`**

In `app/Models/User.php`, immediately after the existing `isPraiseCommitteeChair()` method:

```php
    public function isPraiseSpecialistFor(int $awardTypeId, ?string $specialistRole = null): bool
    {
        return \App\Models\PraiseCommitteeMember::activeSpecialistsFor($awardTypeId, $specialistRole)
            ->where('user_id', $this->id)
            ->exists();
    }
```

- [ ] **Step 7: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: all tests PASS (9 total: 6 existing + 3 new).

- [ ] **Step 8: Lint and commit**

```bash
php -l app/Models/PraiseCommitteeMember.php
php -l app/Models/PraiseAwardType.php
php -l app/Models/PraiseNomination.php
php -l app/Models/PraiseCriterionScore.php
php -l app/Models/PraiseAwardCriterion.php
php -l app/Models/User.php
git add app/Models/PraiseCommitteeMember.php app/Models/PraiseAwardType.php app/Models/PraiseNomination.php app/Models/PraiseCriterionScore.php app/Models/PraiseAwardCriterion.php app/Models/User.php tests/Feature/Rewards/PraiseModelTest.php
git commit -m "feat(rewards): add Phase 2 model fields and specialist/classification helpers"
```

---

### Task 3: PraiseAwardTypeController — Phase 2 compatibility

The existing admin "Award Types" edit UI (`rewards.types.update`) validates `scoring_mode` against only 2 values and its `syncCriteria()` drops `sub_criteria` on every save. Left unfixed, the first time anyone edits a Phase 2 award type (Research Impact, Teaching Excellence, KaGADlingan) through this existing screen, Phase 2 data would be rejected or silently wiped. Fix before any Phase 2 award type is seeded.

**Files:**
- Modify: `app/Http/Controllers/Rewards/PraiseAwardTypeController.php`
- Modify: `tests/Feature/Rewards/PraiseAwardTypeControllerTest.php`

**Interfaces:**
- Consumes: `PraiseAwardType::SCORING_CLASSIFICATION` (Task 2).
- Produces: nothing new consumed by later tasks — this task only protects existing functionality.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Rewards/PraiseAwardTypeControllerTest.php`:

```php
    public function test_can_create_a_classification_award_type_with_no_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'CLASS-NEW', 'name' => 'Classification Award', 'scoring_mode' => 'classification',
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => null, 'label' => 'Qualified']]],
            'criteria' => [],
        ]);

        $response->assertRedirect();
        $type = PraiseAwardType::where('code', 'CLASS-NEW')->firstOrFail();
        $this->assertTrue($type->isClassification());
        $this->assertSame('h_index', $type->classification_rule['field']);
    }

    public function test_update_preserves_sub_criteria_metadata_on_each_criterion(): void
    {
        $admin = $this->userWithPermission('rewards.manage');
        $type = PraiseAwardType::create(['code' => 'TEACH-CT', 'name' => 'Teaching']);

        $response = $this->actingAs($admin)->patch(route('rewards.types.update', $type), [
            'code' => 'TEACH-CT', 'name' => 'Teaching', 'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'Leadership', 'weight' => 100, 'sub_criteria' => ['scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated']],
            ],
        ]);

        $response->assertRedirect();
        $criterion = $type->fresh()->criteria()->firstOrFail();
        $this->assertSame('rank_normalized', $criterion->scoringMethod());
    }

    public function test_can_set_rater_composition_on_an_award_type(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'COMP-NEW', 'name' => 'Composed Award', 'scoring_mode' => 'scored',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
            'criteria' => [['label' => 'A', 'weight' => 100]],
        ]);

        $response->assertRedirect();
        $this->assertSame(['end_user' => 2, 'tech_specialist' => 1], PraiseAwardType::where('code', 'COMP-NEW')->firstOrFail()->rater_composition);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeControllerTest"`
Expected: the 3 new tests FAIL (`scoring_mode` rejects `classification`; `sub_criteria` dropped).

- [ ] **Step 3: Update `validated()` and `syncCriteria()`**

In `app/Http/Controllers/Rewards/PraiseAwardTypeController.php`, replace the `validated()` method:

```php
    private function validated(Request $request, ?PraiseAwardType $ignoring = null): array
    {
        $data = $request->validate([
            'code' => 'required|string|max:100|unique:praise_award_types,code' . ($ignoring ? ",{$ignoring->id}" : ''),
            'name' => 'required|string|max:255',
            'official_form_no' => 'nullable|string|max:255',
            'level' => 'nullable|in:campus,system',
            'category' => 'nullable|in:individual,team',
            'scoring_mode' => 'required|in:scored,eligibility_only,classification',
            'min_years_employed' => 'nullable|integer|min:0',
            'min_vs_rating_periods' => 'nullable|integer|min:0',
            'requires_clearance' => 'boolean',
            'min_evaluators' => 'nullable|integer|min:0',
            'rater_composition' => 'nullable|array',
            'classification_rule' => 'nullable|array',
            'campus_cash_prize_max' => 'nullable|numeric|min:0',
            'campus_incentive_note' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'criteria' => 'array',
            'criteria.*.label' => 'required_with:criteria|string|max:255',
            'criteria.*.description' => 'nullable|string',
            'criteria.*.weight' => 'required_with:criteria|numeric|min:0|max:100',
            'criteria.*.sub_criteria' => 'nullable|array',
        ]);

        if ($data['scoring_mode'] === 'scored') {
            $sum = round(collect($data['criteria'] ?? [])->sum('weight'), 2);
            if ($sum !== 100.0) {
                throw ValidationException::withMessages(['criteria' => "Criteria weights must sum to 100 (currently {$sum})."]);
            }
        }

        return $data;
    }
```

And replace `syncCriteria()`:

```php
    private function syncCriteria(PraiseAwardType $type, array $criteria): void
    {
        $type->criteria()->delete();

        foreach ($criteria as $index => $criterion) {
            PraiseAwardCriterion::create([
                'award_type_id' => $type->id,
                'label' => $criterion['label'],
                'description' => $criterion['description'] ?? null,
                'weight' => $criterion['weight'],
                'sort_order' => $index + 1,
                'sub_criteria' => $criterion['sub_criteria'] ?? null,
            ]);
        }
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeControllerTest"`
Expected: all 8 tests PASS (5 existing + 3 new).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseAwardTypeController.php
git add app/Http/Controllers/Rewards/PraiseAwardTypeController.php tests/Feature/Rewards/PraiseAwardTypeControllerTest.php
git commit -m "fix(rewards): let the award-type admin UI accept classification mode, rater composition, and sub-criteria"
```

---

### Task 4: Seeder — 6 new specialized award types

**Files:**
- Modify: `database/seeders/PraiseAwardTypeSeeder.php`
- Modify: `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`

**Interfaces:**
- Consumes: Task 2's `PraiseAwardType` fillable/casts.
- Produces: award type codes `STI-PATENTS`, `STI-INNOVATIONS`, `PUBLICATION`, `RESEARCH-IMPACT`, `COMMUNITY-IMPACT`, `KAGADLINGAN` — Tasks 10–16 reference these codes directly.

- [ ] **Step 1: Write the failing tests**

In `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`, rename and update the two count assertions, then add new tests. Replace `test_seeds_exactly_ten_award_types`:

```php
    public function test_seeds_exactly_sixteen_award_types(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(16, PraiseAwardType::count());
    }
```

Replace `test_seeder_is_idempotent`'s count assertion:

```php
    public function test_seeder_is_idempotent(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(16, PraiseAwardType::count());
        $this->assertSame(3, PraiseAwardType::where('code', 'OUTSTANDING-L1')->firstOrFail()->criteria()->count());
    }
```

Append new tests at the end of the class:

```php
    public function test_research_impact_is_a_classification_award_with_no_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'RESEARCH-IMPACT')->firstOrFail();
        $this->assertTrue($type->isClassification());
        $this->assertSame(0, $type->criteria()->count());
        $this->assertSame('h_index', $type->classification_rule['field']);
        $this->assertCount(3, $type->classification_rule['bands']);
    }

    public function test_sti_innovations_has_exact_rater_composition(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'STI-INNOVATIONS')->firstOrFail();
        $this->assertSame(['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1], $type->rater_composition);
    }

    public function test_community_impact_weights_are_normalized_to_sum_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'COMMUNITY-IMPACT')->firstOrFail();
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
        $this->assertSame(['community_impact_rater' => 3], $type->rater_composition);
    }

    public function test_kagadlingan_has_three_manual_entry_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'KAGADLINGAN')->firstOrFail();
        $manualEntryCount = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry')->count();
        $this->assertSame(3, $manualEntryCount);
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_sti_patents_and_publication_are_simple_general_committee_awards(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        foreach (['STI-PATENTS', 'PUBLICATION'] as $code) {
            $type = PraiseAwardType::where('code', $code)->firstOrFail();
            $this->assertSame(PraiseAwardType::SCORING_SCORED, $type->scoring_mode);
            $this->assertFalse($type->hasRaterComposition());
            $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
        }
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeSeederTest"`
Expected: FAIL — count is still 10, new award types don't exist.

- [ ] **Step 3: Add the 6 new definitions**

In `database/seeders/PraiseAwardTypeSeeder.php`, append to the array returned by `definitions()`, immediately after the `TOP-RATED-TEACHER` entry and before the closing `];`:

```php
            [
                'code' => 'STI-PATENTS',
                'name' => 'STI Patents, Utility Models, and Industrial Designs Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part I)',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significance and Novelty of the Invention', 'weight' => 50],
                    ['label' => 'Impact and Practical Application', 'weight' => 50],
                ],
            ],
            [
                'code' => 'STI-INNOVATIONS',
                'name' => 'STI Innovations Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part II)',
                'min_years_employed' => 2,
                'min_evaluators' => 5,
                'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Innovativeness and Originality', 'weight' => 40],
                    ['label' => 'Efficiency and Cost-effectiveness', 'weight' => 25],
                    ['label' => 'Applicability and Sustainability of Use', 'weight' => 20],
                    ['label' => 'Extent of Adoption/Utilization', 'weight' => 15],
                ],
            ],
            [
                'code' => 'PUBLICATION',
                'name' => 'Publication Award',
                'official_form_no' => 'PRAISE Nomination Form 7 (Part III)',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Quality and Rigor of Research', 'weight' => 50],
                    ['label' => 'Relevance and Impact of Publication', 'weight' => 50],
                ],
            ],
            [
                'code' => 'RESEARCH-IMPACT',
                'name' => 'Sinagtala Research Impact Award',
                'official_form_no' => 'PRAISE Nomination Form 8 (Part I)',
                'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
                'min_years_employed' => 2,
                'min_evaluators' => 0,
                'classification_rule' => [
                    'field' => 'h_index',
                    'bands' => [
                        ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                        ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                        ['min' => 10, 'max' => null, 'label' => 'Distinguished Researcher'],
                    ],
                ],
                'campus_incentive_note' => 'Certificate or plaque, tiered by classification',
                'criteria' => [],
            ],
            [
                'code' => 'COMMUNITY-IMPACT',
                'name' => 'Sinagtala Community Impact Award',
                'official_form_no' => 'PRAISE Nomination Form 8 (Part II)',
                'min_years_employed' => 2,
                'min_evaluators' => 3,
                'rater_composition' => ['community_impact_rater' => 3],
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Impact and Sustainability', 'weight' => 44.44],
                    ['label' => 'Collaboration and Resource Efficiency', 'weight' => 22.22],
                    ['label' => 'Scope, Duration, and Alignment', 'weight' => 16.67],
                    ['label' => 'Ethical Standards', 'weight' => 16.67],
                ],
            ],
            [
                'code' => 'KAGADLINGAN',
                'name' => 'KaGADlingan Award',
                'official_form_no' => 'PRAISE Nomination Form 12',
                'min_years_employed' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Relevance to GAD Mandate', 'weight' => 30, 'sub_criteria' => ['entry_mode' => 'manual_entry']],
                    ['label' => 'Effectiveness of Implementation', 'weight' => 25],
                    ['label' => 'Level of Participation and Collaboration', 'weight' => 20, 'sub_criteria' => ['entry_mode' => 'manual_entry']],
                    ['label' => 'Sustainability and Institutionalization', 'weight' => 25, 'sub_criteria' => ['entry_mode' => 'manual_entry']],
                ],
            ],
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeSeederTest"`
Expected: all 10 tests PASS (5 original, minus the 2 renamed/updated, plus 5 new — 4 pre-existing untouched + 2 renamed + 5 new — i.e. 10 total, since `test_scored_award_types_criteria_weights_sum_to_one_hundred`, `test_eligibility_only_award_types_have_no_criteria`, `test_best_org_unit_is_a_team_award`, and `test_teaching_level_2_requires_five_years` are unmodified and still pass unchanged).

- [ ] **Step 5: Lint and commit**

```bash
php -l database/seeders/PraiseAwardTypeSeeder.php
git add database/seeders/PraiseAwardTypeSeeder.php tests/Feature/Rewards/PraiseAwardTypeSeederTest.php
git commit -m "feat(rewards): seed the 6 specialized PRAISE award types"
```

---

### Task 5: Seeder — Teaching Excellence full rubric upgrade

**Files:**
- Modify: `database/seeders/PraiseAwardTypeSeeder.php`
- Modify: `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`

**Interfaces:**
- Consumes: Task 2's `PraiseAwardCriterion::scoringMethod()`/`entryMode()`.
- Produces: `OUTSTANDING-L2-TEACH` now has 12 leaf criteria — Tasks 6–9's scoring service methods and Task 16's evaluation-panel display are built and tested against this exact shape.

- [ ] **Step 1: Write the failing tests**

Append to `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`:

```php
    public function test_teaching_excellence_has_twelve_leaf_criteria_summing_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $this->assertSame(12, $type->criteria()->count());
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_teaching_excellence_scoring_methods_match_the_rubric(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $methods = $type->criteria->pluck(null, 'label')->map(fn ($c) => $c->scoringMethod());

        $this->assertSame('weighted_source_average', $methods['Ethics and Integrity']);
        $this->assertSame('point_lookup', $methods['Level of Education']);
        $this->assertSame('rank_normalized', $methods['Leadership']);
        $this->assertSame('rater_average', $methods['Teaching Innovations']);
    }

    public function test_teaching_excellence_has_three_manual_entry_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $type = PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->firstOrFail();
        $manualEntryLabels = $type->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry')->pluck('label')->sort()->values();

        $this->assertSame(['Ethics and Integrity', 'Level of Education', 'Teaching Effectiveness'], $manualEntryLabels->toArray());
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeSeederTest"`
Expected: the 3 new tests FAIL (Teaching Excellence still has its Phase 1 4-criteria shape).

- [ ] **Step 3: Replace `OUTSTANDING-L2-TEACH`'s criteria array**

In `database/seeders/PraiseAwardTypeSeeder.php`, find the `OUTSTANDING-L2-TEACH` definition and replace its `'criteria' => [...]` value:

```php
                'criteria' => [
                    ['label' => 'Teaching Effectiveness', 'weight' => 15, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'manual_entry',
                    ]],
                    ['label' => 'Teaching Innovations', 'weight' => 15, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Student Mentoring', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Instructional Competence', 'scoring_method' => 'rater_average', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Ethics and Integrity', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry',
                    ]],
                    ['label' => 'Leadership', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Professional Development', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Professional and Personal Qualities', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Outreach and Extension', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Community Involvement', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Contributions to PSHS/Campus', 'weight' => 10, 'sub_criteria' => [
                        'parent_label' => 'Community Involvement', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Level of Education', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry',
                    ]],
                    ['label' => 'Research Engagement', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Published Research', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                    ['label' => 'Awards and Recognition', 'weight' => 5, 'sub_criteria' => [
                        'parent_label' => 'Scholarly Work', 'scoring_method' => 'rank_normalized', 'entry_mode' => 'committee_rated',
                    ]],
                ],
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAwardTypeSeederTest"`
Expected: all 13 tests PASS. Also re-run the full suite once here since this touches shared fixture data: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=Praise"` — expect no regressions (Phase 1's `PraiseAwardTypeSeederTest::test_seeder_is_idempotent` already updated in Task 4 covers this).

- [ ] **Step 5: Lint and commit**

```bash
php -l database/seeders/PraiseAwardTypeSeeder.php
git add database/seeders/PraiseAwardTypeSeeder.php tests/Feature/Rewards/PraiseAwardTypeSeederTest.php
git commit -m "feat(rewards): upgrade Teaching Excellence to its full 12-criterion rubric"
```

---

### Task 6: PraiseScoringService — `classify()`

**Files:**
- Modify: `app/Services/Rewards/PraiseScoringService.php`
- Modify: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Produces: `PraiseScoringService::classify(PraiseAwardType $awardType, array $extraFields): ?array` returning `['tier' => string, 'value' => mixed, 'field' => string]` or `null`. Task 10 (`PraiseWorkflowService::screen()`) calls this.

- [ ] **Step 1: Write the failing unit tests**

Add to `tests/Unit/Rewards/PraiseScoringServiceTest.php` (add `use App\Models\PraiseAwardType;` — already imported):

```php
    public function test_classify_returns_the_matching_band_label(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-CLASSIFY-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => [
                'field' => 'h_index',
                'bands' => [
                    ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                    ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                    ['min' => 10, 'max' => null, 'label' => 'Distinguished Researcher'],
                ],
            ],
        ]);

        $this->assertSame('Emerging Researcher', $this->service()->classify($type, ['h_index' => 2])['tier']);
        $this->assertSame('Established Researcher', $this->service()->classify($type, ['h_index' => 9])['tier']);
        $this->assertSame('Distinguished Researcher', $this->service()->classify($type, ['h_index' => 25])['tier']);
    }

    public function test_classify_returns_null_when_value_is_below_every_band_or_missing(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-CLASSIFY-TEST2', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher']]],
        ]);

        $this->assertNull($this->service()->classify($type, ['h_index' => 0]));
        $this->assertNull($this->service()->classify($type, []));
    }

    public function test_classify_returns_null_when_award_type_has_no_classification_rule(): void
    {
        $type = PraiseAwardType::create(['code' => 'PLAIN-TEST', 'name' => 'Plain']);

        $this->assertNull($this->service()->classify($type, ['h_index' => 5]));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: the 3 new tests FAIL (method doesn't exist).

- [ ] **Step 3: Add `classify()`**

In `app/Services/Rewards/PraiseScoringService.php`, add `use App\Models\PraiseAwardType;` to the imports and add this method (anywhere in the class, e.g. right after `criterionAverages()`):

```php
    public function classify(PraiseAwardType $awardType, array $extraFields): ?array
    {
        $rule = $awardType->classification_rule;
        if (! $rule) {
            return null;
        }

        $value = $extraFields[$rule['field']] ?? null;
        if ($value === null) {
            return null;
        }

        foreach ($rule['bands'] as $band) {
            $min = $band['min'] ?? null;
            $max = $band['max'] ?? null;
            if (($min === null || $value >= $min) && ($max === null || $value <= $max)) {
                return ['tier' => $band['label'], 'value' => $value, 'field' => $rule['field']];
            }
        }

        return null;
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: all tests PASS (5 existing + 3 new = 8).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseScoringService.php
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "feat(rewards): add classification-band scoring to PraiseScoringService"
```

---

### Task 7: PraiseScoringService — weighted multi-source average

**Files:**
- Modify: `app/Services/Rewards/PraiseScoringService.php`
- Modify: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Consumes: `PraiseCriterionScore.rater_source` (Task 1/2).
- Produces: `PraiseScoringService::sourceAverage(PraiseNomination $nomination, int $criterionId, string $source): ?float`, `PraiseScoringService::weightedSourceAverage(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float`. Task 8's `weightedTotal()` dispatch and Task 9's `manualEntryCriteriaComplete()` call these.

- [ ] **Step 1: Write the failing unit test**

Add to `tests/Unit/Rewards/PraiseScoringServiceTest.php`:

```php
    public function test_weighted_source_average_blends_student_and_teacher_auh_scores_sixty_forty(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-WSA-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics and Integrity', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $student1 = User::factory()->create();
        $student2 = User::factory()->create();
        $teacher = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $student1->id, 'score' => 90, 'rater_source' => 'student']);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $student2->id, 'score' => 80, 'rater_source' => 'student']);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $teacher->id, 'score' => 70, 'rater_source' => 'teacher_auh']);

        // student avg = 85, teacher avg = 70 -> 85*0.6 + 70*0.4 = 51 + 28 = 79
        $this->assertSame(79.0, $this->service()->weightedSourceAverage($nomination, $criterion));
    }

    public function test_source_average_returns_null_when_no_scores_for_that_source_exist(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-WSA-TEST2', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Ethics', 'weight' => 5, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertNull($this->service()->sourceAverage($nomination, $criterion->id, 'student'));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: the 2 new tests FAIL (methods don't exist).

- [ ] **Step 3: Add `sourceAverage()` and `weightedSourceAverage()`**

Add `use App\Models\PraiseAwardCriterion;` to the imports in `app/Services/Rewards/PraiseScoringService.php`, then add:

```php
    public function sourceAverage(PraiseNomination $nomination, int $criterionId, string $source): ?float
    {
        $avg = $nomination->criterionScores()
            ->where('criterion_id', $criterionId)
            ->where('rater_source', $source)
            ->avg('score');

        return $avg !== null ? round((float) $avg, 2) : null;
    }

    public function weightedSourceAverage(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $student = $this->sourceAverage($nomination, $criterion->id, 'student') ?? 0.0;
        $teacherAuh = $this->sourceAverage($nomination, $criterion->id, 'teacher_auh') ?? 0.0;

        return round($student * 0.60 + $teacherAuh * 0.40, 2);
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: all 10 tests PASS.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseScoringService.php
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "feat(rewards): add weighted multi-source average scoring to PraiseScoringService"
```

---

### Task 8: PraiseScoringService — rank-normalized, point-lookup, and `weightedTotal()` dispatch

**Files:**
- Modify: `app/Services/Rewards/PraiseScoringService.php`
- Modify: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Produces: `PraiseScoringService::rankNormalizedContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float`, `PraiseScoringService::pointLookupContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float`; `weightedTotal()` now dispatches per criterion's `scoringMethod()` instead of always doing `avg * weight/100`.

- [ ] **Step 1: Write the failing unit tests**

Add to `tests/Unit/Rewards/PraiseScoringServiceTest.php`:

```php
    public function test_rank_normalized_contribution_scales_by_cohort_max_within_the_same_period(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nominee1 = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $nominee2 = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nominee1->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 40]);
        PraiseCriterionScore::create(['nomination_id' => $nominee2->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 80]);

        // nominee1: 40/80 * 10 = 5.0; nominee2 (cohort max): 80/80 * 10 = 10.0
        $this->assertSame(5.0, $this->service()->rankNormalizedContribution($nominee1->fresh(), $criterion));
        $this->assertSame(10.0, $this->service()->rankNormalizedContribution($nominee2->fresh(), $criterion));
    }

    public function test_rank_normalized_contribution_ignores_nominations_from_other_periods(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST2', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $thisPeriod = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $otherPeriod = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2025']);
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $thisPeriod->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 40]);
        PraiseCriterionScore::create(['nomination_id' => $otherPeriod->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 100]);

        // thisPeriod is the sole nominee in CY2026, so it IS its own cohort max: 40/40 * 10 = 10.0
        $this->assertSame(10.0, $this->service()->rankNormalizedContribution($thisPeriod->fresh(), $criterion));
    }

    public function test_rank_normalized_contribution_is_zero_when_no_scores_exist_yet(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-RN-TEST3', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertSame(0.0, $this->service()->rankNormalizedContribution($nomination, $criterion));
    }

    public function test_point_lookup_contribution_scales_the_point_value_out_of_five(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-PL-TEST', 'name' => 'Teaching']);
        $criterion = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Level of Education', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'point_lookup'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater->id, 'score' => 3]);

        // 3/5 * 100 = 60%; 60% of 5% weight = 3.0
        $this->assertSame(3.0, $this->service()->pointLookupContribution($nomination->fresh(), $criterion));
    }

    public function test_weighted_total_dispatches_by_scoring_method_per_criterion(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MIX-TEST', 'name' => 'Teaching']);
        $plain = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Innovations', 'weight' => 90, 'sort_order' => 1]);
        $ranked = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Leadership', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['scoring_method' => 'rank_normalized'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'period' => 'CY2026']);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $plain->id, 'rater_id' => $rater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ranked->id, 'rater_id' => $rater->id, 'score' => 50]);

        // plain: 80 * 0.90 = 72; ranked (sole nominee is its own max): 50/50 * 10 = 10; total = 82
        $this->assertSame(82.0, $this->service()->weightedTotal($nomination->fresh(['awardType.criteria'])));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: the 5 new tests FAIL; the pre-existing `weightedTotal` tests still PASS (default dispatch branch preserves old behavior).

- [ ] **Step 3: Add the two contribution methods and rewrite `weightedTotal()`**

In `app/Services/Rewards/PraiseScoringService.php`, add a class constant and the two new methods, then replace `weightedTotal()`:

```php
    private const POINT_LOOKUP_MAX = 5;
```

(add this line right after the class opens, before `criterionAverages()`)

```php
    public function rankNormalizedContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $ownAverage = $this->criterionAverages($nomination)[$criterion->id] ?? 0.0;

        $maxAverage = PraiseCriterionScore::query()
            ->join('praise_nominations', 'praise_nominations.id', '=', 'praise_criterion_scores.nomination_id')
            ->where('praise_criterion_scores.criterion_id', $criterion->id)
            ->where('praise_nominations.award_type_id', $nomination->award_type_id)
            ->where('praise_nominations.period', $nomination->period)
            ->selectRaw('praise_criterion_scores.nomination_id, AVG(praise_criterion_scores.score) as avg_score')
            ->groupBy('praise_criterion_scores.nomination_id')
            ->get()
            ->max('avg_score');

        if (! $maxAverage) {
            return 0.0;
        }

        return round(($ownAverage / (float) $maxAverage) * (float) $criterion->weight, 2);
    }

    public function pointLookupContribution(PraiseNomination $nomination, PraiseAwardCriterion $criterion): float
    {
        $points = $this->criterionAverages($nomination)[$criterion->id] ?? 0.0;
        $pct = ($points / self::POINT_LOOKUP_MAX) * 100;

        return round($pct * ((float) $criterion->weight / 100), 2);
    }

    public function weightedTotal(PraiseNomination $nomination): float
    {
        $averages = $this->criterionAverages($nomination);
        $total = 0.0;

        foreach ($nomination->awardType->criteria as $criterion) {
            $total += match ($criterion->scoringMethod()) {
                'rank_normalized' => $this->rankNormalizedContribution($nomination, $criterion),
                'point_lookup' => $this->pointLookupContribution($nomination, $criterion),
                'weighted_source_average' => round($this->weightedSourceAverage($nomination, $criterion) * ((float) $criterion->weight / 100), 2),
                default => ($averages[$criterion->id] ?? 0.0) * ((float) $criterion->weight / 100),
            };
        }

        return round($total, 2);
    }
```

Remove the old `weightedTotal()` method body (the one being replaced) — do not leave two definitions.

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: all 15 tests PASS (10 from Task 7 + 5 new), including the 2 pre-existing Phase 1 `weightedTotal` tests (unaffected — they use criteria with no `sub_criteria`, so `scoringMethod()` returns `'rater_average'`, hitting the `default` branch, identical to the old code).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseScoringService.php
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "feat(rewards): add rank-normalized and point-lookup scoring, dispatch weightedTotal per criterion"
```

---

### Task 9: PraiseScoringService — quorum and composition helpers

**Files:**
- Modify: `app/Services/Rewards/PraiseScoringService.php`
- Modify: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Consumes: `PraiseAwardCriterion::entryMode()` (Task 2), `PraiseCommitteeMember::activeSpecialistsFor()` (Task 2).
- Produces: `distinctRatersWhoScoredAllCriteria()` now excludes `manual_entry` criteria from the count; `manualEntryCriteriaComplete(PraiseNomination $nomination): bool`; `ratersMeetingComposition(PraiseNomination $nomination): array` returning `['met' => bool, 'progress' => ['<role>' => ['required' => int, 'complete' => int]]]`. Task 10's `PraiseWorkflowService::recordEvaluation()` calls all three; Task 16's evaluation panel reads `ratersMeetingComposition()`'s `progress`.

- [ ] **Step 1: Write the failing unit tests**

Add to `tests/Unit/Rewards/PraiseScoringServiceTest.php` (add `use App\Models\PraiseCommitteeMember;` to imports):

```php
    public function test_distinct_raters_who_scored_all_criteria_ignores_manual_entry_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-QUORUM-TEST', 'name' => 'Mix']);
        $committeeRated = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 90, 'sort_order' => 1]);
        PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'B', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $rater = User::factory()->create();
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $committeeRated->id, 'rater_id' => $rater->id, 'score' => 80]);

        // The rater scored the only committee-rated criterion (the manual_entry one doesn't count against them).
        $this->assertSame(1, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }

    public function test_manual_entry_criteria_complete_requires_at_least_one_score_per_manual_criterion(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-MANUAL-TEST', 'name' => 'Mix']);
        $manual = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Level of Education', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $manual->id, 'rater_id' => User::factory()->create()->id, 'score' => 3]);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_manual_entry_criteria_complete_requires_both_sources_for_weighted_source_average(): void
    {
        $type = PraiseAwardType::create(['code' => 'MIX-MANUAL-TEST2', 'name' => 'Mix']);
        $ethics = PraiseAwardCriterion::create([
            'award_type_id' => $type->id, 'label' => 'Ethics', 'weight' => 5, 'sort_order' => 1,
            'sub_criteria' => ['scoring_method' => 'weighted_source_average', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ethics->id, 'rater_id' => User::factory()->create()->id, 'score' => 90, 'rater_source' => 'student']);
        $this->assertFalse($this->service()->manualEntryCriteriaComplete($nomination->fresh()));

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $ethics->id, 'rater_id' => User::factory()->create()->id, 'score' => 80, 'rater_source' => 'teacher_auh']);
        $this->assertTrue($this->service()->manualEntryCriteriaComplete($nomination->fresh()));
    }

    public function test_raters_meeting_composition_reports_progress_per_specialist_role(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-COMP-TEST', 'name' => 'STI Innovations', 'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $endUser1 = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $endUser1->id, 'level' => 'campus', 'seat' => 'End User', 'award_type_id' => $type->id,
            'specialist_role' => 'end_user', 'active_from' => now()->subDay()->toDateString(),
        ]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $endUser1->id, 'score' => 80]);

        $result = $this->service()->ratersMeetingComposition($nomination->fresh());

        $this->assertFalse($result['met']);
        $this->assertSame(1, $result['progress']['end_user']['complete']);
        $this->assertSame(2, $result['progress']['end_user']['required']);
        $this->assertSame(0, $result['progress']['tech_specialist']['complete']);
    }

    public function test_raters_meeting_composition_handles_a_single_undifferentiated_role(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'CI-COMP-TEST', 'name' => 'Community Impact', 'rater_composition' => ['community_impact_rater' => 2],
        ]);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);

        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();
        foreach ([$rater1, $rater2] as $rater) {
            PraiseCommitteeMember::create([
                'user_id' => $rater->id, 'level' => 'campus', 'seat' => 'CI Rater', 'award_type_id' => $type->id,
                'specialist_role' => null, 'active_from' => now()->subDay()->toDateString(),
            ]);
        }
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater1->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $rater2->id, 'score' => 90]);

        $result = $this->service()->ratersMeetingComposition($nomination->fresh());

        $this->assertTrue($result['met']);
        $this->assertSame(2, $result['progress']['community_impact_rater']['complete']);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: the 5 new tests FAIL (`manualEntryCriteriaComplete`/`ratersMeetingComposition` don't exist; `distinctRatersWhoScoredAllCriteria` still counts all criteria).

- [ ] **Step 3: Update `distinctRatersWhoScoredAllCriteria()` and add the two new methods**

Replace `distinctRatersWhoScoredAllCriteria()` in `app/Services/Rewards/PraiseScoringService.php`:

```php
    public function distinctRatersWhoScoredAllCriteria(PraiseNomination $nomination): int
    {
        $committeeRatedIds = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'committee_rated')->pluck('id');
        if ($committeeRatedIds->isEmpty()) {
            return 0;
        }

        return $nomination->criterionScores()
            ->whereIn('criterion_id', $committeeRatedIds)
            ->selectRaw('rater_id, COUNT(DISTINCT criterion_id) as scored')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(DISTINCT criterion_id) >= ?', [$committeeRatedIds->count()])
            ->get()
            ->count();
    }
```

Add after it:

```php
    public function manualEntryCriteriaComplete(PraiseNomination $nomination): bool
    {
        $manualEntryCriteria = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'manual_entry');

        foreach ($manualEntryCriteria as $criterion) {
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

    public function ratersMeetingComposition(PraiseNomination $nomination): array
    {
        $composition = $nomination->awardType->rater_composition ?? [];
        $singleRole = count($composition) === 1;
        $committeeRatedIds = $nomination->awardType->criteria->filter(fn ($c) => $c->entryMode() === 'committee_rated')->pluck('id');
        $criterionCount = $committeeRatedIds->count();

        $completeRaterIds = $nomination->criterionScores()
            ->whereIn('criterion_id', $committeeRatedIds)
            ->selectRaw('rater_id, COUNT(DISTINCT criterion_id) as scored')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(DISTINCT criterion_id) >= ?', [$criterionCount])
            ->pluck('rater_id');

        $progress = [];
        $met = true;
        foreach ($composition as $role => $required) {
            $count = PraiseCommitteeMember::activeSpecialistsFor($nomination->award_type_id, $singleRole ? null : $role)
                ->whereIn('user_id', $completeRaterIds)
                ->count();
            $progress[$role] = ['required' => $required, 'complete' => $count];
            if ($count < $required) {
                $met = false;
            }
        }

        return ['met' => $met, 'progress' => $progress];
    }
```

Add `use App\Models\PraiseCommitteeMember;` to the file's imports.

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseScoringServiceTest"`
Expected: all 20 tests PASS. Also confirm no regression on the pre-existing `test_distinct_raters_who_scored_all_criteria` and `test_distinct_raters_is_zero_for_award_type_with_no_criteria` (both use criteria with no `sub_criteria`, so every criterion is `committee_rated` by default — behavior is unchanged for them).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseScoringService.php
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "feat(rewards): add manual-entry completeness and composition-exact quorum checks"
```

---

### Task 10: PraiseWorkflowService — classification screening and `extra_fields` on submit

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php`
- Modify: `tests/Feature/Rewards/PraiseNominationTest.php`

**Interfaces:**
- Consumes: `PraiseAwardType::isClassification()` (Task 2), `PraiseScoringService::classify()` (Task 6).
- Produces: `submit()` now persists `extra_fields`; `screen()` now has a classification branch that writes `qualification_snapshot['classification_tier']` and advances straight to `evaluated`. Task 13's controller wiring and Task 15's `PraiseExtraFieldsValidationService` build on `submit()` accepting `extra_fields`.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Rewards/PraiseNominationTest.php`:

```php
    public function test_submit_stores_extra_fields_when_provided(): void
    {
        $nominator = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'EXTRA-FIELDS-TEST', 'name' => 'Extra Fields Test']);
        $nominee = User::factory()->create();

        $nomination = app(\App\Services\Rewards\PraiseWorkflowService::class)->submit([
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'narrative_fields' => [],
            'extra_fields' => ['h_index' => 4],
        ], $nominator);

        $this->assertSame(4, $nomination->fresh()->extra_fields['h_index']);
    }

    public function test_screening_pass_on_classification_award_computes_tier_and_evaluates(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = PraiseAwardType::create([
            'code' => 'RI-SCREEN-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => [
                'field' => 'h_index',
                'bands' => [
                    ['min' => 1, 'max' => 3, 'label' => 'Emerging Researcher'],
                    ['min' => 4, 'max' => 9, 'label' => 'Established Researcher'],
                ],
            ],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'extra_fields' => ['h_index' => 6], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $fresh = $nomination->fresh();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $fresh->status);
        $this->assertSame('Established Researcher', $fresh->qualification_snapshot['classification_tier']);
        $this->assertSame(6, $fresh->qualification_snapshot['classification_value']);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: both new tests FAIL (`extra_fields` isn't persisted by `submit()`; `screen()` has no classification branch).

- [ ] **Step 3: Update `submit()` and `screen()`**

In `app/Services/Rewards/PraiseWorkflowService.php`, inside `submit()`'s `PraiseNomination::create([...])` call, add one line after `'qualification_snapshot' => ...`:

```php
                'extra_fields' => $data['extra_fields'] ?? null,
```

Then replace the `screen()` method:

```php
    public function screen(PraiseNomination $nomination, string $decision, ?string $remarks, User $actor): PraiseNomination
    {
        if ($nomination->status !== PraiseNomination::STATUS_SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'Only submitted nominations can be screened.']);
        }

        return DB::transaction(function () use ($nomination, $decision, $remarks, $actor) {
            if ($decision === 'fail') {
                $nomination->update(['status' => PraiseNomination::STATUS_SCREENED_FAIL, 'remarks' => $remarks]);
                $this->log($nomination, $actor, 'screened_fail', $remarks, PraiseNomination::STATUS_SCREENED_FAIL);

                return $nomination;
            }

            if ($nomination->awardType->isClassification()) {
                $tier = $this->scoring->classify($nomination->awardType, $nomination->extra_fields ?? []);
                $snapshot = array_merge($nomination->qualification_snapshot ?? [], [
                    'classification_tier' => $tier['tier'] ?? null,
                    'classification_value' => $tier['value'] ?? null,
                ]);
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED, 'remarks' => $remarks, 'qualification_snapshot' => $snapshot]);
                $this->log($nomination, $actor, 'screened_pass_classified', $remarks, PraiseNomination::STATUS_EVALUATED);

                return $nomination;
            }

            if ($nomination->awardType->isEligibilityOnly()) {
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED, 'remarks' => $remarks]);
                $this->log($nomination, $actor, 'screened_pass_evaluation_waived', $remarks, PraiseNomination::STATUS_EVALUATED);

                return $nomination;
            }

            $nomination->update(['status' => PraiseNomination::STATUS_SCREENED_PASS, 'remarks' => $remarks]);
            $this->log($nomination, $actor, 'screened_pass', $remarks, PraiseNomination::STATUS_SCREENED_PASS);

            return $nomination;
        });
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: all tests PASS (7 existing + 2 new).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseWorkflowService.php
git add app/Services/Rewards/PraiseWorkflowService.php tests/Feature/Rewards/PraiseNominationTest.php
git commit -m "feat(rewards): compute classification tier at screening, persist nomination extra_fields"
```

---

### Task 11: PraiseWorkflowService — specialist authorization and composition/manual-entry-gated evaluation

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php`
- Modify: `tests/Feature/Rewards/PraiseEvaluationTest.php`

**Interfaces:**
- Consumes: `User::isPraiseSpecialistFor()` (Task 2), `PraiseAwardType::hasRaterComposition()` (Task 2), `PraiseScoringService::manualEntryCriteriaComplete()`/`ratersMeetingComposition()` (Task 9).
- Produces: `recordEvaluation()` now authorizes specialist-rated awards via specialist seats (not general committee membership), gates the `evaluated` transition on composition-exact quorum when `rater_composition` is set, and always requires `manualEntryCriteriaComplete()` in addition to the rater quorum. Also accepts an optional `rater_source` per criterion-score row.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Rewards/PraiseEvaluationTest.php` (add `use App\Models\PraiseCriterionScore;` if not already present — it is not, since the file currently references it fully-qualified in one spot; add the import and simplify that one usage, or keep using the fully-qualified name — for consistency, add the import):

```php
    private function specialistSeat(PraiseAwardType $awardType, ?string $role = null): User
    {
        $user = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Specialist',
            'award_type_id' => $awardType->id, 'specialist_role' => $role,
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    public function test_general_committee_member_cannot_score_a_specialist_rated_award(): void
    {
        $generalMember = $this->committeeMember();
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        $response = $this->actingAs($generalMember)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('rater');
    }

    public function test_specialist_seat_can_score_but_composition_gates_completion(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST2', 'name' => 'STI Innovations', 'min_evaluators' => 5,
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 2, 'ci_admin_expert' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $endUser = $this->specialistSeat($type, 'end_user');

        $response = $this->actingAs($endUser)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);
    }

    public function test_composition_exact_quorum_required_before_evaluated_even_if_headcount_is_met(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-EVAL-TEST3', 'name' => 'STI Innovations', 'min_evaluators' => 3,
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        foreach (range(1, 3) as $i) {
            $rater = $this->specialistSeat($type, 'end_user');
            $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
                'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
            ]);
        }

        // 3 raters scored (headcount met) but all are end_user; composition needs 2 end_user + 1 tech_specialist.
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);
    }

    public function test_evaluation_waits_for_manual_entry_criteria_even_after_committee_rated_quorum_is_met(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEACH-MANUAL-EVAL-TEST', 'name' => 'Teaching', 'min_evaluators' => 1]);
        $rated = $type->criteria()->create(['label' => 'Innovations', 'weight' => 90, 'sort_order' => 1]);
        $manual = $type->criteria()->create([
            'label' => 'Level of Education', 'weight' => 10, 'sort_order' => 2,
            'sub_criteria' => ['scoring_method' => 'point_lookup', 'entry_mode' => 'manual_entry'],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $rater = $this->committeeMember();

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $rated->id, 'score' => 80]],
        ]);
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $manual->id, 'score' => 3]],
        ]);
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseEvaluationTest"`
Expected: the 4 new tests FAIL (no specialist authorization branch; quorum still counts headcount only; manual_entry criteria aren't gated).

- [ ] **Step 3: Rewrite `recordEvaluation()`**

Replace the entire `recordEvaluation()` method in `app/Services/Rewards/PraiseWorkflowService.php`:

```php
    public function recordEvaluation(PraiseNomination $nomination, array $criterionScores, User $rater): PraiseNomination
    {
        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            throw ValidationException::withMessages(['status' => 'This nomination is not open for evaluation.']);
        }

        $awardType = $nomination->awardType;

        if ($awardType->hasRaterComposition()) {
            $specialistRoles = array_keys($awardType->rater_composition);
            $hasMatchingSeat = count($specialistRoles) === 1
                ? $rater->isPraiseSpecialistFor($awardType->id)
                : collect($specialistRoles)->contains(fn ($role) => $rater->isPraiseSpecialistFor($awardType->id, $role));

            if (! $hasMatchingSeat) {
                throw ValidationException::withMessages(['rater' => 'Only a specialist committee seat for this award type may score this nomination.']);
            }
        } elseif (! $rater->isPraiseCommitteeMember($nomination->level)) {
            throw ValidationException::withMessages(['rater' => 'Only active PRAISE Committee members may score nominations.']);
        }

        return DB::transaction(function () use ($nomination, $criterionScores, $rater) {
            foreach ($criterionScores as $row) {
                PraiseCriterionScore::updateOrCreate(
                    [
                        'nomination_id' => $nomination->id,
                        'criterion_id' => $row['criterion_id'],
                        'rater_id' => $rater->id,
                    ],
                    [
                        'score' => $row['score'],
                        'remarks' => $row['remarks'] ?? null,
                        'rater_source' => $row['rater_source'] ?? null,
                    ]
                );
            }

            if ($nomination->status === PraiseNomination::STATUS_SCREENED_PASS) {
                $nomination->update(['status' => PraiseNomination::STATUS_UNDER_EVALUATION]);
            }

            $nomination->refresh();
            $awardType = $nomination->awardType;
            $manualEntryReady = $this->scoring->manualEntryCriteriaComplete($nomination);

            $quorumMet = $awardType->hasRaterComposition()
                ? $this->scoring->ratersMeetingComposition($nomination)['met']
                : $this->scoring->distinctRatersWhoScoredAllCriteria($nomination) >= $awardType->min_evaluators;

            if ($quorumMet && $manualEntryReady) {
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED]);
                $this->log($nomination, $rater, 'evaluated', 'Quorum and required manual entries complete', PraiseNomination::STATUS_EVALUATED);
            } else {
                $this->log($nomination, $rater, 'evaluation_submitted', 'Evaluation recorded; not yet complete', $nomination->status);
            }

            return $nomination->fresh();
        });
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseEvaluationTest"`
Expected: all 9 tests PASS (5 existing + 4 new). Confirm the 5 pre-existing tests (quorum of one/two, non-member rejected, closed-status rejected, resubmission) are unaffected — none of their award types set `rater_composition` or `sub_criteria`, so they take the same code paths as before.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseWorkflowService.php
git add app/Services/Rewards/PraiseWorkflowService.php tests/Feature/Rewards/PraiseEvaluationTest.php
git commit -m "feat(rewards): gate specialist-award scoring on specialist seats and composition-exact quorum"
```

---

### Task 12: PraiseCommitteeController — specialist seat fields

**Files:**
- Modify: `app/Http/Controllers/Rewards/PraiseCommitteeController.php`
- Modify: `tests/Feature/Rewards/PraiseCommitteeTest.php`

**Interfaces:**
- Consumes: Task 1/2's `award_type_id`/`specialist_role` columns.
- Produces: `rewards.committee.store`/`.update` now accept and persist `award_type_id`/`specialist_role`.

- [ ] **Step 1: Write the failing test**

Add to `tests/Feature/Rewards/PraiseCommitteeTest.php` (add `use App\Models\PraiseAwardType;` to imports):

```php
    public function test_admin_can_add_a_specialist_committee_seat_scoped_to_an_award_type(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'STI-INNOVATIONS-CT', 'name' => 'STI Innovations']);

        $response = $this->actingAs($admin)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'End User Specialist',
            'award_type_id' => $type->id, 'specialist_role' => 'end_user',
            'active_from' => now()->toDateString(),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_committee_members', [
            'user_id' => $nominee->id, 'award_type_id' => $type->id, 'specialist_role' => 'end_user',
        ]);
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseCommitteeTest"`
Expected: FAIL — `award_type_id`/`specialist_role` are silently dropped (not in `validated()`'s rule list, so `$request->validate()` strips them).

- [ ] **Step 3: Update `validated()`**

In `app/Http/Controllers/Rewards/PraiseCommitteeController.php`, replace `validated()`:

```php
    private function validated(Request $request): array
    {
        return $request->validate([
            'user_id' => 'required|exists:users,id',
            'level' => 'required|in:campus,system',
            'seat' => 'required|string|max:255',
            'award_type_id' => 'nullable|exists:praise_award_types,id',
            'specialist_role' => 'nullable|string|max:100',
            'is_chairperson' => 'boolean',
            'is_secretariat' => 'boolean',
            'active_from' => 'required|date',
            'active_until' => 'nullable|date|after_or_equal:active_from',
        ]);
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseCommitteeTest"`
Expected: all 5 tests PASS (4 existing + 1 new).

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseCommitteeController.php
git add app/Http/Controllers/Rewards/PraiseCommitteeController.php tests/Feature/Rewards/PraiseCommitteeTest.php
git commit -m "feat(rewards): let the committee admin UI create award-type-scoped specialist seats"
```

---

### Task 13: `PraiseExtraFieldsValidationService` and `PraiseNominationController` wiring

**Files:**
- Create: `app/Services/Rewards/PraiseExtraFieldsValidationService.php`
- Create: `tests/Unit/Rewards/PraiseExtraFieldsValidationServiceTest.php`
- Modify: `app/Http/Controllers/Rewards/PraiseNominationController.php`
- Modify: `tests/Feature/Rewards/PraiseNominationTest.php`

**Interfaces:**
- Produces: `PraiseExtraFieldsValidationService::rulesFor(string $awardTypeCode): array` returning Laravel dot-notation validation rules for `extra_fields.*`, empty array for award types with no extra fields. `PraiseNominationController::store()` merges these into its existing validation and forwards `extra_fields` to `PraiseWorkflowService::submit()` (already accepting it since Task 10).

- [ ] **Step 1: Write the failing unit test**

Create `tests/Unit/Rewards/PraiseExtraFieldsValidationServiceTest.php`:

```php
<?php

namespace Tests\Unit\Rewards;

use App\Services\Rewards\PraiseExtraFieldsValidationService;
use Tests\TestCase;

class PraiseExtraFieldsValidationServiceTest extends TestCase
{
    public function test_returns_empty_rules_for_award_types_with_no_extra_fields(): void
    {
        $this->assertSame([], (new PraiseExtraFieldsValidationService())->rulesFor('KAGADLINGAN'));
        $this->assertSame([], (new PraiseExtraFieldsValidationService())->rulesFor('OUTSTANDING-L1'));
    }

    public function test_returns_rules_for_each_of_the_five_extra_fields_award_types(): void
    {
        $service = new PraiseExtraFieldsValidationService();

        foreach (['STI-PATENTS', 'STI-INNOVATIONS', 'PUBLICATION', 'RESEARCH-IMPACT', 'COMMUNITY-IMPACT'] as $code) {
            $this->assertNotEmpty($service->rulesFor($code), "Expected validation rules for {$code}");
        }
    }

    public function test_research_impact_requires_h_index_and_scholar_url(): void
    {
        $rules = (new PraiseExtraFieldsValidationService())->rulesFor('RESEARCH-IMPACT');

        $this->assertArrayHasKey('extra_fields.h_index', $rules);
        $this->assertArrayHasKey('extra_fields.google_scholar_url', $rules);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseExtraFieldsValidationServiceTest"`
Expected: FAIL — class doesn't exist.

- [ ] **Step 3: Create `PraiseExtraFieldsValidationService`**

Create `app/Services/Rewards/PraiseExtraFieldsValidationService.php`:

```php
<?php

namespace App\Services\Rewards;

class PraiseExtraFieldsValidationService
{
    public function rulesFor(string $awardTypeCode): array
    {
        return match ($awardTypeCode) {
            'STI-PATENTS' => [
                'extra_fields.invention_type' => 'required|in:patent,utility_model,industrial_design',
                'extra_fields.title' => 'required|string|max:255',
                'extra_fields.registration_no' => 'required|string|max:100',
                'extra_fields.date_issued' => 'required|date',
                'extra_fields.description' => 'required|string',
            ],
            'STI-INNOVATIONS' => [
                'extra_fields.title' => 'required|string|max:255',
                'extra_fields.description' => 'required|string',
                'extra_fields.units_using' => 'required|integer|min:1',
                'extra_fields.months_in_use' => 'required|integer|min:1',
                'extra_fields.internal_development_certified' => 'required|boolean',
            ],
            'PUBLICATION' => [
                'extra_fields.journal_title' => 'required|string|max:255',
                'extra_fields.issn' => 'nullable|string|max:20',
                'extra_fields.publisher' => 'required|string|max:255',
                'extra_fields.journal_website' => 'nullable|url',
                'extra_fields.year' => 'required|integer|min:1900|max:' . (date('Y') + 1),
                'extra_fields.volume' => 'nullable|string|max:50',
                'extra_fields.number' => 'nullable|string|max:50',
                'extra_fields.pagination' => 'nullable|string|max:50',
                'extra_fields.doi' => 'nullable|string|max:255',
                'extra_fields.authorship_role' => 'required|in:lead,co-author,senior',
                'extra_fields.abstract' => 'required|string',
                'extra_fields.impact_factor' => 'nullable|numeric|min:0',
                'extra_fields.quartile' => 'nullable|string|max:10',
                'extra_fields.indexed_in' => 'nullable|string|max:255',
            ],
            'RESEARCH-IMPACT' => [
                'extra_fields.h_index' => 'required|integer|min:0',
                'extra_fields.google_scholar_url' => 'required|url',
            ],
            'COMMUNITY-IMPACT' => [
                'extra_fields.project_title' => 'required|string|max:255',
                'extra_fields.rationale' => 'required|string',
                'extra_fields.major_outputs' => 'required|string',
                'extra_fields.beneficiaries_description' => 'required|string',
                'extra_fields.alignment_to_mission' => 'required|string',
                'extra_fields.duration_start' => 'required|date',
                'extra_fields.duration_end' => 'nullable|date|after_or_equal:extra_fields.duration_start',
                'extra_fields.is_ongoing' => 'required|boolean',
                'extra_fields.funding_institutions' => 'nullable|array',
                'extra_fields.funding_institutions.*.name' => 'required_with:extra_fields.funding_institutions|string|max:255',
                'extra_fields.funding_institutions.*.amount' => 'required_with:extra_fields.funding_institutions|numeric|min:0',
                'extra_fields.expenses_incurred' => 'nullable|string',
                'extra_fields.collaborators' => 'nullable|array',
                'extra_fields.collaborators.*.name' => 'required_with:extra_fields.collaborators|string|max:255',
                'extra_fields.collaborators.*.role' => 'required_with:extra_fields.collaborators|string|max:255',
                'extra_fields.project_leader' => 'required|array',
                'extra_fields.project_leader.name' => 'required|string|max:255',
                'extra_fields.project_leader.role' => 'required|string|max:255',
                'extra_fields.project_members' => 'nullable|array',
                'extra_fields.project_members.*.name' => 'required_with:extra_fields.project_members|string|max:255',
                'extra_fields.project_members.*.role' => 'required_with:extra_fields.project_members|string|max:255',
                'extra_fields.ethical_considerations' => 'required|string',
                'extra_fields.risk_mitigation' => 'required|string',
            ],
            default => [],
        };
    }
}
```

- [ ] **Step 4: Run unit test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseExtraFieldsValidationServiceTest"`
Expected: all 3 tests PASS.

- [ ] **Step 5: Write the failing controller-level tests**

Add to `tests/Feature/Rewards/PraiseNominationTest.php`:

```php
    public function test_sti_patents_nomination_requires_registration_fields(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'STI-PATENTS', 'name' => 'STI Patents']);
        $type->criteria()->create(['label' => 'A', 'weight' => 50, 'sort_order' => 1]);
        $type->criteria()->create(['label' => 'B', 'weight' => 50, 'sort_order' => 2]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $response->assertSessionHasErrors(['extra_fields.invention_type', 'extra_fields.title', 'extra_fields.registration_no']);
    }

    public function test_sti_patents_nomination_succeeds_with_full_extra_fields(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'STI-PATENTS', 'name' => 'STI Patents']);
        $type->criteria()->create(['label' => 'A', 'weight' => 50, 'sort_order' => 1]);
        $type->criteria()->create(['label' => 'B', 'weight' => 50, 'sort_order' => 2]);
        $nominee = User::factory()->create();

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id, 'narrative_fields' => [],
            'extra_fields' => [
                'invention_type' => 'patent', 'title' => 'A Better Widget', 'registration_no' => 'PH-12345',
                'date_issued' => '2025-01-01', 'description' => 'Description of the invention.',
            ],
        ]);

        $response->assertRedirect();
        $nomination = PraiseNomination::where('nominee_id', $nominee->id)->firstOrFail();
        $this->assertSame('PH-12345', $nomination->extra_fields['registration_no']);
    }

    public function test_research_impact_nomination_requires_h_index_and_scholar_url(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'RESEARCH-IMPACT', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $response->assertSessionHasErrors(['extra_fields.h_index', 'extra_fields.google_scholar_url']);
    }

    public function test_research_impact_nomination_succeeds_with_h_index(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'RESEARCH-IMPACT', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION]);
        $nominee = User::factory()->create();

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id, 'narrative_fields' => [],
            'extra_fields' => ['h_index' => 7, 'google_scholar_url' => 'https://scholar.google.com/citations?user=xyz'],
        ]);

        $response->assertRedirect();
        $this->assertSame(7, PraiseNomination::where('nominee_id', $nominee->id)->firstOrFail()->extra_fields['h_index']);
    }

    public function test_community_impact_nomination_requires_project_title_and_leader(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'COMMUNITY-IMPACT', 'name' => 'Community Impact']);
        $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $response->assertSessionHasErrors(['extra_fields.project_title', 'extra_fields.project_leader']);
    }

    public function test_community_impact_nomination_succeeds_with_full_project_data(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'COMMUNITY-IMPACT', 'name' => 'Community Impact']);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nominee = User::factory()->create();

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id, 'narrative_fields' => [$criterion->id => 'x'],
            'extra_fields' => [
                'project_title' => 'Community Reading Program', 'rationale' => 'Because literacy matters.',
                'major_outputs' => 'Books distributed.', 'beneficiaries_description' => '500 students.',
                'alignment_to_mission' => 'Aligned to outreach mission.', 'duration_start' => '2025-01-01',
                'duration_end' => '2025-12-31', 'is_ongoing' => false,
                'project_leader' => ['name' => 'Juan Dela Cruz', 'role' => 'Lead'],
                'ethical_considerations' => 'None applicable.', 'risk_mitigation' => 'None applicable.',
            ],
        ]);

        $response->assertRedirect();
        $this->assertSame('Community Reading Program', PraiseNomination::where('nominee_id', $nominee->id)->firstOrFail()->extra_fields['project_title']);
    }

    public function test_sti_innovations_and_publication_nominations_accept_their_extra_fields(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');

        $innovations = PraiseAwardType::create(['code' => 'STI-INNOVATIONS', 'name' => 'STI Innovations']);
        $innovations->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nominee1 = User::factory()->create();
        $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $innovations->id, 'nominee_id' => $nominee1->id, 'narrative_fields' => [],
            'extra_fields' => ['title' => 'Better Process', 'description' => 'x', 'units_using' => 3, 'months_in_use' => 6, 'internal_development_certified' => true],
        ])->assertRedirect();
        $this->assertSame(3, PraiseNomination::where('nominee_id', $nominee1->id)->firstOrFail()->extra_fields['units_using']);

        $publication = PraiseAwardType::create(['code' => 'PUBLICATION', 'name' => 'Publication']);
        $publication->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nominee2 = User::factory()->create();
        $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $publication->id, 'nominee_id' => $nominee2->id, 'narrative_fields' => [],
            'extra_fields' => [
                'journal_title' => 'Journal of Testing', 'publisher' => 'Test Press', 'year' => 2026,
                'authorship_role' => 'lead', 'abstract' => 'An abstract.',
            ],
        ])->assertRedirect();
        $this->assertSame('Journal of Testing', PraiseNomination::where('nominee_id', $nominee2->id)->firstOrFail()->extra_fields['journal_title']);
    }
```

- [ ] **Step 6: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: the new tests FAIL — the controller doesn't merge extra-fields rules yet, so no validation error is raised and no `extra_fields` are stored.

- [ ] **Step 7: Wire the service into the controller**

In `app/Http/Controllers/Rewards/PraiseNominationController.php`, update the constructor and `store()`:

```php
    public function __construct(
        private PraiseWorkflowService $workflow,
        private PraisePdfService $pdf,
        private \App\Services\Rewards\PraiseExtraFieldsValidationService $extraFieldsRules,
    ) {
    }
```

```php
    public function store(Request $request)
    {
        $this->authorize('rewards.nominate');

        $awardType = PraiseAwardType::findOrFail($request->input('award_type_id'));

        $data = $request->validate(array_merge([
            'award_type_id' => 'required|exists:praise_award_types,id',
            'nominee_id' => 'nullable|exists:users,id',
            'team_members' => 'nullable|array',
            'team_members.*' => 'string|max:255',
            'narrative_fields' => 'nullable|array',
            'extra_fields' => 'nullable|array',
            'period' => 'nullable|string|max:50',
            'supporting_documents' => 'nullable|array',
            'supporting_documents.*' => 'string',
            'clearance_attested' => 'boolean',
            'cash_advance_attested' => 'boolean',
        ], $this->extraFieldsRules->rulesFor($awardType->code)));

        $this->workflow->submit($data, $request->user());

        return redirect()->route('rewards.nominations.index')->with('success', 'Nomination submitted successfully.');
    }
```

- [ ] **Step 8: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseNominationTest"`
Expected: all tests PASS (9 from Task 10 + 8 new = 17). Then re-run the full Praise regression to confirm nothing else broke: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=Praise"`.

- [ ] **Step 9: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseExtraFieldsValidationService.php
php -l app/Http/Controllers/Rewards/PraiseNominationController.php
git add app/Services/Rewards/PraiseExtraFieldsValidationService.php tests/Unit/Rewards/PraiseExtraFieldsValidationServiceTest.php app/Http/Controllers/Rewards/PraiseNominationController.php tests/Feature/Rewards/PraiseNominationTest.php
git commit -m "feat(rewards): validate and persist award-specific extra_fields on nomination submit"
```

---

### Task 14: Vue frontend — dedicated extra-fields sub-forms

No backend tests apply to this task (Vue components aren't covered by the PHPUnit suite in this project). Verify by reading the rendered component logic carefully and cross-checking every field name against Task 13's validation rules (a typo'd field name here would pass frontend rendering but fail backend validation silently from the user's perspective).

**Files:**
- Create: `resources/js/Pages/Rewards/Nominations/ExtraFields/StiPatentsFields.vue`
- Create: `resources/js/Pages/Rewards/Nominations/ExtraFields/StiInnovationsFields.vue`
- Create: `resources/js/Pages/Rewards/Nominations/ExtraFields/PublicationFields.vue`
- Create: `resources/js/Pages/Rewards/Nominations/ExtraFields/ResearchImpactFields.vue`
- Create: `resources/js/Pages/Rewards/Nominations/ExtraFields/CommunityImpactFields.vue`
- Modify: `resources/js/Pages/Rewards/Nominations/Create.vue`

**Interfaces:**
- Consumes: `PraiseAwardType.code` (from the `awardTypes` prop already passed to `Create.vue`).
- Produces: each sub-component emits `update:modelValue` with the full `extra_fields` object (standard Vue `v-model` contract), so `Create.vue` binds `v-model="form.extra_fields"` directly.

- [ ] **Step 1: Create `StiPatentsFields.vue`**

```vue
<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Patent / Utility Model / Industrial Design Details</h3>
    <div>
      <label class="text-sm font-medium text-slate-700">Type</label>
      <select :value="modelValue.invention_type" @change="update('invention_type', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
        <option value="" disabled>Select type</option>
        <option value="patent">Patent</option>
        <option value="utility_model">Utility Model</option>
        <option value="industrial_design">Industrial Design</option>
      </select>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Title</label>
      <input :value="modelValue.title" @input="update('title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Registration No.</label>
        <input :value="modelValue.registration_no" @input="update('registration_no', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Date Issued</label>
        <input type="date" :value="modelValue.date_issued" @input="update('date_issued', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Description</label>
      <textarea :value="modelValue.description" @input="update('description', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
```

- [ ] **Step 2: Create `StiInnovationsFields.vue`**

```vue
<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Innovation Details</h3>
    <div>
      <label class="text-sm font-medium text-slate-700">Title</label>
      <input :value="modelValue.title" @input="update('title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Description</label>
      <textarea :value="modelValue.description" @input="update('description', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Units Using It</label>
        <input type="number" min="1" :value="modelValue.units_using" @input="update('units_using', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Months In Use</label>
        <input type="number" min="1" :value="modelValue.months_in_use" @input="update('months_in_use', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <label class="flex items-center gap-2 text-sm">
      <input type="checkbox" :checked="modelValue.internal_development_certified" @change="update('internal_development_certified', $event.target.checked)" />
      This innovation was developed internally by PSHS-CRC personnel
    </label>
  </div>
</template>
```

- [ ] **Step 3: Create `PublicationFields.vue`**

```vue
<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Publication Details</h3>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Journal Title</label>
        <input :value="modelValue.journal_title" @input="update('journal_title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Publisher</label>
        <input :value="modelValue.publisher" @input="update('publisher', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">ISSN</label>
        <input :value="modelValue.issn" @input="update('issn', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Journal Website</label>
        <input :value="modelValue.journal_website" @input="update('journal_website', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Year</label>
        <input type="number" :value="modelValue.year" @input="update('year', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Authorship Role</label>
        <select :value="modelValue.authorship_role" @change="update('authorship_role', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
          <option value="" disabled>Select role</option>
          <option value="lead">Lead Author</option>
          <option value="co-author">Co-Author</option>
          <option value="senior">Senior Author</option>
        </select>
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Volume</label>
        <input :value="modelValue.volume" @input="update('volume', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Number</label>
        <input :value="modelValue.number" @input="update('number', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Pagination</label>
        <input :value="modelValue.pagination" @input="update('pagination', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">DOI</label>
        <input :value="modelValue.doi" @input="update('doi', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Impact Factor</label>
        <input type="number" step="0.001" :value="modelValue.impact_factor" @input="update('impact_factor', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Quartile</label>
        <input :value="modelValue.quartile" @input="update('quartile', $event.target.value)" placeholder="Q1 / Q2 / Q3 / Q4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Indexed In</label>
      <input :value="modelValue.indexed_in" @input="update('indexed_in', $event.target.value)" placeholder="e.g. Web of Science, Scopus" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Abstract</label>
      <textarea :value="modelValue.abstract" @input="update('abstract', $event.target.value)" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
```

- [ ] **Step 4: Create `ResearchImpactFields.vue`**

```vue
<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Research Impact Details</h3>
    <p class="text-xs text-slate-500">This award is classified automatically by h-index at screening: 1&ndash;3 Emerging Researcher, 4&ndash;9 Established Researcher, 10+ Distinguished Researcher.</p>
    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">h-index</label>
        <input type="number" min="0" :value="modelValue.h_index" @input="update('h_index', Number($event.target.value))" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Google Scholar Profile URL</label>
        <input :value="modelValue.google_scholar_url" @input="update('google_scholar_url', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
    </div>
  </div>
</template>
```

- [ ] **Step 5: Create `CommunityImpactFields.vue`**

```vue
<script setup>
const props = defineProps({ modelValue: Object })
const emit = defineEmits(['update:modelValue'])
function update(field, value) {
  emit('update:modelValue', { ...props.modelValue, [field]: value })
}
function updateLeader(field, value) {
  update('project_leader', { ...(props.modelValue.project_leader || {}), [field]: value })
}
function addRow(field) {
  const rows = [...(props.modelValue[field] || []), field === 'funding_institutions' ? { name: '', amount: '' } : { name: '', role: '' }]
  update(field, rows)
}
function updateRow(field, index, key, value) {
  const rows = [...(props.modelValue[field] || [])]
  rows[index] = { ...rows[index], [key]: value }
  update(field, rows)
}
function removeRow(field, index) {
  const rows = [...(props.modelValue[field] || [])]
  rows.splice(index, 1)
  update(field, rows)
}
</script>

<template>
  <div class="space-y-4 border-t border-slate-200 pt-4">
    <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Community Impact Project Details</h3>

    <div>
      <label class="text-sm font-medium text-slate-700">Project Title</label>
      <input :value="modelValue.project_title" @input="update('project_title', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Rationale</label>
      <textarea :value="modelValue.rationale" @input="update('rationale', $event.target.value)" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Major Outputs</label>
      <textarea :value="modelValue.major_outputs" @input="update('major_outputs', $event.target.value)" rows="3" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Beneficiaries</label>
      <textarea :value="modelValue.beneficiaries_description" @input="update('beneficiaries_description', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Alignment to PSHS Mission</label>
      <textarea :value="modelValue.alignment_to_mission" @input="update('alignment_to_mission', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>

    <div class="grid grid-cols-2 gap-3">
      <div>
        <label class="text-sm font-medium text-slate-700">Duration Start</label>
        <input type="date" :value="modelValue.duration_start" @input="update('duration_start', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
      </div>
      <div>
        <label class="text-sm font-medium text-slate-700">Duration End</label>
        <input type="date" :disabled="modelValue.is_ongoing" :value="modelValue.duration_end" @input="update('duration_end', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1 disabled:bg-slate-100" />
      </div>
    </div>
    <label class="flex items-center gap-2 text-sm">
      <input type="checkbox" :checked="modelValue.is_ongoing" @change="update('is_ongoing', $event.target.checked)" /> Project is ongoing
    </label>

    <div class="border-t border-slate-100 pt-3">
      <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Project Leader</label>
      <div class="grid grid-cols-2 gap-3 mt-1">
        <input :value="modelValue.project_leader?.name" @input="updateLeader('name', $event.target.value)" placeholder="Name" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
        <input :value="modelValue.project_leader?.role" @input="updateLeader('role', $event.target.value)" placeholder="Role" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
      </div>
    </div>

    <div v-for="field in ['funding_institutions', 'collaborators', 'project_members']" :key="field" class="border-t border-slate-100 pt-3">
      <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide capitalize">{{ field.replace('_', ' ') }}</label>
      <div v-for="(row, i) in (modelValue[field] || [])" :key="i" class="flex gap-2 mt-1">
        <input
          :value="row.name"
          @input="updateRow(field, i, 'name', $event.target.value)"
          placeholder="Name"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1"
        />
        <input
          v-if="field === 'funding_institutions'"
          type="number" min="0"
          :value="row.amount"
          @input="updateRow(field, i, 'amount', Number($event.target.value))"
          placeholder="Amount"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-32"
        />
        <input
          v-else
          :value="row.role"
          @input="updateRow(field, i, 'role', $event.target.value)"
          placeholder="Role"
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-40"
        />
        <button type="button" @click="removeRow(field, i)" class="text-slate-400 hover:text-red-600 px-2">×</button>
      </div>
      <button type="button" @click="addRow(field)" class="text-xs text-indigo-600 hover:text-indigo-700 font-medium mt-1">+ Add</button>
    </div>

    <div>
      <label class="text-sm font-medium text-slate-700">Expenses Incurred</label>
      <textarea :value="modelValue.expenses_incurred" @input="update('expenses_incurred', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Ethical Considerations</label>
      <textarea :value="modelValue.ethical_considerations" @input="update('ethical_considerations', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
    <div>
      <label class="text-sm font-medium text-slate-700">Risk Mitigation</label>
      <textarea :value="modelValue.risk_mitigation" @input="update('risk_mitigation', $event.target.value)" rows="2" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1"></textarea>
    </div>
  </div>
</template>
```

- [ ] **Step 6: Wire the sub-components into `Create.vue`**

In `resources/js/Pages/Rewards/Nominations/Create.vue`, add imports after the existing `AdminLayout` import:

```js
import StiPatentsFields from './ExtraFields/StiPatentsFields.vue'
import StiInnovationsFields from './ExtraFields/StiInnovationsFields.vue'
import PublicationFields from './ExtraFields/PublicationFields.vue'
import ResearchImpactFields from './ExtraFields/ResearchImpactFields.vue'
import CommunityImpactFields from './ExtraFields/CommunityImpactFields.vue'
```

Add `extra_fields: {}` to the `useForm({...})` call (alongside the existing fields).

Add a computed property after `isTeamAward`:

```js
const extraFieldsComponents = {
  'STI-PATENTS': StiPatentsFields,
  'STI-INNOVATIONS': StiInnovationsFields,
  'PUBLICATION': PublicationFields,
  'RESEARCH-IMPACT': ResearchImpactFields,
  'COMMUNITY-IMPACT': CommunityImpactFields,
}
const extraFieldsComponent = computed(() => selectedType.value ? extraFieldsComponents[selectedType.value.code] : null)
```

Update the existing `watch(selectedType, ...)` to also reset `extra_fields`:

```js
watch(selectedType, (type) => {
  form.narrative_fields = {}
  form.extra_fields = {}
  if (type) {
    type.criteria.forEach(c => { form.narrative_fields[c.id] = '' })
  }
})
```

Finally, render the matching sub-component right after the Period field block and before the criteria-scoring block:

```vue
          <component :is="extraFieldsComponent" v-if="extraFieldsComponent" v-model="form.extra_fields" />
```

- [ ] **Step 7: Manual verification (no automated frontend tests in this project)**

Run `npm run build` (or the project's usual dev build command) inside the worktree to confirm no Vue compilation errors:

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && npm run build 2>&1 | tail -40"
```

Expected: build succeeds with no errors referencing the 5 new files or `Create.vue`.

- [ ] **Step 8: Commit**

```bash
git add resources/js/Pages/Rewards/Nominations/ExtraFields resources/js/Pages/Rewards/Nominations/Create.vue
git commit -m "feat(rewards): add dedicated nomination form fields for the 5 specialized award types"
```

---

### Task 15: PDF Blade partials per award type

**Files:**
- Create: `resources/views/rewards/praise/partials/sti-patents.blade.php`
- Create: `resources/views/rewards/praise/partials/sti-innovations.blade.php`
- Create: `resources/views/rewards/praise/partials/publication.blade.php`
- Create: `resources/views/rewards/praise/partials/community-impact.blade.php`
- Create: `resources/views/rewards/praise/partials/classification-result.blade.php`
- Modify: `resources/views/rewards/praise/pdf.blade.php`
- Modify: `tests/Feature/Rewards/PraisePdfTest.php`

**Interfaces:**
- Consumes: `$nomination->extra_fields`, `$nomination->qualification_snapshot['classification_tier']`.
- Produces: nothing consumed by later tasks — this is a leaf/output task.

- [ ] **Step 1: Write the failing tests**

Rendering the Blade view directly (not round-tripping through mPDF) is the reliable way to assert on PDF *content* — a compiled PDF's byte stream isn't reliably greppable for plain text. Add to `tests/Feature/Rewards/PraisePdfTest.php`:

```php
    public function test_pdf_view_renders_classification_result_for_a_classification_award(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'RI-PDF-TEST', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION,
            'classification_rule' => ['field' => 'h_index', 'bands' => [['min' => 4, 'max' => 9, 'label' => 'Established Researcher']]],
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'extra_fields' => ['h_index' => 6],
            'qualification_snapshot' => ['classification_tier' => 'Established Researcher', 'classification_value' => 6],
        ])->fresh(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', ['nomination' => $nomination, 'criterionAverages' => [], 'weightedTotal' => 0])->render();

        $this->assertStringContainsString('Established Researcher', $html);
    }

    public function test_pdf_view_renders_community_impact_project_data(): void
    {
        $type = PraiseAwardType::create(['code' => 'CI-PDF-TEST', 'name' => 'Community Impact']);
        $criterion = $type->criteria()->create(['label' => 'Impact and Sustainability', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [$criterion->id => 'Great project.'],
            'extra_fields' => [
                'project_title' => 'Community Reading Program',
                'project_leader' => ['name' => 'Juan Dela Cruz', 'role' => 'Lead'],
            ],
        ])->fresh(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', ['nomination' => $nomination, 'criterionAverages' => [], 'weightedTotal' => 0])->render();

        $this->assertStringContainsString('Community Reading Program', $html);
        $this->assertStringContainsString('Juan Dela Cruz', $html);
    }

    public function test_generates_a_pdf_for_a_classification_award_without_error(): void
    {
        Storage::fake('s3');

        $type = PraiseAwardType::create(['code' => 'RI-PDF-TEST2', 'name' => 'Research Impact', 'scoring_mode' => PraiseAwardType::SCORING_CLASSIFICATION]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'extra_fields' => ['h_index' => 6],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraisePdfTest"`
Expected: the 2 content-assertion tests FAIL — today's `pdf.blade.php` renders nothing about classification tiers or `extra_fields`, so neither string appears in the output. The third ("without error") test PASSES already (mPDF happily renders the unchanged template with no error) — that's expected and fine; it's a regression safety net, not the test driving this task's change.

- [ ] **Step 3: Create the 5 partials**

`resources/views/rewards/praise/partials/sti-patents.blade.php`:

```blade
<div class="field-row"><label>Type:</label> {{ ucwords(str_replace('_', ' ', $nomination->extra_fields['invention_type'] ?? '')) }}</div>
<div class="field-row"><label>Title:</label> {{ $nomination->extra_fields['title'] ?? '' }}</div>
<div class="field-row"><label>Registration No.:</label> {{ $nomination->extra_fields['registration_no'] ?? '' }}</div>
<div class="field-row"><label>Date Issued:</label> {{ $nomination->extra_fields['date_issued'] ?? '' }}</div>
<div class="field-row"><label>Description:</label> {{ $nomination->extra_fields['description'] ?? '' }}</div>
```

`resources/views/rewards/praise/partials/sti-innovations.blade.php`:

```blade
<div class="field-row"><label>Title:</label> {{ $nomination->extra_fields['title'] ?? '' }}</div>
<div class="field-row"><label>Description:</label> {{ $nomination->extra_fields['description'] ?? '' }}</div>
<div class="field-row"><label>Units Using:</label> {{ $nomination->extra_fields['units_using'] ?? '' }}</div>
<div class="field-row"><label>Months In Use:</label> {{ $nomination->extra_fields['months_in_use'] ?? '' }}</div>
<div class="field-row"><label>Internally Developed:</label> {{ ($nomination->extra_fields['internal_development_certified'] ?? false) ? 'Yes' : 'No' }}</div>
```

`resources/views/rewards/praise/partials/publication.blade.php`:

```blade
<div class="field-row"><label>Journal:</label> {{ $nomination->extra_fields['journal_title'] ?? '' }} ({{ $nomination->extra_fields['publisher'] ?? '' }}, {{ $nomination->extra_fields['year'] ?? '' }})</div>
<div class="field-row"><label>Authorship Role:</label> {{ ucfirst($nomination->extra_fields['authorship_role'] ?? '') }}</div>
<div class="field-row"><label>DOI:</label> {{ $nomination->extra_fields['doi'] ?? '—' }}</div>
<div class="field-row"><label>Indexed In:</label> {{ $nomination->extra_fields['indexed_in'] ?? '—' }}</div>
<div class="field-row"><label>Abstract:</label> {{ $nomination->extra_fields['abstract'] ?? '' }}</div>
```

`resources/views/rewards/praise/partials/community-impact.blade.php`:

```blade
<div class="field-row"><label>Project Title:</label> {{ $nomination->extra_fields['project_title'] ?? '' }}</div>
<div class="field-row"><label>Project Leader:</label> {{ $nomination->extra_fields['project_leader']['name'] ?? '' }} ({{ $nomination->extra_fields['project_leader']['role'] ?? '' }})</div>
<div class="field-row"><label>Duration:</label> {{ $nomination->extra_fields['duration_start'] ?? '' }} &ndash; {{ ($nomination->extra_fields['is_ongoing'] ?? false) ? 'ongoing' : ($nomination->extra_fields['duration_end'] ?? '') }}</div>
<div class="field-row"><label>Rationale:</label> {{ $nomination->extra_fields['rationale'] ?? '' }}</div>
<div class="field-row"><label>Major Outputs:</label> {{ $nomination->extra_fields['major_outputs'] ?? '' }}</div>
<div class="field-row"><label>Beneficiaries:</label> {{ $nomination->extra_fields['beneficiaries_description'] ?? '' }}</div>
```

`resources/views/rewards/praise/partials/classification-result.blade.php`:

```blade
<table class="criteria">
    <thead><tr><th>Classification Field</th><th>Value</th><th>Tier</th></tr></thead>
    <tbody>
        <tr class="total-row">
            <td>{{ $nomination->qualification_snapshot['classification_tier'] ? ucwords(str_replace('_', ' ', $nomination->awardType->classification_rule['field'] ?? '')) : '—' }}</td>
            <td>{{ $nomination->qualification_snapshot['classification_value'] ?? '—' }}</td>
            <td>{{ $nomination->qualification_snapshot['classification_tier'] ?? 'Not yet classified' }}</td>
        </tr>
    </tbody>
</table>
```

- [ ] **Step 4: Wire the partials into `pdf.blade.php`**

In `resources/views/rewards/praise/pdf.blade.php`, immediately after the `@if($nomination->qualification_snapshot)` checklist block and before the `@if($nomination->awardType->scoring_mode === 'scored' ...)` criteria table, add:

```blade
    @php($extraFieldsPartial = [
        'STI-PATENTS' => 'rewards.praise.partials.sti-patents',
        'STI-INNOVATIONS' => 'rewards.praise.partials.sti-innovations',
        'PUBLICATION' => 'rewards.praise.partials.publication',
        'COMMUNITY-IMPACT' => 'rewards.praise.partials.community-impact',
    ][$nomination->awardType->code] ?? null)
    @if($extraFieldsPartial)
        @include($extraFieldsPartial)
    @endif

    @if($nomination->awardType->isClassification())
        @include('rewards.praise.partials.classification-result')
    @endif
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraisePdfTest"`
Expected: all 6 tests PASS (3 existing + 3 new).

- [ ] **Step 6: Lint and commit**

```bash
git add resources/views/rewards/praise/partials resources/views/rewards/praise/pdf.blade.php tests/Feature/Rewards/PraisePdfTest.php
git commit -m "feat(rewards): add PDF partials for the 5 award types with extra_fields and classification results"
```

---

### Task 16: Evaluation panel & nomination detail — composition progress and resolved scores

**Files:**
- Modify: `app/Http/Controllers/Rewards/PraiseEvaluationController.php`
- Modify: `app/Http/Controllers/Rewards/PraiseNominationController.php`
- Modify: `resources/js/Pages/Rewards/Evaluations/Panel.vue`
- Modify: `resources/js/Pages/Rewards/Nominations/Show.vue`
- Modify: `tests/Feature/Rewards/PraiseEvaluationTest.php`

**Interfaces:**
- Consumes: `PraiseScoringService::ratersMeetingComposition()` (Task 9), `PraiseScoringService::weightedTotal()` (Task 8).
- Produces: nothing consumed by later tasks — this is display polish, the last task before final regression.

- [ ] **Step 1: Write the failing backend test**

Add to `tests/Feature/Rewards/PraiseEvaluationTest.php`:

```php
    public function test_evaluation_panel_exposes_composition_progress_for_specialist_rated_awards(): void
    {
        $type = PraiseAwardType::create([
            'code' => 'STI-INN-PANEL-TEST', 'name' => 'STI Innovations',
            'rater_composition' => ['end_user' => 2, 'tech_specialist' => 1],
        ]);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
        $endUser = $this->specialistSeat($type, 'end_user');
        \App\Models\PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $criterion->id, 'rater_id' => $endUser->id, 'score' => 80]);
        $viewer = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $viewer->id, 'level' => 'campus', 'seat' => 'HR', 'active_from' => now()->subMonth()->toDateString(),
        ]);

        $response = $this->actingAs($viewer)->get(route('rewards.evaluations.panel'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('nominations.0.composition_progress.end_user.complete', 1)
            ->where('nominations.0.composition_progress.end_user.required', 2)
        );
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseEvaluationTest"`
Expected: FAIL — `composition_progress` isn't in the panel's props yet.

- [ ] **Step 3: Add `composition_progress` to `PraiseEvaluationController::panel()`**

Replace the `panel()` method's mapping closure in `app/Http/Controllers/Rewards/PraiseEvaluationController.php`:

```php
    public function panel(Request $request)
    {
        $this->authorize('rewards.evaluate');

        $nominations = PraiseNomination::with(['awardType.criteria', 'nominee'])
            ->whereIn('status', [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION])
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($n) use ($request) {
                $myScores = $n->criterionScores()->where('rater_id', $request->user()->id)->get()->keyBy('criterion_id');
                $n->my_scores = $myScores;
                $n->criterion_averages = $this->scoring->criterionAverages($n);
                $n->raters_complete = $this->scoring->distinctRatersWhoScoredAllCriteria($n);
                $n->composition_progress = $n->awardType->hasRaterComposition()
                    ? $this->scoring->ratersMeetingComposition($n)['progress']
                    : null;

                return $n;
            });

        return Inertia::render('Rewards/Evaluations/Panel', ['nominations' => $nominations]);
    }
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseEvaluationTest"`
Expected: all 10 tests PASS (9 existing after Task 11 + 1 new).

- [ ] **Step 5: Update `Panel.vue` to show composition progress**

In `resources/js/Pages/Rewards/Evaluations/Panel.vue`, replace the raters-complete line:

```vue
            <div class="text-xs text-slate-500" v-if="!n.composition_progress">{{ n.raters_complete }}/{{ n.award_type.min_evaluators }} raters complete</div>
            <div class="text-xs text-slate-500 flex gap-3" v-else>
              <span v-for="(p, role) in n.composition_progress" :key="role">{{ role.replace(/_/g, ' ') }}: {{ p.complete }}/{{ p.required }}</span>
            </div>
```

(This replaces the single existing `<div class="text-xs text-slate-500">{{ n.raters_complete }}/{{ n.award_type.min_evaluators }} raters complete</div>` line.)

- [ ] **Step 6: Add `weighted_total` to `PraiseNominationController::show()` and display it in `Show.vue`**

In `app/Http/Controllers/Rewards/PraiseNominationController.php`, update `show()`:

```php
    public function show(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $praiseNomination->load([
            'awardType.criteria', 'nominee', 'nominator',
            'criterionScores.criterion', 'criterionScores.rater',
            'reward', 'logs.actor',
        ]);
        $praiseNomination->criterion_averages = app(\App\Services\Rewards\PraiseScoringService::class)->criterionAverages($praiseNomination);
        $praiseNomination->weighted_total = $praiseNomination->awardType->scoring_mode === 'scored'
            ? app(\App\Services\Rewards\PraiseScoringService::class)->weightedTotal($praiseNomination)
            : null;

        return Inertia::render('Rewards/Nominations/Show', ['nomination' => $praiseNomination]);
    }
```

In `resources/js/Pages/Rewards/Nominations/Show.vue`, add after the closing `</div>` of the `narrative_fields` block (still inside the first card):

```vue
        <div v-if="nomination.qualification_snapshot?.classification_tier" class="mt-4 border-t border-slate-200 pt-4">
          <p class="text-sm font-medium text-slate-700">Classification: <span class="text-indigo-700">{{ nomination.qualification_snapshot.classification_tier }}</span></p>
        </div>

        <div v-if="nomination.weighted_total !== null && nomination.weighted_total !== undefined" class="mt-4 border-t border-slate-200 pt-4">
          <p class="text-sm font-medium text-slate-700">Weighted Total Score: {{ nomination.weighted_total }}</p>
        </div>

        <div v-if="nomination.extra_fields" class="mt-4 border-t border-slate-200 pt-4 space-y-1">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Additional Details</p>
          <div v-for="(value, key) in nomination.extra_fields" :key="key" class="text-sm text-slate-600">
            <span class="font-medium">{{ key.replace(/_/g, ' ') }}:</span>
            <span v-if="typeof value === 'object'"> {{ JSON.stringify(value) }}</span>
            <span v-else> {{ value }}</span>
          </div>
        </div>
```

- [ ] **Step 7: Run the full Praise regression**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=Praise"`
Expected: all Praise tests PASS with no regressions.

- [ ] **Step 8: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseEvaluationController.php
php -l app/Http/Controllers/Rewards/PraiseNominationController.php
git add app/Http/Controllers/Rewards/PraiseEvaluationController.php app/Http/Controllers/Rewards/PraiseNominationController.php resources/js/Pages/Rewards/Evaluations/Panel.vue resources/js/Pages/Rewards/Nominations/Show.vue tests/Feature/Rewards/PraiseEvaluationTest.php
git commit -m "feat(rewards): show composition progress, weighted totals, and extra fields in the UI"
```

---

### Task 17: Full regression and finishing the branch

- [ ] **Step 1: Run the complete Praise-filtered regression suite**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && OTEL_SDK_DISABLED=true php artisan test --filter=Praise"`
Expected: all tests PASS (Phase 1's 62 + Phase 2's ~60 new/modified = roughly 120+ tests, exact count depends on final tallies from each task above). Investigate and fix any failure before proceeding — do not skip to Step 2 with red tests.

- [ ] **Step 2: Frontend build check**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase2-specialized-awards && npm run build 2>&1 | tail -40"`
Expected: clean build, no errors.

- [ ] **Step 3: Invoke the finishing-a-development-branch skill**

Announce and use `superpowers:finishing-a-development-branch`. Base branch is `main`. This worktree is at `.worktrees/praise-phase2-specialized-awards` (created via `git worktree add`, not under `.claude/worktrees` or a native tool — cleanup in that skill's Step 6 applies the `.worktrees/` path rule).

Present the standard 3-option menu and follow whichever the user chooses.
