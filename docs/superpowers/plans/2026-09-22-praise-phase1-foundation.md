# PRAISE Rewards & Recognition — Phase 1 (Foundation) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the never-populated generic `RewardType`→`RewardNomination` pipeline with a structured, weighted-criteria PRAISE engine and implement the 10 non-specialized, campus-level award types with official-form-accurate nomination, screening, evaluation, approval, award-recording, and PDF generation.

**Architecture:** Five new tables (`praise_award_types`, `praise_award_criteria`, `praise_nominations`, `praise_criterion_scores`, `praise_committee_members`) replace four never-seeded tables outright (no data migration needed — confirmed zero rows exist). A `PraiseWorkflowService` owns all status transitions and logging (submit → screen → evaluate → decide), backed by `PraiseQualificationService` (years-employed + VS-rating checks against existing HR data) and `PraiseScoringService` (weighted criterion aggregation, replacing the manual's paper tabulation sheet). One data-driven Vue nomination form and one shared PDF template serve all 10 award types, since they share an identical shape (photo box, Yes/No attachment checklist, N weighted narrative criteria, 3-signature certification) — this is a deliberate DRY simplification from the spec's per-award-type file suggestion, documented in Global Constraints below.

**Tech Stack:** Laravel 12 / PHP 8.4 (Docker service `php`), Vue 3 `<script setup>` plain JS + Inertia 2 + Tailwind, mPDF 8, PHPUnit feature/unit tests with `RefreshDatabase`.

**Spec:** `docs/superpowers/specs/2026-09-22-praise-phase1-foundation-design.md` — this plan implements all of it. Phases 2–4 (specialized awards, in-app surveys, system-level tier + appeals + annual reporting) are separate, later plans.

## Global Constraints

- **10 award types, not 8** — an earlier shorthand in this project's chat undercounted them; the approved, detailed design (and this plan) implements exactly 10: Outstanding Employee Level 1, Level 2 Non-Teaching, Level 2 Teaching (Sinagtala Teaching Excellence), Exemplary Behavior, Cost-Economy Measure, Exemplary Newly Hired, Loyalty, Service, Best Organizational Unit, Top-rated Teacher.
- **No employee discipline-case table exists.** `discipline_cases` (audited during planning) is scoped to **students**, not employees. The spec's "clearance_ok" auto-check has no data source — it becomes a manual attestation checkbox on the nomination form (`clearance_attested`), stored in `qualification_snapshot` alongside `cash_advance_attested`, matching how the paper forms already work. Only `years_employed` and `vs_rating` are computed automatically.
- **`nominee_id` is nullable** on `praise_nominations` (the spec's table didn't mark it so). Team/unit awards (Best Organizational Unit) have no single nominee — `team_members` (JSON) carries the roster instead.
- **`min_evaluators`** (unsignedTinyInteger, default 1) is added to `praise_award_types` — named in spec §5's prose but missing from its §4.1 column table. This plan's migration includes it; it drives evaluation quorum.
- **One generic nomination form, not 10.** All 10 award types share an identical shape (photo box, 4 Yes/No attachment checkboxes, N weighted criteria each with guidance text + a narrative box, 3-signature certification). A single data-driven `Create.vue` renders the right criteria set per award type. Deviates from spec §9's "one dedicated form per award type" suggestion — the manual-accuracy goal is preserved (rendered output matches each printed form), the file count is not multiplied by 10.
- **One generic PDF criteria-table partial, not 10** — same rationale, applied to `resources/views/rewards/praise/*.blade.php`.
- **No nominee photo upload in Phase 1.** No `users`/`EmployeeProfile` photo field exists to source it from (confirmed during planning). The PDF renders an empty photo box, matching a blank paper form before a photo is pasted in. A photo-upload fast-follow is out of scope here.
- **Heavy logic lives in `app/Services/Rewards/*`, not controllers** — per this project's own CLAUDE.md convention ("Thin controllers; heavy logic goes in Service classes"), which the *old* Reward* controllers didn't follow. This rebuild does.
- **`draft` stays in the status enum** for future-proofing but is never produced by Phase 1's UI/controllers — nominations are created directly as `submitted`. No draft-save UX is built (YAGNI; not required by the manual or the spec).
- **Route names and Vue page paths are kept** (`rewards.types.*`, `rewards.nominations.*`, `rewards.evaluations.*`, `rewards.approvals.*`, `rewards.awards.*`, `rewards.dashboard`, `rewards.reports`) — controllers and models behind them are replaced, not the URLs, so nothing outside this module needs to change. New: `rewards.committee.*` and `rewards.nominations.pdf`. Removed: `rewards.evaluations.update` (superseded — re-submitting the same rater's scores via `evaluations.store` replaces a single-evaluation-record edit, since scoring is now per-criterion, not a single row).
- **`rewards.*` permissions are extended, not renamed** — `rewards.nominate`/`rewards.evaluate`/`rewards.approve`/`rewards.manage` keep their meaning (Gantimpala shares this namespace and is untouched); `rewards.committee.manage` is new.
- Project rules: plain JS (no TypeScript), Inertia pages only, thin controllers, stage files **by path** (never `git add -A` / `.`), never `--no-verify`, never force-push. Work on branch `feat/praise-rewards-recognition-phase1` (already created off the current tree). Do not push or deploy without being asked.
- Every commit message ends with these two trailer lines:
  ```
  Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
  ```
- Test command (quiet). Replace `FILTER` with a class or method name:
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=FILTER"`
- Lint changed files before each commit via the project's `lint` skill (PHP syntax-check).

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_09_22_000001_create_praise_core_tables.php` (create) | Drop 4 old reward_* tables; create 5 praise_* tables; repoint `rewards`/`recognition_logs` FKs |
| `app/Models/PraiseAwardType.php`, `PraiseAwardCriterion.php`, `PraiseNomination.php`, `PraiseCriterionScore.php`, `PraiseCommitteeMember.php` (create) | Eloquent models |
| `app/Models/RewardType.php`, `RewardNomination.php`, `RewardEvaluation.php`, `RewardApproval.php` (delete) | Superseded |
| `app/Models/Reward.php`, `RecognitionLog.php` (modify) | Repoint `nomination()` to `PraiseNomination` |
| `app/Models/User.php` (modify) | Add `praiseCommitteeMemberships()`, `isPraiseCommitteeMember()`, `isPraiseCommitteeChair()` |
| `app/Services/Rewards/PraiseQualificationService.php` (create) | Years-employed + VS-rating computation |
| `app/Services/Rewards/PraiseScoringService.php` (create) | Weighted criterion-score aggregation, quorum counting |
| `app/Services/Rewards/PraiseWorkflowService.php` (create) | submit/screen/recordEvaluation/decide + logging |
| `app/Services/Rewards/PraisePdfService.php` (create) | mPDF generation, S3 storage, QR |
| `database/seeders/PraiseAwardTypeSeeder.php` (create) | 10 award types + criteria |
| `database/seeders/PermissionsSeeder.php`, `RolePermissionSeeder.php` (modify) | `rewards.committee.manage` |
| `app/Http/Controllers/Rewards/PraiseCommitteeController.php` (create) | Committee membership CRUD |
| `app/Http/Controllers/Rewards/RewardTypeController.php`, `RewardNominationController.php`, `RewardEvaluationController.php`, `RewardApprovalController.php` (delete) | Superseded |
| `app/Http/Controllers/Rewards/PraiseAwardTypeController.php`, `PraiseNominationController.php`, `PraiseEvaluationController.php`, `PraiseApprovalController.php` (create) | New controllers |
| `app/Http/Controllers/Rewards/RewardController.php`, `RecognitionReportController.php` (modify) | Repoint to `PraiseNomination` |
| `routes/web.php` (modify) | Repoint class references; add committee + PDF routes; remove `evaluations.update` |
| `resources/js/Layouts/navigation.js` (modify) | Add Committee link |
| `resources/views/rewards/praise/pdf.blade.php`, `criteria-table.blade.php` (create) | Shared PDF template |
| `resources/js/Pages/Rewards/RewardTypes/Index.vue`, `Nominations/Create.vue`, `Nominations/Index.vue`, `Nominations/Show.vue`, `Evaluations/Panel.vue`, `Approvals/Index.vue` (rewrite) | Data-driven UI |
| `resources/js/Pages/Rewards/Committee/Index.vue` (create) | Committee membership UI |
| `tests/Unit/Rewards/*`, `tests/Feature/Rewards/*` (create) | Test coverage |

---

### Task 1: Praise schema migration

**Files:**
- Create: `database/migrations/2026_09_22_000001_create_praise_core_tables.php`
- Test: `tests/Feature/Rewards/PraiseSchemaTest.php`

**Interfaces:**
- Produces: tables `praise_award_types`, `praise_award_criteria`, `praise_nominations`, `praise_criterion_scores`, `praise_committee_members`; `rewards.nomination_id` and `recognition_logs.nomination_id` now FK to `praise_nominations`. All later tasks build on these exact column names.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseSchemaTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PraiseSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_reward_tables_are_gone(): void
    {
        $this->assertFalse(Schema::hasTable('reward_types'));
        $this->assertFalse(Schema::hasTable('reward_nominations'));
        $this->assertFalse(Schema::hasTable('reward_evaluations'));
        $this->assertFalse(Schema::hasTable('reward_approvals'));
    }

    public function test_new_praise_tables_exist_with_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_award_types', [
            'code', 'name', 'level', 'category', 'scoring_mode',
            'min_years_employed', 'min_vs_rating_periods', 'requires_clearance',
            'min_evaluators', 'campus_cash_prize_max', 'is_active',
        ]));
        $this->assertTrue(Schema::hasColumns('praise_award_criteria', ['award_type_id', 'label', 'weight', 'sort_order']));
        $this->assertTrue(Schema::hasColumns('praise_nominations', [
            'award_type_id', 'level', 'nominee_id', 'nominated_by', 'narrative_fields',
            'qualification_snapshot', 'status', 'pdf_path',
        ]));
        $this->assertTrue(Schema::hasColumns('praise_criterion_scores', ['nomination_id', 'criterion_id', 'rater_id', 'score']));
        $this->assertTrue(Schema::hasColumns('praise_committee_members', ['user_id', 'level', 'seat', 'is_chairperson', 'active_from']));
    }

    public function test_nominee_id_is_nullable_for_team_awards(): void
    {
        $typeId = DB::table('praise_award_types')->insertGetId([
            'code' => 'TEAM', 'name' => 'Best Unit', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Nominator', 'email' => 'nominator@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $typeId, 'nominated_by' => $userId,
            'narrative_fields' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('praise_nominations', ['id' => $id, 'nominee_id' => null]);
    }

    public function test_rewards_and_recognition_logs_fk_reference_praise_nominations(): void
    {
        $typeId = DB::table('praise_award_types')->insertGetId([
            'code' => 'TEST', 'name' => 'Test Award', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Test User', 'email' => 'test@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $typeId, 'nominated_by' => $userId,
            'narrative_fields' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rewardId = DB::table('rewards')->insertGetId([
            'nomination_id' => $nominationId, 'award_date' => now()->toDateString(),
            'incentive_type' => 'certificate', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertDatabaseHas('rewards', ['id' => $rewardId, 'nomination_id' => $nominationId]);

        $this->expectException(QueryException::class);
        DB::table('rewards')->insert([
            'nomination_id' => 999999, 'award_date' => now()->toDateString(),
            'incentive_type' => 'certificate', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseSchemaTest`
Expected: FAIL — tables `praise_award_types` etc. do not exist.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_09_22_000001_create_praise_core_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rewards', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });

        Schema::dropIfExists('reward_evaluations');
        Schema::dropIfExists('reward_approvals');
        Schema::dropIfExists('reward_nominations');
        Schema::dropIfExists('reward_types');

        Schema::create('praise_award_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('official_form_no')->nullable();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->enum('category', ['individual', 'team'])->default('individual');
            $table->enum('scoring_mode', ['scored', 'eligibility_only'])->default('scored');
            $table->unsignedTinyInteger('min_years_employed')->nullable();
            $table->unsignedTinyInteger('min_vs_rating_periods')->nullable();
            $table->boolean('requires_clearance')->default(true);
            $table->unsignedTinyInteger('min_evaluators')->default(1);
            $table->decimal('campus_cash_prize_max', 10, 2)->nullable();
            $table->string('campus_incentive_note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index('is_active');
            $table->index('level');
        });

        Schema::create('praise_award_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_type_id')->constrained('praise_award_types')->cascadeOnDelete();
            $table->string('label');
            $table->text('description')->nullable();
            $table->decimal('weight', 5, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('sub_criteria')->nullable();
            $table->timestamps();

            $table->index(['award_type_id', 'sort_order']);
        });

        Schema::create('praise_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('award_type_id')->constrained('praise_award_types')->cascadeOnDelete();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->foreignId('nominee_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('nominated_by')->constrained('users')->cascadeOnDelete();
            $table->json('team_members')->nullable();
            $table->json('narrative_fields');
            $table->json('supporting_documents')->nullable();
            $table->json('qualification_snapshot')->nullable();
            $table->enum('status', [
                'draft', 'submitted', 'screened_pass', 'screened_fail',
                'under_evaluation', 'evaluated', 'approved', 'rejected', 'awarded',
            ])->default('submitted');
            $table->string('period')->nullable();
            $table->text('remarks')->nullable();
            $table->string('pdf_path')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('status');
            $table->index(['nominee_id', 'award_type_id']);
            $table->index('nominated_by');
        });

        Schema::create('praise_criterion_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('praise_award_criteria')->cascadeOnDelete();
            $table->foreignId('rater_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('score', 5, 2);
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'criterion_id', 'rater_id'], 'praise_scores_unique');
        });

        Schema::create('praise_committee_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('level', ['campus', 'system'])->default('campus');
            $table->string('seat');
            $table->boolean('is_chairperson')->default(false);
            $table->boolean('is_secretariat')->default(false);
            $table->date('active_from');
            $table->date('active_until')->nullable();
            $table->timestamps();

            $table->index(['level', 'active_from', 'active_until'], 'praise_committee_active_idx');
        });

        Schema::table('rewards', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('praise_nominations')->cascadeOnDelete();
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('praise_nominations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rewards', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->dropForeign(['nomination_id']);
        });

        Schema::dropIfExists('praise_committee_members');
        Schema::dropIfExists('praise_criterion_scores');
        Schema::dropIfExists('praise_nominations');
        Schema::dropIfExists('praise_award_criteria');
        Schema::dropIfExists('praise_award_types');

        Schema::create('reward_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('category', ['individual', 'team'])->default('individual');
            $table->enum('type', ['monetary', 'non_monetary', 'mixed'])->default('non_monetary');
            $table->text('criteria')->nullable();
            $table->enum('frequency', ['monthly', 'quarterly', 'annual', 'ad_hoc'])->default('annual');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index('category');
            $table->index('frequency');
            $table->index('is_active');
        });

        Schema::create('reward_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reward_type_id')->constrained('reward_types')->cascadeOnDelete();
            $table->foreignId('nominee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('nominated_by')->constrained('users')->cascadeOnDelete();
            $table->text('justification');
            $table->json('supporting_documents')->nullable();
            $table->enum('status', ['pending', 'screened', 'evaluated', 'approved', 'rejected'])->default('pending');
            $table->string('period')->nullable();
            $table->string('team_name')->nullable();
            $table->text('remarks')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('status');
            $table->index(['nominee_id', 'reward_type_id']);
            $table->index('nominated_by');
        });

        Schema::create('reward_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('reward_nominations')->cascadeOnDelete();
            $table->foreignId('evaluator_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('score')->nullable();
            $table->text('remarks')->nullable();
            $table->enum('evaluation_stage', ['screening', 'final'])->default('screening');
            $table->json('criterion_scores')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'evaluator_id', 'evaluation_stage'], 'reward_evals_unique');
            $table->index('evaluation_stage');
            $table->index('evaluator_id');
        });

        Schema::create('reward_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('reward_nominations')->cascadeOnDelete();
            $table->foreignId('approver_id')->constrained('users')->cascadeOnDelete();
            $table->enum('decision', ['approved', 'rejected', 'deferred'])->nullable();
            $table->text('remarks')->nullable();
            $table->enum('level', ['committee', 'head_of_office'])->default('committee');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['nomination_id', 'level']);
            $table->index(['nomination_id', 'decision']);
            $table->index('level');
        });

        Schema::table('rewards', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('reward_nominations')->cascadeOnDelete();
        });
        Schema::table('recognition_logs', function (Blueprint $table) {
            $table->foreign('nomination_id')->references('id')->on('reward_nominations')->cascadeOnDelete();
        });
    }
};
```

- [ ] **Step 4: Run the migration in dev and run the test**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_22_000001_create_praise_core_tables.php"
```

Run: the test command with `FILTER=PraiseSchemaTest`
Expected: PASS (4 tests).

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add database/migrations/2026_09_22_000001_create_praise_core_tables.php tests/Feature/Rewards/PraiseSchemaTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): replace reward_* tables with structured praise_* schema

Drops reward_types/reward_nominations/reward_evaluations/reward_approvals
(confirmed empty in every environment) and creates praise_award_types,
praise_award_criteria, praise_nominations, praise_criterion_scores, and
praise_committee_members. Repoints rewards.nomination_id and
recognition_logs.nomination_id at praise_nominations.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 2: Praise Eloquent models

**Files:**
- Create: `app/Models/PraiseAwardType.php`, `app/Models/PraiseAwardCriterion.php`, `app/Models/PraiseNomination.php`, `app/Models/PraiseCriterionScore.php`, `app/Models/PraiseCommitteeMember.php`
- Delete: `app/Models/RewardType.php`, `app/Models/RewardNomination.php`, `app/Models/RewardEvaluation.php`, `app/Models/RewardApproval.php`
- Modify: `app/Models/Reward.php:26`, `app/Models/RecognitionLog.php:27`
- Test: `tests/Feature/Rewards/PraiseModelTest.php`

**Interfaces:**
- Consumes: tables from Task 1.
- Produces: `PraiseAwardType::criteria()` (ordered by `sort_order`), `::nominations()`, `::isEligibilityOnly(): bool`; `PraiseAwardCriterion::awardType()`, `::scores()`; `PraiseNomination::STATUS_*` constants (`DRAFT`, `SUBMITTED`, `SCREENED_PASS`, `SCREENED_FAIL`, `UNDER_EVALUATION`, `EVALUATED`, `APPROVED`, `REJECTED`, `AWARDED`), `::awardType()`, `::nominee()`, `::nominator()`, `::criterionScores()`, `::reward()`, `::logs()`; `PraiseCriterionScore::nomination()`, `::criterion()`, `::rater()`; `PraiseCommitteeMember::user()`, `::activeAt(string $level, ?string $date = null)` (static). All later tasks reference these exact names.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseModelTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_award_type_orders_criteria_by_sort_order(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Second', 'weight' => 50, 'sort_order' => 2]);
        PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'First', 'weight' => 50, 'sort_order' => 1]);

        $this->assertSame(['First', 'Second'], $type->criteria()->pluck('label')->toArray());
        $this->assertFalse($type->isEligibilityOnly());
    }

    public function test_nomination_relates_to_award_type_nominee_and_nominator(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nominee = User::factory()->create();
        $nominator = User::factory()->create();

        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'nominated_by' => $nominator->id,
            'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->assertTrue($nomination->awardType->is($type));
        $this->assertTrue($nomination->nominee->is($nominee));
        $this->assertTrue($nomination->nominator->is($nominator));
    }

    public function test_nomination_supports_nullable_nominee_for_team_awards(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $nominator = User::factory()->create();

        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => $nominator->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [],
        ]);

        $this->assertNull($nomination->nominee_id);
        $this->assertSame(['Registrar Office'], $nomination->team_members);
    }

    public function test_criterion_score_relates_to_nomination_criterion_and_rater(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $criterion = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'C1', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [],
        ]);
        $rater = User::factory()->create();

        $score = PraiseCriterionScore::create([
            'nomination_id' => $nomination->id,
            'criterion_id' => $criterion->id,
            'rater_id' => $rater->id,
            'score' => 87.5,
        ]);

        $this->assertTrue($score->nomination->is($nomination));
        $this->assertTrue($score->criterion->is($criterion));
        $this->assertTrue($score->rater->is($rater));
    }

    public function test_committee_member_active_at_respects_date_window(): void
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => '2026-01-01', 'active_until' => '2026-06-30',
        ]);

        $this->assertTrue($user->is(PraiseCommitteeMember::activeAt('campus', '2026-03-01')->first()->user));
        $this->assertNull(PraiseCommitteeMember::activeAt('campus', '2026-09-01')->first());
    }

    public function test_reward_and_recognition_log_relate_to_praise_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [],
        ]);

        $reward = Reward::create([
            'nomination_id' => $nomination->id, 'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);
        $log = RecognitionLog::create([
            'nomination_id' => $nomination->id, 'actor_id' => $nomination->nominated_by,
            'action' => 'submitted', 'status_snapshot' => 'submitted',
        ]);

        $this->assertTrue($reward->nomination->is($nomination));
        $this->assertTrue($log->nomination->is($nomination));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseModelTest`
Expected: FAIL — `Class "App\Models\PraiseAwardType" not found`.

- [ ] **Step 3: Create the five new models**

Create `app/Models/PraiseAwardType.php`:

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

    protected $fillable = [
        'code', 'name', 'official_form_no', 'level', 'category', 'scoring_mode',
        'min_years_employed', 'min_vs_rating_periods', 'requires_clearance',
        'min_evaluators', 'campus_cash_prize_max', 'campus_incentive_note',
        'is_active', 'created_by',
    ];

    protected $casts = [
        'requires_clearance' => 'boolean',
        'is_active' => 'boolean',
        'campus_cash_prize_max' => 'decimal:2',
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
}
```

Create `app/Models/PraiseAwardCriterion.php`:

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
}
```

Create `app/Models/PraiseNomination.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PraiseNomination extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_SCREENED_PASS = 'screened_pass';
    public const STATUS_SCREENED_FAIL = 'screened_fail';
    public const STATUS_UNDER_EVALUATION = 'under_evaluation';
    public const STATUS_EVALUATED = 'evaluated';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_AWARDED = 'awarded';

    protected $fillable = [
        'award_type_id', 'level', 'nominee_id', 'nominated_by', 'team_members',
        'narrative_fields', 'supporting_documents', 'qualification_snapshot',
        'status', 'period', 'remarks', 'pdf_path',
    ];

    protected $casts = [
        'team_members' => 'array',
        'narrative_fields' => 'array',
        'supporting_documents' => 'array',
        'qualification_snapshot' => 'array',
    ];

    protected $attributes = [
        'level' => 'campus',
        'status' => self::STATUS_SUBMITTED,
    ];

    public function awardType()
    {
        return $this->belongsTo(PraiseAwardType::class, 'award_type_id');
    }

    public function nominee()
    {
        return $this->belongsTo(User::class, 'nominee_id');
    }

    public function nominator()
    {
        return $this->belongsTo(User::class, 'nominated_by');
    }

    public function criterionScores()
    {
        return $this->hasMany(PraiseCriterionScore::class, 'nomination_id');
    }

    public function reward()
    {
        return $this->hasOne(Reward::class, 'nomination_id');
    }

    public function logs()
    {
        return $this->hasMany(RecognitionLog::class, 'nomination_id')->orderBy('acted_at');
    }
}
```

Create `app/Models/PraiseCriterionScore.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCriterionScore extends Model
{
    protected $fillable = ['nomination_id', 'criterion_id', 'rater_id', 'score', 'remarks'];

    protected $casts = ['score' => 'decimal:2'];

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
}
```

Create `app/Models/PraiseCommitteeMember.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseCommitteeMember extends Model
{
    protected $fillable = ['user_id', 'level', 'seat', 'is_chairperson', 'is_secretariat', 'active_from', 'active_until'];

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

    public static function activeAt(string $level, ?string $date = null)
    {
        $date ??= now()->toDateString();

        return static::where('level', $level)
            ->where('active_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('active_until')->orWhere('active_until', '>=', $date);
            });
    }
}
```

- [ ] **Step 4: Delete the four superseded models**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git rm app/Models/RewardType.php app/Models/RewardNomination.php app/Models/RewardEvaluation.php app/Models/RewardApproval.php
```

(Their controllers/callers are updated in Tasks 7–11; deleting them here means `composer dump-autoload` won't resurrect stale class references.)

- [ ] **Step 5: Repoint `Reward` and `RecognitionLog`**

In `app/Models/Reward.php`, change:

```php
    public function nomination(): BelongsTo
    {
        return $this->belongsTo(RewardNomination::class, 'nomination_id');
    }
```

to:

```php
    public function nomination(): BelongsTo
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }
```

In `app/Models/RecognitionLog.php`, change:

```php
    public function nomination(): BelongsTo
    {
        return $this->belongsTo(RewardNomination::class, 'nomination_id');
    }
```

to:

```php
    public function nomination(): BelongsTo
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }
```

- [ ] **Step 6: Run tests and lint**

Run: the test command with `FILTER=PraiseModelTest`
Expected: PASS (6 tests).

Run the `lint` skill on every file touched in this task.

- [ ] **Step 7: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Models/PraiseAwardType.php app/Models/PraiseAwardCriterion.php app/Models/PraiseNomination.php app/Models/PraiseCriterionScore.php app/Models/PraiseCommitteeMember.php app/Models/Reward.php app/Models/RecognitionLog.php tests/Feature/Rewards/PraiseModelTest.php
git rm app/Models/RewardType.php app/Models/RewardNomination.php app/Models/RewardEvaluation.php app/Models/RewardApproval.php
git commit -m "$(cat <<'EOF'
feat(rewards): add Praise Eloquent models, retire Reward* models

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 3: Qualification check service

**Files:**
- Create: `app/Services/Rewards/PraiseQualificationService.php`
- Test: `tests/Unit/Rewards/PraiseQualificationServiceTest.php`

**Interfaces:**
- Consumes: `User::serviceRecordEntries()` (existing, `app/Models/User.php:367`, returns `HasMany<HR\ServiceRecordEntry>`), `HR\ServiceRecordEntry` columns `service_from`, `credited_as_government_service`; `EmployeeIPCR` (`app/Models/EmployeeIPCR.php`) columns `user_id`, `rating_period_id`, `status`, `final_adjectival_rating`, constant `STATUS_DIRECTOR_SIGNED`; `IPCRRatingPeriod` columns `year`, `semester`.
- Produces: `App\Services\Rewards\PraiseQualificationService::evaluate(User $nominee, PraiseAwardType $awardType): array` returning `['years_employed' => int, 'years_employed_ok' => bool, 'vs_ratings' => string[], 'vs_rating_ok' => bool]`. Task 8's `PraiseWorkflowService::submit()` calls this directly.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Rewards/PraiseQualificationServiceTest.php`:

```php
<?php

namespace Tests\Unit\Rewards;

use App\Models\EmployeeIPCR;
use App\Models\HR\ServiceRecordEntry;
use App\Models\IPCRRatingPeriod;
use App\Models\PraiseAwardType;
use App\Models\User;
use App\Services\Rewards\PraiseQualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseQualificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseQualificationService
    {
        return app(PraiseQualificationService::class);
    }

    private function awardType(array $overrides = []): PraiseAwardType
    {
        return PraiseAwardType::create(array_merge([
            'code' => 'TEST', 'name' => 'Test Award',
            'min_years_employed' => 2, 'min_vs_rating_periods' => 2,
        ], $overrides));
    }

    public function test_years_employed_counts_from_earliest_credited_service_entry(): void
    {
        $user = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYears(3)->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYear()->toDateString(),
            'position_title' => 'Teacher II', 'credited_as_government_service' => true,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(3, $result['years_employed']);
        $this->assertTrue($result['years_employed_ok']);
    }

    public function test_uncredited_service_entries_are_excluded(): void
    {
        $user = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYears(10)->toDateString(),
            'position_title' => 'Consultant', 'credited_as_government_service' => false,
        ]);
        ServiceRecordEntry::create([
            'user_id' => $user->id, 'service_from' => now()->subYear()->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(1, $result['years_employed']);
        $this->assertFalse($result['years_employed_ok']);
    }

    public function test_no_minimum_years_requirement_always_passes(): void
    {
        $user = User::factory()->create();

        $result = $this->service()->evaluate($user, $this->awardType(['min_years_employed' => null]));

        $this->assertTrue($result['years_employed_ok']);
    }

    public function test_vs_rating_ok_requires_both_recent_periods_very_satisfactory_or_better(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);
        $p2 = IPCRRatingPeriod::create(['label' => 'S2 2025', 'year' => 2025, 'semester' => 2]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id,
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Very Satisfactory',
        ]);
        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p2->id,
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame(['Outstanding', 'Very Satisfactory'], $result['vs_ratings']);
        $this->assertTrue($result['vs_rating_ok']);
    }

    public function test_vs_rating_fails_if_either_recent_period_is_below_very_satisfactory(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);
        $p2 = IPCRRatingPeriod::create(['label' => 'S2 2025', 'year' => 2025, 'semester' => 2]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id,
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Satisfactory',
        ]);
        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p2->id,
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertFalse($result['vs_rating_ok']);
    }

    public function test_vs_rating_fails_when_fewer_periods_finalized_than_required(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id,
            'status' => EmployeeIPCR::STATUS_DIRECTOR_SIGNED, 'final_adjectival_rating' => 'Outstanding',
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertCount(1, $result['vs_ratings']);
        $this->assertFalse($result['vs_rating_ok']);
    }

    public function test_unsigned_ipcrs_are_ignored(): void
    {
        $user = User::factory()->create();
        $p1 = IPCRRatingPeriod::create(['label' => 'S1 2025', 'year' => 2025, 'semester' => 1]);

        EmployeeIPCR::create([
            'user_id' => $user->id, 'rating_period_id' => $p1->id,
            'status' => 'New Target', 'final_adjectival_rating' => null,
        ]);

        $result = $this->service()->evaluate($user, $this->awardType());

        $this->assertSame([], $result['vs_ratings']);
    }

    public function test_no_minimum_vs_rating_periods_always_passes(): void
    {
        $user = User::factory()->create();

        $result = $this->service()->evaluate($user, $this->awardType(['min_vs_rating_periods' => null]));

        $this->assertTrue($result['vs_rating_ok']);
        $this->assertSame([], $result['vs_ratings']);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseQualificationServiceTest`
Expected: FAIL — `Class "App\Services\Rewards\PraiseQualificationService" not found`.

- [ ] **Step 3: Implement the service**

Create `app/Services/Rewards/PraiseQualificationService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\EmployeeIPCR;
use App\Models\PraiseAwardType;
use App\Models\User;
use Carbon\Carbon;

class PraiseQualificationService
{
    private const PASSING_ADJECTIVALS = ['Very Satisfactory', 'Outstanding'];

    public function evaluate(User $nominee, PraiseAwardType $awardType): array
    {
        $yearsEmployed = $this->yearsEmployed($nominee);
        $vsRatings = $this->recentAdjectivalRatings($nominee, $awardType->min_vs_rating_periods ?? 0);

        return [
            'years_employed' => $yearsEmployed,
            'years_employed_ok' => $awardType->min_years_employed === null
                || $yearsEmployed >= $awardType->min_years_employed,
            'vs_ratings' => $vsRatings,
            'vs_rating_ok' => $awardType->min_vs_rating_periods === null
                || (count($vsRatings) >= $awardType->min_vs_rating_periods
                    && collect($vsRatings)->every(fn ($r) => in_array($r, self::PASSING_ADJECTIVALS, true))),
        ];
    }

    private function yearsEmployed(User $nominee): int
    {
        $earliest = $nominee->serviceRecordEntries()
            ->where('credited_as_government_service', true)
            ->orderBy('service_from')
            ->value('service_from');

        if (! $earliest) {
            return 0;
        }

        return Carbon::parse($earliest)->diffInYears(now());
    }

    private function recentAdjectivalRatings(User $nominee, int $periods): array
    {
        if ($periods <= 0) {
            return [];
        }

        return EmployeeIPCR::where('user_id', $nominee->id)
            ->where('status', EmployeeIPCR::STATUS_DIRECTOR_SIGNED)
            ->whereNotNull('final_adjectival_rating')
            ->join('ipcr_rating_periods', 'employee_ipcrs.rating_period_id', '=', 'ipcr_rating_periods.id')
            ->orderByDesc('ipcr_rating_periods.year')
            ->orderByDesc('ipcr_rating_periods.semester')
            ->limit($periods)
            ->pluck('employee_ipcrs.final_adjectival_rating')
            ->toArray();
    }
}
```

- [ ] **Step 4: Run tests and lint**

Run: the test command with `FILTER=PraiseQualificationServiceTest`
Expected: PASS (8 tests).

Run the `lint` skill on `app/Services/Rewards/PraiseQualificationService.php`.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraiseQualificationService.php tests/Unit/Rewards/PraiseQualificationServiceTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): add PraiseQualificationService for years-employed and VS-rating checks

Computes the manual's Sec. 9 qualification checks (>=2 years employed,
Very Satisfactory-or-better for the last N IPCR periods) from the
existing hr_service_record_entries and employee_ipcrs tables. No
employee discipline-case table exists (discipline_cases is
student-scoped), so the "no pending case" and "no unliquidated cash
advance" checks stay manual attestations captured on the nomination
form, not computed here.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 4: Weighted scoring service

**Files:**
- Create: `app/Services/Rewards/PraiseScoringService.php`
- Test: `tests/Unit/Rewards/PraiseScoringServiceTest.php`

**Interfaces:**
- Consumes: `PraiseNomination::criterionScores()`, `::awardType()` (Task 2); `PraiseCriterionScore` columns `criterion_id`, `rater_id`, `score` (Task 2); `PraiseAwardType::criteria()` (Task 2).
- Produces: `App\Services\Rewards\PraiseScoringService::criterionAverages(PraiseNomination $nomination): array` (`[criterion_id => float average]`); `::weightedTotal(PraiseNomination $nomination): float`; `::distinctRatersWhoScoredAllCriteria(PraiseNomination $nomination): int`. Task 8 (`recordEvaluation`) calls `distinctRatersWhoScoredAllCriteria()` for quorum; Task 9's evaluation panel and Task 11's PDF call `criterionAverages()`/`weightedTotal()`.

- [ ] **Step 1: Write the failing test**

Create `tests/Unit/Rewards/PraiseScoringServiceTest.php`:

```php
<?php

namespace Tests\Unit\Rewards;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraiseScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseScoringServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseScoringService
    {
        return app(PraiseScoringService::class);
    }

    private function nominationWithTwoCriteria(): array
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $c1 = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Achievement', 'weight' => 40, 'sort_order' => 1]);
        $c2 = PraiseAwardCriterion::create(['award_type_id' => $type->id, 'label' => 'Impact', 'weight' => 60, 'sort_order' => 2]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        return [$nomination, $c1, $c2];
    }

    public function test_criterion_averages_across_multiple_raters(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater1 = User::factory()->create();
        $rater2 = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater1->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater2->id, 'score' => 90]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $rater1->id, 'score' => 70]);

        $averages = $this->service()->criterionAverages($nomination);

        $this->assertSame(85.0, $averages[$c1->id]);
        $this->assertSame(70.0, $averages[$c2->id]);
    }

    public function test_weighted_total_combines_criterion_averages_by_weight(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $rater->id, 'score' => 90]);

        // 80 * 0.40 + 90 * 0.60 = 32 + 54 = 86
        $this->assertSame(86.0, $this->service()->weightedTotal($nomination));
    }

    public function test_weighted_total_treats_unscored_criteria_as_zero(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $rater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $rater->id, 'score' => 100]);

        // 100 * 0.40 + 0 * 0.60 = 40
        $this->assertSame(40.0, $this->service()->weightedTotal($nomination));
    }

    public function test_distinct_raters_who_scored_all_criteria(): void
    {
        [$nomination, $c1, $c2] = $this->nominationWithTwoCriteria();
        $completeRater = User::factory()->create();
        $partialRater = User::factory()->create();

        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $completeRater->id, 'score' => 80]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c2->id, 'rater_id' => $completeRater->id, 'score' => 90]);
        PraiseCriterionScore::create(['nomination_id' => $nomination->id, 'criterion_id' => $c1->id, 'rater_id' => $partialRater->id, 'score' => 70]);

        $this->assertSame(1, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }

    public function test_distinct_raters_is_zero_for_award_type_with_no_criteria(): void
    {
        $type = PraiseAwardType::create(['code' => 'EMPTY', 'name' => 'No Criteria']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $this->assertSame(0, $this->service()->distinctRatersWhoScoredAllCriteria($nomination));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseScoringServiceTest`
Expected: FAIL — `Class "App\Services\Rewards\PraiseScoringService" not found`.

- [ ] **Step 3: Implement the service**

Create `app/Services/Rewards/PraiseScoringService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\PraiseNomination;

class PraiseScoringService
{
    public function criterionAverages(PraiseNomination $nomination): array
    {
        return $nomination->criterionScores()
            ->selectRaw('criterion_id, AVG(score) as avg_score')
            ->groupBy('criterion_id')
            ->pluck('avg_score', 'criterion_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->toArray();
    }

    public function weightedTotal(PraiseNomination $nomination): float
    {
        $averages = $this->criterionAverages($nomination);
        $total = 0.0;

        foreach ($nomination->awardType->criteria as $criterion) {
            $avg = $averages[$criterion->id] ?? 0.0;
            $total += $avg * ((float) $criterion->weight / 100);
        }

        return round($total, 2);
    }

    public function distinctRatersWhoScoredAllCriteria(PraiseNomination $nomination): int
    {
        $criterionCount = $nomination->awardType->criteria()->count();
        if ($criterionCount === 0) {
            return 0;
        }

        return $nomination->criterionScores()
            ->selectRaw('rater_id, COUNT(DISTINCT criterion_id) as scored')
            ->groupBy('rater_id')
            ->havingRaw('COUNT(DISTINCT criterion_id) >= ?', [$criterionCount])
            ->get()
            ->count();
    }
}
```

- [ ] **Step 4: Run tests and lint**

Run: the test command with `FILTER=PraiseScoringServiceTest`
Expected: PASS (5 tests).

Run the `lint` skill on `app/Services/Rewards/PraiseScoringService.php`.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraiseScoringService.php tests/Unit/Rewards/PraiseScoringServiceTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): add PraiseScoringService for weighted criterion aggregation

Replaces the manual's paper tabulation sheet: per-criterion rater
averages, a weighted total, and a quorum count used to gate the
evaluated transition.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 5: Seed the 10 award types and their criteria

**Files:**
- Create: `database/seeders/PraiseAwardTypeSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`

**Interfaces:**
- Consumes: `PraiseAwardType`, `PraiseAwardCriterion` (Task 2).
- Produces: 10 `PraiseAwardType` rows with codes `OUTSTANDING-L1`, `OUTSTANDING-L2-NT`, `OUTSTANDING-L2-TEACH`, `EXEMPLARY-BEHAVIOR`, `COST-ECONOMY`, `EXEMPLARY-NEWLY-HIRED`, `LOYALTY`, `SERVICE`, `BEST-ORG-UNIT`, `TOP-RATED-TEACHER`, each with its criteria. Tasks 8–11 reference these codes in their controller/Vue tests (e.g. selecting `OUTSTANDING-L1` to submit a nomination).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseAwardTypeSeederTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use Database\Seeders\PraiseAwardTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardTypeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_exactly_ten_award_types(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(10, PraiseAwardType::count());
    }

    public function test_scored_award_types_criteria_weights_sum_to_one_hundred(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $scoredTypes = PraiseAwardType::where('scoring_mode', PraiseAwardType::SCORING_SCORED)->get();
        $this->assertGreaterThan(0, $scoredTypes->count());

        foreach ($scoredTypes as $type) {
            $sum = $type->criteria()->sum('weight');
            $this->assertEquals(100.0, (float) $sum, "Award type {$type->code} criteria weights sum to {$sum}, not 100");
        }
    }

    public function test_eligibility_only_award_types_have_no_criteria(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        foreach (['LOYALTY', 'SERVICE'] as $code) {
            $type = PraiseAwardType::where('code', $code)->firstOrFail();
            $this->assertTrue($type->isEligibilityOnly());
            $this->assertSame(0, $type->criteria()->count());
        }
    }

    public function test_best_org_unit_is_a_team_award(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame('team', PraiseAwardType::where('code', 'BEST-ORG-UNIT')->value('category'));
    }

    public function test_seeder_is_idempotent(): void
    {
        (new PraiseAwardTypeSeeder())->run();
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(10, PraiseAwardType::count());
        $this->assertSame(3, PraiseAwardType::where('code', 'OUTSTANDING-L1')->firstOrFail()->criteria()->count());
    }

    public function test_teaching_level_2_requires_five_years(): void
    {
        (new PraiseAwardTypeSeeder())->run();

        $this->assertSame(5, PraiseAwardType::where('code', 'OUTSTANDING-L2-TEACH')->value('min_years_employed'));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseAwardTypeSeederTest`
Expected: FAIL — `Class "Database\Seeders\PraiseAwardTypeSeeder" not found`.

- [ ] **Step 3: Implement the seeder**

Create `database/seeders/PraiseAwardTypeSeeder.php`:

```php
<?php

namespace Database\Seeders;

use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use Illuminate\Database\Seeder;

class PraiseAwardTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->definitions() as $definition) {
            $criteria = $definition['criteria'];
            unset($definition['criteria']);

            $type = PraiseAwardType::updateOrCreate(['code' => $definition['code']], $definition);

            $type->criteria()->delete();
            foreach ($criteria as $index => $criterion) {
                PraiseAwardCriterion::create(array_merge($criterion, [
                    'award_type_id' => $type->id,
                    'sort_order' => $index + 1,
                ]));
            }
        }
    }

    private function definitions(): array
    {
        return [
            [
                'code' => 'OUTSTANDING-L1',
                'name' => 'Outstanding Employee Award — Level 1',
                'official_form_no' => 'PRAISE Nomination Form 1',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 40, 'description' => 'Description of the project/work accomplished, strategies, activities done, problems encountered.'],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 40, 'description' => "Effects of the nominee's work and behavior on colleagues, clients, and supervisors."],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 20, 'description' => "How the nominee's work habits and professionalism promote reliability and operational efficiency."],
                ],
            ],
            [
                'code' => 'OUTSTANDING-L2-NT',
                'name' => 'Outstanding Employee Award — Level 2 (Non-Teaching)',
                'official_form_no' => 'PRAISE Nomination Form 2',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 20],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 20],
                    ['label' => 'Professional and Personal Competence', 'weight' => 10, 'description' => 'Committee involvement and leadership; training attendance and application of learning.'],
                    ['label' => 'Work Competence', 'weight' => 35, 'description' => 'Technical skills and mastery, productivity and reliability, communication and coordination.'],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 15],
                ],
            ],
            [
                'code' => 'OUTSTANDING-L2-TEACH',
                'name' => 'Outstanding Employee Award — Level 2 (Teaching) / Sinagtala Teaching Excellence Award',
                'official_form_no' => 'PRAISE Nomination Form 3',
                'min_years_employed' => 5,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Instructional Competence', 'weight' => 40, 'description' => 'Effectiveness of teaching methods, innovations in teaching practices, student mentoring and intervention activities.'],
                    ['label' => 'Professional and Personal Qualities', 'weight' => 20, 'description' => 'Commitment to professional development, leadership in curriculum development and academic initiatives, ethics and integrity.'],
                    ['label' => 'Community Involvement and Impact', 'weight' => 20, 'description' => 'Contributions to the PSHS System/Campus, outreach and extension programs, collaborations.'],
                    ['label' => 'Scholarly Work and Achievements', 'weight' => 20, 'description' => 'Contributions to educational and/or STEM/Humanities research, awards and recognition, research and other scholarly work publications.'],
                ],
            ],
            [
                'code' => 'EXEMPLARY-BEHAVIOR',
                'name' => 'Exemplary Behavior Award',
                'official_form_no' => 'PRAISE Nomination Form 5',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Special Commendations', 'weight' => 20, 'description' => 'Performance of service going beyond the call of duty or extraordinary norm/s manifested, per RA 6713.'],
                    ['label' => 'Quality and Consistency of Behavioral Performance', 'weight' => 50],
                    ['label' => 'Impact of Behavioral Performance', 'weight' => 20],
                    ['label' => 'Risk or Temptation Inherent in the Work', 'weight' => 10],
                ],
            ],
            [
                'code' => 'COST-ECONOMY',
                'name' => 'Cost-Economy Measure Award',
                'official_form_no' => 'PRAISE Nomination Form 6',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last Year', 'weight' => 50, 'description' => 'Ideas, suggestions, inventions, discoveries, or performance of functions resulting in savings in man-hours and cost.'],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 50],
                ],
            ],
            [
                'code' => 'EXEMPLARY-NEWLY-HIRED',
                'name' => 'Exemplary Newly Hired Award',
                'official_form_no' => 'PRAISE Nomination Form 9',
                'min_years_employed' => 0,
                'min_vs_rating_periods' => null,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Significant Achievement/s for the Last 2 Semesters', 'weight' => 40],
                    ['label' => 'Impact of Accomplishments from Colleague and Immediate Head', 'weight' => 40],
                    ['label' => 'Contribution on Efficiency of Operation', 'weight' => 20],
                ],
            ],
            [
                'code' => 'LOYALTY',
                'name' => 'Loyalty Award',
                'scoring_mode' => PraiseAwardType::SCORING_ELIGIBILITY_ONLY,
                'min_years_employed' => 10,
                'requires_clearance' => false,
                'min_evaluators' => 0,
                'campus_incentive_note' => 'Certificate or plaque, per completed years-of-service milestone (10 years, then every 5 years)',
                'criteria' => [],
            ],
            [
                'code' => 'SERVICE',
                'name' => 'Service Award',
                'scoring_mode' => PraiseAwardType::SCORING_ELIGIBILITY_ONLY,
                'requires_clearance' => false,
                'min_evaluators' => 0,
                'campus_incentive_note' => 'Certificate or plaque, for retirees or Campus Directors completing their term',
                'criteria' => [],
            ],
            [
                'code' => 'BEST-ORG-UNIT',
                'name' => 'Best Organizational Unit Award',
                'category' => 'team',
                'requires_clearance' => false,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => "Contribution to the Agency's Performance Targets", 'weight' => 100],
                ],
            ],
            [
                'code' => 'TOP-RATED-TEACHER',
                'name' => 'Top-rated Teacher Award',
                'min_years_employed' => 2,
                'min_vs_rating_periods' => 2,
                'min_evaluators' => 1,
                'campus_cash_prize_max' => 10000,
                'campus_incentive_note' => 'Certificate or plaque',
                'criteria' => [
                    ['label' => 'Student Evaluation', 'weight' => 50],
                    ['label' => 'Immediate Head Evaluation', 'weight' => 50],
                ],
            ],
        ];
    }
}
```

- [ ] **Step 4: Register the seeder in `DatabaseSeeder.php`**

At the end of `database/seeders/DatabaseSeeder.php`'s `run()` method, after the `SubstitutionPermissionSeeder` call, add:

```php
        // ── Rewards & Recognition (PRAISE) Module ───────────────────────────────
        $this->call(PraiseAwardTypeSeeder::class);
```

- [ ] **Step 5: Run tests and lint**

Run: the test command with `FILTER=PraiseAwardTypeSeederTest`
Expected: PASS (6 tests).

Run the `lint` skill on `database/seeders/PraiseAwardTypeSeeder.php` and `database/seeders/DatabaseSeeder.php`.

- [ ] **Step 6: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add database/seeders/PraiseAwardTypeSeeder.php database/seeders/DatabaseSeeder.php tests/Feature/Rewards/PraiseAwardTypeSeederTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): seed the 10 Phase 1 PRAISE award types and criteria

Weights and eligibility rules taken from PSHSS FAM 4.9 Rev.1 (Forms 1,
2, 3, 5, 6, 9) plus the campus-custom Top-rated Teacher, Loyalty,
Service, and Best Organizational Unit awards. Idempotent
(updateOrCreate by code; criteria replaced on reseed).

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 6: PRAISE Committee membership

**Files:**
- Create: `app/Http/Controllers/Rewards/PraiseCommitteeController.php`, `resources/js/Pages/Rewards/Committee/Index.vue`
- Modify: `app/Models/User.php` (add methods), `database/seeders/PermissionsSeeder.php:249`, `database/seeders/RolePermissionSeeder.php:95`, `routes/web.php`, `resources/js/Layouts/navigation.js`
- Test: `tests/Feature/Rewards/PraiseCommitteeTest.php`

**Interfaces:**
- Consumes: `PraiseCommitteeMember::activeAt()` (Task 2).
- Produces: `User::praiseCommitteeMemberships()` (`HasMany<PraiseCommitteeMember>`), `User::isPraiseCommitteeMember(string $level = 'campus'): bool`, `User::isPraiseCommitteeChair(string $level = 'campus'): bool`. Tasks 9 and 10's `PraiseWorkflowService` call these directly. Route `rewards.committee.index/store/update/destroy`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseCommitteeTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseCommitteeMember;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseCommitteeTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function grant(string $roleName, string $permission): void
    {
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        Role::firstOrCreate(['name' => $roleName])->permissions()->syncWithoutDetaching($perm);
    }

    public function test_user_model_reports_active_committee_membership_and_chair(): void
    {
        $chair = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();

        PraiseCommitteeMember::create([
            'user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);
        PraiseCommitteeMember::create([
            'user_id' => $member->id, 'level' => 'campus', 'seat' => 'Head of HR',
            'is_chairperson' => false, 'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($chair->isPraiseCommitteeMember('campus'));
        $this->assertTrue($chair->isPraiseCommitteeChair('campus'));
        $this->assertTrue($member->isPraiseCommitteeMember('campus'));
        $this->assertFalse($member->isPraiseCommitteeChair('campus'));
        $this->assertFalse($outsider->isPraiseCommitteeMember('campus'));
        $this->assertFalse($chair->isPraiseCommitteeMember('system'));
    }

    public function test_user_with_rewards_committee_manage_can_add_a_member(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $nominee = User::factory()->create();

        $response = $this->actingAs($admin)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'Head of Budget and Finance',
            'is_chairperson' => false, 'active_from' => now()->toDateString(),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_committee_members', ['user_id' => $nominee->id, 'seat' => 'Head of Budget and Finance']);
    }

    public function test_user_without_rewards_committee_manage_is_forbidden(): void
    {
        $staff = $this->userWithRole('Staff');
        $nominee = User::factory()->create();

        $response = $this->actingAs($staff)->post(route('rewards.committee.store'), [
            'user_id' => $nominee->id, 'level' => 'campus', 'seat' => 'Whoever',
            'active_from' => now()->toDateString(),
        ]);

        $response->assertForbidden();
    }

    public function test_committee_member_can_be_removed(): void
    {
        $admin = $this->userWithRole('HR');
        $this->grant('HR', 'rewards.committee.manage');
        $this->grant('HR', 'rewards.view');
        $member = PraiseCommitteeMember::create([
            'user_id' => User::factory()->create()->id, 'level' => 'campus', 'seat' => 'Employees Association Rep',
            'active_from' => now()->toDateString(),
        ]);

        $response = $this->actingAs($admin)->delete(route('rewards.committee.destroy', $member));

        $response->assertRedirect();
        $this->assertDatabaseMissing('praise_committee_members', ['id' => $member->id]);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseCommitteeTest`
Expected: FAIL — `isPraiseCommitteeMember` method does not exist / route `rewards.committee.store` not defined.

- [ ] **Step 3: Add the User model methods**

In `app/Models/User.php`, immediately after the `serviceRecordEntries()` method (around line 367), add:

```php

    public function praiseCommitteeMemberships()
    {
        return $this->hasMany(\App\Models\PraiseCommitteeMember::class);
    }

    public function isPraiseCommitteeMember(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->exists();
    }

    public function isPraiseCommitteeChair(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->where('is_chairperson', true)
            ->exists();
    }
```

- [ ] **Step 4: Add the `rewards.committee.manage` permission**

In `database/seeders/PermissionsSeeder.php`, after line 249 (`rewards.manage`), add:

```php
            ['module' => 'Rewards', 'name' => 'rewards.committee.manage', 'description' => 'Configure PRAISE Committee membership and seats'],
```

In `database/seeders/RolePermissionSeeder.php`, change line 95 from:

```php
            'rewards.gantimpala.view', 'rewards.gantimpala.manage',
```

to:

```php
            'rewards.gantimpala.view', 'rewards.gantimpala.manage', 'rewards.committee.manage',
```

- [ ] **Step 5: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseCommitteeController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseCommitteeMember;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseCommitteeController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        return Inertia::render('Rewards/Committee/Index', [
            'members' => PraiseCommitteeMember::with('user:id,name,email')
                ->orderBy('level')
                ->orderByDesc('is_chairperson')
                ->orderBy('seat')
                ->get(),
            'employees' => User::employees()->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.committee.manage');

        PraiseCommitteeMember::create($this->validated($request));

        return back()->with('success', 'Committee member added.');
    }

    public function update(Request $request, PraiseCommitteeMember $praiseCommitteeMember)
    {
        $this->authorize('rewards.committee.manage');

        $praiseCommitteeMember->update($this->validated($request));

        return back()->with('success', 'Committee member updated.');
    }

    public function destroy(PraiseCommitteeMember $praiseCommitteeMember)
    {
        $this->authorize('rewards.committee.manage');

        $praiseCommitteeMember->delete();

        return back()->with('success', 'Committee member removed.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'user_id' => 'required|exists:users,id',
            'level' => 'required|in:campus,system',
            'seat' => 'required|string|max:255',
            'is_chairperson' => 'boolean',
            'is_secretariat' => 'boolean',
            'active_from' => 'required|date',
            'active_until' => 'nullable|date|after_or_equal:active_from',
        ]);
    }
}
```

- [ ] **Step 6: Add routes**

In `routes/web.php`, inside the existing `Route::middleware(['auth'])->prefix('rewards')->name('rewards.')->group(...)` block, immediately before the `// ── Gantimpala Agad Award ...` comment, add:

```php
    // ── PRAISE Committee membership ───────────────────────────────────────────
    Route::get('/committee', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'index'])
        ->name('committee.index');
    Route::post('/committee', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'store'])
        ->name('committee.store');
    Route::patch('/committee/{praiseCommitteeMember}', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'update'])
        ->name('committee.update');
    Route::delete('/committee/{praiseCommitteeMember}', [\App\Http\Controllers\Rewards\PraiseCommitteeController::class, 'destroy'])
        ->name('committee.destroy');

```

- [ ] **Step 7: Create the Vue page**

Create `resources/js/Pages/Rewards/Committee/Index.vue`:

```vue
<script setup>
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ members: Array, employees: Array })

const showModal = ref(false)
const form = useForm({
  user_id: '',
  level: 'campus',
  seat: '',
  is_chairperson: false,
  is_secretariat: false,
  active_from: new Date().toISOString().slice(0, 10),
  active_until: '',
})

function openModal() {
  form.reset()
  showModal.value = true
}

function submit() {
  form.post(route('rewards.committee.store'), {
    preserveScroll: true,
    onSuccess: () => { showModal.value = false },
  })
}

function remove(member) {
  if (confirm(`Remove ${member.user.name} from the ${member.seat} seat?`)) {
    useForm({}).delete(route('rewards.committee.destroy', member.id), { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="PRAISE Committee" />
  <AdminLayout title="PRAISE Committee">
    <div class="max-w-5xl mx-auto py-6 px-4">
      <div class="flex items-center justify-between mb-6">
        <h1 class="text-xl font-semibold text-slate-800">PRAISE Committee Membership</h1>
        <button @click="openModal" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-1">
          <PlusIcon class="w-4 h-4" /> Add Member
        </button>
      </div>

      <div class="bg-white rounded-lg border border-slate-200 overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 text-xs font-semibold text-slate-500 uppercase tracking-wide">
            <tr>
              <th class="px-4 py-2 text-left">Name</th>
              <th class="px-4 py-2 text-left">Seat</th>
              <th class="px-4 py-2 text-left">Level</th>
              <th class="px-4 py-2 text-left">Role</th>
              <th class="px-4 py-2 text-left">Active From</th>
              <th class="px-4 py-2"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="m in members" :key="m.id" class="border-t border-slate-100">
              <td class="px-4 py-2">{{ m.user?.name }}</td>
              <td class="px-4 py-2">{{ m.seat }}</td>
              <td class="px-4 py-2 capitalize">{{ m.level }}</td>
              <td class="px-4 py-2">
                <span v-if="m.is_chairperson" class="text-xs font-medium text-indigo-700">Chairperson</span>
                <span v-else-if="m.is_secretariat" class="text-xs font-medium text-slate-500">Secretariat</span>
                <span v-else class="text-xs text-slate-400">Member</span>
              </td>
              <td class="px-4 py-2">{{ m.active_from }}</td>
              <td class="px-4 py-2 text-right">
                <button @click="remove(m)" class="text-red-600 hover:text-red-700">
                  <TrashIcon class="w-4 h-4" />
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="showModal" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50" @click.self="showModal = false">
        <div class="bg-white rounded-lg p-6 w-full max-w-md">
          <h2 class="text-lg font-semibold mb-4">Add Committee Member</h2>
          <form @submit.prevent="submit" class="space-y-3">
            <select v-model="form.user_id" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
              <option value="" disabled>Select employee</option>
              <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
            </select>
            <input v-model="form.seat" required placeholder="Seat (e.g. Campus Director)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
            <select v-model="form.level" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
              <option value="campus">Campus</option>
              <option value="system">System</option>
            </select>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_chairperson" /> Chairperson</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_secretariat" /> Secretariat</label>
            <input v-model="form.active_from" type="date" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
            <input v-model="form.active_until" type="date" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" placeholder="Active until (optional)" />
            <div class="flex justify-end gap-2 pt-2">
              <button type="button" @click="showModal = false" class="px-4 py-2 text-sm text-slate-600">Cancel</button>
              <button type="submit" :disabled="form.processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Save</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 8: Add the sidebar link**

In `resources/js/Layouts/navigation.js`, in the Rewards & Recog section's `children` array (after the `rewards.types.index` entry around line 1012), add:

```js
      {
        label: "PRAISE Committee",
        routeName: "rewards.committee.index",
        href: route("rewards.committee.index"),
        icon: UserGroupIcon,
        permissions: ["rewards.view"],
      },
```

(Confirm `UserGroupIcon` is already imported from `@heroicons/vue/24/outline` at the top of the file; add it to the existing import list if not.)

- [ ] **Step 9: Run tests and lint**

Run: the test command with `FILTER=PraiseCommitteeTest`
Expected: PASS (4 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 10: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Models/User.php app/Http/Controllers/Rewards/PraiseCommitteeController.php resources/js/Pages/Rewards/Committee/Index.vue database/seeders/PermissionsSeeder.php database/seeders/RolePermissionSeeder.php routes/web.php resources/js/Layouts/navigation.js tests/Feature/Rewards/PraiseCommitteeTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): add PRAISE Committee membership management

Real seated members (per manual Sec. 7.1) replace the old
permission-only "committee/head_of_office" levels. Evaluation and
approval actions in later tasks check membership here, not just the
rewards.evaluate/rewards.approve permission.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 7: Award type management (replaces `RewardTypeController`)

**Files:**
- Create: `app/Http/Controllers/Rewards/PraiseAwardTypeController.php`
- Delete: `app/Http/Controllers/Rewards/RewardTypeController.php`
- Modify: `routes/web.php`, `resources/js/Pages/Rewards/RewardTypes/Index.vue` (rewrite)
- Test: `tests/Feature/Rewards/PraiseAwardTypeControllerTest.php`

**Interfaces:**
- Consumes: `PraiseAwardType`, `PraiseAwardCriterion` (Task 2).
- Produces: routes `rewards.types.index/store/update/destroy` now backed by `PraiseAwardTypeController`. Task 8's nomination `create()` reads `PraiseAwardType::where('is_active', true)->with('criteria')` the same way this controller's `index()` does.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseAwardTypeControllerTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardTypeControllerTest extends TestCase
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

    public function test_can_create_an_award_type_with_criteria_summing_to_one_hundred(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'NEW-AWARD',
            'name' => 'New Award',
            'scoring_mode' => 'scored',
            'min_evaluators' => 1,
            'criteria' => [
                ['label' => 'Part A', 'weight' => 60],
                ['label' => 'Part B', 'weight' => 40],
            ],
        ]);

        $response->assertRedirect();
        $type = PraiseAwardType::where('code', 'NEW-AWARD')->firstOrFail();
        $this->assertSame(2, $type->criteria()->count());
        $this->assertEquals(100.0, (float) $type->criteria()->sum('weight'));
    }

    public function test_rejects_scored_award_type_whose_criteria_do_not_sum_to_one_hundred(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'BAD-AWARD',
            'name' => 'Bad Award',
            'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'Part A', 'weight' => 60],
                ['label' => 'Part B', 'weight' => 30],
            ],
        ]);

        $response->assertSessionHasErrors('criteria');
        $this->assertDatabaseMissing('praise_award_types', ['code' => 'BAD-AWARD']);
    }

    public function test_eligibility_only_award_type_needs_no_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');

        $response = $this->actingAs($admin)->post(route('rewards.types.store'), [
            'code' => 'ELIGIBLE-ONLY',
            'name' => 'Eligible Only',
            'scoring_mode' => 'eligibility_only',
            'criteria' => [],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_award_types', ['code' => 'ELIGIBLE-ONLY']);
    }

    public function test_update_replaces_criteria(): void
    {
        $admin = $this->userWithPermission('rewards.manage');
        $type = PraiseAwardType::create(['code' => 'EXISTING', 'name' => 'Existing Award']);
        $type->criteria()->create(['label' => 'Old', 'weight' => 100, 'sort_order' => 1]);

        $response = $this->actingAs($admin)->patch(route('rewards.types.update', $type), [
            'code' => 'EXISTING', 'name' => 'Existing Award', 'scoring_mode' => 'scored',
            'criteria' => [
                ['label' => 'New A', 'weight' => 50],
                ['label' => 'New B', 'weight' => 50],
            ],
        ]);

        $response->assertRedirect();
        $this->assertSame(['New A', 'New B'], $type->fresh()->criteria()->pluck('label')->toArray());
    }

    public function test_user_without_rewards_manage_cannot_create_award_type(): void
    {
        $viewer = $this->userWithPermission('rewards.view');

        $response = $this->actingAs($viewer)->post(route('rewards.types.store'), [
            'code' => 'X', 'name' => 'X', 'scoring_mode' => 'scored', 'criteria' => [['label' => 'A', 'weight' => 100]],
        ]);

        $response->assertForbidden();
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseAwardTypeControllerTest`
Expected: FAIL — route `rewards.types.store` still points at the old `RewardTypeController`, which validates against `reward_types` and rejects `criteria`/`scoring_mode` fields; the weight-sum assertions fail.

- [ ] **Step 3: Delete the old controller**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git rm app/Http/Controllers/Rewards/RewardTypeController.php
```

- [ ] **Step 4: Create the new controller**

Create `app/Http/Controllers/Rewards/PraiseAwardTypeController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardCriterion;
use App\Models\PraiseAwardType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PraiseAwardTypeController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        return Inertia::render('Rewards/RewardTypes/Index', [
            'awardTypes' => PraiseAwardType::with('criteria')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.manage');

        $data = $this->validated($request);
        $criteria = $data['criteria'];
        unset($data['criteria']);

        $data['created_by'] = auth()->id();

        DB::transaction(function () use ($data, $criteria) {
            $type = PraiseAwardType::create($data);
            $this->syncCriteria($type, $criteria);
        });

        return redirect()->route('rewards.types.index')->with('success', 'Award type created.');
    }

    public function update(Request $request, PraiseAwardType $praiseAwardType)
    {
        $this->authorize('rewards.manage');

        $data = $this->validated($request, $praiseAwardType);
        $criteria = $data['criteria'];
        unset($data['criteria']);

        DB::transaction(function () use ($praiseAwardType, $data, $criteria) {
            $praiseAwardType->update($data);
            $this->syncCriteria($praiseAwardType, $criteria);
        });

        return back()->with('success', 'Award type updated.');
    }

    public function destroy(PraiseAwardType $praiseAwardType)
    {
        $this->authorize('rewards.manage');

        $praiseAwardType->delete();

        return back()->with('success', 'Award type deleted.');
    }

    private function validated(Request $request, ?PraiseAwardType $ignoring = null): array
    {
        $data = $request->validate([
            'code' => 'required|string|max:100|unique:praise_award_types,code' . ($ignoring ? ",{$ignoring->id}" : ''),
            'name' => 'required|string|max:255',
            'official_form_no' => 'nullable|string|max:255',
            'level' => 'nullable|in:campus,system',
            'category' => 'nullable|in:individual,team',
            'scoring_mode' => 'required|in:scored,eligibility_only',
            'min_years_employed' => 'nullable|integer|min:0',
            'min_vs_rating_periods' => 'nullable|integer|min:0',
            'requires_clearance' => 'boolean',
            'min_evaluators' => 'nullable|integer|min:0',
            'campus_cash_prize_max' => 'nullable|numeric|min:0',
            'campus_incentive_note' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'criteria' => 'array',
            'criteria.*.label' => 'required_with:criteria|string|max:255',
            'criteria.*.description' => 'nullable|string',
            'criteria.*.weight' => 'required_with:criteria|numeric|min:0|max:100',
        ]);

        if ($data['scoring_mode'] === 'scored') {
            $sum = round(collect($data['criteria'] ?? [])->sum('weight'), 2);
            if ($sum !== 100.0) {
                throw ValidationException::withMessages(['criteria' => "Criteria weights must sum to 100 (currently {$sum})."]);
            }
        }

        return $data;
    }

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
            ]);
        }
    }
}
```

- [ ] **Step 5: Repoint the routes**

In `routes/web.php`, in the `// ── Reward Types ──` block, change every `\App\Http\Controllers\Rewards\RewardTypeController::class` to `\App\Http\Controllers\Rewards\PraiseAwardTypeController::class` (4 occurrences: `index`, `store`, `update`, `destroy`). Route names and paths (`/types`, `rewards.types.*`) stay the same.

- [ ] **Step 6: Rewrite the Vue page**

Rewrite `resources/js/Pages/Rewards/RewardTypes/Index.vue`:

```vue
<script setup>
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { PlusIcon, TrashIcon, PencilIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ awardTypes: Array })

const showModal = ref(false)
const editing = ref(null)

function blankCriterion() {
  return { label: '', description: '', weight: 0 }
}

const form = useForm({
  code: '', name: '', official_form_no: '', level: 'campus', category: 'individual',
  scoring_mode: 'scored', min_years_employed: 2, min_vs_rating_periods: 2,
  requires_clearance: true, min_evaluators: 1, campus_cash_prize_max: 10000,
  campus_incentive_note: 'Certificate or plaque', is_active: true,
  criteria: [blankCriterion()],
})

const weightSum = () => form.criteria.reduce((sum, c) => sum + Number(c.weight || 0), 0)

function openCreate() {
  editing.value = null
  form.reset()
  form.criteria = [blankCriterion()]
  showModal.value = true
}

function openEdit(type) {
  editing.value = type
  form.code = type.code
  form.name = type.name
  form.official_form_no = type.official_form_no
  form.level = type.level
  form.category = type.category
  form.scoring_mode = type.scoring_mode
  form.min_years_employed = type.min_years_employed
  form.min_vs_rating_periods = type.min_vs_rating_periods
  form.requires_clearance = type.requires_clearance
  form.min_evaluators = type.min_evaluators
  form.campus_cash_prize_max = type.campus_cash_prize_max
  form.campus_incentive_note = type.campus_incentive_note
  form.is_active = type.is_active
  form.criteria = type.criteria.map(c => ({ label: c.label, description: c.description, weight: Number(c.weight) }))
  showModal.value = true
}

function addCriterion() {
  form.criteria.push(blankCriterion())
}

function removeCriterion(index) {
  form.criteria.splice(index, 1)
}

function submit() {
  const options = { preserveScroll: true, onSuccess: () => { showModal.value = false } }
  if (editing.value) {
    form.patch(route('rewards.types.update', editing.value.id), options)
  } else {
    form.post(route('rewards.types.store'), options)
  }
}

function destroy(type) {
  if (confirm(`Delete "${type.name}"? This cannot be undone.`)) {
    useForm({}).delete(route('rewards.types.destroy', type.id), { preserveScroll: true })
  }
}
</script>

<template>
  <Head title="PRAISE Award Types" />
  <AdminLayout title="PRAISE Award Types">
    <div class="max-w-5xl mx-auto py-6 px-4">
      <div class="flex items-center justify-between mb-6">
        <h1 class="text-xl font-semibold text-slate-800">Award Types</h1>
        <button @click="openCreate" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium flex items-center gap-1">
          <PlusIcon class="w-4 h-4" /> New Award Type
        </button>
      </div>

      <div class="space-y-3">
        <div v-for="type in awardTypes" :key="type.id" class="bg-white rounded-lg border border-slate-200 p-4">
          <div class="flex items-start justify-between">
            <div>
              <div class="font-medium text-slate-800">{{ type.name }}</div>
              <div class="text-xs text-slate-500">{{ type.code }} · {{ type.official_form_no || 'No official form' }} · {{ type.level }} · {{ type.scoring_mode }}</div>
            </div>
            <div class="flex gap-2">
              <button @click="openEdit(type)" class="text-slate-500 hover:text-indigo-600"><PencilIcon class="w-4 h-4" /></button>
              <button @click="destroy(type)" class="text-red-600 hover:text-red-700"><TrashIcon class="w-4 h-4" /></button>
            </div>
          </div>
          <div v-if="type.criteria.length" class="mt-2 text-xs text-slate-600">
            <span v-for="c in type.criteria" :key="c.id" class="inline-block mr-3">{{ c.label }} ({{ c.weight }}%)</span>
          </div>
        </div>
      </div>

      <div v-if="showModal" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 overflow-y-auto py-8" @click.self="showModal = false">
        <div class="bg-white rounded-lg p-6 w-full max-w-2xl">
          <h2 class="text-lg font-semibold mb-4">{{ editing ? 'Edit' : 'New' }} Award Type</h2>
          <form @submit.prevent="submit" class="space-y-3">
            <div class="grid grid-cols-2 gap-3">
              <input v-model="form.code" placeholder="Code (e.g. OUTSTANDING-L1)" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.name" placeholder="Name" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.official_form_no" placeholder="Official form no." class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <select v-model="form.scoring_mode" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="scored">Scored</option>
                <option value="eligibility_only">Eligibility only</option>
              </select>
              <select v-model="form.level" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="campus">Campus</option>
                <option value="system">System</option>
              </select>
              <select v-model="form.category" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full">
                <option value="individual">Individual</option>
                <option value="team">Team</option>
              </select>
              <input v-model.number="form.min_years_employed" type="number" placeholder="Min years employed" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.min_vs_rating_periods" type="number" placeholder="Min VS-rating periods" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.min_evaluators" type="number" placeholder="Min evaluators" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model.number="form.campus_cash_prize_max" type="number" placeholder="Campus cash prize max (₱)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full" />
              <input v-model="form.campus_incentive_note" placeholder="Incentive note" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full col-span-2" />
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.requires_clearance" /> Requires clearance attestation</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" /> Active</label>

            <div v-if="form.scoring_mode === 'scored'" class="border-t border-slate-200 pt-3">
              <div class="flex items-center justify-between mb-2">
                <h3 class="text-sm font-semibold text-slate-700">Criteria (must total 100%)</h3>
                <span :class="weightSum() === 100 ? 'text-green-600' : 'text-red-600'" class="text-xs font-medium">{{ weightSum() }}%</span>
              </div>
              <div v-for="(c, i) in form.criteria" :key="i" class="flex gap-2 mb-2 items-start">
                <input v-model="c.label" placeholder="Criterion label" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
                <input v-model.number="c.weight" type="number" placeholder="%" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-20" />
                <button type="button" @click="removeCriterion(i)" class="text-red-500 hover:text-red-700 mt-2"><TrashIcon class="w-4 h-4" /></button>
              </div>
              <button type="button" @click="addCriterion" class="text-sm text-indigo-600 hover:text-indigo-700">+ Add criterion</button>
            </div>

            <div v-if="form.errors.criteria" class="text-sm text-red-600">{{ form.errors.criteria }}</div>

            <div class="flex justify-end gap-2 pt-2">
              <button type="button" @click="showModal = false" class="px-4 py-2 text-sm text-slate-600">Cancel</button>
              <button type="submit" :disabled="form.processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Save</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 7: Run tests and lint**

Run: the test command with `FILTER=PraiseAwardTypeControllerTest`
Expected: PASS (5 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 8: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Http/Controllers/Rewards/PraiseAwardTypeController.php routes/web.php resources/js/Pages/Rewards/RewardTypes/Index.vue tests/Feature/Rewards/PraiseAwardTypeControllerTest.php
git rm app/Http/Controllers/Rewards/RewardTypeController.php
git commit -m "$(cat <<'EOF'
feat(rewards): replace RewardTypeController with PraiseAwardTypeController

Award types now carry structured, weighted criteria (validated to sum
to 100 for scored types) instead of a single free-text criteria field.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 8: Nomination lifecycle — submit and screen (replaces `RewardNominationController`)

**Files:**
- Create: `app/Services/Rewards/PraiseWorkflowService.php`, `app/Http/Controllers/Rewards/PraiseNominationController.php`, `resources/js/Pages/Rewards/Nominations/Create.vue` (rewrite), `resources/js/Pages/Rewards/Nominations/Index.vue` (rewrite), `resources/js/Pages/Rewards/Nominations/Show.vue` (rewrite)
- Delete: `app/Http/Controllers/Rewards/RewardNominationController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Rewards/PraiseNominationTest.php`

**Interfaces:**
- Consumes: `PraiseQualificationService::evaluate()` (Task 3), `PraiseNomination::STATUS_*` (Task 2).
- Produces: `App\Services\Rewards\PraiseWorkflowService::submit(array $data, User $nominator): PraiseNomination`, `::screen(PraiseNomination $nomination, string $decision, ?string $remarks, User $actor): PraiseNomination`. Task 9 adds `recordEvaluation()` and Task 10 adds `decide()` to this same class (both `private function log()` and `storeDocuments()` helpers defined here are reused by those methods).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseNominationTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\HR\ServiceRecordEntry;
use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseNominationTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission, string $role = 'Faculty'): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $r->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user;
    }

    private function scoredAwardType(): PraiseAwardType
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'min_years_employed' => 2]);
        $c1 = $type->criteria()->create(['label' => 'Achievement', 'weight' => 60, 'sort_order' => 1]);
        $c2 = $type->criteria()->create(['label' => 'Impact', 'weight' => 40, 'sort_order' => 2]);

        return $type;
    }

    public function test_submit_creates_a_nomination_with_qualification_snapshot(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = $this->scoredAwardType();
        $nominee = User::factory()->create();
        ServiceRecordEntry::create([
            'user_id' => $nominee->id, 'service_from' => now()->subYears(3)->toDateString(),
            'position_title' => 'Teacher I', 'credited_as_government_service' => true,
        ]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id,
            'nominee_id' => $nominee->id,
            'narrative_fields' => [$type->criteria[0]->id => 'Did great things.', $type->criteria[1]->id => 'Big impact.'],
            'clearance_attested' => true,
            'cash_advance_attested' => true,
        ]);

        $response->assertRedirect();
        $nomination = PraiseNomination::where('nominee_id', $nominee->id)->firstOrFail();
        $this->assertSame(PraiseNomination::STATUS_SUBMITTED, $nomination->status);
        $this->assertSame(3, $nomination->qualification_snapshot['years_employed']);
        $this->assertTrue($nomination->qualification_snapshot['years_employed_ok']);
        $this->assertTrue($nomination->qualification_snapshot['clearance_attested']);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'submitted']);
    }

    public function test_team_award_accepts_null_nominee_with_team_members(): void
    {
        $nominator = $this->userWithPermission('rewards.nominate');
        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $type->criteria()->create(['label' => 'Contribution', 'weight' => 100, 'sort_order' => 1]);

        $response = $this->actingAs($nominator)->post(route('rewards.nominations.store'), [
            'award_type_id' => $type->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [$type->criteria[0]->id => 'Great unit.'],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_nominations', ['award_type_id' => $type->id, 'nominee_id' => null]);
    }

    public function test_screening_pass_moves_status_forward(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), [
            'decision' => 'pass',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_SCREENED_PASS, $nomination->fresh()->status);
    }

    public function test_screening_fail_is_terminal(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), [
            'decision' => 'fail', 'remarks' => 'Missing service record.',
        ]);

        $this->assertSame(PraiseNomination::STATUS_SCREENED_FAIL, $nomination->fresh()->status);
    }

    public function test_screening_pass_on_eligibility_only_award_skips_straight_to_evaluated(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = PraiseAwardType::create([
            'code' => 'LOYALTY-TEST', 'name' => 'Loyalty', 'scoring_mode' => 'eligibility_only',
        ]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_cannot_screen_a_nomination_twice(): void
    {
        $screener = $this->userWithPermission('rewards.evaluate', 'HR');
        $type = $this->scoredAwardType();
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);

        $response = $this->actingAs($screener)->post(route('rewards.nominations.screen', $nomination), ['decision' => 'pass']);

        $response->assertSessionHasErrors('status');
    }

    public function test_my_recognitions_requires_authentication_only_shows_own_nominations(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $type = $this->scoredAwardType();

        PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => $me->id, 'nominee_id' => $me->id, 'narrative_fields' => []]);
        PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => $other->id, 'nominee_id' => $other->id, 'narrative_fields' => []]);

        $response = $this->actingAs($me)->get(route('rewards.my-recognitions'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('nominations', 1));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseNominationTest`
Expected: FAIL — route `rewards.nominations.store` still points at the old `RewardNominationController`, which validates against `reward_types`/`justification` and has no qualification snapshot.

- [ ] **Step 3: Delete the old controller**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git rm app/Http/Controllers/Rewards/RewardNominationController.php
```

- [ ] **Step 4: Create `PraiseWorkflowService` (submit + screen)**

Create `app/Services/Rewards/PraiseWorkflowService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PraiseWorkflowService
{
    private const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_DOCUMENT_MIMES = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(
        private PraiseQualificationService $qualifications,
    ) {
    }

    public function submit(array $data, User $nominator): PraiseNomination
    {
        $awardType = PraiseAwardType::findOrFail($data['award_type_id']);
        $nominee = isset($data['nominee_id']) ? User::findOrFail($data['nominee_id']) : null;
        $check = $nominee ? $this->qualifications->evaluate($nominee, $awardType) : [];

        return DB::transaction(function () use ($data, $nominator, $awardType, $nominee, $check) {
            $paths = $this->storeDocuments($data['supporting_documents'] ?? []);

            $nomination = PraiseNomination::create([
                'award_type_id' => $awardType->id,
                'level' => $awardType->level,
                'nominee_id' => $nominee?->id,
                'nominated_by' => $nominator->id,
                'team_members' => $data['team_members'] ?? null,
                'narrative_fields' => $data['narrative_fields'] ?? [],
                'supporting_documents' => $paths ?: null,
                'qualification_snapshot' => array_merge($check, [
                    'clearance_attested' => (bool) ($data['clearance_attested'] ?? false),
                    'cash_advance_attested' => (bool) ($data['cash_advance_attested'] ?? false),
                ]),
                'status' => PraiseNomination::STATUS_SUBMITTED,
                'period' => $data['period'] ?? null,
            ]);

            $this->log($nomination, $nominator, 'submitted', null, PraiseNomination::STATUS_SUBMITTED);

            return $nomination;
        });
    }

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

    private function storeDocuments(array $dataUris): array
    {
        $paths = [];

        foreach ($dataUris as $dataUri) {
            if (! preg_match('/^data:([^;]+);base64,(.+)$/', $dataUri, $m)) {
                throw ValidationException::withMessages(['supporting_documents' => 'Invalid file format.']);
            }

            $mime = strtolower(trim($m[1]));
            if (! isset(self::ALLOWED_DOCUMENT_MIMES[$mime])) {
                throw ValidationException::withMessages(['supporting_documents' => 'Files must be PDF, Word, JPG, or PNG.']);
            }

            $binary = base64_decode($m[2], true);
            if ($binary === false || strlen($binary) > self::MAX_DOCUMENT_BYTES) {
                throw ValidationException::withMessages(['supporting_documents' => 'Invalid or oversized file.']);
            }

            $path = 'rewards/praise-documents/' . uniqid() . '.' . self::ALLOWED_DOCUMENT_MIMES[$mime];
            Storage::disk('s3')->put($path, $binary);
            $paths[] = $path;
        }

        return $paths;
    }

    private function log(PraiseNomination $nomination, User $actor, string $action, ?string $notes, string $statusSnapshot): void
    {
        RecognitionLog::create([
            'nomination_id' => $nomination->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'notes' => $notes,
            'status_snapshot' => $statusSnapshot,
        ]);
    }
}
```

- [ ] **Step 5: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseNominationController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseNominationController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('rewards.view');

        $query = PraiseNomination::with(['awardType', 'nominee', 'nominator'])
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('award_type_id')) {
            $query->where('award_type_id', $request->award_type_id);
        }

        return Inertia::render('Rewards/Nominations/Index', [
            'nominations' => $query->paginate(20)->withQueryString(),
            'awardTypes' => PraiseAwardType::where('is_active', true)->orderBy('name')->get(),
            'filters' => $request->only(['status', 'award_type_id']),
        ]);
    }

    public function show(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $praiseNomination->load([
            'awardType.criteria', 'nominee', 'nominator',
            'criterionScores.criterion', 'criterionScores.rater',
            'reward', 'logs.actor',
        ]);

        return Inertia::render('Rewards/Nominations/Show', ['nomination' => $praiseNomination]);
    }

    public function create()
    {
        $this->authorize('rewards.nominate');

        return Inertia::render('Rewards/Nominations/Create', [
            'awardTypes' => PraiseAwardType::where('is_active', true)->with('criteria')->orderBy('name')->get(),
            'employees' => User::employees()->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('rewards.nominate');

        $data = $request->validate([
            'award_type_id' => 'required|exists:praise_award_types,id',
            'nominee_id' => 'nullable|exists:users,id',
            'team_members' => 'nullable|array',
            'team_members.*' => 'string|max:255',
            'narrative_fields' => 'nullable|array',
            'period' => 'nullable|string|max:50',
            'supporting_documents' => 'nullable|array',
            'supporting_documents.*' => 'string',
            'clearance_attested' => 'boolean',
            'cash_advance_attested' => 'boolean',
        ]);

        $this->workflow->submit($data, $request->user());

        return redirect()->route('rewards.nominations.index')->with('success', 'Nomination submitted successfully.');
    }

    public function screen(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'decision' => 'required|in:pass,fail',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->screen($praiseNomination, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Nomination screened.');
    }

    public function destroy(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.manage');

        $praiseNomination->delete();

        return redirect()->route('rewards.nominations.index')->with('success', 'Nomination deleted.');
    }

    public function myNominations(Request $request)
    {
        $user = $request->user();

        $nominations = PraiseNomination::with(['awardType', 'nominee'])
            ->where(function ($q) use ($user) {
                $q->where('nominee_id', $user->id)->orWhere('nominated_by', $user->id);
            })
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Rewards/MyRecognitions/Index', ['nominations' => $nominations]);
    }
}
```

- [ ] **Step 6: Repoint routes**

In `routes/web.php`, replace the `// ── Nominations ──` and `// ── My Recognitions ──` blocks:

```php
    // ── Nominations ───────────────────────────────────────────────────────────
    Route::get('/nominations', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'index'])
        ->name('nominations.index');
    Route::get('/nominations/create', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'create'])
        ->name('nominations.create');
    Route::post('/nominations', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'store'])
        ->name('nominations.store');
    Route::get('/nominations/{rewardNomination}', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'show'])
        ->name('nominations.show');
    Route::post('/nominations/{rewardNomination}/screen', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'screen'])
        ->name('nominations.screen');
    Route::delete('/nominations/{rewardNomination}', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'destroy'])
        ->name('nominations.destroy');

    // ── My Recognitions ───────────────────────────────────────────────────────
    Route::get('/my-recognitions', [\App\Http\Controllers\Rewards\RewardNominationController::class, 'myNominations'])
        ->name('my-recognitions');
```

with:

```php
    // ── Nominations ───────────────────────────────────────────────────────────
    Route::get('/nominations', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'index'])
        ->name('nominations.index');
    Route::get('/nominations/create', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'create'])
        ->name('nominations.create');
    Route::post('/nominations', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'store'])
        ->name('nominations.store');
    Route::get('/nominations/{praiseNomination}', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'show'])
        ->name('nominations.show');
    Route::post('/nominations/{praiseNomination}/screen', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'screen'])
        ->name('nominations.screen');
    Route::delete('/nominations/{praiseNomination}', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'destroy'])
        ->name('nominations.destroy');

    // ── My Recognitions ───────────────────────────────────────────────────────
    Route::get('/my-recognitions', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'myNominations'])
        ->name('my-recognitions');
```

The route parameter is renamed from `{rewardNomination}` to `{praiseNomination}` to match this controller's `PraiseNomination $praiseNomination` type-hints — Laravel's implicit route-model binding resolves by parameter name, not just type-hint, so a mismatch here would silently fail to bind.

- [ ] **Step 7: Rewrite the nomination Create form (data-driven, all 10 award types)**

Rewrite `resources/js/Pages/Rewards/Nominations/Create.vue`:

```vue
<script setup>
import { computed, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ awardTypes: Array, employees: Array })

const form = useForm({
  award_type_id: '',
  nominee_id: '',
  team_members: [],
  narrative_fields: {},
  period: '',
  supporting_documents: [],
  clearance_attested: false,
  cash_advance_attested: false,
})

const selectedType = computed(() => props.awardTypes.find(t => t.id === Number(form.award_type_id)))
const isTeamAward = computed(() => selectedType.value?.category === 'team')

watch(selectedType, (type) => {
  form.narrative_fields = {}
  if (type) {
    type.criteria.forEach(c => { form.narrative_fields[c.id] = '' })
  }
})

const teamMemberInput = ref('')
function addTeamMember() {
  if (teamMemberInput.value.trim()) {
    form.team_members.push(teamMemberInput.value.trim())
    teamMemberInput.value = ''
  }
}
function removeTeamMember(i) {
  form.team_members.splice(i, 1)
}

function onFileChange(e) {
  const files = Array.from(e.target.files || [])
  files.forEach(file => {
    const reader = new FileReader()
    reader.onload = () => form.supporting_documents.push(reader.result)
    reader.readAsDataURL(file)
  })
}

function submit() {
  form.post(route('rewards.nominations.store'), { preserveScroll: true })
}
</script>

<template>
  <Head title="New PRAISE Nomination" />
  <AdminLayout title="New PRAISE Nomination">
    <div class="max-w-3xl mx-auto py-6 px-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-6">Program on Awards and Incentives for Service Excellence (PRAISE)</h1>

      <form @submit.prevent="submit" class="space-y-5 bg-white rounded-lg border border-slate-200 p-6">
        <div>
          <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Award</label>
          <select v-model="form.award_type_id" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
            <option value="" disabled>Select an award</option>
            <option v-for="t in awardTypes" :key="t.id" :value="t.id">{{ t.name }}<template v-if="t.official_form_no"> ({{ t.official_form_no }})</template></option>
          </select>
        </div>

        <template v-if="selectedType">
          <div v-if="!isTeamAward">
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Nominee</label>
            <select v-model="form.nominee_id" required class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1">
              <option value="" disabled>Select employee</option>
              <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
            </select>
          </div>

          <div v-else>
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Unit / Office Members</label>
            <div class="flex gap-2 mt-1">
              <input v-model="teamMemberInput" @keydown.enter.prevent="addTeamMember" placeholder="Add member or unit name" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
              <button type="button" @click="addTeamMember" class="bg-slate-100 hover:bg-slate-200 px-3 py-2 rounded-lg text-sm">Add</button>
            </div>
            <div class="flex flex-wrap gap-2 mt-2">
              <span v-for="(m, i) in form.team_members" :key="i" class="bg-slate-100 text-xs px-2 py-1 rounded flex items-center gap-1">
                {{ m }} <button type="button" @click="removeTeamMember(i)" class="text-slate-400 hover:text-red-600">×</button>
              </span>
            </div>
          </div>

          <div>
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Period</label>
            <input v-model="form.period" placeholder="e.g. CY 2026" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mt-1" />
          </div>

          <div v-if="selectedType.scoring_mode === 'scored'" class="space-y-4 border-t border-slate-200 pt-4">
            <div v-for="c in selectedType.criteria" :key="c.id">
              <label class="text-sm font-medium text-slate-700">{{ c.weight }}% — {{ c.label }}</label>
              <p v-if="c.description" class="text-xs text-slate-500 mb-1">{{ c.description }}</p>
              <textarea v-model="form.narrative_fields[c.id]" rows="4" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full"></textarea>
            </div>
          </div>

          <div class="border-t border-slate-200 pt-4 space-y-2">
            <label class="text-xs font-semibold text-slate-500 uppercase tracking-wide block">Supporting Documents (PDF, Word, JPG, PNG — 5MB max each)</label>
            <input type="file" multiple accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" @change="onFileChange" class="text-sm" />
          </div>

          <div v-if="selectedType.requires_clearance" class="border-t border-slate-200 pt-4 space-y-2">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.clearance_attested" /> No pending administrative or criminal case</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.cash_advance_attested" /> No unliquidated cash advances</label>
          </div>

          <div v-if="Object.keys(form.errors).length" class="text-sm text-red-600 space-y-1">
            <p v-for="(msg, key) in form.errors" :key="key">{{ msg }}</p>
          </div>

          <button type="submit" :disabled="form.processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
            Submit Nomination
          </button>
        </template>
      </form>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 8: Rewrite `Nominations/Index.vue`**

Rewrite `resources/js/Pages/Rewards/Nominations/Index.vue`:

```vue
<script setup>
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Object, awardTypes: Array, filters: Object })

const statusColors = {
  submitted: 'bg-slate-100 text-slate-700',
  screened_pass: 'bg-blue-100 text-blue-700',
  screened_fail: 'bg-red-100 text-red-700',
  under_evaluation: 'bg-amber-100 text-amber-700',
  evaluated: 'bg-indigo-100 text-indigo-700',
  approved: 'bg-green-100 text-green-700',
  rejected: 'bg-red-100 text-red-700',
  awarded: 'bg-emerald-100 text-emerald-700',
}

function filterBy(field, value) {
  router.get(route('rewards.nominations.index'), { ...props.filters, [field]: value }, { preserveState: true })
}
</script>

<template>
  <Head title="PRAISE Nominations" />
  <AdminLayout title="PRAISE Nominations">
    <div class="max-w-5xl mx-auto py-6 px-4">
      <div class="flex items-center justify-between mb-4">
        <h1 class="text-xl font-semibold text-slate-800">Nominations</h1>
        <Link :href="route('rewards.nominations.create')" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          New Nomination
        </Link>
      </div>

      <select :value="filters.award_type_id" @change="filterBy('award_type_id', $event.target.value)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm mb-4">
        <option value="">All award types</option>
        <option v-for="t in awardTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
      </select>

      <div class="bg-white rounded-lg border border-slate-200 overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 text-xs font-semibold text-slate-500 uppercase tracking-wide">
            <tr>
              <th class="px-4 py-2 text-left">Nominee</th>
              <th class="px-4 py-2 text-left">Award</th>
              <th class="px-4 py-2 text-left">Status</th>
              <th class="px-4 py-2 text-left">Submitted</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="n in nominations.data" :key="n.id" class="border-t border-slate-100 hover:bg-slate-50 cursor-pointer" @click="router.visit(route('rewards.nominations.show', n.id))">
              <td class="px-4 py-2">{{ n.nominee?.name || (n.team_members || []).join(', ') }}</td>
              <td class="px-4 py-2">{{ n.award_type.name }}</td>
              <td class="px-4 py-2"><span :class="statusColors[n.status]" class="px-2 py-0.5 rounded text-xs font-medium">{{ n.status.replace('_', ' ') }}</span></td>
              <td class="px-4 py-2 text-slate-500">{{ new Date(n.created_at).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 9: Rewrite `Nominations/Show.vue`**

Rewrite `resources/js/Pages/Rewards/Nominations/Show.vue`:

```vue
<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nomination: Object })

const screenForm = useForm({ decision: 'pass', remarks: '' })
function submitScreen(decision) {
  screenForm.decision = decision
  screenForm.post(route('rewards.nominations.screen', props.nomination.id), { preserveScroll: true })
}
</script>

<template>
  <Head :title="`Nomination — ${nomination.nominee?.name || 'Team'}`" />
  <AdminLayout title="PRAISE Nomination">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-6">
      <div class="bg-white rounded-lg border border-slate-200 p-6">
        <h1 class="text-lg font-semibold text-slate-800">{{ nomination.award_type.name }}</h1>
        <p class="text-sm text-slate-500">{{ nomination.nominee?.name || (nomination.team_members || []).join(', ') }} · Status: {{ nomination.status.replace('_', ' ') }}</p>

        <div v-if="nomination.qualification_snapshot" class="mt-4 grid grid-cols-2 gap-2 text-xs">
          <div :class="nomination.qualification_snapshot.years_employed_ok ? 'text-green-700' : 'text-red-700'">
            Years employed: {{ nomination.qualification_snapshot.years_employed }} {{ nomination.qualification_snapshot.years_employed_ok ? '✓' : '✗' }}
          </div>
          <div :class="nomination.qualification_snapshot.vs_rating_ok ? 'text-green-700' : 'text-red-700'">
            VS ratings: {{ (nomination.qualification_snapshot.vs_ratings || []).join(', ') || 'none' }} {{ nomination.qualification_snapshot.vs_rating_ok ? '✓' : '✗' }}
          </div>
          <div :class="nomination.qualification_snapshot.clearance_attested ? 'text-green-700' : 'text-amber-700'">
            Clearance attested: {{ nomination.qualification_snapshot.clearance_attested ? 'Yes' : 'No' }}
          </div>
          <div :class="nomination.qualification_snapshot.cash_advance_attested ? 'text-green-700' : 'text-amber-700'">
            No cash advance attested: {{ nomination.qualification_snapshot.cash_advance_attested ? 'Yes' : 'No' }}
          </div>
        </div>

        <div v-if="nomination.narrative_fields" class="mt-6 space-y-4">
          <div v-for="c in nomination.award_type.criteria" :key="c.id">
            <p class="text-sm font-medium text-slate-700">{{ c.weight }}% — {{ c.label }}</p>
            <p class="text-sm text-slate-600 whitespace-pre-line mt-1">{{ nomination.narrative_fields[c.id] || '—' }}</p>
          </div>
        </div>
      </div>

      <div v-if="nomination.status === 'submitted'" class="bg-white rounded-lg border border-slate-200 p-6">
        <h2 class="text-sm font-semibold text-slate-700 mb-2">Screening</h2>
        <textarea v-model="screenForm.remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="submitScreen('pass')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Pass</button>
          <button @click="submitScreen('fail')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Fail</button>
        </div>
      </div>

      <div class="bg-white rounded-lg border border-slate-200 p-6">
        <h2 class="text-sm font-semibold text-slate-700 mb-2">History</h2>
        <ul class="text-xs text-slate-500 space-y-1">
          <li v-for="log in nomination.logs" :key="log.id">{{ new Date(log.acted_at).toLocaleString('en-PH') }} — {{ log.actor?.name }}: {{ log.action }}</li>
        </ul>
      </div>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 10: Run tests and lint**

Run: the test command with `FILTER=PraiseNominationTest`
Expected: PASS (6 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 11: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraiseWorkflowService.php app/Http/Controllers/Rewards/PraiseNominationController.php routes/web.php resources/js/Pages/Rewards/Nominations/Create.vue resources/js/Pages/Rewards/Nominations/Index.vue resources/js/Pages/Rewards/Nominations/Show.vue tests/Feature/Rewards/PraiseNominationTest.php
git rm app/Http/Controllers/Rewards/RewardNominationController.php
git commit -m "$(cat <<'EOF'
feat(rewards): add PraiseWorkflowService submit/screen and PraiseNominationController

One data-driven nomination form now serves all active award types by
rendering each award type's own weighted criteria — matches every
official form's shape (photo box, attachment checklist, N weighted
narrative criteria) without a separate Vue file per award type.
Qualification snapshot is computed and frozen at submission time.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 9: Evaluation — committee scoring with quorum (replaces `RewardEvaluationController`)

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php` (add `recordEvaluation()`)
- Create: `app/Http/Controllers/Rewards/PraiseEvaluationController.php`, `resources/js/Pages/Rewards/Evaluations/Panel.vue` (rewrite)
- Delete: `app/Http/Controllers/Rewards/RewardEvaluationController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Rewards/PraiseEvaluationTest.php`

**Interfaces:**
- Consumes: `PraiseScoringService::distinctRatersWhoScoredAllCriteria()` (Task 4), `User::isPraiseCommitteeMember()` (Task 6), `PraiseCriterionScore` (Task 2).
- Produces: `PraiseWorkflowService::recordEvaluation(PraiseNomination $nomination, array $criterionScores, User $rater): PraiseNomination` where `$criterionScores` is `[['criterion_id' => int, 'score' => float, 'remarks' => ?string], ...]`. Route `rewards.evaluations.panel/store`; `rewards.evaluations.update` is **removed** (superseded — see Global Constraints).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseEvaluationTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission, string $role = 'HR'): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $r->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user;
    }

    private function committeeMember(): User
    {
        $user = $this->userWithPermission('rewards.evaluate');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Head of HR',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    private function screenedNomination(int $minEvaluators = 1): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'min_evaluators' => $minEvaluators]);
        $c1 = $type->criteria()->create(['label' => 'A', 'weight' => 60, 'sort_order' => 1]);
        $c2 = $type->criteria()->create(['label' => 'B', 'weight' => 40, 'sort_order' => 2]);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_PASS,
        ]);
    }

    public function test_committee_member_scoring_all_criteria_meets_quorum_of_one(): void
    {
        $rater = $this->committeeMember();
        $nomination = $this->screenedNomination(1);
        $criteria = $nomination->awardType->criteria;

        $response = $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 80],
                ['criterion_id' => $criteria[1]->id, 'score' => 90],
            ],
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criteria[0]->id, 'score' => 80]);
    }

    public function test_quorum_of_two_needs_a_second_distinct_rater(): void
    {
        $rater1 = $this->committeeMember();
        $rater2 = $this->committeeMember();
        $nomination = $this->screenedNomination(2);
        $criteria = $nomination->awardType->criteria;

        $this->actingAs($rater1)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 80],
                ['criterion_id' => $criteria[1]->id, 'score' => 90],
            ],
        ]);
        $this->assertSame(PraiseNomination::STATUS_UNDER_EVALUATION, $nomination->fresh()->status);

        $this->actingAs($rater2)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 70],
                ['criterion_id' => $criteria[1]->id, 'score' => 85],
            ],
        ]);
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_non_committee_member_with_permission_cannot_score(): void
    {
        $notOnCommittee = $this->userWithPermission('rewards.evaluate');
        $nomination = $this->screenedNomination(1);
        $criteria = $nomination->awardType->criteria;

        $response = $this->actingAs($notOnCommittee)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criteria[0]->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('rater');
    }

    public function test_cannot_score_a_nomination_that_is_not_open_for_evaluation(): void
    {
        $rater = $this->committeeMember();
        $type = PraiseAwardType::create(['code' => 'TEST2', 'name' => 'Test2']);
        $criterion = $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [['criterion_id' => $criterion->id, 'score' => 80]],
        ]);

        $response->assertSessionHasErrors('status');
    }

    public function test_rater_can_resubmit_before_quorum_is_reached(): void
    {
        $rater = $this->committeeMember();
        $nomination = $this->screenedNomination(2);
        $criteria = $nomination->awardType->criteria;

        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 60],
                ['criterion_id' => $criteria[1]->id, 'score' => 60],
            ],
        ]);
        $this->actingAs($rater)->post(route('rewards.evaluations.store', $nomination), [
            'criterion_scores' => [
                ['criterion_id' => $criteria[0]->id, 'score' => 95],
                ['criterion_id' => $criteria[1]->id, 'score' => 95],
            ],
        ]);

        $this->assertSame(1, \App\Models\PraiseCriterionScore::where('nomination_id', $nomination->id)->where('criterion_id', $criteria[0]->id)->count());
        $this->assertDatabaseHas('praise_criterion_scores', ['nomination_id' => $nomination->id, 'criterion_id' => $criteria[0]->id, 'score' => 95]);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseEvaluationTest`
Expected: FAIL — route `rewards.evaluations.store` still points at the old `RewardEvaluationController`, which expects a single `score`/`evaluation_stage`, not `criterion_scores`.

- [ ] **Step 3: Delete the old controller**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git rm app/Http/Controllers/Rewards/RewardEvaluationController.php
```

- [ ] **Step 4: Add `recordEvaluation()` to `PraiseWorkflowService`**

In `app/Services/Rewards/PraiseWorkflowService.php`, change the constructor from:

```php
    public function __construct(
        private PraiseQualificationService $qualifications,
    ) {
    }
```

to:

```php
    public function __construct(
        private PraiseQualificationService $qualifications,
        private PraiseScoringService $scoring,
    ) {
    }
```

Add `use App\Models\PraiseCriterionScore;` and `use App\Models\PraiseAwardType;` is already present — add this new `use` line among the existing ones at the top of the file. Then add this method after `screen()`:

```php

    public function recordEvaluation(PraiseNomination $nomination, array $criterionScores, User $rater): PraiseNomination
    {
        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            throw ValidationException::withMessages(['status' => 'This nomination is not open for evaluation.']);
        }

        if (! $rater->isPraiseCommitteeMember($nomination->level)) {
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
                    ]
                );
            }

            if ($nomination->status === PraiseNomination::STATUS_SCREENED_PASS) {
                $nomination->update(['status' => PraiseNomination::STATUS_UNDER_EVALUATION]);
            }

            $ratersComplete = $this->scoring->distinctRatersWhoScoredAllCriteria($nomination);

            if ($ratersComplete >= $nomination->awardType->min_evaluators) {
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED]);
                $this->log($nomination, $rater, 'evaluated', "Quorum met: {$ratersComplete} rater(s)", PraiseNomination::STATUS_EVALUATED);
            } else {
                $this->log($nomination, $rater, 'evaluation_submitted', "{$ratersComplete}/{$nomination->awardType->min_evaluators} raters complete", $nomination->status);
            }

            return $nomination->fresh();
        });
    }
```

- [ ] **Step 5: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseEvaluationController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseScoringService;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseEvaluationController extends Controller
{
    public function __construct(
        private PraiseWorkflowService $workflow,
        private PraiseScoringService $scoring,
    ) {
    }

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

                return $n;
            });

        return Inertia::render('Rewards/Evaluations/Panel', ['nominations' => $nominations]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.evaluate');

        $data = $request->validate([
            'criterion_scores' => 'required|array|min:1',
            'criterion_scores.*.criterion_id' => 'required|exists:praise_award_criteria,id',
            'criterion_scores.*.score' => 'required|numeric|min:0|max:100',
            'criterion_scores.*.remarks' => 'nullable|string',
        ]);

        $this->workflow->recordEvaluation($praiseNomination, $data['criterion_scores'], $request->user());

        return back()->with('success', 'Evaluation submitted.');
    }
}
```

- [ ] **Step 6: Update routes**

In `routes/web.php`, replace the `// ── Evaluation Panel ──` block:

```php
    // ── Evaluation Panel ──────────────────────────────────────────────────────
    Route::get('/evaluations', [\App\Http\Controllers\Rewards\RewardEvaluationController::class, 'panel'])
        ->name('evaluations.panel');
    Route::post('/nominations/{rewardNomination}/evaluations', [\App\Http\Controllers\Rewards\RewardEvaluationController::class, 'store'])
        ->name('evaluations.store');
    Route::patch('/evaluations/{rewardEvaluation}', [\App\Http\Controllers\Rewards\RewardEvaluationController::class, 'update'])
        ->name('evaluations.update');
```

with:

```php
    // ── Evaluation Panel ──────────────────────────────────────────────────────
    Route::get('/evaluations', [\App\Http\Controllers\Rewards\PraiseEvaluationController::class, 'panel'])
        ->name('evaluations.panel');
    Route::post('/nominations/{praiseNomination}/evaluations', [\App\Http\Controllers\Rewards\PraiseEvaluationController::class, 'store'])
        ->name('evaluations.store');
```

- [ ] **Step 7: Rewrite the evaluation panel Vue page**

Rewrite `resources/js/Pages/Rewards/Evaluations/Panel.vue`:

```vue
<script setup>
import { reactive } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Array })

const forms = reactive({})
function formFor(nomination) {
  if (!forms[nomination.id]) {
    const criterion_scores = nomination.award_type.criteria.map(c => ({
      criterion_id: c.id,
      score: nomination.my_scores[c.id]?.score ?? '',
      remarks: nomination.my_scores[c.id]?.remarks ?? '',
    }))
    forms[nomination.id] = useForm({ criterion_scores })
  }
  return forms[nomination.id]
}

function submit(nomination) {
  formFor(nomination).post(route('rewards.evaluations.store', nomination.id), { preserveScroll: true })
}
</script>

<template>
  <Head title="PRAISE Evaluations" />
  <AdminLayout title="PRAISE Evaluation Panel">
    <div class="max-w-4xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">Evaluation Panel</h1>

      <div v-for="n in nominations" :key="n.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="flex items-center justify-between mb-3">
          <div>
            <div class="font-medium text-slate-800">{{ n.nominee?.name || 'Team nomination' }} — {{ n.award_type.name }}</div>
            <div class="text-xs text-slate-500">{{ n.raters_complete }}/{{ n.award_type.min_evaluators }} raters complete</div>
          </div>
        </div>

        <div v-for="c in n.award_type.criteria" :key="c.id" class="mb-3">
          <label class="text-sm text-slate-700">{{ c.weight }}% — {{ c.label }} <span class="text-xs text-slate-400">(avg: {{ n.criterion_averages[c.id] ?? '—' }})</span></label>
          <div class="flex gap-2 mt-1">
            <input type="number" min="0" max="100" v-model.number="formFor(n).criterion_scores.find(cs => cs.criterion_id === c.id).score" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-24" />
            <input v-model="formFor(n).criterion_scores.find(cs => cs.criterion_id === c.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm flex-1" />
          </div>
        </div>

        <button @click="submit(n)" :disabled="formFor(n).processing" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium mt-2">
          Submit My Scores
        </button>
      </div>

      <p v-if="!nominations.length" class="text-sm text-slate-500">No nominations awaiting evaluation.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 8: Run tests and lint**

Run: the test command with `FILTER=PraiseEvaluationTest`
Expected: PASS (5 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 9: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraiseWorkflowService.php app/Http/Controllers/Rewards/PraiseEvaluationController.php routes/web.php resources/js/Pages/Rewards/Evaluations/Panel.vue tests/Feature/Rewards/PraiseEvaluationTest.php
git rm app/Http/Controllers/Rewards/RewardEvaluationController.php
git commit -m "$(cat <<'EOF'
feat(rewards): add committee-seat-gated, quorum-enforced evaluation

Fixes two real defects in the code being replaced: the evaluation
panel's dead stage filter (screening vs. final always matched the same
nominations) and the single-evaluator auto-advance with no quorum.
Scoring is now per-criterion, requires an active PRAISE Committee seat
at the nomination's level, and only advances to evaluated once
min_evaluators distinct raters have scored every criterion.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 10: Chairperson approval (replaces `RewardApprovalController`)

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php` (add `decide()`)
- Create: `app/Http/Controllers/Rewards/PraiseApprovalController.php`, `resources/js/Pages/Rewards/Approvals/Index.vue` (rewrite)
- Delete: `app/Http/Controllers/Rewards/RewardApprovalController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Rewards/PraiseApprovalTest.php`

**Interfaces:**
- Consumes: `User::isPraiseCommitteeChair()` (Task 6), `PraiseNomination::STATUS_EVALUATED/APPROVED/REJECTED` (Task 2).
- Produces: `PraiseWorkflowService::decide(PraiseNomination $nomination, string $decision, ?string $remarks, User $chair): PraiseNomination`. No separate approvals table is needed — the old `reward_approvals`' two-level model (committee/head_of_office) is replaced by this single chairperson decision point plus the existing `RecognitionLog` audit trail (Task 11's PDF and reporting read the decision straight off `nomination.status` and `nomination.logs`).

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseApprovalTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function userWithPermission(string $permission, string $role = 'HR'): User
    {
        $r = Role::firstOrCreate(['name' => $role]);
        $perm = Permission::firstOrCreate(['name' => $permission], ['module' => 'Rewards', 'description' => $permission]);
        $r->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($r->id);

        return $user;
    }

    private function chairperson(): User
    {
        $user = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create([
            'user_id' => $user->id, 'level' => 'campus', 'seat' => 'Campus Director',
            'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);

        return $user;
    }

    private function evaluatedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $type->criteria()->create(['label' => 'A', 'weight' => 100, 'sort_order' => 1]);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED,
        ]);
    }

    public function test_chairperson_can_approve_an_evaluated_nomination(): void
    {
        $chair = $this->chairperson();
        $nomination = $this->evaluatedNomination();

        $response = $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), [
            'decision' => 'approved', 'remarks' => 'Well deserved.',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_APPROVED, $nomination->fresh()->status);
        $this->assertDatabaseHas('recognition_logs', ['nomination_id' => $nomination->id, 'action' => 'approved']);
    }

    public function test_chairperson_can_reject_an_evaluated_nomination(): void
    {
        $chair = $this->chairperson();
        $nomination = $this->evaluatedNomination();

        $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'rejected']);

        $this->assertSame(PraiseNomination::STATUS_REJECTED, $nomination->fresh()->status);
    }

    public function test_committee_member_who_is_not_chair_cannot_decide(): void
    {
        $member = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create([
            'user_id' => $member->id, 'level' => 'campus', 'seat' => 'Head of Budget', 'is_chairperson' => false,
            'active_from' => now()->subMonth()->toDateString(),
        ]);
        $nomination = $this->evaluatedNomination();

        $response = $this->actingAs($member)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'approved']);

        $response->assertSessionHasErrors('chair');
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_cannot_decide_a_nomination_that_is_not_yet_evaluated(): void
    {
        $chair = $this->chairperson();
        $type = PraiseAwardType::create(['code' => 'TEST2', 'name' => 'Test2']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($chair)->post(route('rewards.approvals.decide', $nomination), ['decision' => 'approved']);

        $response->assertSessionHasErrors('status');
    }

    public function test_index_lists_only_evaluated_nominations(): void
    {
        $chair = $this->chairperson();
        $evaluated = $this->evaluatedNomination();
        $submittedType = PraiseAwardType::create(['code' => 'SUB', 'name' => 'Sub']);
        PraiseNomination::create([
            'award_type_id' => $submittedType->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SUBMITTED,
        ]);

        $response = $this->actingAs($chair)->get(route('rewards.approvals.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('nominations', 1)
            ->where('nominations.0.id', $evaluated->id));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseApprovalTest`
Expected: FAIL — route `rewards.approvals.decide` still points at the old `RewardApprovalController`, which requires a `level` field and has no chairperson check.

- [ ] **Step 3: Delete the old controller**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git rm app/Http/Controllers/Rewards/RewardApprovalController.php
```

- [ ] **Step 4: Add `decide()` to `PraiseWorkflowService`**

In `app/Services/Rewards/PraiseWorkflowService.php`, add this method after `recordEvaluation()`:

```php

    public function decide(PraiseNomination $nomination, string $decision, ?string $remarks, User $chair): PraiseNomination
    {
        if ($nomination->status !== PraiseNomination::STATUS_EVALUATED) {
            throw ValidationException::withMessages(['status' => 'Only evaluated nominations can be decided.']);
        }

        if (! $chair->isPraiseCommitteeChair($nomination->level)) {
            throw ValidationException::withMessages(['chair' => 'Only the PRAISE Committee chairperson may record a decision.']);
        }

        $newStatus = $decision === 'approved' ? PraiseNomination::STATUS_APPROVED : PraiseNomination::STATUS_REJECTED;

        return DB::transaction(function () use ($nomination, $newStatus, $decision, $remarks, $chair) {
            $nomination->update(['status' => $newStatus, 'remarks' => $remarks]);
            $this->log($nomination, $chair, $decision, $remarks, $newStatus);

            return $nomination;
        });
    }
```

- [ ] **Step 5: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseApprovalController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseApprovalController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $nominations = PraiseNomination::with(['awardType', 'nominee', 'nominator'])
            ->where('status', PraiseNomination::STATUS_EVALUATED)
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('Rewards/Approvals/Index', ['nominations' => $nominations]);
    }

    public function decide(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decide($praiseNomination, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Decision recorded.');
    }
}
```

- [ ] **Step 6: Update routes**

In `routes/web.php`, replace the `// ── Approvals ──` block:

```php
    // ── Approvals ─────────────────────────────────────────────────────────────
    Route::get('/approvals', [\App\Http\Controllers\Rewards\RewardApprovalController::class, 'index'])
        ->name('approvals.index');
    Route::post('/nominations/{rewardNomination}/approve', [\App\Http\Controllers\Rewards\RewardApprovalController::class, 'decide'])
        ->name('approvals.decide');
```

with:

```php
    // ── Approvals ─────────────────────────────────────────────────────────────
    Route::get('/approvals', [\App\Http\Controllers\Rewards\PraiseApprovalController::class, 'index'])
        ->name('approvals.index');
    Route::post('/nominations/{praiseNomination}/approve', [\App\Http\Controllers\Rewards\PraiseApprovalController::class, 'decide'])
        ->name('approvals.decide');
```

- [ ] **Step 7: Rewrite the approvals Vue page**

Rewrite `resources/js/Pages/Rewards/Approvals/Index.vue`:

```vue
<script setup>
import { reactive } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ nominations: Array })

const forms = reactive({})
function formFor(id) {
  if (!forms[id]) {
    forms[id] = useForm({ decision: 'approved', remarks: '' })
  }
  return forms[id]
}

function decide(nomination, decision) {
  const form = formFor(nomination.id)
  form.decision = decision
  form.post(route('rewards.approvals.decide', nomination.id), { preserveScroll: true })
}
</script>

<template>
  <Head title="PRAISE Approvals" />
  <AdminLayout title="PRAISE Approvals">
    <div class="max-w-4xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">Awaiting Chairperson Decision</h1>

      <div v-for="n in nominations" :key="n.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ n.nominee?.name || 'Team nomination' }} — {{ n.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-3">Nominated by {{ n.nominator?.name }}</div>

        <textarea v-model="formFor(n.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(n, 'approved')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Approve</button>
          <button @click="decide(n, 'rejected')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Reject</button>
        </div>
      </div>

      <p v-if="!nominations.length" class="text-sm text-slate-500">No nominations awaiting a decision.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 8: Run tests and lint**

Run: the test command with `FILTER=PraiseApprovalTest`
Expected: PASS (5 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 9: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraiseWorkflowService.php app/Http/Controllers/Rewards/PraiseApprovalController.php routes/web.php resources/js/Pages/Rewards/Approvals/Index.vue tests/Feature/Rewards/PraiseApprovalTest.php
git rm app/Http/Controllers/Rewards/RewardApprovalController.php
git commit -m "$(cat <<'EOF'
feat(rewards): add chairperson-only decision, replacing the two-level approval model

Fixes the unenforced committee->head_of_office sequencing in the code
being replaced (head_of_office could previously approve with no
committee decision on record) by collapsing Phase 1 to one campus-level
decision point, checked against an actual PraiseCommitteeMember seat
with is_chairperson=true rather than a role permission alone.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 11: Award recording and reporting (repoint `RewardController`, `RecognitionReportController`)

**Files:**
- Modify: `app/Http/Controllers/Rewards/RewardController.php`, `app/Http/Controllers/Rewards/RecognitionReportController.php`, `routes/web.php`, `resources/js/Pages/Rewards/Awards/Index.vue`, `resources/js/Pages/Rewards/Dashboard.vue`, `resources/js/Pages/Rewards/Reports/Index.vue`
- Test: `tests/Feature/Rewards/PraiseAwardRecordingTest.php`

**Interfaces:**
- Consumes: `PraiseNomination::STATUS_APPROVED/AWARDED` (Task 2), `Reward::nomination()` (Task 2, already repointed).
- Produces: recording a `Reward` now also transitions the nomination to `STATUS_AWARDED` (fixes the old code's gap — nominations stayed `approved` forever with no terminal state). No new route names.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseAwardRecordingTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAwardRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => 'rewards.manage'], ['module' => 'Rewards', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($perm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
    }

    public function test_recording_an_award_transitions_nomination_to_awarded(): void
    {
        $admin = $this->admin();
        $nomination = $this->approvedNomination();

        $response = $this->actingAs($admin)->post(route('rewards.awards.store', $nomination), [
            'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_AWARDED, $nomination->fresh()->status);
        $this->assertDatabaseHas('rewards', ['nomination_id' => $nomination->id, 'incentive_type' => 'certificate']);
    }

    public function test_cannot_award_a_nomination_that_is_not_approved(): void
    {
        $admin = $this->admin();
        $type = PraiseAwardType::create(['code' => 'PENDING', 'name' => 'Pending Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED,
        ]);

        $response = $this->actingAs($admin)->post(route('rewards.awards.store', $nomination), [
            'award_date' => now()->toDateString(), 'incentive_type' => 'certificate',
        ]);

        $response->assertSessionHasErrors('nomination');
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_dashboard_counts_nominations_by_status(): void
    {
        $admin = $this->admin();
        $viewPerm = Permission::firstOrCreate(['name' => 'rewards.view'], ['module' => 'Rewards', 'description' => 'x']);
        Role::where('name', 'HR')->first()->permissions()->syncWithoutDetaching($viewPerm);
        $this->approvedNomination();

        $response = $this->actingAs($admin)->get(route('rewards.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('stats.approved', 1));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraiseAwardRecordingTest`
Expected: FAIL — `RewardController` still type-hints `RewardNomination` (deleted in Task 2) and never transitions status to `awarded`.

- [ ] **Step 3: Rewrite `RewardController`**

Rewrite `app/Http/Controllers/Rewards/RewardController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Models\RecognitionLog;
use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class RewardController extends Controller
{
    public function index()
    {
        $this->authorize('rewards.view');

        $rewards = Reward::with(['nomination.awardType', 'nomination.nominee', 'recorder'])
            ->orderByDesc('award_date')
            ->paginate(20);

        return Inertia::render('Rewards/Awards/Index', ['rewards' => $rewards]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.manage');

        if ($praiseNomination->status !== PraiseNomination::STATUS_APPROVED) {
            return back()->withErrors(['nomination' => 'Only approved nominations can be awarded.']);
        }

        $data = $request->validate([
            'award_date' => 'required|date',
            'incentive_type' => 'required|in:cash,leave_credits,certificate,plaque,other',
            'incentive_value' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        DB::transaction(function () use ($data, $praiseNomination) {
            Reward::create([
                'nomination_id' => $praiseNomination->id,
                'award_date' => $data['award_date'],
                'incentive_type' => $data['incentive_type'],
                'incentive_value' => $data['incentive_value'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'recorded_by' => auth()->id(),
            ]);

            $praiseNomination->update(['status' => PraiseNomination::STATUS_AWARDED]);

            RecognitionLog::create([
                'nomination_id' => $praiseNomination->id,
                'actor_id' => auth()->id(),
                'action' => 'awarded',
                'notes' => "Incentive: {$data['incentive_type']}",
                'status_snapshot' => PraiseNomination::STATUS_AWARDED,
            ]);
        });

        return back()->with('success', 'Award recorded.');
    }

    public function update(Request $request, Reward $reward)
    {
        $this->authorize('rewards.manage');

        $data = $request->validate([
            'award_date' => 'required|date',
            'incentive_type' => 'required|in:cash,leave_credits,certificate,plaque,other',
            'incentive_value' => 'nullable|numeric|min:0',
            'remarks' => 'nullable|string',
        ]);

        $reward->update($data);

        return back()->with('success', 'Award updated.');
    }
}
```

- [ ] **Step 4: Rewrite `RecognitionReportController`**

Rewrite `app/Http/Controllers/Rewards/RecognitionReportController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class RecognitionReportController extends Controller
{
    public function dashboard()
    {
        $this->authorize('rewards.view');

        $stats = [
            'total_nominations' => PraiseNomination::count(),
            'submitted' => PraiseNomination::where('status', PraiseNomination::STATUS_SUBMITTED)->count(),
            'under_evaluation' => PraiseNomination::whereIn('status', [
                PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION,
            ])->count(),
            'evaluated' => PraiseNomination::where('status', PraiseNomination::STATUS_EVALUATED)->count(),
            'approved' => PraiseNomination::where('status', PraiseNomination::STATUS_APPROVED)->count(),
            'rejected' => PraiseNomination::whereIn('status', [
                PraiseNomination::STATUS_SCREENED_FAIL, PraiseNomination::STATUS_REJECTED,
            ])->count(),
            'awarded' => PraiseNomination::where('status', PraiseNomination::STATUS_AWARDED)->count(),
        ];

        $byType = PraiseNomination::select('award_type_id', DB::raw('count(*) as total'))
            ->with('awardType:id,name')
            ->groupBy('award_type_id')
            ->get();

        $recentAwards = Reward::with(['nomination.nominee', 'nomination.awardType'])
            ->orderByDesc('award_date')
            ->limit(10)
            ->get();

        return Inertia::render('Rewards/Dashboard', compact('stats', 'byType', 'recentAwards'));
    }

    public function report(Request $request)
    {
        $this->authorize('rewards.view');

        $year = $request->get('year', now()->year);
        $typeId = $request->get('award_type_id');

        $query = PraiseNomination::with(['awardType', 'nominee', 'reward'])->whereYear('created_at', $year);
        if ($typeId) {
            $query->where('award_type_id', $typeId);
        }
        $nominations = $query->orderByDesc('created_at')->get();

        $awardsByIncentive = Reward::select('incentive_type', DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->groupBy('incentive_type')
            ->get();

        return Inertia::render('Rewards/Reports/Index', [
            'nominations' => $nominations,
            'awardsByIncentive' => $awardsByIncentive,
            'awardTypes' => PraiseAwardType::orderBy('name')->get(['id', 'name']),
            'filters' => compact('year', 'typeId'),
        ]);
    }
}
```

- [ ] **Step 5: Repoint the awards route parameter**

In `routes/web.php`, change:

```php
    Route::post('/nominations/{rewardNomination}/award', [\App\Http\Controllers\Rewards\RewardController::class, 'store'])
        ->name('awards.store');
```

to:

```php
    Route::post('/nominations/{praiseNomination}/award', [\App\Http\Controllers\Rewards\RewardController::class, 'store'])
        ->name('awards.store');
```

(The route parameter name must match the controller's `PraiseNomination $praiseNomination` type-hint for Laravel's implicit route-model binding.)

- [ ] **Step 6: Update the three Vue pages' field references**

In `resources/js/Pages/Rewards/Awards/Index.vue`, `resources/js/Pages/Rewards/Dashboard.vue`, and `resources/js/Pages/Rewards/Reports/Index.vue`: change any reference to `nomination.reward_type` to `nomination.award_type`, and any `reward_type_id` filter field to `award_type_id`, matching the controllers' new eager-load and query-param names above. (Read each file first — Inertia prop shapes changed, but page layout does not need to change beyond these field renames.)

- [ ] **Step 7: Run tests and lint**

Run: the test command with `FILTER=PraiseAwardRecordingTest`
Expected: PASS (3 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 8: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Http/Controllers/Rewards/RewardController.php app/Http/Controllers/Rewards/RecognitionReportController.php routes/web.php resources/js/Pages/Rewards/Awards/Index.vue resources/js/Pages/Rewards/Dashboard.vue resources/js/Pages/Rewards/Reports/Index.vue tests/Feature/Rewards/PraiseAwardRecordingTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): repoint award recording and reporting to PraiseNomination

Recording a Reward now also transitions the nomination to the awarded
terminal status, fixing a gap in the old code where approved
nominations never reached a terminal state.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 12: PDF generation (one shared template for all 10 award types)

**Files:**
- Create: `app/Services/Rewards/PraisePdfService.php`, `resources/views/rewards/praise/pdf.blade.php`
- Modify: `app/Http/Controllers/Rewards/PraiseNominationController.php` (add `downloadPdf()`), `routes/web.php`, `resources/js/Pages/Rewards/Nominations/Show.vue`
- Test: `tests/Feature/Rewards/PraisePdfTest.php`

**Interfaces:**
- Consumes: `PraiseScoringService::weightedTotal()`/`criterionAverages()` (Task 4), `PraiseNomination::awardType.criteria` (Task 2), the `imageDataUri()`-style S3 pattern already proven in `GantimpalaPdfService`.
- Produces: `App\Services\Rewards\PraisePdfService::generate(PraiseNomination $nomination): string` (returns the S3 path, mirrors `GantimpalaPdfService::generate()`'s signature exactly). Route `rewards.nominations.pdf`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraisePdfTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\User;
use App\Services\Rewards\PraisePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PraisePdfTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraisePdfService
    {
        return app(PraisePdfService::class);
    }

    public function test_generates_and_stores_a_pdf_for_a_scored_nomination(): void
    {
        Storage::fake('s3');

        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award', 'official_form_no' => 'Nomination Form 1']);
        $criterion = $type->criteria()->create(['label' => 'Achievement', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id,
            'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [$criterion->id => 'Did excellent work all year.'],
            'status' => PraiseNomination::STATUS_APPROVED,
        ]);
        PraiseCriterionScore::create([
            'nomination_id' => $nomination->id, 'criterion_id' => $criterion->id,
            'rater_id' => User::factory()->create()->id, 'score' => 92,
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
        $this->assertStringStartsWith('%PDF', Storage::disk('s3')->get($path));
        $this->assertSame($path, $nomination->fresh()->pdf_path);
    }

    public function test_generates_a_pdf_for_a_team_nomination_with_no_nominee(): void
    {
        Storage::fake('s3');

        $type = PraiseAwardType::create(['code' => 'TEAM', 'name' => 'Best Unit', 'category' => 'team']);
        $criterion = $type->criteria()->create(['label' => 'Contribution', 'weight' => 100, 'sort_order' => 1]);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'team_members' => ['Registrar Office'],
            'narrative_fields' => [$criterion->id => 'Great teamwork.'],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }

    public function test_generates_a_pdf_for_an_eligibility_only_nomination_with_no_criteria(): void
    {
        Storage::fake('s3');

        $nominee = User::factory()->create();
        $type = PraiseAwardType::create(['code' => 'LOYALTY-TEST', 'name' => 'Loyalty', 'scoring_mode' => 'eligibility_only']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominee_id' => $nominee->id,
            'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
        ]);

        $path = $this->service()->generate($nomination);

        Storage::disk('s3')->assertExists($path);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=PraisePdfTest`
Expected: FAIL — `Class "App\Services\Rewards\PraisePdfService" not found`.

- [ ] **Step 3: Create the Blade template**

Create `resources/views/rewards/praise/pdf.blade.php`:

```blade
<!DOCTYPE html>
<html>
<head>
<style>
    body { font-family: helvetica, sans-serif; font-size: 10pt; color: #1a1a1a; }
    .header-block { text-align: center; margin-bottom: 12px; }
    .header-block h1 { font-size: 12pt; margin: 0; }
    .header-block h2 { font-size: 11pt; margin: 4px 0 0; }
    .photo-box { border: 1px solid #333; width: 90px; height: 110px; float: right; text-align: center; font-size: 8pt; color: #888; padding-top: 45px; }
    .field-row { margin: 4px 0; }
    .field-row label { font-weight: bold; }
    table.criteria { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.criteria th, table.criteria td { border: 1px solid #333; padding: 6px; vertical-align: top; font-size: 9pt; }
    table.criteria th { background: #f0f0f0; text-align: left; }
    .weight-col { width: 12%; text-align: center; }
    .total-row { font-weight: bold; background: #f7f7f7; }
    .signatures { margin-top: 20px; width: 100%; }
    .signatures td { width: 33%; text-align: center; padding-top: 30px; border-top: 1px solid #333; font-size: 9pt; }
    .checklist { margin-top: 8px; font-size: 9pt; }
    .footer-code { font-size: 7pt; color: #888; margin-top: 10px; }
</style>
</head>
<body>
    <div class="header-block">
        <h1>PHILIPPINE SCIENCE HIGH SCHOOL — CARAGA REGION CAMPUS</h1>
        <h2>Program on Awards and Incentives for Service Excellence (PRAISE)</h2>
        <h2>{{ $nomination->award_type->name }}</h2>
        @if($nomination->award_type->official_form_no)
            <p style="font-size:9pt;color:#666;">{{ $nomination->award_type->official_form_no }}</p>
        @endif
    </div>

    <div class="photo-box">Photo of nominee</div>

    <div class="field-row"><label>Name of Nominee:</label> {{ $nomination->nominee->name ?? implode(', ', $nomination->team_members ?? []) }}</div>
    <div class="field-row"><label>Position/Division:</label> {{ $nomination->nominee->office->name ?? '—' }}</div>
    <div class="field-row"><label>Period:</label> {{ $nomination->period ?? '—' }}</div>

    @if($nomination->qualification_snapshot)
        <div class="checklist">
            <div>IPCR / VS rating for last {{ $nomination->award_type->min_vs_rating_periods ?? 0 }} period(s): {{ ($nomination->qualification_snapshot['vs_rating_ok'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>Years employed &ge; {{ $nomination->award_type->min_years_employed ?? 0 }}: {{ ($nomination->qualification_snapshot['years_employed_ok'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>No pending administrative/criminal case attested: {{ ($nomination->qualification_snapshot['clearance_attested'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>No unliquidated cash advances attested: {{ ($nomination->qualification_snapshot['cash_advance_attested'] ?? false) ? 'Yes' : 'No' }}</div>
        </div>
    @endif

    @if($nomination->award_type->scoring_mode === 'scored' && $nomination->award_type->criteria->count())
        <table class="criteria">
            <thead>
                <tr><th class="weight-col">Score / Weight</th><th>Criteria</th></tr>
            </thead>
            <tbody>
                @foreach($nomination->award_type->criteria as $criterion)
                    <tr>
                        <td class="weight-col">{{ $criterion->weight }}%<br>{{ $criterionAverages[$criterion->id] ?? '—' }}</td>
                        <td>
                            <strong>{{ $criterion->label }}</strong>
                            @if($criterion->description)<br><em style="font-size:8pt;color:#555;">{{ $criterion->description }}</em>@endif
                            <br><br>{{ $nomination->narrative_fields[$criterion->id] ?? '' }}
                        </td>
                    </tr>
                @endforeach
                <tr class="total-row">
                    <td class="weight-col">{{ $weightedTotal }}</td>
                    <td>Total Score</td>
                </tr>
            </tbody>
        </table>
    @endif

    <p style="margin-top:16px;font-size:9pt;">We attest to all the facts contained herein and authorize the use of these information for publication. We understand that the PRAISE Committee will validate the accuracy of the information contained in this form and we grant our consent to the conduct of background investigation.</p>

    <table class="signatures">
        <tr>
            <td>{{ $nomination->nominee->name ?? '' }}<br>Nominee</td>
            <td>{{ $nomination->nominator->name ?? '' }}<br>Nominator</td>
            <td>PRAISE Committee Chairperson</td>
        </tr>
    </table>

    <p class="footer-code">Generated via Atlas (BugSayMis) — PSHS-CRC Campus Management Information System · Nomination #{{ $nomination->id }} · {{ now()->format('Y-m-d H:i') }}</p>
</body>
</html>
```

- [ ] **Step 4: Create the service**

Create `app/Services/Rewards/PraisePdfService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\PraiseNomination;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class PraisePdfService
{
    public function __construct(private PraiseScoringService $scoring)
    {
    }

    public function generate(PraiseNomination $nomination): string
    {
        $nomination->loadMissing(['awardType.criteria', 'nominee', 'nominator']);

        $html = view('rewards.praise.pdf', [
            'nomination' => $nomination,
            'criterionAverages' => $this->scoring->criterionAverages($nomination),
            'weightedTotal' => $this->scoring->weightedTotal($nomination),
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_top' => 18,
            'margin_bottom' => 18,
            'tempDir' => sys_get_temp_dir(),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'],
            'fontDir' => (new ConfigVariables)->getDefaults()['fontDir'],
        ]);

        $mpdf->SetTitle($nomination->awardType->name . ' — Nomination #' . $nomination->id);
        $mpdf->WriteHTML($html);

        $content = $mpdf->Output('', 'S');
        $path = "rewards/praise/{$nomination->id}/nomination_{$nomination->id}.pdf";
        Storage::disk('s3')->put($path, $content, ['ContentType' => 'application/pdf']);

        $nomination->update(['pdf_path' => $path]);

        return $path;
    }
}
```

- [ ] **Step 5: Add the controller action**

In `app/Http/Controllers/Rewards/PraiseNominationController.php`, add `use App\Services\Rewards\PraisePdfService;` to the imports, change the constructor to:

```php
    public function __construct(
        private PraiseWorkflowService $workflow,
        private PraisePdfService $pdf,
    ) {
    }
```

and add this method after `show()`:

```php

    public function downloadPdf(PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $path = $this->pdf->generate($praiseNomination);

        return redirect(Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(5)));
    }
```

Add `use Illuminate\Support\Facades\Storage;` to the imports.

- [ ] **Step 6: Add the route**

In `routes/web.php`, immediately after the `nominations.show` route, add:

```php
    Route::get('/nominations/{praiseNomination}/pdf', [\App\Http\Controllers\Rewards\PraiseNominationController::class, 'downloadPdf'])
        ->name('nominations.pdf');
```

- [ ] **Step 7: Add the download button**

In `resources/js/Pages/Rewards/Nominations/Show.vue`, inside the first card (right after the status line `<p class="text-sm text-slate-500">...</p>`), add:

```vue
        <a :href="route('rewards.nominations.pdf', nomination.id)" target="_blank" class="inline-block mt-3 text-sm text-indigo-600 hover:text-indigo-700 font-medium">
          Download PDF
        </a>
```

- [ ] **Step 8: Run tests and lint**

Run: the test command with `FILTER=PraisePdfTest`
Expected: PASS (3 tests).

Run the `lint` skill on every PHP file touched in this task.

- [ ] **Step 9: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/Rewards/PraisePdfService.php resources/views/rewards/praise/pdf.blade.php app/Http/Controllers/Rewards/PraiseNominationController.php routes/web.php resources/js/Pages/Rewards/Nominations/Show.vue tests/Feature/Rewards/PraisePdfTest.php
git commit -m "$(cat <<'EOF'
feat(rewards): add PDF generation for all 10 Phase 1 award types

One shared Blade template (mirrors GantimpalaPdfService's proven
mPDF + S3 pattern) renders every award type's criteria table, since
all 10 share the same official-form shape. No nominee photo upload
exists yet, so the photo box renders empty — matches a blank paper
form before a photo is pasted in.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

---

### Task 13: Final wiring — HR Dashboard repoint, full regression, PR readiness

**Files:**
- Modify: `app/Http/Controllers/HR/HRDashboardController.php:16-17,395-413`
- Test: `tests/Feature/Rewards/HRDashboardRewardsSectionTest.php`

**Interfaces:**
- Consumes: `PraiseNomination`, `PraiseAwardType` (Task 2). This is the last remaining caller of the deleted `RewardType`/`RewardNomination` classes found during a full-repo grep — every other Task already covered its own callers.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/HRDashboardRewardsSectionTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Reward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HRDashboardRewardsSectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_dashboard_rewards_section_counts_praise_nominations(): void
    {
        $role = Role::firstOrCreate(['name' => 'HR']);
        $perm = Permission::firstOrCreate(['name' => 'rewards.view'], ['module' => 'Rewards', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($perm);
        // hr.dashboard.view is the existing gate on the HR Dashboard route itself.
        $dashboardPerm = Permission::firstOrCreate(['name' => 'hr.dashboard.view'], ['module' => 'HR', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching($dashboardPerm);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $type = PraiseAwardType::create(['code' => 'TEST', 'name' => 'Test Award']);
        $nomination = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => $user->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
        Reward::create(['nomination_id' => $nomination->id, 'award_date' => now()->toDateString(), 'incentive_type' => 'cash', 'incentive_value' => 5000]);

        $response = $this->actingAs($user)->get(route('hr.dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('rewards.kpi.total_nominations', 1)
            ->where('rewards.kpi.awarded', 1)
            ->where('rewards.kpi.total_value', 5000.0));
    }
}
```

(If `route('hr.dashboard')` or the `hr.dashboard.view` permission name differ from what's actually in `routes/web.php`/`PermissionsSeeder.php`, adjust the test to match the real route name and permission — check both files first; this task only fixes the Reward*-model reference, not the surrounding dashboard route/permission wiring, which predates this plan.)

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=HRDashboardRewardsSectionTest`
Expected: FAIL — `Class "App\Models\RewardNomination" not found` (deleted in Task 2).

- [ ] **Step 3: Fix the controller**

In `app/Http/Controllers/HR/HRDashboardController.php`, change:

```php
use App\Models\Reward;
use App\Models\RewardNomination;
```

to:

```php
use App\Models\PraiseNomination;
use App\Models\Reward;
```

Then change the `rewardsSection()` method body from:

```php
        $byType = RewardNomination::whereYear('created_at', $year)
            ->select('reward_type_id', DB::raw('count(*) as total'))
            ->with('rewardType:id,name')
            ->groupBy('reward_type_id')
            ->get()
            ->map(fn ($r) => ['name' => $r->rewardType?->name ?? 'Unspecified', 'total' => (int) $r->total]);

        $awardsByIncentive = Reward::select('incentive_type', DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->groupBy('incentive_type')
            ->get();

        return [
            'year' => $year,
            'kpi'  => [
                'total_nominations' => RewardNomination::whereYear('created_at', $year)->count(),
                'pending'           => RewardNomination::whereYear('created_at', $year)
                                            ->whereIn('status', ['pending', 'screened', 'evaluated'])->count(),
                'awarded'           => Reward::whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))->count(),
                'total_value'       => (float) $awardsByIncentive->sum('total_value'),
            ],
            'byType'            => $byType,
            'awardsByIncentive' => $awardsByIncentive,
        ];
```

to:

```php
        $byType = PraiseNomination::whereYear('created_at', $year)
            ->select('award_type_id', DB::raw('count(*) as total'))
            ->with('awardType:id,name')
            ->groupBy('award_type_id')
            ->get()
            ->map(fn ($r) => ['name' => $r->awardType?->name ?? 'Unspecified', 'total' => (int) $r->total]);

        $awardsByIncentive = Reward::select('incentive_type', DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->groupBy('incentive_type')
            ->get();

        return [
            'year' => $year,
            'kpi'  => [
                'total_nominations' => PraiseNomination::whereYear('created_at', $year)->count(),
                'pending'           => PraiseNomination::whereYear('created_at', $year)
                                            ->whereIn('status', [
                                                PraiseNomination::STATUS_SUBMITTED,
                                                PraiseNomination::STATUS_SCREENED_PASS,
                                                PraiseNomination::STATUS_UNDER_EVALUATION,
                                                PraiseNomination::STATUS_EVALUATED,
                                            ])->count(),
                'awarded'           => Reward::whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))->count(),
                'total_value'       => (float) $awardsByIncentive->sum('total_value'),
            ],
            'byType'            => $byType,
            'awardsByIncentive' => $awardsByIncentive,
        ];
```

- [ ] **Step 4: Run the test**

Run: the test command with `FILTER=HRDashboardRewardsSectionTest`
Expected: PASS. If it fails on the route name or `hr.dashboard.view` permission (unrelated to this fix), open `routes/web.php` and `database/seeders/PermissionsSeeder.php`, find the real route name and gating permission for the HR Dashboard, and adjust only those two literals in the test — do not change `rewardsSection()` further.

- [ ] **Step 5: Full-module regression pass**

Run every test file this plan created or touched, in one pass:

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=Praise"
```

Expected: all Praise* test classes pass (Tasks 1–13's ~45 tests combined). If any fail due to cross-task interaction (e.g. a route name collision, a permission not seeded), fix the specific regression — do not reintroduce old Reward* code to work around it.

Also run the pre-existing test suite for files this plan modified but didn't primarily own, to catch anything the grep in Step 3 missed:

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && grep -rl 'RewardType\|RewardNomination\|RewardEvaluation\|RewardApproval' app/ database/ resources/ 2>/dev/null"
```

Expected: no output (confirms nothing references the four deleted classes anywhere in the codebase — a non-empty result here means a straggler caller was missed and must be fixed before this task closes).

- [ ] **Step 6: Lint everything touched across the whole plan**

Run the `lint` skill against every PHP file created or modified across all 13 tasks (the full file list is in this plan's **File Structure** table).

- [ ] **Step 7: Confirm the sidebar and permissions are seedable end-to-end in dev**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate:fresh --seed" 
```

Expected: migration + full seed run completes with no errors (confirms `PraiseAwardTypeSeeder`'s registration in `DatabaseSeeder.php` from Task 5 and the `rewards.committee.manage` permission from Task 6 are wired correctly end-to-end, not just in isolated tests). **This targets the dev database — never run `migrate:fresh` against production.**

- [ ] **Step 8: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Http/Controllers/HR/HRDashboardController.php tests/Feature/Rewards/HRDashboardRewardsSectionTest.php
git commit -m "$(cat <<'EOF'
fix(rewards): repoint HRDashboardController's rewards section to PraiseNomination

Last remaining caller of the deleted RewardType/RewardNomination
classes, found via a full-repo grep during final regression. Closes
out PRAISE Phase 1 — Foundation + the 10 non-specialized award types.

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01Gy4vWECfLDAtSVZLqPrSfZ
EOF
)"
```

Do not merge, push, or deploy this branch — the user reviews and decides when.
