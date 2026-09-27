# PRAISE Phase 4 (System Tier, Appeals, Annual Report) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add System-level forwarding of campus-approved nominations, a formal appeals process for rejections, and a generated annual PDF report for the Executive Director — the last three capabilities from the original 4-phase PRAISE plan.

**Architecture:** Two new tables (`praise_system_forwards`, `praise_appeals`), both purely additive, each with a small set of new `PraiseWorkflowService` methods that reuse Phase 1's existing `isPraiseCommitteeChair()`/committee-seat infrastructure rather than adding new authorization concepts. Granting an appeal never invents a new status transition — it resets an existing status to a value the existing `screen()`/`decide()`/`decideSystemForward()` methods already read and act on. The annual report is a new PDF service following `PraisePdfService`'s exact established pattern.

**Tech Stack:** Laravel 12 / PHP 8.3 (container CLI) / Vue 3 `<script setup>` / Inertia.js 2 / MySQL 8.0 / mPDF 8.

**Spec:** `docs/superpowers/specs/2026-09-27-praise-phase4-system-tier-appeals-reporting-design.md`

## Global Constraints

- Every migration in this plan is additive (two new tables, no changes to existing tables).
- `praise_system_forwards`/`praise_appeals` follow the exact same "service-layer precondition, `ValidationException::withMessages()` on failure" pattern every existing `PraiseWorkflowService` method already uses — no new validation idiom.
- **Filing an appeal is available to the nomination's nominee or nominator specifically, not gated by a committee/management permission** — a nominee is very often an ordinary employee with no `rewards.evaluate`/`rewards.approve` permission at all. The controller authorizes with the baseline `rewards.view` permission plus an inline ownership check (`$nomination->nominee_id === $user->id || $nomination->nominated_by === $user->id`), mirroring how `PraiseNominationController::myNominations()` already scopes by ownership rather than a permission string.
- **Deciding** anything in this phase (a system forward, an appeal) is gated by the same `rewards.approve` permission `PraiseApprovalController::decide()` already uses at the controller level, with the real authorization (which specific chair) enforced in the service layer exactly like `decide()` already does.
- Run tests via `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=<Filter>"` from the `/Users/junlou/bugsaymis-docker` host directory.

---

### Task 1: Migration — `praise_system_forwards` and `praise_appeals`

**Files:**
- Create: `database/migrations/2026_09_27_000001_create_praise_phase4_tables.php`
- Create: `tests/Feature/Rewards/PraiseSchemaTest.php` additions

**Interfaces:**
- Produces: `praise_system_forwards` table (nomination_id unique FK, forwarded_by, forwarded_at, status, decided_by, decided_at, remarks), `praise_appeals` table (nomination_id FK, scope, filed_by, filed_at, reason, status, decided_by, decided_at, decision_remarks). All later tasks build on these.

- [ ] **Step 1: Write the failing schema tests**

Add to `tests/Feature/Rewards/PraiseSchemaTest.php`:

```php
    public function test_praise_system_forwards_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_system_forwards', [
            'nomination_id', 'forwarded_by', 'forwarded_at', 'status', 'decided_by', 'decided_at', 'remarks',
        ]));
    }

    public function test_praise_appeals_table_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('praise_appeals', [
            'nomination_id', 'scope', 'filed_by', 'filed_at', 'reason', 'status', 'decided_by', 'decided_at', 'decision_remarks',
        ]));
    }

    public function test_a_nomination_can_only_be_forwarded_once(): void
    {
        $type = DB::table('praise_award_types')->insertGetId([
            'code' => 'FORWARD-UNIQUE-TEST', 'name' => 'Forward Unique Test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'name' => 'Forwarder', 'email' => 'forward-unique-test@example.com', 'password' => bcrypt('secret'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $nominationId = DB::table('praise_nominations')->insertGetId([
            'award_type_id' => $type, 'nominated_by' => $userId, 'narrative_fields' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('praise_system_forwards')->insert([
            'nomination_id' => $nominationId, 'forwarded_by' => $userId, 'forwarded_at' => now(),
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('praise_system_forwards')->insert([
            'nomination_id' => $nominationId, 'forwarded_by' => $userId, 'forwarded_at' => now(),
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: the 3 new tests FAIL.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_09_27_000001_create_praise_phase4_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('praise_system_forwards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->unique()->constrained('praise_nominations')->cascadeOnDelete();
            $table->foreignId('forwarded_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('forwarded_at');
            $table->enum('status', ['submitted', 'approved', 'rejected', 'deferred'])->default('submitted');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('praise_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nomination_id')->constrained('praise_nominations')->cascadeOnDelete();
            $table->enum('scope', ['campus', 'system']);
            $table->foreignId('filed_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('filed_at');
            $table->text('reason');
            $table->enum('status', ['pending', 'denied', 'granted'])->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_remarks')->nullable();
            $table->timestamps();

            $table->index(['nomination_id', 'scope', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('praise_appeals');
        Schema::dropIfExists('praise_system_forwards');
    }
};
```

- [ ] **Step 4: Run migration in dev, then run the tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && php artisan migrate --path=database/migrations/2026_09_27_000001_create_praise_phase4_tables.php"`
Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSchemaTest"`
Expected: all 16 tests PASS (13 existing + 3 new).

- [ ] **Step 5: Lint and commit**

```bash
php -l database/migrations/2026_09_27_000001_create_praise_phase4_tables.php
git add database/migrations/2026_09_27_000001_create_praise_phase4_tables.php tests/Feature/Rewards/PraiseSchemaTest.php
git commit -m "feat(rewards): add PRAISE Phase 4 schema (system forwards, appeals)"
```

---

### Task 2: Models — `PraiseSystemForward`, `PraiseAppeal`, and `User::isPraiseCommitteeSecretariat()`

**Files:**
- Create: `app/Models/PraiseSystemForward.php`
- Create: `app/Models/PraiseAppeal.php`
- Modify: `app/Models/User.php`
- Modify: `tests/Feature/Rewards/PraiseModelTest.php`

**Interfaces:**
- Produces: `PraiseSystemForward` (relations `nomination()`, `forwardedBy()`, `decidedBy()`), `PraiseAppeal` (relations `nomination()`, `filedBy()`, `decidedBy()`), `User::isPraiseCommitteeSecretariat(string $level = 'campus'): bool`. Tasks 3-4 use all of these.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Rewards/PraiseModelTest.php`:

```php
    public function test_user_reports_committee_secretariat_status(): void
    {
        $secretariat = User::factory()->create();
        $plainMember = User::factory()->create();
        PraiseCommitteeMember::create([
            'user_id' => $secretariat->id, 'level' => 'campus', 'seat' => 'Secretariat',
            'is_secretariat' => true, 'active_from' => now()->subMonth()->toDateString(),
        ]);
        PraiseCommitteeMember::create([
            'user_id' => $plainMember->id, 'level' => 'campus', 'seat' => 'Member',
            'active_from' => now()->subMonth()->toDateString(),
        ]);

        $this->assertTrue($secretariat->isPraiseCommitteeSecretariat('campus'));
        $this->assertFalse($plainMember->isPraiseCommitteeSecretariat('campus'));
        $this->assertFalse($secretariat->isPraiseCommitteeSecretariat('system'));
    }

    public function test_praise_system_forward_relates_to_nomination_and_users(): void
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-MT', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $forwarder = User::factory()->create();
        $decider = User::factory()->create();

        $forward = \App\Models\PraiseSystemForward::create([
            'nomination_id' => $nomination->id, 'forwarded_by' => $forwarder->id, 'forwarded_at' => now(),
            'status' => 'approved', 'decided_by' => $decider->id, 'decided_at' => now(),
        ]);

        $this->assertTrue($forward->nomination->is($nomination));
        $this->assertTrue($forward->forwardedBy->is($forwarder));
        $this->assertTrue($forward->decidedBy->is($decider));
    }

    public function test_praise_appeal_relates_to_nomination_and_users(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-MT', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => []]);
        $filer = User::factory()->create();

        $appeal = \App\Models\PraiseAppeal::create([
            'nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => $filer->id,
            'filed_at' => now(), 'reason' => 'New evidence was not considered.',
        ]);

        $this->assertTrue($appeal->nomination->is($nomination));
        $this->assertTrue($appeal->filedBy->is($filer));
        $this->assertNull($appeal->decidedBy);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: the 3 new tests FAIL.

- [ ] **Step 3: Create the models**

Create `app/Models/PraiseSystemForward.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseSystemForward extends Model
{
    protected $fillable = ['nomination_id', 'forwarded_by', 'forwarded_at', 'status', 'decided_by', 'decided_at', 'remarks'];

    protected $casts = ['forwarded_at' => 'datetime', 'decided_at' => 'datetime'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function forwardedBy()
    {
        return $this->belongsTo(User::class, 'forwarded_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
```

Create `app/Models/PraiseAppeal.php`:

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PraiseAppeal extends Model
{
    protected $fillable = ['nomination_id', 'scope', 'filed_by', 'filed_at', 'reason', 'status', 'decided_by', 'decided_at', 'decision_remarks'];

    protected $casts = ['filed_at' => 'datetime', 'decided_at' => 'datetime'];

    public function nomination()
    {
        return $this->belongsTo(PraiseNomination::class, 'nomination_id');
    }

    public function filedBy()
    {
        return $this->belongsTo(User::class, 'filed_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
```

- [ ] **Step 4: Add `User::isPraiseCommitteeSecretariat()`**

In `app/Models/User.php`, immediately after `isPraiseCommitteeChair()`:

```php
    public function isPraiseCommitteeSecretariat(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->where('is_secretariat', true)
            ->exists();
    }
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseModelTest"`
Expected: all tests PASS (13 existing + 3 new).

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Models/PraiseSystemForward.php app/Models/PraiseAppeal.php app/Models/User.php
git add app/Models/PraiseSystemForward.php app/Models/PraiseAppeal.php app/Models/User.php tests/Feature/Rewards/PraiseModelTest.php
git commit -m "feat(rewards): add PraiseSystemForward/PraiseAppeal models and isPraiseCommitteeSecretariat()"
```

---

### Task 3: `PraiseWorkflowService` — `forwardToSystem()` and `decideSystemForward()`

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php`
- Create: `tests/Feature/Rewards/PraiseSystemForwardTest.php`

**Interfaces:**
- Consumes: `PraiseSystemForward` (Task 2), `User::isPraiseCommitteeSecretariat()`/`isPraiseCommitteeChair()` (Task 2/existing).
- Produces: `PraiseWorkflowService::forwardToSystem(PraiseNomination, User): PraiseSystemForward`, `decideSystemForward(PraiseSystemForward, string, ?string, User): PraiseSystemForward`. Task 5's controller calls both.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseSystemForwardTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PraiseSystemForwardTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED,
        ]);
    }

    private function campusChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function campusSecretariat(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Secretariat', 'is_secretariat' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function systemChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    public function test_chair_can_forward_an_approved_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->campusChair();

        $forward = $this->workflow()->forwardToSystem($nomination, $chair);

        $this->assertSame('submitted', $forward->status);
        $this->assertSame($chair->id, $forward->forwarded_by);
    }

    public function test_secretariat_can_forward_an_approved_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $secretariat = $this->campusSecretariat();

        $forward = $this->workflow()->forwardToSystem($nomination, $secretariat);

        $this->assertSame($secretariat->id, $forward->forwarded_by);
    }

    public function test_plain_committee_member_cannot_forward(): void
    {
        $nomination = $this->approvedNomination();
        $plainMember = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $plainMember->id, 'level' => 'campus', 'seat' => 'Member', 'active_from' => now()->subMonth()->toDateString()]);

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination, $plainMember);
    }

    public function test_cannot_forward_a_nomination_that_is_not_approved(): void
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-NOT-APPROVED-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_EVALUATED]);
        $chair = $this->campusChair();

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination, $chair);
    }

    public function test_cannot_forward_the_same_nomination_twice(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->campusChair();
        $this->workflow()->forwardToSystem($nomination, $chair);

        $this->expectException(ValidationException::class);
        $this->workflow()->forwardToSystem($nomination->fresh(), $chair);
    }

    public function test_system_chair_can_decide_a_forward(): void
    {
        $nomination = $this->approvedNomination();
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $systemChair = $this->systemChair();

        $decided = $this->workflow()->decideSystemForward($forward, 'approved', 'Well deserved.', $systemChair);

        $this->assertSame('approved', $decided->status);
        $this->assertSame($systemChair->id, $decided->decided_by);
        $this->assertSame(PraiseNomination::STATUS_APPROVED, $nomination->fresh()->status, 'the campus-level status must never change');
    }

    public function test_campus_chair_cannot_decide_a_system_forward(): void
    {
        $nomination = $this->approvedNomination();
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $campusChair = $this->campusChair();

        $this->expectException(ValidationException::class);
        $this->workflow()->decideSystemForward($forward, 'approved', null, $campusChair);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSystemForwardTest"`
Expected: FAIL — the methods don't exist.

- [ ] **Step 3: Add `forwardToSystem()` and `decideSystemForward()`**

Add `use App\Models\PraiseSystemForward;` to `app/Services/Rewards/PraiseWorkflowService.php`'s imports, then add these two public methods (anywhere after `decide()`):

```php
    public function forwardToSystem(PraiseNomination $nomination, User $forwarder): PraiseSystemForward
    {
        if ($nomination->level !== 'campus' || $nomination->status !== PraiseNomination::STATUS_APPROVED) {
            throw ValidationException::withMessages(['status' => 'Only an approved campus-level nomination can be forwarded to the System level.']);
        }

        if (PraiseSystemForward::where('nomination_id', $nomination->id)->exists()) {
            throw ValidationException::withMessages(['nomination' => 'This nomination has already been forwarded.']);
        }

        if (! $forwarder->isPraiseCommitteeChair('campus') && ! $forwarder->isPraiseCommitteeSecretariat('campus')) {
            throw ValidationException::withMessages(['forwarder' => 'Only the PRAISE Committee chairperson or secretariat may forward a nomination.']);
        }

        return DB::transaction(function () use ($nomination, $forwarder) {
            $forward = PraiseSystemForward::create([
                'nomination_id' => $nomination->id,
                'forwarded_by' => $forwarder->id,
                'forwarded_at' => now(),
                'status' => 'submitted',
            ]);

            $this->log($nomination, $forwarder, 'forwarded_to_system', null, $nomination->status);

            return $forward;
        });
    }

    public function decideSystemForward(PraiseSystemForward $forward, string $decision, ?string $remarks, User $chair): PraiseSystemForward
    {
        if (! in_array($decision, ['approved', 'rejected', 'deferred'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid decision.']);
        }

        if (! $chair->isPraiseCommitteeChair('system')) {
            throw ValidationException::withMessages(['chair' => 'Only the System-level PRAISE Committee chairperson may decide a forwarded nomination.']);
        }

        return DB::transaction(function () use ($forward, $decision, $remarks, $chair) {
            $forward->update([
                'status' => $decision,
                'decided_by' => $chair->id,
                'decided_at' => now(),
                'remarks' => $remarks,
            ]);

            $this->log($forward->nomination, $chair, "system_{$decision}", $remarks, $forward->nomination->status);

            return $forward->fresh();
        });
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSystemForwardTest"`
Expected: all 7 tests PASS.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseWorkflowService.php
git add app/Services/Rewards/PraiseWorkflowService.php tests/Feature/Rewards/PraiseSystemForwardTest.php
git commit -m "feat(rewards): add forwardToSystem/decideSystemForward to PraiseWorkflowService"
```

---

### Task 4: `PraiseWorkflowService` — `fileAppeal()` and `decideAppeal()`

**Files:**
- Modify: `app/Services/Rewards/PraiseWorkflowService.php`
- Create: `tests/Feature/Rewards/PraiseAppealTest.php`

**Interfaces:**
- Consumes: `PraiseAppeal`, `PraiseSystemForward` (Task 2/3).
- Produces: `fileAppeal(PraiseNomination, string $scope, string $reason, User): PraiseAppeal`, `decideAppeal(PraiseAppeal, string $decision, ?string $remarks, User): PraiseAppeal`. Task 6's controller calls both.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseAppealTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\User;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PraiseAppealTest extends TestCase
{
    use RefreshDatabase;

    private function workflow(): PraiseWorkflowService
    {
        return app(PraiseWorkflowService::class);
    }

    private function campusChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function systemChair(): User
    {
        $user = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $user->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        return $user;
    }

    private function rejectedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-REJECTED-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id,
            'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED,
        ]);
    }

    public function test_can_file_a_campus_appeal_on_a_rejected_nomination(): void
    {
        $nomination = $this->rejectedNomination();
        $filer = User::factory()->create();

        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'The evaluation missed key evidence.', $filer);

        $this->assertSame('pending', $appeal->status);
        $this->assertSame('campus', $appeal->scope);
    }

    public function test_cannot_file_a_campus_appeal_on_a_non_rejected_nomination(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-APPROVED-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
    }

    public function test_cannot_file_a_second_pending_appeal_on_the_same_decision(): void
    {
        $nomination = $this->rejectedNomination();
        $filer = User::factory()->create();
        $this->workflow()->fileAppeal($nomination, 'campus', 'First appeal.', $filer);

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'campus', 'Second appeal.', $filer);
    }

    public function test_cannot_file_a_system_appeal_without_a_rejected_forward(): void
    {
        $nomination = $this->rejectedNomination();

        $this->expectException(ValidationException::class);
        $this->workflow()->fileAppeal($nomination, 'system', 'Reason.', User::factory()->create());
    }

    public function test_can_file_a_system_appeal_when_the_forward_was_rejected(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SYSTEM-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $this->workflow()->decideSystemForward($forward, 'rejected', null, $this->systemChair());

        $appeal = $this->workflow()->fileAppeal($nomination->fresh(), 'system', 'Reason.', User::factory()->create());

        $this->assertSame('system', $appeal->scope);
    }

    public function test_denying_an_appeal_leaves_the_nomination_status_unchanged(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $decided = $this->workflow()->decideAppeal($appeal, 'denied', 'Original decision stands.', $chair);

        $this->assertSame('denied', $decided->status);
        $this->assertSame(PraiseNomination::STATUS_REJECTED, $nomination->fresh()->status);
    }

    public function test_granting_a_campus_appeal_on_a_rejected_nomination_reopens_it_to_evaluated(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $this->workflow()->decideAppeal($appeal, 'granted', null, $chair);

        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }

    public function test_granting_a_campus_appeal_on_a_screened_fail_nomination_reopens_it_to_submitted(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SCREENFAIL-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_SCREENED_FAIL]);
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());
        $chair = $this->campusChair();

        $this->workflow()->decideAppeal($appeal, 'granted', null, $chair);

        $this->assertSame(PraiseNomination::STATUS_SUBMITTED, $nomination->fresh()->status);
    }

    public function test_granting_a_system_appeal_reopens_the_forward_to_submitted(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-SYSTEM-GRANT-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
        $forward = $this->workflow()->forwardToSystem($nomination, $this->campusChair());
        $systemChair = $this->systemChair();
        $this->workflow()->decideSystemForward($forward, 'rejected', null, $systemChair);
        $appeal = $this->workflow()->fileAppeal($nomination->fresh(), 'system', 'Reason.', User::factory()->create());

        $this->workflow()->decideAppeal($appeal, 'granted', null, $systemChair);

        $this->assertSame('submitted', $forward->fresh()->status);
    }

    public function test_system_chair_cannot_decide_a_campus_appeal(): void
    {
        $nomination = $this->rejectedNomination();
        $appeal = $this->workflow()->fileAppeal($nomination, 'campus', 'Reason.', User::factory()->create());

        $this->expectException(ValidationException::class);
        $this->workflow()->decideAppeal($appeal, 'denied', null, $this->systemChair());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAppealTest"`
Expected: FAIL — the methods don't exist.

- [ ] **Step 3: Add `fileAppeal()` and `decideAppeal()`**

Add `use App\Models\PraiseAppeal;` to `app/Services/Rewards/PraiseWorkflowService.php`'s imports, then add:

```php
    public function fileAppeal(PraiseNomination $nomination, string $scope, string $reason, User $filedBy): PraiseAppeal
    {
        if ($scope === 'campus') {
            if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_FAIL, PraiseNomination::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages(['status' => 'Only a screened-fail or rejected nomination can be appealed at the campus level.']);
            }
        } elseif ($scope === 'system') {
            $forward = PraiseSystemForward::where('nomination_id', $nomination->id)->first();
            if (! $forward || $forward->status !== 'rejected') {
                throw ValidationException::withMessages(['status' => 'Only a System-level-rejected nomination can be appealed at the system level.']);
            }
        } else {
            throw ValidationException::withMessages(['scope' => 'Invalid appeal scope.']);
        }

        if (PraiseAppeal::where('nomination_id', $nomination->id)->where('scope', $scope)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['nomination' => 'An appeal for this decision is already pending.']);
        }

        return DB::transaction(function () use ($nomination, $scope, $reason, $filedBy) {
            $appeal = PraiseAppeal::create([
                'nomination_id' => $nomination->id,
                'scope' => $scope,
                'filed_by' => $filedBy->id,
                'filed_at' => now(),
                'reason' => $reason,
            ]);

            $this->log($nomination, $filedBy, "appeal_filed_{$scope}", $reason, $nomination->status);

            return $appeal;
        });
    }

    public function decideAppeal(PraiseAppeal $appeal, string $decision, ?string $remarks, User $chair): PraiseAppeal
    {
        if (! in_array($decision, ['denied', 'granted'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid decision.']);
        }

        if (! $chair->isPraiseCommitteeChair($appeal->scope)) {
            throw ValidationException::withMessages(['chair' => 'Only the relevant PRAISE Committee chairperson may decide this appeal.']);
        }

        return DB::transaction(function () use ($appeal, $decision, $remarks, $chair) {
            $appeal->update([
                'status' => $decision,
                'decided_by' => $chair->id,
                'decided_at' => now(),
                'decision_remarks' => $remarks,
            ]);

            $nomination = $appeal->nomination;

            if ($decision === 'granted') {
                if ($appeal->scope === 'campus') {
                    $reopenedStatus = $nomination->status === PraiseNomination::STATUS_SCREENED_FAIL
                        ? PraiseNomination::STATUS_SUBMITTED
                        : PraiseNomination::STATUS_EVALUATED;
                    $nomination->update(['status' => $reopenedStatus]);
                } else {
                    PraiseSystemForward::where('nomination_id', $nomination->id)->update(['status' => 'submitted']);
                }
            }

            $this->log($nomination, $chair, "appeal_{$decision}", $remarks, $nomination->fresh()->status);

            return $appeal->fresh();
        });
    }
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAppealTest"`
Expected: all 9 tests PASS.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseWorkflowService.php
git add app/Services/Rewards/PraiseWorkflowService.php tests/Feature/Rewards/PraiseAppealTest.php
git commit -m "feat(rewards): add fileAppeal/decideAppeal to PraiseWorkflowService"
```

---

### Task 5: `PraiseSystemForwardController`

**Files:**
- Create: `app/Http/Controllers/Rewards/PraiseSystemForwardController.php`
- Create: `tests/Feature/Rewards/PraiseSystemForwardControllerTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `PraiseWorkflowService::forwardToSystem()`/`decideSystemForward()` (Task 3).
- Produces: `rewards.system-forwards.index`, `rewards.system-forwards.store` (forward one nomination), `rewards.system-forwards.decide`. Task 8's Vue page consumes these.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseSystemForwardControllerTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseSystemForwardControllerTest extends TestCase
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

    private function approvedNomination(): PraiseNomination
    {
        $type = PraiseAwardType::create(['code' => 'FORWARD-CTRL-TEST', 'name' => 'Teaching']);

        return PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_APPROVED]);
    }

    public function test_index_lists_submitted_and_deferred_forwards(): void
    {
        $viewer = $this->userWithPermission('rewards.approve');
        $nomination = $this->approvedNomination();
        $chair = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);
        $forward = PraiseSystemForward::create(['nomination_id' => $nomination->id, 'forwarded_by' => $chair->id, 'forwarded_at' => now(), 'status' => 'submitted']);

        $response = $this->actingAs($viewer)->get(route('rewards.system-forwards.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('forwards', 1)->where('forwards.0.id', $forward->id));
    }

    public function test_chair_can_forward_a_nomination(): void
    {
        $nomination = $this->approvedNomination();
        $chair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($chair)->post(route('rewards.system-forwards.store', $nomination));

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_system_forwards', ['nomination_id' => $nomination->id, 'forwarded_by' => $chair->id]);
    }

    public function test_system_chair_can_decide_a_forward(): void
    {
        $nomination = $this->approvedNomination();
        $campusChair = User::factory()->create();
        PraiseCommitteeMember::create(['user_id' => $campusChair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);
        $forward = PraiseSystemForward::create(['nomination_id' => $nomination->id, 'forwarded_by' => $campusChair->id, 'forwarded_at' => now(), 'status' => 'submitted']);
        $systemChair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $systemChair->id, 'level' => 'system', 'seat' => 'System Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($systemChair)->post(route('rewards.system-forwards.decide', $forward), ['decision' => 'approved', 'remarks' => 'Approved.']);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_system_forwards', ['id' => $forward->id, 'status' => 'approved']);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSystemForwardControllerTest"`
Expected: FAIL — routes/controller don't exist.

- [ ] **Step 3: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseSystemForwardController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseSystemForwardController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $forwards = PraiseSystemForward::whereIn('status', ['submitted', 'deferred'])
            ->with(['nomination.awardType', 'nomination.nominee', 'forwardedBy'])
            ->orderBy('forwarded_at')
            ->get();

        return Inertia::render('Rewards/SystemForwards/Index', ['forwards' => $forwards]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.approve');

        $this->workflow->forwardToSystem($praiseNomination, $request->user());

        return back()->with('success', 'Nomination forwarded to the System-level committee.');
    }

    public function decide(Request $request, PraiseSystemForward $praiseSystemForward)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected,deferred',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decideSystemForward($praiseSystemForward, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Decision recorded.');
    }
}
```

- [ ] **Step 4: Add routes**

In `routes/web.php`, inside the `rewards.` prefix group, immediately after `awards.update`:

```php
    // ── System-Level Forwards (Phase 4) ───────────────────────────────────────
    Route::get('/system-forwards', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'index'])
        ->name('system-forwards.index');
    Route::post('/nominations/{praiseNomination}/system-forward', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'store'])
        ->name('system-forwards.store');
    Route::post('/system-forwards/{praiseSystemForward}/decide', [\App\Http\Controllers\Rewards\PraiseSystemForwardController::class, 'decide'])
        ->name('system-forwards.decide');
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseSystemForwardControllerTest"`
Expected: all 3 tests PASS.

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseSystemForwardController.php
git add app/Http/Controllers/Rewards/PraiseSystemForwardController.php tests/Feature/Rewards/PraiseSystemForwardControllerTest.php routes/web.php
git commit -m "feat(rewards): add PraiseSystemForwardController"
```

---

### Task 6: `PraiseAppealController`

**Files:**
- Create: `app/Http/Controllers/Rewards/PraiseAppealController.php`
- Create: `tests/Feature/Rewards/PraiseAppealControllerTest.php`
- Modify: `routes/web.php`

**Interfaces:**
- Consumes: `PraiseWorkflowService::fileAppeal()`/`decideAppeal()` (Task 4).
- Produces: `rewards.appeals.index`, `rewards.appeals.store`, `rewards.appeals.decide`. Task 9's Vue page consumes these.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Rewards/PraiseAppealControllerTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseCommitteeMember;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAppealControllerTest extends TestCase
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

    public function test_nominee_can_file_an_appeal_on_their_own_rejected_nomination(): void
    {
        $nominee = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => $nominee->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);

        $response = $this->actingAs($nominee)->post(route('rewards.appeals.store', $nomination), [
            'scope' => 'campus', 'reason' => 'The decision overlooked recent accomplishments.',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('praise_appeals', ['nomination_id' => $nomination->id, 'filed_by' => $nominee->id]);
    }

    public function test_an_unrelated_user_cannot_file_an_appeal(): void
    {
        $outsider = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST2', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominee_id' => User::factory()->create()->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);

        $response = $this->actingAs($outsider)->post(route('rewards.appeals.store', $nomination), [
            'scope' => 'campus', 'reason' => 'Reason.',
        ]);

        $response->assertForbidden();
    }

    public function test_index_lists_pending_appeals(): void
    {
        $viewer = $this->userWithPermission('rewards.approve');
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST3', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);
        $appeal = PraiseAppeal::create(['nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => now(), 'reason' => 'Reason.']);

        $response = $this->actingAs($viewer)->get(route('rewards.appeals.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('appeals', 1)->where('appeals.0.id', $appeal->id));
    }

    public function test_chair_can_decide_an_appeal(): void
    {
        $type = PraiseAwardType::create(['code' => 'APPEAL-CTRL-TEST4', 'name' => 'Teaching']);
        $nomination = PraiseNomination::create(['award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [], 'status' => PraiseNomination::STATUS_REJECTED]);
        $appeal = PraiseAppeal::create(['nomination_id' => $nomination->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => now(), 'reason' => 'Reason.']);
        $chair = $this->userWithPermission('rewards.approve');
        PraiseCommitteeMember::create(['user_id' => $chair->id, 'level' => 'campus', 'seat' => 'Chair', 'is_chairperson' => true, 'active_from' => now()->subMonth()->toDateString()]);

        $response = $this->actingAs($chair)->post(route('rewards.appeals.decide', $appeal), ['decision' => 'granted']);

        $response->assertRedirect();
        $this->assertSame(PraiseNomination::STATUS_EVALUATED, $nomination->fresh()->status);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAppealControllerTest"`
Expected: FAIL — routes/controller don't exist.

- [ ] **Step 3: Create the controller**

Create `app/Http/Controllers/Rewards/PraiseAppealController.php`:

```php
<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\PraiseAppeal;
use App\Models\PraiseNomination;
use App\Services\Rewards\PraiseWorkflowService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PraiseAppealController extends Controller
{
    public function __construct(private PraiseWorkflowService $workflow)
    {
    }

    public function index()
    {
        $this->authorize('rewards.approve');

        $appeals = PraiseAppeal::where('status', 'pending')
            ->with(['nomination.awardType', 'nomination.nominee', 'filedBy'])
            ->orderBy('filed_at')
            ->get();

        return Inertia::render('Rewards/Appeals/Index', ['appeals' => $appeals]);
    }

    public function store(Request $request, PraiseNomination $praiseNomination)
    {
        $this->authorize('rewards.view');

        $user = $request->user();
        abort_unless($praiseNomination->nominee_id === $user->id || $praiseNomination->nominated_by === $user->id, 403);

        $data = $request->validate([
            'scope' => 'required|in:campus,system',
            'reason' => 'required|string|max:2000',
        ]);

        $this->workflow->fileAppeal($praiseNomination, $data['scope'], $data['reason'], $user);

        return back()->with('success', 'Appeal filed.');
    }

    public function decide(Request $request, PraiseAppeal $praiseAppeal)
    {
        $this->authorize('rewards.approve');

        $data = $request->validate([
            'decision' => 'required|in:denied,granted',
            'remarks' => 'nullable|string',
        ]);

        $this->workflow->decideAppeal($praiseAppeal, $data['decision'], $data['remarks'] ?? null, $request->user());

        return back()->with('success', 'Appeal decision recorded.');
    }
}
```

- [ ] **Step 4: Add routes**

In `routes/web.php`, immediately after Task 5's system-forward routes:

```php
    // ── Appeals (Phase 4) ─────────────────────────────────────────────────────
    Route::get('/appeals', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'index'])
        ->name('appeals.index');
    Route::post('/nominations/{praiseNomination}/appeals', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'store'])
        ->name('appeals.store');
    Route::post('/appeals/{praiseAppeal}/decide', [\App\Http\Controllers\Rewards\PraiseAppealController::class, 'decide'])
        ->name('appeals.decide');
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAppealControllerTest"`
Expected: all 4 tests PASS.

- [ ] **Step 6: Lint and commit**

```bash
php -l app/Http/Controllers/Rewards/PraiseAppealController.php
git add app/Http/Controllers/Rewards/PraiseAppealController.php tests/Feature/Rewards/PraiseAppealControllerTest.php routes/web.php
git commit -m "feat(rewards): add PraiseAppealController"
```

---

### Task 7: Frontend — nomination Show page additions

No backend tests apply. Verify by reading against Tasks 5-6's controller routes.

**Files:**
- Modify: `resources/js/Pages/Rewards/Nominations/Show.vue`

**Interfaces:**
- Consumes: `rewards.system-forwards.store`, `rewards.appeals.store` (Tasks 5-6).

- [ ] **Step 1: Add the forward and appeal actions**

In `resources/js/Pages/Rewards/Nominations/Show.vue`, add a `<script setup>` helper and template block. Add to the script:

```js
const appealForm = useForm({ scope: 'campus', reason: '' })
function fileAppeal(scope) {
  appealForm.scope = scope
  appealForm.post(route('rewards.appeals.store', props.nomination.id), { preserveScroll: true })
}
function forwardToSystem() {
  router.post(route('rewards.system-forwards.store', props.nomination.id), {}, { preserveScroll: true })
}
```

(Add `router` to the existing `@inertiajs/vue3` import if not already imported.)

Add to the template, after the existing History card:

```vue
      <div v-if="nomination.status === 'approved'" class="bg-white rounded-lg border border-slate-200 p-6">
        <h2 class="text-sm font-semibold text-slate-700 mb-2">System-Level Forwarding</h2>
        <button @click="forwardToSystem" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          Forward to System Level
        </button>
      </div>

      <div v-if="['screened_fail', 'rejected'].includes(nomination.status)" class="bg-white rounded-lg border border-slate-200 p-6">
        <h2 class="text-sm font-semibold text-slate-700 mb-2">File an Appeal</h2>
        <textarea v-model="appealForm.reason" placeholder="State the grounds for your appeal" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <button @click="fileAppeal('campus')" :disabled="appealForm.processing" class="bg-amber-600 hover:bg-amber-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
          File Appeal
        </button>
      </div>
```

- [ ] **Step 2: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && npm run build 2>&1 | tail -40` (real `npm`/`node` on the host — run `npm install --no-audit --no-fund` first if `node_modules` isn't present, and `git checkout -- package-lock.json` afterward if the install touches its `name` field).
Expected: clean build.

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/Rewards/Nominations/Show.vue
git commit -m "feat(rewards): add forward-to-system and file-appeal actions to the nomination Show page"
```

---

### Task 8: Frontend — System-Level Review page

No backend tests apply. Verify against Task 5's controller.

**Files:**
- Create: `resources/js/Pages/Rewards/SystemForwards/Index.vue`
- Modify: `resources/js/Layouts/navigation.js`

- [ ] **Step 1: Create the page**

```vue
<script setup>
import { useForm } from '@inertiajs/vue3'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ forwards: Array })

const forms = {}
function formFor(id) {
  if (!forms[id]) forms[id] = useForm({ decision: 'approved', remarks: '' })
  return forms[id]
}
function decide(id, decision) {
  formFor(id).decision = decision
  formFor(id).post(route('rewards.system-forwards.decide', id), { preserveScroll: true })
}
</script>

<template>
  <Head title="System-Level Review" />
  <AdminLayout title="System-Level Review">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">System-Level Review</h1>

      <div v-for="f in forwards" :key="f.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ f.nomination.nominee?.name || 'Team nomination' }} — {{ f.nomination.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-3">Forwarded by {{ f.forwarded_by?.name }}</div>
        <textarea v-model="formFor(f.id).remarks" placeholder="Remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(f.id, 'approved')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Approve</button>
          <button @click="decide(f.id, 'rejected')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Reject</button>
          <button @click="decide(f.id, 'deferred')" class="bg-slate-200 hover:bg-slate-300 text-slate-700 px-4 py-2 rounded-lg text-sm font-medium">Defer</button>
        </div>
      </div>

      <p v-if="!forwards.length" class="text-sm text-slate-500">No forwarded nominations awaiting review.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Add a sidebar link**

In `resources/js/Layouts/navigation.js`, immediately after the "PRAISE Committee" entry:

```js
      {
        label: "System-Level Review",
        routeName: "rewards.system-forwards.index",
        href: route("rewards.system-forwards.index"),
        icon: ClipboardDocumentCheckIcon,
        permissions: ["rewards.approve"],
      },
```

- [ ] **Step 3: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Rewards/SystemForwards resources/js/Layouts/navigation.js
git commit -m "feat(rewards): add System-Level Review Vue page"
```

---

### Task 9: Frontend — Appeals page

No backend tests apply. Verify against Task 6's controller.

**Files:**
- Create: `resources/js/Pages/Rewards/Appeals/Index.vue`
- Modify: `resources/js/Layouts/navigation.js`

- [ ] **Step 1: Create the page**

```vue
<script setup>
import { useForm, Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const props = defineProps({ appeals: Array })

const forms = {}
function formFor(id) {
  if (!forms[id]) forms[id] = useForm({ decision: 'denied', remarks: '' })
  return forms[id]
}
function decide(id, decision) {
  formFor(id).decision = decision
  formFor(id).post(route('rewards.appeals.decide', id), { preserveScroll: true })
}
</script>

<template>
  <Head title="Appeals" />
  <AdminLayout title="PRAISE Appeals">
    <div class="max-w-3xl mx-auto py-6 px-4 space-y-4">
      <h1 class="text-xl font-semibold text-slate-800 mb-2">Pending Appeals</h1>

      <div v-for="a in appeals" :key="a.id" class="bg-white rounded-lg border border-slate-200 p-5">
        <div class="font-medium text-slate-800">{{ a.nomination.nominee?.name || 'Team nomination' }} — {{ a.nomination.award_type.name }}</div>
        <div class="text-xs text-slate-500 mb-2">Filed by {{ a.filed_by?.name }} · {{ a.scope }} level</div>
        <p class="text-sm text-slate-600 mb-3">{{ a.reason }}</p>
        <textarea v-model="formFor(a.id).remarks" placeholder="Decision remarks (optional)" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-full mb-2"></textarea>
        <div class="flex gap-2">
          <button @click="decide(a.id, 'granted')" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Grant (Reopen)</button>
          <button @click="decide(a.id, 'denied')" class="bg-slate-200 hover:bg-slate-300 text-slate-700 px-4 py-2 rounded-lg text-sm font-medium">Deny</button>
        </div>
      </div>

      <p v-if="!appeals.length" class="text-sm text-slate-500">No pending appeals.</p>
    </div>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Add a sidebar link**

In `resources/js/Layouts/navigation.js`, immediately after the "System-Level Review" entry added in Task 8:

```js
      {
        label: "Appeals",
        routeName: "rewards.appeals.index",
        href: route("rewards.appeals.index"),
        icon: ClipboardDocumentCheckIcon,
        permissions: ["rewards.approve"],
      },
```

- [ ] **Step 3: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/Rewards/Appeals resources/js/Layouts/navigation.js
git commit -m "feat(rewards): add Appeals Vue page"
```

---

### Task 10: `PraiseAnnualReportService`

**Files:**
- Create: `app/Services/Rewards/PraiseAnnualReportService.php`
- Create: `tests/Unit/Rewards/PraiseAnnualReportServiceTest.php`

**Interfaces:**
- Produces: `PraiseAnnualReportService::compile(int $year): array` returning the full data set §4 of the spec lists (summary, awards by type, system forwards, appeals, incentives). Task 11's PDF service and controller consume this.

- [ ] **Step 1: Write the failing unit tests**

Create `tests/Unit/Rewards/PraiseAnnualReportServiceTest.php`:

```php
<?php

namespace Tests\Unit\Rewards;

use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Reward;
use App\Models\User;
use App\Services\Rewards\PraiseAnnualReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PraiseAnnualReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PraiseAnnualReportService
    {
        return app(PraiseAnnualReportService::class);
    }

    public function test_compile_reports_totals_for_the_given_year(): void
    {
        $type = PraiseAwardType::create(['code' => 'REPORT-TEST', 'name' => 'Teaching']);
        $awarded = PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_AWARDED, 'created_at' => '2026-03-01',
        ]);
        Reward::create(['nomination_id' => $awarded->id, 'award_date' => '2026-03-15', 'incentive_type' => 'cash', 'incentive_value' => 10000]);
        PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_REJECTED, 'created_at' => '2026-05-01',
        ]);
        PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_SUBMITTED, 'created_at' => '2025-12-01',
        ]);

        $forward = PraiseSystemForward::create(['nomination_id' => $awarded->id, 'forwarded_by' => User::factory()->create()->id, 'forwarded_at' => '2026-04-01', 'status' => 'approved']);
        PraiseAppeal::create(['nomination_id' => $awarded->id, 'scope' => 'campus', 'filed_by' => User::factory()->create()->id, 'filed_at' => '2026-04-10', 'reason' => 'x', 'status' => 'granted']);

        $report = $this->service()->compile(2026);

        $this->assertSame(2, $report['summary']['total_nominations']);
        $this->assertSame(1, $report['summary']['total_awarded']);
        $this->assertSame(1, $report['system_forwards']['total']);
        $this->assertSame(1, $report['system_forwards']['by_status']['approved']);
        $this->assertSame(1, $report['appeals']['total']);
        $this->assertSame(1, $report['appeals']['by_status']['granted']);
        $this->assertEquals(10000.0, (float) $report['incentives']['total_value']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAnnualReportServiceTest"`
Expected: FAIL — the class doesn't exist.

- [ ] **Step 3: Create the service**

Create `app/Services/Rewards/PraiseAnnualReportService.php`:

```php
<?php

namespace App\Services\Rewards;

use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\PraiseSystemForward;
use App\Models\Reward;
use Illuminate\Support\Facades\DB;

class PraiseAnnualReportService
{
    public function compile(int $year): array
    {
        $nominations = PraiseNomination::whereYear('created_at', $year)->get();

        $summary = [
            'total_nominations' => $nominations->count(),
            'total_awarded' => $nominations->where('status', PraiseNomination::STATUS_AWARDED)->count(),
        ];

        $byType = PraiseNomination::whereYear('created_at', $year)
            ->where('status', PraiseNomination::STATUS_AWARDED)
            ->select('award_type_id', DB::raw('count(*) as total'))
            ->with('awardType:id,name')
            ->groupBy('award_type_id')
            ->get();

        $forwardIds = $nominations->pluck('id');
        $forwards = PraiseSystemForward::whereIn('nomination_id', $forwardIds)->get();
        $systemForwards = [
            'total' => $forwards->count(),
            'by_status' => [
                'submitted' => $forwards->where('status', 'submitted')->count(),
                'approved' => $forwards->where('status', 'approved')->count(),
                'rejected' => $forwards->where('status', 'rejected')->count(),
                'deferred' => $forwards->where('status', 'deferred')->count(),
            ],
        ];

        $appeals = PraiseAppeal::whereIn('nomination_id', $forwardIds)->get();
        $appealsSummary = [
            'total' => $appeals->count(),
            'by_status' => [
                'pending' => $appeals->where('status', 'pending')->count(),
                'denied' => $appeals->where('status', 'denied')->count(),
                'granted' => $appeals->where('status', 'granted')->count(),
            ],
        ];

        $incentives = Reward::whereHas('nomination', fn ($q) => $q->whereYear('created_at', $year))
            ->select(DB::raw('count(*) as count'), DB::raw('sum(incentive_value) as total_value'))
            ->first();

        return [
            'year' => $year,
            'summary' => $summary,
            'by_type' => $byType,
            'system_forwards' => $systemForwards,
            'appeals' => $appealsSummary,
            'incentives' => [
                'count' => (int) ($incentives->count ?? 0),
                'total_value' => (float) ($incentives->total_value ?? 0),
            ],
        ];
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAnnualReportServiceTest"`
Expected: the test PASSES.

- [ ] **Step 5: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseAnnualReportService.php
git add app/Services/Rewards/PraiseAnnualReportService.php tests/Unit/Rewards/PraiseAnnualReportServiceTest.php
git commit -m "feat(rewards): add PraiseAnnualReportService"
```

---

### Task 11: Annual report PDF generation

**Files:**
- Create: `app/Services/Rewards/PraiseAnnualReportPdfService.php`
- Create: `resources/views/rewards/praise/annual-report.blade.php`
- Modify: `app/Http/Controllers/Rewards/RecognitionReportController.php`
- Modify: `routes/web.php`
- Create: `tests/Feature/Rewards/PraiseAnnualReportTest.php`

**Interfaces:**
- Consumes: `PraiseAnnualReportService::compile()` (Task 10).
- Produces: `rewards.reports.annual` route, downloadable PDF. Leaf task.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Rewards/PraiseAnnualReportTest.php`:

```php
<?php

namespace Tests\Feature\Rewards;

use App\Models\Permission;
use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PraiseAnnualReportTest extends TestCase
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

    public function test_hr_can_generate_and_download_the_annual_report(): void
    {
        Storage::fake('s3');
        $viewer = $this->userWithPermission('rewards.view');
        $type = PraiseAwardType::create(['code' => 'ANNUAL-REPORT-TEST', 'name' => 'Teaching']);
        PraiseNomination::create([
            'award_type_id' => $type->id, 'nominated_by' => User::factory()->create()->id, 'narrative_fields' => [],
            'status' => PraiseNomination::STATUS_AWARDED, 'created_at' => '2026-01-15',
        ]);

        $response = $this->actingAs($viewer)->get(route('rewards.reports.annual', ['year' => 2026]));

        $response->assertRedirect();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAnnualReportTest"`
Expected: FAIL — route doesn't exist.

- [ ] **Step 3: Create the Blade template**

Create `resources/views/rewards/praise/annual-report.blade.php`:

```blade
<!DOCTYPE html>
<html>
<head>
<style>
    body { font-family: helvetica, sans-serif; font-size: 10pt; color: #1a1a1a; }
    .header-block { text-align: center; margin-bottom: 16px; }
    .header-block h1 { font-size: 12pt; margin: 0; }
    .header-block h2 { font-size: 11pt; margin: 4px 0 0; }
    h3 { font-size: 10pt; margin: 16px 0 4px; border-bottom: 1px solid #333; padding-bottom: 2px; }
    table { width: 100%; border-collapse: collapse; margin-top: 4px; }
    th, td { border: 1px solid #333; padding: 5px; font-size: 9pt; text-align: left; }
    th { background: #f0f0f0; }
    .signatures { margin-top: 30px; width: 100%; }
    .signatures td { width: 50%; text-align: center; padding-top: 30px; border-top: 1px solid #333; border-left: none; border-right: none; border-bottom: none; font-size: 9pt; }
</style>
</head>
<body>
    <div class="header-block">
        <h1>PHILIPPINE SCIENCE HIGH SCHOOL — CARAGA REGION CAMPUS</h1>
        <h2>Program on Awards and Incentives for Service Excellence (PRAISE)</h2>
        <h2>Annual Report — CY {{ $report['year'] }}</h2>
    </div>

    <h3>1. Executive Summary</h3>
    <table>
        <tr><th>Total Nominations</th><td>{{ $report['summary']['total_nominations'] }}</td></tr>
        <tr><th>Total Awarded</th><td>{{ $report['summary']['total_awarded'] }}</td></tr>
    </table>

    <h3>2. Awards by Type</h3>
    <table>
        <thead><tr><th>Award Type</th><th>Number Awarded</th></tr></thead>
        <tbody>
            @foreach($report['by_type'] as $row)
                <tr><td>{{ $row->awardType->name }}</td><td>{{ $row->total }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <h3>3. System-Level Forwards</h3>
    <table>
        <tr><th>Total Forwarded</th><td>{{ $report['system_forwards']['total'] }}</td></tr>
        <tr><th>Approved</th><td>{{ $report['system_forwards']['by_status']['approved'] }}</td></tr>
        <tr><th>Rejected</th><td>{{ $report['system_forwards']['by_status']['rejected'] }}</td></tr>
        <tr><th>Deferred</th><td>{{ $report['system_forwards']['by_status']['deferred'] }}</td></tr>
        <tr><th>Pending</th><td>{{ $report['system_forwards']['by_status']['submitted'] }}</td></tr>
    </table>

    <h3>4. Appeals Filed</h3>
    <table>
        <tr><th>Total Filed</th><td>{{ $report['appeals']['total'] }}</td></tr>
        <tr><th>Denied (original decision upheld)</th><td>{{ $report['appeals']['by_status']['denied'] }}</td></tr>
        <tr><th>Granted (reopened)</th><td>{{ $report['appeals']['by_status']['granted'] }}</td></tr>
        <tr><th>Pending</th><td>{{ $report['appeals']['by_status']['pending'] }}</td></tr>
    </table>

    <h3>5. Incentives Disbursed</h3>
    <table>
        <tr><th>Number of Incentives</th><td>{{ $report['incentives']['count'] }}</td></tr>
        <tr><th>Total Cash Value</th><td>&#8369;{{ number_format($report['incentives']['total_value'], 2) }}</td></tr>
    </table>

    <table class="signatures">
        <tr>
            <td>PRAISE Committee Chairperson</td>
            <td>Executive Director</td>
        </tr>
    </table>

    <p style="margin-top:16px;font-size:7pt;color:#888;">Generated via Atlas (BugSayMis) — PSHS-CRC Campus Management Information System · {{ now()->format('Y-m-d H:i') }}</p>
</body>
</html>
```

- [ ] **Step 4: Create `PraiseAnnualReportPdfService`**

Create `app/Services/Rewards/PraiseAnnualReportPdfService.php`:

```php
<?php

namespace App\Services\Rewards;

use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class PraiseAnnualReportPdfService
{
    public function __construct(private PraiseAnnualReportService $reportService)
    {
    }

    public function generate(int $year): string
    {
        $report = $this->reportService->compile($year);

        $html = view('rewards.praise.annual-report', ['report' => $report])->render();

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

        $mpdf->SetTitle("PRAISE Annual Report — CY {$year}");
        $mpdf->WriteHTML($html);

        $content = $mpdf->Output('', 'S');
        $path = "rewards/praise/annual-reports/praise-annual-report-{$year}.pdf";
        Storage::disk('s3')->put($path, $content, ['ContentType' => 'application/pdf']);

        return $path;
    }
}
```

- [ ] **Step 5: Wire the controller action and route**

Add to `app/Http/Controllers/Rewards/RecognitionReportController.php`:

```php
    public function annual(\Illuminate\Http\Request $request, \App\Services\Rewards\PraiseAnnualReportPdfService $pdf)
    {
        $this->authorize('rewards.view');

        $year = (int) $request->get('year', now()->year);
        $path = $pdf->generate($year);

        return redirect(\Illuminate\Support\Facades\Storage::disk('s3')->temporaryUrl($path, now()->addMinutes(5)));
    }
```

Add to `routes/web.php`, immediately after the `reports` route:

```php
    Route::get('/reports/annual', [\App\Http\Controllers\Rewards\RecognitionReportController::class, 'annual'])
        ->name('reports.annual');
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=PraiseAnnualReportTest"`
Expected: the test PASSES.

- [ ] **Step 7: Lint and commit**

```bash
php -l app/Services/Rewards/PraiseAnnualReportPdfService.php app/Http/Controllers/Rewards/RecognitionReportController.php
git add app/Services/Rewards/PraiseAnnualReportPdfService.php resources/views/rewards/praise/annual-report.blade.php app/Http/Controllers/Rewards/RecognitionReportController.php routes/web.php tests/Feature/Rewards/PraiseAnnualReportTest.php
git commit -m "feat(rewards): generate the PRAISE annual report PDF"
```

---

### Task 12: Frontend — "Generate Annual Report" action on the Reports page

No backend tests apply.

**Files:**
- Modify: `resources/js/Pages/Rewards/Reports/Index.vue`

- [ ] **Step 1: Add the action**

Add a year input and a link/button to `resources/js/Pages/Rewards/Reports/Index.vue` (read the file first to match its existing filter-form structure), e.g.:

```vue
<a :href="route('rewards.reports.annual', { year: filters.year })" target="_blank" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
  Generate Annual Report (CY {{ filters.year }})
</a>
```

placed near the existing year filter control so it always reflects the currently-selected year.

- [ ] **Step 2: Build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 3: Commit**

```bash
git add resources/js/Pages/Rewards/Reports/Index.vue
git commit -m "feat(rewards): add Generate Annual Report action to the Reports page"
```

---

### Task 13: Full regression and finishing the branch

- [ ] **Step 1: Run the complete Praise-filtered regression**

Run: `docker compose exec php bash -c "cd /var/www/html/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && OTEL_SDK_DISABLED=true php artisan test --filter=Praise"`
Expected: all PASS. Investigate and fix any failure before proceeding.

- [ ] **Step 2: Frontend build check**

Run: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.worktrees/praise-phase4-system-tier-appeals-reporting && npm run build 2>&1 | tail -40`
Expected: clean build.

- [ ] **Step 3: Invoke the finishing-a-development-branch skill**

Announce and use `superpowers:finishing-a-development-branch`. Base branch is `main`. Given the shared primary checkout may be busy with another session's work (as it was for Phases 2-3's finish), prefer merging via a temporary isolated worktree for `main` rather than switching the shared checkout's branch — check `git worktree list` and the primary checkout's `git status`/`git branch --show-current` first.

Present the standard 3-option menu and follow whichever the user chooses. **This is the last of the originally-planned 4 phases** — once this merges, the full PRAISE Rewards & Recognition rebuild (foundation, specialized awards, survey collection, system tier/appeals/reporting) is complete.