# Class Record — Quarterly Approval, Lock & Unlock Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the record-wide class-record sign-off with a per-quarter submit → AUH → ACIDAA → CID Chief approval (PIN + digital signature), auto-lock on submit, unlock only by an approved request (or audited admin emergency unlock), driven from the Approval Inbox, with reminders/escalation and per-quarter signed exports.

**Architecture:** A new `class_record_quarter_approvals` table (one row per submission/unlock cycle per quarter) is driven by a new `QuarterApprovalService` that reuses the existing approver-resolution and `DigitalSignatureService`. The existing `class_record_quarters.is_locked` flag stays the single enforced lock (all current write guards keep working); approval state machine sets/clears it. The Approval Inbox gets two new types; the record page gets a quarter strip + timeline + modals as new Vue components. Everything is additive (blue-green safe).

**Tech Stack:** Laravel 12 / PHP 8.4, MySQL 8, Vue 3 `<script setup>` + Inertia 2 + Tailwind 3 (plain JS), PHPUnit feature tests (`Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld`), mPDF / PhpSpreadsheet for exports.

**Spec:** `docs/superpowers/specs/2026-10-08-class-record-quarterly-approval-design.md` (read it first — decisions D1–D6 are binding).

## Global Constraints

- All paths below are relative to the Laravel app root `src/bugsaymis/` (inside `/Users/junlou/bugsaymis-docker`).
- Plain JS only — never TypeScript in Vue files. Heroicons from `@heroicons/vue/24/outline`.
- Controllers return JSON for these AJAX endpoints (matching the existing class-record controllers) or `back()->with('success', …)` when called through the Inbox (Inertia).
- Files uploads/`FormData` never used (Cloudflare WAF) — none are needed in this feature.
- Migrations: `YYYY_MM_DD_HHMMSS_description.php`, additive only (new table / nullable columns), always a `down()`; **no destructive change in this deploy** (blue-green).
- Dates shown in `en-PH` locale; server timestamps `Asia/Manila` where formatted; use `Carbon::parse($x)` — never `new DateTime()` on Eloquent date casts.
- Never `git add -A` / `git add .`; stage files by name. Never `--no-verify`. **Do not deploy, merge to `main`, bump the app version, or send release emails** — the user deploys explicitly.
- Dev `.env` sends REAL mail: tests use `Mail::fake()` (already in `setUpWorld()`); never trigger real mail while testing manually.
- UI rules (user preferences): indigo-dominant, minimal; status colours only for real status; **no** gradient text, glassmorphism badges or blurred glow blobs; follow existing input/button Tailwind conventions in `CLAUDE.md`.
- Constants (verbatim from spec): types `submission`|`unlock`; statuses `awaiting_auh`, `awaiting_acidaa`, `awaiting_cid`, `approved`, `returned`, `cancelled`; signature stages `teacher_submission`, `auh_check`, `acidaa_check`, `cid_chief_check`; reminder thresholds: teacher every **3** days after quarter `end_date`; approver after **2** days then every **2** days; escalate after **5** days (repeat every **3** days).
- Submit gate (D5): allowed when the quarter's `school_year_quarters.end_date` is null or `today >= end_date`.

## Review Focus

Failure modes the spec implies that no single task's happy-path tests would catch (each is pinned by a test in the named task):

1. **Learn push / discussion / quiz pushes write scores into a locked quarter** (`ClassRecordPushService`) — must be refused. (Task 6)
2. **Approved assessment-deletion request deletes an assessment in a locked quarter.** (Task 6)
3. **Approver is deactivated / designation reassigned mid-flight** — item must stay visible to Administrator + CID Chief and be reassignable. (Tasks 4, 11)
4. **Teacher is also the unit head / ACIDAA teaches the record / no ACIDAA exists** — chain must skip stages correctly and never let anyone sign twice. (Task 3)
5. **Unlock of Q1 while Q2 is still in review** — Q2's open review is cancelled, Q2 reopens, nothing is left half-locked. (Task 4)
6. **Wrong PIN on any stage leaves state and signatures untouched** (422 `pin` error, as the Inbox expects). (Tasks 2, 3, 11)
7. **Double click / race on approve returns 409, never a second signature.** (Task 3)
8. **Quarter with no calendar row** must not be gated. (Task 2)
9. **Legacy submitted record backfilled twice** must not duplicate rows. (Task 7)

## Environment (do once, before Task 1)

- [ ] **Create an isolated branch/worktree** (another Claude/Kiro/Codex session shares the checkout and may switch branches). From `src/bugsaymis`:

```bash
git fetch -q; git branch --show-current            # expect devoct2026
git worktree add .claude/worktrees/crq-approval -b feat/class-record-quarterly-approval devoct2026
```

Follow the repo's worktree-in-docker recipe: the worktree is visible in the php container at `/var/www/html/bugsaymis/.claude/worktrees/crq-approval`. Give it a real `vendor/` dir of per-package symlinks into the main `vendor/` **except** copy `vendor/composer` and `vendor/autoload.php`; copy `.env`; use a private test DB and a phpunit wrapper that defines `PHPUNIT_COMPOSER_INSTALL` to the worktree autoload. If this proves troublesome, work on `feat/class-record-quarterly-approval` in the main checkout and **re-verify `git branch --show-current` after every long command** before trusting a result.

- [ ] **Create a private test DB** (never touch the shared `bugsaymis_test`):

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec mysql mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS bugsaymis_test_crq"
```

- [ ] **Test command used throughout** (replace `NAME` with a test class/method):

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -e DB_DATABASE=bugsaymis_test_crq php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=NAME"
```

(from the worktree, `cd` into `.claude/worktrees/crq-approval` inside the container and use the phpunit wrapper instead of `artisan test`.)

- [ ] **Baseline:** run `--filter=ClassRecord` once and record which tests already fail (the 5 stale WAT tests are known). Do not "fix" them.

---

## File Structure

**Create (backend)**
- `database/migrations/2026_10_08_100000_create_class_record_quarter_approvals_table.php` — the approvals table.
- `app/Models/ClassRecord/ClassRecordQuarterApproval.php` — model, constants, scopes, relations.
- `app/Services/ClassRecord/QuarterApprovalService.php` — the state machine (submit/approve/return/cancel/unlock/emergency/reassign) + `panel()` view-model.
- `app/Services/ClassRecord/QuarterApprovalNotifier.php` — bell + email notifications for every hand-off.
- `app/Http/Controllers/ClassRecord/ClassRecordQuarterApprovalController.php` — JSON endpoints.
- `app/Mail/ClassRecord/ClassRecordQuarterDecisionMail.php` — email for final approval / return / unlock decision.
- `resources/views/emails/class-record-quarter-decision.blade.php` — only if `emails.document_status` cannot be reused (it can; prefer reuse — see Task 3).
- `app/Console/Commands/ClassRecord/BackfillQuarterApprovals.php` — legacy backfill (`--dry-run`).
- `app/Console/Commands/ClassRecord/SendApprovalReminders.php` — reminders + escalation.

**Create (frontend)**
- `resources/js/Composables/useQuarterApproval.js` — actions + state.
- `resources/js/Pages/ClassRecord/components/QuarterStatusChip.vue`
- `resources/js/Pages/ClassRecord/components/QuarterStatusStrip.vue`
- `resources/js/Pages/ClassRecord/components/ApprovalTimeline.vue`
- `resources/js/Pages/ClassRecord/components/QuarterApprovalPanel.vue`
- `resources/js/Pages/ClassRecord/components/SubmitQuarterModal.vue`
- `resources/js/Pages/ClassRecord/components/UnlockRequestModal.vue`
- `resources/js/Pages/ClassRecord/components/ReturnReasonModal.vue`

**Create (tests)** — all in `tests/Feature/ClassRecord/`: `QuarterApprovalSchemaTest`, `QuarterApprovalSubmitTest`, `QuarterApprovalChainTest`, `QuarterApprovalUnlockTest`, `QuarterApprovalHttpTest`, `QuarterLockEnforcementTest`, `QuarterApprovalBackfillTest`, `QuarterApprovalInboxTest`, `QuarterApprovalRemindersTest`, `QuarterApprovalFooterTest`.

**Modify**
- `app/Services/ClassRecord/ClassRecordSignoffService.php` — make `unitHeadIds` usable by the new service (private→public is NOT needed: new service uses `auhApprover`, `auhIsAcidaa`, `acidaaFor`, already public); keep file otherwise unchanged until Task 5 deprecations.
- `app/Http/Controllers/ClassRecord/ClassRecordController.php` — `update()` status check, legacy `submit/check*` endpoints.
- `app/Http/Controllers/ClassRecord/ClassRecordQuarterController.php` — `lock()` / `unlock()` semantics.
- `app/Http/Controllers/ClassRecord/ClassRecordPageController.php` — pass `panel` prop (replaces `signoff`).
- `app/Models/ClassRecord/ClassRecord.php` — `canChangeGradingOption`, relation `quarterApprovals()`.
- `app/Services/Learn/ClassRecordPushService.php`, `app/Http/Controllers/ClassRecord/ClassRecordAssessmentController.php` (deletion approval) — lock guards.
- `app/Services/ApprovalInboxService.php`, `app/Http/Controllers/ApprovalInboxController.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/Layouts/navigation.js` — inbox integration.
- `resources/js/Pages/ClassRecord/Show.vue`, `Index.vue`, `Monitor/Index.vue`, `resources/js/Pages/Approvals/Inbox.vue`.
- `app/Services/ClassRecord/ClassRecordFooterBuilder.php`, the document-verify controller behind route `document.verify.doc`.
- `routes/web.php`, `routes/console.php`.

---

# PHASE 1 — Engine

### Task 1: Schema + model

**Files:**
- Create: `database/migrations/2026_10_08_100000_create_class_record_quarter_approvals_table.php`
- Create: `app/Models/ClassRecord/ClassRecordQuarterApproval.php`
- Modify: `app/Models/ClassRecord/ClassRecord.php` (add relation)
- Test: `tests/Feature/ClassRecord/QuarterApprovalSchemaTest.php`

**Interfaces:**
- Produces: `ClassRecordQuarterApproval` with constants `TYPE_SUBMISSION='submission'`, `TYPE_UNLOCK='unlock'`, `STATUS_AWAITING_AUH`, `STATUS_AWAITING_ACIDAA`, `STATUS_AWAITING_CID`, `STATUS_APPROVED`, `STATUS_RETURNED`, `STATUS_CANCELLED`, `OPEN_STATUSES` (the three `awaiting_*`), scope `open()`, `isOpen(): bool`, relations `classRecord()`, `quarterRow()`, `requestedBy()`, `auhUser()`, `acidaaUser()`, `auhBy()`, `acidaaBy()`, `cidBy()`; `ClassRecord::quarterApprovals(): HasMany`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalSchemaTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_table_has_the_spec_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('class_record_quarter_approvals', [
            'class_record_id', 'class_record_quarter_id', 'quarter', 'type', 'cycle', 'status',
            'requested_by_id', 'requested_at', 'reason', 'auh_user_id', 'acidaa_user_id',
            'auh_by_id', 'auh_at', 'acidaa_by_id', 'acidaa_at', 'cid_by_id', 'cid_at',
            'cascade_quarters', 'content_hash', 'acting_as', 'last_reminded_at', 'reminder_count',
            'legacy_record_signoff',
        ]));
    }

    public function test_model_open_scope_and_relations(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);

        $row = ClassRecordQuarterApproval::create([
            'class_record_id' => $record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => 1,
            'type' => ClassRecordQuarterApproval::TYPE_SUBMISSION, 'cycle' => 1,
            'status' => ClassRecordQuarterApproval::STATUS_AWAITING_AUH,
            'requested_by_id' => $teacher->id, 'requested_at' => now(),
        ]);

        $this->assertTrue($row->isOpen());
        $this->assertSame(1, ClassRecordQuarterApproval::open()->count());
        $this->assertSame($teacher->id, $row->requestedBy->id);
        $this->assertSame(1, $record->quarterApprovals()->count());

        $row->update(['status' => ClassRecordQuarterApproval::STATUS_APPROVED]);
        $this->assertFalse($row->fresh()->isOpen());
    }

    public function test_cycle_is_unique_per_record_quarter_and_type(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);
        $attrs = [
            'class_record_id' => $record->id, 'class_record_quarter_id' => $quarter->id, 'quarter' => 1,
            'type' => 'submission', 'cycle' => 1, 'status' => 'awaiting_auh',
            'requested_by_id' => $teacher->id, 'requested_at' => now(),
        ];
        ClassRecordQuarterApproval::create($attrs);

        $this->expectException(\Illuminate\Database\QueryException::class);
        ClassRecordQuarterApproval::create($attrs);
    }
}
```

- [ ] **Step 2: Run it — expect FAIL** (`--filter=QuarterApprovalSchemaTest`; error: table/class missing).

- [ ] **Step 3: Write the migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_record_quarter_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_record_id')->constrained('class_records', 'id', 'crqa_record_fk')->cascadeOnDelete();
            $table->foreignId('class_record_quarter_id')->constrained('class_record_quarters', 'id', 'crqa_quarter_fk')->cascadeOnDelete();
            $table->unsignedTinyInteger('quarter');
            $table->string('type', 16);                       // submission | unlock
            $table->unsignedSmallInteger('cycle');
            $table->string('status', 24);                     // awaiting_auh|awaiting_acidaa|awaiting_cid|approved|returned|cancelled
            $table->foreignId('requested_by_id')->nullable()->constrained('users', 'id', 'crqa_requester_fk')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->text('reason')->nullable();               // unlock reason / return reason
            $table->unsignedBigInteger('auh_user_id')->nullable();     // snapshotted approvers
            $table->unsignedBigInteger('acidaa_user_id')->nullable();
            $table->unsignedBigInteger('auh_by_id')->nullable();
            $table->timestamp('auh_at')->nullable();
            $table->unsignedBigInteger('acidaa_by_id')->nullable();
            $table->timestamp('acidaa_at')->nullable();
            $table->unsignedBigInteger('cid_by_id')->nullable();
            $table->timestamp('cid_at')->nullable();
            $table->json('cascade_quarters')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->string('acting_as', 16)->nullable();      // admin
            $table->timestamp('last_reminded_at')->nullable();
            $table->unsignedSmallInteger('reminder_count')->default(0);
            $table->boolean('legacy_record_signoff')->default(false);
            $table->timestamps();

            $table->unique(['class_record_id', 'quarter', 'type', 'cycle'], 'crqa_cycle_unique');
            $table->index('status', 'crqa_status_idx');
            $table->index(['auh_user_id', 'status'], 'crqa_auh_idx');
            $table->index(['acidaa_user_id', 'status'], 'crqa_acidaa_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_record_quarter_approvals');
    }
};
```

- [ ] **Step 4: Write the model**

```php
<?php

namespace App\Models\ClassRecord;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassRecordQuarterApproval extends Model
{
    public const TYPE_SUBMISSION = 'submission';
    public const TYPE_UNLOCK = 'unlock';

    public const STATUS_AWAITING_AUH = 'awaiting_auh';
    public const STATUS_AWAITING_ACIDAA = 'awaiting_acidaa';
    public const STATUS_AWAITING_CID = 'awaiting_cid';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_RETURNED = 'returned';
    public const STATUS_CANCELLED = 'cancelled';

    public const OPEN_STATUSES = [
        self::STATUS_AWAITING_AUH, self::STATUS_AWAITING_ACIDAA, self::STATUS_AWAITING_CID,
    ];

    protected $table = 'class_record_quarter_approvals';

    protected $guarded = [];

    protected $casts = [
        'quarter' => 'integer',
        'cycle' => 'integer',
        'cascade_quarters' => 'array',
        'requested_at' => 'datetime',
        'auh_at' => 'datetime',
        'acidaa_at' => 'datetime',
        'cid_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'legacy_record_signoff' => 'boolean',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function classRecord(): BelongsTo { return $this->belongsTo(ClassRecord::class); }
    public function quarterRow(): BelongsTo { return $this->belongsTo(ClassRecordQuarter::class, 'class_record_quarter_id'); }
    public function requestedBy(): BelongsTo { return $this->belongsTo(User::class, 'requested_by_id'); }
    public function auhUser(): BelongsTo { return $this->belongsTo(User::class, 'auh_user_id'); }
    public function acidaaUser(): BelongsTo { return $this->belongsTo(User::class, 'acidaa_user_id'); }
    public function auhBy(): BelongsTo { return $this->belongsTo(User::class, 'auh_by_id'); }
    public function acidaaBy(): BelongsTo { return $this->belongsTo(User::class, 'acidaa_by_id'); }
    public function cidBy(): BelongsTo { return $this->belongsTo(User::class, 'cid_by_id'); }
}
```

Add to `ClassRecord.php` (next to the other relations):

```php
public function quarterApprovals(): \Illuminate\Database\Eloquent\Relations\HasMany
{
    return $this->hasMany(ClassRecordQuarterApproval::class);
}
```

- [ ] **Step 5: Run `--filter=QuarterApprovalSchemaTest` — expect PASS.**
- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_10_08_100000_create_class_record_quarter_approvals_table.php app/Models/ClassRecord/ClassRecordQuarterApproval.php app/Models/ClassRecord/ClassRecord.php tests/Feature/ClassRecord/QuarterApprovalSchemaTest.php
git commit -m "feat(class-record): quarter approvals table and model"
```
(Add the attribution trailer from the session's system reminder to every commit in this plan.)

---

### Task 2: `QuarterApprovalService` — route resolution, submit gate, content hash, submit

**Files:**
- Create: `app/Services/ClassRecord/QuarterApprovalService.php`
- Create: `app/Services/ClassRecord/QuarterApprovalNotifier.php` (stub methods; filled in Task 3)
- Test: `tests/Feature/ClassRecord/QuarterApprovalSubmitTest.php`

**Interfaces:**
- Consumes: `ClassRecordSignoffService::{auhApprover, auhIsAcidaa, acidaaFor}`, `DigitalSignatureService::{assertSigningPin, sign}`, `SchoolYearQuarter`.
- Produces (all on `QuarterApprovalService`):
  - `resolveRoute(ClassRecord $record): array{auh_user_id: ?int, acidaa_user_id: ?int}`
  - `submitOpensOn(ClassRecord $record, int $quarter): ?\Illuminate\Support\Carbon`
  - `contentHash(ClassRecord $record, int $quarter): string`
  - `submit(ClassRecord $record, int $quarter, User $user, ?string $pin): ClassRecordQuarterApproval`
  - `isAdmin(User $user): bool`
  - `firstStatus(array $route): string`
  - constants `STAGE_TEACHER='teacher_submission'`, `STAGE_AUH='auh_check'`, `STAGE_ACIDAA='acidaa_check'`, `STAGE_CID='cid_chief_check'`.
- `QuarterApprovalNotifier` methods (bodies in Task 3): `handoff(ClassRecordQuarterApproval $a): void`, `returned(ClassRecordQuarterApproval $a, User $by): void`, `approved(ClassRecordQuarterApproval $a): void`, `unlockDecided(ClassRecordQuarterApproval $a): void`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalSubmitTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
    }

    private function pinUser(string $pin = '123456'): User
    {
        $u = User::factory()->create();
        $u->forceFill(['signature_pin' => $pin])->save();

        return $u->fresh();
    }

    public function test_route_has_auh_and_acidaa_when_both_exist(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher);

        $route = $this->svc->resolveRoute($record);

        $this->assertSame($auh->id, $route['auh_user_id']);
        $this->assertSame($acidaa->id, $route['acidaa_user_id']);
    }

    public function test_acidaa_acts_as_auh_and_is_not_a_second_stage_when_teacher_is_unit_head(): void
    {
        $teacher = User::factory()->create();
        $office = \App\Models\Office::create(['name' => 'U'.uniqid(), 'unit_head' => $teacher->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();
        $acidaa = $this->makeAcidaa();
        $record = $this->makeRecord($teacher);

        $route = $this->svc->resolveRoute($record);

        $this->assertSame($acidaa->id, $route['auh_user_id']);      // ACIDAA acts as the AUH
        $this->assertNull($route['acidaa_user_id']);                // not a second stage
    }

    public function test_acidaa_stage_is_absent_when_nobody_holds_the_designation(): void
    {
        $teacher = User::factory()->create();
        $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);

        $this->assertNull($this->svc->resolveRoute($record)['acidaa_user_id']);
    }

    public function test_submit_opens_on_quarter_end_date_and_null_calendar_is_not_gated(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->assertNull($this->svc->submitOpensOn($record, 1));

        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);
        $this->assertSame('2025-10-31', $this->svc->submitOpensOn($record, 1)->toDateString());
    }

    public function test_submit_before_end_date_is_refused_and_after_is_allowed(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);

        Carbon::setTestNow('2025-10-30 09:00:00');
        try {
            $this->svc->submit($record, 1, $teacher, null);
            $this->fail('expected refusal before the quarter ends');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('October 31, 2025', $e->getMessage());
        }

        Carbon::setTestNow('2025-10-31 08:00:00');
        $row = $this->svc->submit($record, 1, $teacher, null);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $row->status);
        Carbon::setTestNow();
    }

    public function test_submit_locks_the_quarter_signs_and_snapshots_approvers(): void
    {
        $teacher = $this->pinUser();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        $row = $this->svc->submit($record, 1, $teacher, '123456');

        $this->assertSame(1, $row->cycle);
        $this->assertSame(Approval::TYPE_SUBMISSION, $row->type);
        $this->assertSame($auh->id, (int) $row->auh_user_id);
        $this->assertSame(64, strlen($row->content_hash));
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', 1)->first();
        $this->assertTrue((bool) $q->is_locked);
        $sig = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $row->id)->first();
        $this->assertSame('teacher_submission', $sig->metadata['stage']);
        $this->assertSame(1, $sig->metadata['quarter']);
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public function test_wrong_pin_changes_nothing(): void
    {
        $teacher = $this->pinUser('123456');
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        try {
            $this->svc->submit($record, 1, $teacher, '000000');
            $this->fail('expected pin failure');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $this->assertSame(0, Approval::count());
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
    }

    public function test_only_a_teacher_on_the_record_can_submit_and_not_twice(): void
    {
        $teacher = User::factory()->create();
        $stranger = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        try {
            $this->svc->submit($record, 1, $stranger, null);
            $this->fail('stranger must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->svc->submit($record, 1, $teacher, null);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->svc->submit($record, 1, $teacher, null);     // already locked / open
    }
}
```


- [ ] **Step 2: Run — expect FAIL** (class missing).

- [ ] **Step 3: Write the service (this task's slice)**

```php
<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuarterApprovalService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_ACIDAA = 'acidaa_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordSignoffService $resolver,
        private readonly QuarterApprovalNotifier $notifier,
    ) {}

    public function isAdmin(User $user): bool
    {
        return $user->hasPermission('class-records.admin');
    }

    /** @return array{auh_user_id: ?int, acidaa_user_id: ?int} */
    public function resolveRoute(ClassRecord $record): array
    {
        $auh = $this->resolver->auhApprover($record);
        $acidaa = $this->resolver->acidaaFor($record);
        $needsAcidaa = ! $this->resolver->auhIsAcidaa($record)
            && $acidaa !== null
            && (! $auh || (int) $auh->id !== (int) $acidaa->id);

        return [
            'auh_user_id' => $auh?->id,
            'acidaa_user_id' => $needsAcidaa ? $acidaa->id : null,
        ];
    }

    public function firstStatus(array $route): string
    {
        return Approval::STATUS_AWAITING_AUH;   // an unassigned AUH stage stays visible to admin/CID
    }

    public function submitOpensOn(ClassRecord $record, int $quarter): ?Carbon
    {
        $row = SchoolYearQuarter::where('school_year_id', $record->school_year_id)
            ->where('quarter', $quarter)->first();

        return $row?->end_date ? Carbon::parse($row->end_date)->startOfDay() : null;
    }

    /** sha256 input for ONE quarter: its assessments' max scores and every active student's scores. */
    public function contentHash(ClassRecord $record, int $quarter): string
    {
        $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
            ->with(['assessments', 'students.scores'])->first();
        $payload = [
            'record' => $record->id,
            'quarter' => $quarter,
            'assessments' => $q ? $q->assessments->sortBy('id')->map(fn ($a) => [$a->id, (float) $a->max_score])->values()->all() : [],
            'scores' => $q ? $q->students->sortBy('id')->map(fn ($s) => [
                $s->id,
                $s->scores->sortBy('class_record_assessment_id')
                    ->map(fn ($sc) => [$sc->class_record_assessment_id, $sc->score === null ? null : (float) $sc->score])
                    ->values()->all(),
            ])->values()->all() : [],
        ];

        return hash('sha256', json_encode($payload));
    }

    public function submit(ClassRecord $record, int $quarter, User $user, ?string $pin): Approval
    {
        abort_unless($quarter >= 1 && $quarter <= 4, 422, 'Invalid quarter.');
        abort_unless(in_array((int) $user->id, $record->allTeacherIds(), true) || $this->isAdmin($user), 403, 'Only a teacher on this record can submit a quarter.');
        abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');

        $opens = $this->submitOpensOn($record, $quarter);
        abort_if($opens && now()->startOfDay()->lt($opens), 422,
            "Quarter {$quarter} can be submitted from {$opens->format('F j, Y')}.");

        $this->signatures->assertSigningPin($user, $pin);

        $approval = DB::transaction(function () use ($record, $quarter, $user) {
            $row = ClassRecordQuarter::firstOrCreate(
                ['class_record_id' => $record->id, 'quarter' => $quarter],
                ['is_locked' => false],
            );
            $locked = ClassRecordQuarter::whereKey($row->id)->lockForUpdate()->first();
            abort_if($locked->is_locked, 422, "Quarter {$quarter} is already submitted or locked.");
            abort_if(Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->open()->exists(), 422, 'An approval is already open for this quarter.');

            $route = $this->resolveRoute($record);
            $cycle = 1 + (int) Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
                ->where('type', Approval::TYPE_SUBMISSION)->max('cycle');

            $approval = Approval::create([
                'class_record_id' => $record->id,
                'class_record_quarter_id' => $locked->id,
                'quarter' => $quarter,
                'type' => Approval::TYPE_SUBMISSION,
                'cycle' => $cycle,
                'status' => $this->firstStatus($route),
                'requested_by_id' => $user->id,
                'requested_at' => now(),
                'auh_user_id' => $route['auh_user_id'],
                'acidaa_user_id' => $route['acidaa_user_id'],
                'content_hash' => $this->contentHash($record, $quarter),
            ]);
            $locked->update(['is_locked' => true, 'locked_at' => now()]);

            return $approval;
        });

        $this->sign($approval, $user, self::STAGE_TEACHER);
        $this->syncRecordStatus($record);
        $this->notifier->handoff($approval);

        return $approval;
    }

    /** Signing failure is logged and never blocks (same contract as ClassRecordSignoffService::sign()). */
    private function sign(Approval $a, User $user, string $stage, array $extra = []): void
    {
        try {
            $record = $a->classRecord;
            $this->signatures->sign(
                signer: $user,
                signableType: Approval::class,
                signableId: $a->id,
                documentTitle: "Class Record — {$record->subject_name} — {$record->year_level_section} — Q{$a->quarter}",
                contentToHash: $a->content_hash ?? $this->contentHash($record, $a->quarter),
                metadata: array_merge(['stage' => $stage, 'quarter' => $a->quarter, 'cycle' => $a->cycle, 'type' => $a->type], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('Class record quarter sign failed', ['approval_id' => $a->id, 'stage' => $stage, 'error' => $e->getMessage()]);
        }
    }

    public function syncRecordStatus(ClassRecord $record): void
    {
        $fresh = ClassRecord::find($record->id);
        if (! $fresh || $fresh->status === 'archived') {
            return;
        }
        $rows = Approval::where('class_record_id', $fresh->id)->where('type', Approval::TYPE_SUBMISSION)->get();
        $locked = ClassRecordQuarter::where('class_record_id', $fresh->id)->where('is_locked', true)->pluck('quarter')->all();
        $approved = $rows->groupBy('quarter')
            ->filter(fn ($g) => $g->sortByDesc('cycle')->first()->status === Approval::STATUS_APPROVED)
            ->keys()->intersect($locked)->count();
        $status = $approved >= 4 ? 'checked' : ($rows->contains(fn ($r) => $r->isOpen()) ? 'submitted' : 'draft');
        ClassRecord::whereKey($fresh->id)->update(['status' => $status]);
        $record->status = $status;
    }
}
```

`QuarterApprovalNotifier` stub (filled in Task 3):

```php
<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;

class QuarterApprovalNotifier
{
    public function handoff(ClassRecordQuarterApproval $a): void {}
    public function returned(ClassRecordQuarterApproval $a, User $by): void {}
    public function approved(ClassRecordQuarterApproval $a): void {}
    public function unlockDecided(ClassRecordQuarterApproval $a): void {}
}
```

- [ ] **Step 4: Run `--filter=QuarterApprovalSubmitTest` — expect PASS.**
- [ ] **Step 5: Commit** (`feat(class-record): quarter submit with calendar gate, lock and signature`).

---

### Task 3: Approval chain — approve / return / cancel + notifications

**Files:**
- Modify: `app/Services/ClassRecord/QuarterApprovalService.php`
- Modify: `app/Services/ClassRecord/QuarterApprovalNotifier.php`
- Create: `app/Mail/ClassRecord/ClassRecordQuarterDecisionMail.php`
- Test: `tests/Feature/ClassRecord/QuarterApprovalChainTest.php`

**Interfaces:**
- Consumes: Task 2 service.
- Produces on `QuarterApprovalService`:
  - `actingStage(Approval $a, User $user): ?string` → `'auh'|'acidaa'|'cid'|null`
  - `approve(Approval $a, User $user, ?string $pin): void`
  - `returnToTeacher(Approval $a, User $user, string $reason): void`
  - `cancel(Approval $a, User $user): void`
  - `latestSubmission(ClassRecord $record, int $quarter): ?Approval`
  - private `cas(Approval $a, string $from, array $set): void` (409 on mismatch), `setLock(ClassRecord $r, int $q, bool $locked): void`, `finalize(Approval $a): void` (extended in Task 4 for `unlock`).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalChainTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
    }

    /** teacher + AUH + ACIDAA + CID Chief and a submitted Q1. */
    private function world(): array
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $acidaa = $this->makeAcidaa();
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);
        $a = $this->svc->submit($record, 1, $teacher, null);

        return compact('teacher', 'auh', 'acidaa', 'cid', 'record', 'a');
    }

    public function test_full_chain_approves_signs_every_stage_and_keeps_the_quarter_locked(): void
    {
        ['auh' => $auh, 'acidaa' => $acidaa, 'cid' => $cid, 'record' => $record, 'a' => $a] = $this->world();

        $this->svc->approve($a, $auh, null);
        $this->assertSame(Approval::STATUS_AWAITING_ACIDAA, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $acidaa, null);
        $this->assertSame(Approval::STATUS_AWAITING_CID, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $cid, null);

        $a->refresh();
        $this->assertSame(Approval::STATUS_APPROVED, $a->status);
        $this->assertSame($auh->id, (int) $a->auh_by_id);
        $this->assertSame($acidaa->id, (int) $a->acidaa_by_id);
        $this->assertSame($cid->id, (int) $a->cid_by_id);
        $this->assertTrue((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
        $stages = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $a->id)
            ->orderBy('id')->get()->pluck('metadata.stage')->all();
        $this->assertSame(['teacher_submission', 'auh_check', 'acidaa_check', 'cid_chief_check'], $stages);
    }

    public function test_stage_skipping_and_wrong_people_are_refused(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'acidaa' => $acidaa, 'cid' => $cid, 'a' => $a] = $this->world();

        foreach ([$cid, $acidaa, $teacher, User::factory()->create()] as $nope) {
            try {
                $this->svc->approve($a->fresh(), $nope, null);
                $this->fail('only the AUH may act on awaiting_auh');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->svc->approve($a->fresh(), $auh, null);
        try {
            $this->svc->approve($a->fresh(), $auh, null);   // same person twice
            $this->fail('AUH cannot sign the ACIDAA stage');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_no_acidaa_skips_that_stage(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $a = $this->svc->submit($record, 1, $teacher, null);

        $this->svc->approve($a, $auh, null);
        $this->assertSame(Approval::STATUS_AWAITING_CID, $a->fresh()->status);
        $this->svc->approve($a->fresh(), $cid, null);
        $this->assertSame(Approval::STATUS_APPROVED, $a->fresh()->status);
    }

    public function test_wrong_pin_leaves_state_and_signatures_untouched(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $auh->forceFill(['signature_pin' => '123456'])->save();
        $before = DigitalSignature::count();

        try {
            $this->svc->approve($a, $auh->fresh(), '999999');
            $this->fail('pin must be checked');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }

        $this->assertSame(Approval::STATUS_AWAITING_AUH, $a->fresh()->status);
        $this->assertSame($before, DigitalSignature::count());
    }

    public function test_stale_copy_acting_twice_gets_409_and_no_second_signature(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $stale = Approval::find($a->id);

        $this->svc->approve($a, $auh, null);
        $count = DigitalSignature::count();

        try {
            $this->svc->approve($stale, $auh, null);      // stale object still says awaiting_auh
            $this->fail('expected 409');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame($count, DigitalSignature::count());
    }

    public function test_return_unlocks_the_quarter_and_resubmit_starts_cycle_two(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'record' => $record, 'a' => $a] = $this->world();

        $this->svc->returnToTeacher($a, $auh, 'Scores for Quiz 2 are missing.');

        $this->assertSame(Approval::STATUS_RETURNED, $a->fresh()->status);
        $this->assertSame('Scores for Quiz 2 are missing.', $a->fresh()->reason);
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $record->id)->first()->is_locked);
        $this->assertSame('draft', $record->fresh()->status);

        $b = $this->svc->submit($record->fresh(), 1, $teacher, null);
        $this->assertSame(2, $b->cycle);
    }

    public function test_return_requires_a_reason(): void
    {
        ['auh' => $auh, 'a' => $a] = $this->world();
        $this->expectException(HttpException::class);
        $this->svc->returnToTeacher($a, $auh, '   ');
    }

    public function test_teacher_can_cancel_before_anyone_signs_but_not_after(): void
    {
        ['teacher' => $teacher, 'auh' => $auh, 'record' => $record, 'a' => $a] = $this->world();

        $this->svc->approve($a, $auh, null);
        try {
            $this->svc->cancel($a->fresh(), $teacher);
            $this->fail('cannot cancel after the AUH has signed');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $b = $this->svc->submit($this->makeRecord($teacher), 2, $teacher, null);
        $this->svc->cancel($b, $teacher);
        $this->assertSame(Approval::STATUS_CANCELLED, $b->fresh()->status);
        $this->assertFalse((bool) ClassRecordQuarter::where('class_record_id', $b->class_record_id)->where('quarter', 2)->first()->is_locked);
    }

    public function test_admin_can_act_on_any_stage_and_is_recorded_as_acting_as_admin(): void
    {
        ['record' => $record, 'a' => $a] = $this->world();
        $admin = $this->adminUser();

        $this->svc->approve($a, $admin, null);

        $this->assertSame('admin', $a->fresh()->acting_as);
        $this->assertSame($admin->id, (int) $a->fresh()->auh_by_id);
    }

    public function test_record_status_becomes_checked_only_when_all_four_quarters_are_approved(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        foreach ([1, 2, 3, 4] as $q) {
            $a = $this->svc->submit($record->fresh(), $q, $teacher, null);
            $this->assertSame('submitted', $record->fresh()->status);
            $this->svc->approve($a, $auh, null);
            $this->svc->approve($a->fresh(), $cid, null);
            $this->assertSame($q === 4 ? 'checked' : 'draft', $record->fresh()->status);
        }
    }
}
```

- [ ] **Step 2: Run — expect FAIL** (methods missing).

- [ ] **Step 3: Add to `QuarterApprovalService`**

```php
public function latestSubmission(ClassRecord $record, int $quarter): ?Approval
{
    return Approval::where('class_record_id', $record->id)->where('quarter', $quarter)
        ->where('type', Approval::TYPE_SUBMISSION)->orderByDesc('cycle')->first();
}

private function designated(Approval $a, User $user, string $stage): bool
{
    return match ($stage) {
        'auh' => (int) $a->auh_user_id === (int) $user->id,
        'acidaa' => (int) $a->acidaa_user_id === (int) $user->id,
        'cid' => $user->hasRole('CID Chief'),
    };
}

public function actingStage(Approval $a, User $user): ?string
{
    $admin = $this->isAdmin($user);
    if (! $admin && in_array((int) $user->id, $a->classRecord->allTeacherIds(), true)) {
        return null;
    }
    $stage = match ($a->status) {
        Approval::STATUS_AWAITING_AUH => 'auh',
        Approval::STATUS_AWAITING_ACIDAA => 'acidaa',
        Approval::STATUS_AWAITING_CID => 'cid',
        default => null,
    };
    if ($stage === null) {
        return null;
    }
    if ($admin) {
        return $stage;
    }
    // never two signatures from one person in one cycle
    if ((int) $a->auh_by_id === (int) $user->id || (int) $a->acidaa_by_id === (int) $user->id) {
        return null;
    }

    return $this->designated($a, $user, $stage) ? $stage : null;
}

/** Atomic compare-and-set on status; a racing or stale caller gets 409 (same contract as ClassRecordSignoffService::transition). */
private function cas(Approval $a, string $from, array $set): void
{
    $n = Approval::whereKey($a->id)->where('status', $from)->update($set);
    abort_if($n !== 1, 409, 'This approval was just updated by someone else. Refresh the page.');
    $a->forceFill($set)->syncOriginal();
}

private function setLock(ClassRecord $record, int $quarter, bool $locked): void
{
    ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)
        ->update(['is_locked' => $locked, 'locked_at' => $locked ? now() : null]);
}

public function approve(Approval $a, User $user, ?string $pin): void
{
    $stage = $this->actingStage($a, $user);
    abort_if($stage === null, 403, 'You cannot act on this approval at its current stage.');
    $this->signatures->assertSigningPin($user, $pin);

    $from = $a->status;
    $actingAsAdmin = $this->isAdmin($user) && ! $this->designated($a, $user, $stage);
    [$set, $sigStage] = match ($stage) {
        'auh' => [['auh_by_id' => $user->id, 'auh_at' => now(),
            'status' => $a->acidaa_user_id ? Approval::STATUS_AWAITING_ACIDAA : Approval::STATUS_AWAITING_CID], self::STAGE_AUH],
        'acidaa' => [['acidaa_by_id' => $user->id, 'acidaa_at' => now(), 'status' => Approval::STATUS_AWAITING_CID], self::STAGE_ACIDAA],
        'cid' => [['cid_by_id' => $user->id, 'cid_at' => now(), 'status' => Approval::STATUS_APPROVED], self::STAGE_CID],
    };
    if ($actingAsAdmin) {
        $set['acting_as'] = 'admin';
    }

    $this->cas($a, $from, $set);
    $this->sign($a, $user, $sigStage, $actingAsAdmin ? ['acting_as' => 'admin'] : []);

    if ($a->status === Approval::STATUS_APPROVED) {
        $this->finalize($a);
    } else {
        $this->notifier->handoff($a);
    }
}

/** Final CID approval. Submission: quarter stays locked. (Unlock handling is added in Task 4.) */
private function finalize(Approval $a): void
{
    $this->syncRecordStatus($a->classRecord);
    $this->notifier->approved($a);
}

public function returnToTeacher(Approval $a, User $user, string $reason): void
{
    abort_if(trim($reason) === '', 422, 'A reason is required to return this to the teacher.');
    abort_if($this->actingStage($a, $user) === null, 403, 'You cannot return this approval.');

    $this->cas($a, $a->status, ['status' => Approval::STATUS_RETURNED, 'reason' => trim($reason)]);
    if ($a->type === Approval::TYPE_SUBMISSION) {
        $this->setLock($a->classRecord, $a->quarter, false);
    }
    $this->syncRecordStatus($a->classRecord);
    $this->notifier->returned($a, $user);
}

public function cancel(Approval $a, User $user): void
{
    $isRequester = (int) $a->requested_by_id === (int) $user->id || $this->isAdmin($user);
    abort_unless($isRequester, 403, 'Only the person who filed this can withdraw it.');
    abort_unless($a->status === Approval::STATUS_AWAITING_AUH && $a->auh_by_id === null, 422, 'It can no longer be withdrawn — an approver has already acted.');

    $this->cas($a, Approval::STATUS_AWAITING_AUH, ['status' => Approval::STATUS_CANCELLED]);
    if ($a->type === Approval::TYPE_SUBMISSION) {
        $this->setLock($a->classRecord, $a->quarter, false);
    }
    $this->syncRecordStatus($a->classRecord);
}
```

- [ ] **Step 4: Fill `QuarterApprovalNotifier`**

```php
<?php

namespace App\Services\ClassRecord;

use App\Mail\ClassRecord\ClassRecordQuarterDecisionMail;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;

class QuarterApprovalNotifier
{
    private function ref(Approval $a): string
    {
        $r = $a->classRecord;

        return "{$r->subject_name} — {$r->year_level_section} — Q{$a->quarter}";
    }

    private function url(Approval $a): string
    {
        return route('class-records.page.show', $a->class_record_id);
    }

    private function teachers(Approval $a)
    {
        return User::whereIn('id', $a->classRecord->allTeacherIds())->get();
    }

    /** The people who must act next (empty for terminal statuses). */
    public function nextApprovers(Approval $a)
    {
        return match ($a->status) {
            Approval::STATUS_AWAITING_AUH => User::whereKey($a->auh_user_id)->get(),
            Approval::STATUS_AWAITING_ACIDAA => User::whereKey($a->acidaa_user_id)->get(),
            Approval::STATUS_AWAITING_CID => User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))
                ->where('status', '<>', 'inactive')->get(),
            default => collect(),
        };
    }

    public function handoff(Approval $a): void
    {
        $label = $a->type === Approval::TYPE_UNLOCK ? 'Unlock request — awaiting your approval' : 'Awaiting your check';
        foreach ($this->nextApprovers($a) as $user) {
            NotificationService::notifyUser($user, 'Class Record', $this->ref($a), $label, $this->url($a));
        }
    }

    public function returned(Approval $a, User $by): void
    {
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), 'Returned by '.$by->name, $this->url($a), $a->reason);
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, 'returned', $by));
        }
    }

    public function approved(Approval $a): void
    {
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), 'Approved and locked', $this->url($a));
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, 'approved', $a->cidBy));
        }
    }

    public function unlockDecided(Approval $a): void
    {
        $verb = $a->status === Approval::STATUS_APPROVED ? 'unlock approved' : 'unlock declined';
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), ucfirst($verb), $this->url($a), $a->reason);
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, $verb === 'unlock approved' ? 'unlock_approved' : 'unlock_declined', $a->cidBy));
        }
    }
}
```


`ClassRecordQuarterDecisionMail` (reuses the existing `emails.document_status` view the way `ClassRecordCheckedMail` does — read that mailable's remaining `with([...])` keys and mirror them exactly):

```php
<?php

namespace App\Mail\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ClassRecordQuarterDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ClassRecordQuarterApproval $approval,
        public User $recipient,
        public string $outcome,          // approved | returned | unlock_approved | unlock_declined
        public ?User $by = null,
    ) {}

    public function build(): static
    {
        $r = $this->approval->classRecord;
        $q = $this->approval->quarter;
        [$subject, $headline, $intro] = match ($this->outcome) {
            'approved' => ["Class Record Approved — Q{$q}", "Quarter {$q} Approved and Locked", "Your class record for <strong>{$r->subject_name}</strong> ({$r->year_level_section}) — Quarter {$q} has been approved and is now locked."],
            'returned' => ["Class Record Returned — Q{$q}", "Quarter {$q} Returned", "Your submission for <strong>{$r->subject_name}</strong> ({$r->year_level_section}) — Quarter {$q} was returned: ".e((string) $this->approval->reason)],
            'unlock_approved' => ["Unlock Approved — Q{$q}", "Quarter {$q} Unlocked", "Your unlock request for <strong>{$r->subject_name}</strong> ({$r->year_level_section}) — Quarter {$q} was approved. You can edit it now and must resubmit it for approval."],
            default => ["Unlock Declined — Q{$q}", "Unlock Request Declined", "Your unlock request for <strong>{$r->subject_name}</strong> ({$r->year_level_section}) — Quarter {$q} was declined: ".e((string) $this->approval->reason)],
        };

        return $this->subject($subject)->view('emails.document_status')->with([
            'recipientName' => $this->recipient->name,
            'headline' => $headline,
            'intro' => $intro,
            'extraRows' => [
                'Subject' => $r->subject_name,
                'Section' => $r->year_level_section,
                'Quarter' => "Q{$q}",
                'School Year' => $r->school_year,
            ],
        ]);
    }
}
```

**Before writing the Mailable, open `app/Mail/ClassRecord/ClassRecordCheckedMail.php` lines 28–60 and copy every additional key its `->with([...])` passes (the view may require `$document`, `actionUrl`, etc. — the test helper notes the existing mail has a render bug). Add a `Mail::fake()`-based test that only asserts it is queued; additionally render it once (`$mail->render()`) in a scratch tinker call and fix any missing variable.**

- [ ] **Step 5: Run `--filter=QuarterApprovalChainTest` and `--filter=QuarterApprovalSubmitTest` — expect PASS.**
- [ ] **Step 6: Commit** (`feat(class-record): quarterly approval chain with PIN-signed stages, return and withdraw`).

---

### Task 4: Unlock requests, cascade, admin emergency unlock, reassign

**Files:**
- Modify: `app/Services/ClassRecord/QuarterApprovalService.php`
- Test: `tests/Feature/ClassRecord/QuarterApprovalUnlockTest.php`

**Interfaces:**
- Produces on the service:
  - `requestUnlock(ClassRecord $record, int $quarter, User $user, string $reason, ?string $pin): Approval`
  - `emergencyUnlock(ClassRecord $record, int $quarter, User $admin, string $reason, ?string $pin): Approval`
  - `reassign(Approval $a, string $stage, User $newApprover, User $admin): void` (`$stage` = `'auh'|'acidaa'`)
  - `finalize()` extended: for `type=unlock` applies the cascade.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalUnlockTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $teacher;
    private User $auh;
    private User $cid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->teacher = User::factory()->create();
        $this->auh = $this->unitHeadFor($this->teacher);
        $this->cid = $this->cidChief();
    }

    private function approveQuarter($record, int $q)
    {
        $a = $this->svc->submit($record->fresh(), $q, $this->teacher, null);
        $this->svc->approve($a, $this->auh, null);
        $this->svc->approve($a->fresh(), $this->cid, null);

        return $a->fresh();
    }

    private function locked($record, int $q): bool
    {
        return (bool) ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $q)->value('is_locked');
    }

    public function test_only_an_approved_locked_quarter_can_be_unlocked_by_request(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->makeQuarter($record, 1);

        $this->expectException(HttpException::class);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'Typo in a score', null);   // never submitted
    }

    public function test_request_needs_a_reason_and_goes_through_the_same_chain(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);

        try {
            $this->svc->requestUnlock($record, 1, $this->teacher, '  ', null);
            $this->fail('reason required');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Wrong score for Juan', null);
        $this->assertSame(Approval::TYPE_UNLOCK, $u->type);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $u->status);
        $this->assertTrue($this->locked($record, 1));            // still locked while pending

        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $this->assertSame(Approval::STATUS_APPROVED, $u->fresh()->status);
        $this->assertFalse($this->locked($record, 1));           // reopened
    }

    public function test_declining_an_unlock_keeps_the_quarter_locked(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Reason', null);

        $this->svc->returnToTeacher($u, $this->auh, 'Not justified.');

        $this->assertSame(Approval::STATUS_RETURNED, $u->fresh()->status);
        $this->assertTrue($this->locked($record, 1));
    }

    public function test_resubmitting_after_an_approved_unlock_runs_the_full_chain_as_cycle_two(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Fix', null);
        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $b = $this->svc->submit($record->fresh(), 1, $this->teacher, null);

        $this->assertSame(2, $b->cycle);
        $this->assertSame(Approval::STATUS_AWAITING_AUH, $b->status);
        $this->assertTrue($this->locked($record, 1));
    }

    public function test_unlocking_q1_cascades_to_approved_q2_and_cancels_q3_in_review(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $this->approveQuarter($record, 2);
        $q3 = $this->svc->submit($record->fresh(), 3, $this->teacher, null);   // in review

        $u = $this->svc->requestUnlock($record, 1, $this->teacher, 'Q1 correction', null);
        $this->assertSame([1, 2, 3], $u->cascade_quarters);

        $this->svc->approve($u, $this->auh, null);
        $this->svc->approve($u->fresh(), $this->cid, null);

        $this->assertFalse($this->locked($record, 1));
        $this->assertFalse($this->locked($record, 2));
        $this->assertFalse($this->locked($record, 3));
        $this->assertSame(Approval::STATUS_CANCELLED, $q3->fresh()->status);
        $this->assertSame('draft', $record->fresh()->status);
    }

    public function test_only_one_open_request_per_quarter(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'A', null);

        $this->expectException(HttpException::class);
        $this->svc->requestUnlock($record, 1, $this->teacher, 'B', null);
    }

    public function test_admin_emergency_unlock_is_logged_cascades_and_needs_a_reason(): void
    {
        $record = $this->makeRecord($this->teacher);
        $this->approveQuarter($record, 1);
        $admin = $this->adminUser();

        try {
            $this->svc->emergencyUnlock($record, 1, $admin, '', null);
            $this->fail('reason required');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        try {
            $this->svc->emergencyUnlock($record, 1, $this->teacher, 'because', null);
            $this->fail('admin only');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $row = $this->svc->emergencyUnlock($record, 1, $admin, 'Registrar deadline correction', null);

        $this->assertFalse($this->locked($record, 1));
        $this->assertSame('admin', $row->acting_as);
        $this->assertSame(Approval::TYPE_UNLOCK, $row->type);
        $this->assertSame(Approval::STATUS_APPROVED, $row->status);
        $this->assertSame('Registrar deadline correction', $row->reason);
    }

    public function test_reassigning_a_stranded_stage_changes_who_can_act(): void
    {
        $record = $this->makeRecord($this->teacher);
        $a = $this->svc->submit($record, 1, $this->teacher, null);
        $newAuh = User::factory()->create();
        $admin = $this->adminUser();

        $this->svc->reassign($a, 'auh', $newAuh, $admin);

        $this->assertSame($newAuh->id, (int) $a->fresh()->auh_user_id);
        $this->assertSame('auh', $this->svc->actingStage($a->fresh(), $newAuh));
        $this->assertNull($this->svc->actingStage($a->fresh(), $this->auh));
    }
}
```

- [ ] **Step 2: Run — expect FAIL.**

- [ ] **Step 3: Implement (add to the service)**

```php
public function requestUnlock(ClassRecord $record, int $quarter, User $user, string $reason, ?string $pin): Approval
{
    abort_unless(in_array((int) $user->id, $record->allTeacherIds(), true) || $this->isAdmin($user), 403, 'Only a teacher on this record can request an unlock.');
    abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
    abort_if(trim($reason) === '', 422, 'Please give the reason for unlocking.');

    $latest = $this->latestSubmission($record, $quarter);
    abort_unless($latest && $latest->status === Approval::STATUS_APPROVED, 422, 'Only an approved quarter can be unlocked.');
    abort_if(Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->open()->exists(), 422, 'An approval is already open for this quarter.');

    $this->signatures->assertSigningPin($user, $pin);

    $route = $this->resolveRoute($record);
    $cascade = array_merge([$quarter], ClassRecordQuarter::where('class_record_id', $record->id)
        ->where('quarter', '>', $quarter)->where('is_locked', true)->orderBy('quarter')->pluck('quarter')->map(fn ($q) => (int) $q)->all());

    $row = Approval::create([
        'class_record_id' => $record->id,
        'class_record_quarter_id' => $latest->class_record_quarter_id,
        'quarter' => $quarter,
        'type' => Approval::TYPE_UNLOCK,
        'cycle' => $latest->cycle,
        'status' => $this->firstStatus($route),
        'requested_by_id' => $user->id,
        'requested_at' => now(),
        'reason' => trim($reason),
        'auh_user_id' => $route['auh_user_id'],
        'acidaa_user_id' => $route['acidaa_user_id'],
        'cascade_quarters' => $cascade,
        'content_hash' => $this->contentHash($record, $quarter),
    ]);

    $this->sign($row, $user, self::STAGE_TEACHER);
    $this->notifier->handoff($row);

    return $row;
}

/** Reopen the listed quarters; any in-review submission in them is cancelled. */
private function applyUnlock(ClassRecord $record, array $quarters, int $origin): void
{
    foreach ($quarters as $q) {
        Approval::where('class_record_id', $record->id)->where('quarter', $q)
            ->where('type', Approval::TYPE_SUBMISSION)->open()
            ->update(['status' => Approval::STATUS_CANCELLED, 'reason' => "Reopened by an unlock of Q{$origin}"]);
        $this->setLock($record, (int) $q, false);
    }
    $this->syncRecordStatus($record);
}

public function emergencyUnlock(ClassRecord $record, int $quarter, User $admin, string $reason, ?string $pin): Approval
{
    abort_unless($this->isAdmin($admin), 403, 'Only an administrator can force an unlock.');
    abort_unless($record->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
    abort_if(trim($reason) === '', 422, 'A reason is required for an emergency unlock.');
    $q = ClassRecordQuarter::where('class_record_id', $record->id)->where('quarter', $quarter)->first();
    abort_unless($q && $q->is_locked, 422, 'This quarter is not locked.');
    $this->signatures->assertSigningPin($admin, $pin);

    $cascade = array_merge([$quarter], ClassRecordQuarter::where('class_record_id', $record->id)
        ->where('quarter', '>', $quarter)->where('is_locked', true)->orderBy('quarter')->pluck('quarter')->map(fn ($x) => (int) $x)->all());
    $cycle = (int) (Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->where('type', Approval::TYPE_SUBMISSION)->max('cycle') ?: 1);
    // an emergency unlock may repeat on the same cycle after a resubmission only if the unique key allows it:
    $cycle = max($cycle, 1);
    while (Approval::where('class_record_id', $record->id)->where('quarter', $quarter)->where('type', Approval::TYPE_UNLOCK)->where('cycle', $cycle)->exists()) {
        $cycle++;       // keep the audit row unique; cycle is informational for unlock rows
    }

    $row = Approval::create([
        'class_record_id' => $record->id, 'class_record_quarter_id' => $q->id, 'quarter' => $quarter,
        'type' => Approval::TYPE_UNLOCK, 'cycle' => $cycle, 'status' => Approval::STATUS_APPROVED,
        'requested_by_id' => $admin->id, 'requested_at' => now(), 'reason' => trim($reason),
        'cid_by_id' => $admin->id, 'cid_at' => now(), 'acting_as' => 'admin',
        'cascade_quarters' => $cascade, 'content_hash' => $this->contentHash($record, $quarter),
    ]);
    $this->sign($row, $admin, self::STAGE_CID, ['acting_as' => 'admin', 'emergency' => true]);
    $this->applyUnlock($record, $cascade, $quarter);
    $this->notifier->unlockDecided($row);

    return $row;
}

public function reassign(Approval $a, string $stage, User $newApprover, User $admin): void
{
    abort_unless($this->isAdmin($admin), 403, 'Only an administrator can reassign an approver.');
    abort_unless($a->isOpen(), 422, 'This approval is no longer open.');
    abort_unless(in_array($stage, ['auh', 'acidaa'], true), 422, 'Invalid stage.');
    $a->update($stage === 'auh' ? ['auh_user_id' => $newApprover->id] : ['acidaa_user_id' => $newApprover->id]);
    logger()->info('Class record approval reassigned', ['approval_id' => $a->id, 'stage' => $stage, 'to' => $newApprover->id, 'by' => $admin->id]);
    $this->notifier->handoff($a->fresh());
}
```

Extend `finalize()`:

```php
private function finalize(Approval $a): void
{
    if ($a->type === Approval::TYPE_UNLOCK) {
        $this->applyUnlock($a->classRecord, $a->cascade_quarters ?: [$a->quarter], $a->quarter);
        $this->notifier->unlockDecided($a);

        return;
    }
    $this->syncRecordStatus($a->classRecord);
    $this->notifier->approved($a);
}
```

And make `returnToTeacher()` call `$this->notifier->unlockDecided($a)` (instead of `returned`) when `$a->type === Approval::TYPE_UNLOCK` (status `returned` → "unlock declined" path):

```php
$a->type === Approval::TYPE_UNLOCK ? $this->notifier->unlockDecided($a->setAttribute('cid_by_id', $a->cid_by_id)) : $this->notifier->returned($a, $user);
```
(and in the notifier `unlockDecided`, treat `status=returned` as declined — the existing `$verb` logic already does.)

- [ ] **Step 4: Run `--filter=QuarterApproval` — expect PASS.**
- [ ] **Step 5: Commit** (`feat(class-record): unlock requests with cascade, admin emergency unlock and reassignment`).

---

### Task 5: HTTP layer — controller, routes, page props, legacy endpoints

**Files:**
- Create: `app/Http/Controllers/ClassRecord/ClassRecordQuarterApprovalController.php`
- Modify: `routes/web.php` (class-record group near line 2839–2849)
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordPageController.php` (`signoff` prop → add `panel`)
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordController.php` (legacy `submit`, `check`, `checkAsUnitHead`, `checkAsAcidaa`)
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordQuarterController.php` (`lock`, `unlock`)
- Modify: `app/Services/ClassRecord/QuarterApprovalService.php` (add `panel()`)
- Test: `tests/Feature/ClassRecord/QuarterApprovalHttpTest.php`; update `tests/Feature/ClassRecord/ClassRecordSignoffTest.php`

**Interfaces:**
- Produces named routes (all POST JSON unless noted), middleware = the existing class-record group:
  - `class-records.quarters.approval.submit` → `POST /class-records/{classRecord}/quarters/{q}/approval/submit`
  - `class-records.quarters.approval.approve` → `POST /class-record-approvals/{approval}/approve`
  - `class-records.quarters.approval.return` → `POST /class-record-approvals/{approval}/return` (`reason`)
  - `class-records.quarters.approval.cancel` → `POST /class-record-approvals/{approval}/cancel`
  - `class-records.quarters.approval.request-unlock` → `POST /class-records/{classRecord}/quarters/{q}/approval/request-unlock` (`reason`, `pin`)
  - `class-records.quarters.approval.emergency-unlock` → `POST /class-records/{classRecord}/quarters/{q}/approval/emergency-unlock` (`reason`, `pin`)
  - `class-records.quarters.approval.reassign` → `POST /class-record-approvals/{approval}/reassign` (`stage`, `user_id`)
- `QuarterApprovalService::panel(ClassRecord $record, User $user): array` with shape:

```php
[
  'has_pin' => bool,
  'quarters' => [ // keyed 1..4
    1 => [
      'quarter' => 1,
      'state' => 'draft|awaiting_auh|awaiting_acidaa|awaiting_cid|approved|returned|unlock_pending|reopened',
      'cycle' => ?int,
      'is_locked' => bool,
      'opens_on' => ?string,            // Y-m-d, null = not gated
      'can_submit' => bool,             // teacher/admin, current SY, unlocked, no open row, today >= opens_on
      'submit_blocked_reason' => ?string,
      'can_request_unlock' => bool,
      'can_emergency_unlock' => bool,
      'can_cancel' => bool,
      'acting_stage' => ?string,        // 'auh'|'acidaa'|'cid' for the viewer on the open row
      'open_approval_id' => ?int,
      'returned_reason' => ?string,
      'unlock' => ?['id'=>int,'reason'=>string,'cascade'=>int[],'status'=>string],
      'timeline' => [ ['key'=>'teacher|auh|acidaa|cid','label'=>string,'position'=>string,'name'=>?string,'at'=>?string(ISO),'state'=>'done|current|pending|skipped','note'=>?string,'verify_token'=>?string] ],
      'history' => [ ['cycle'=>int,'type'=>string,'status'=>string,'at'=>?string,'reason'=>?string] ],
    ], ...
  ],
]
```

- [ ] **Step 1: Write failing HTTP tests**

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalHttpTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_full_http_flow(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))
            ->assertOk()->assertJsonPath('approval.status', 'awaiting_auh');
        $a = Approval::first();

        $this->actingAs($cid)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertForbidden();
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.quarters.approval.approve', $a->id))->assertOk();

        $this->assertSame('approved', $a->fresh()->status);
    }

    public function test_return_requires_reason_and_unlock_request_endpoint(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();
        $a = Approval::first();

        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.return', $a->id), [])->assertStatus(422);
        $this->actingAs($auh)->postJson(route('class-records.quarters.approval.return', $a->id), ['reason' => 'Incomplete'])->assertOk();
        $this->assertSame('returned', $a->fresh()->status);
    }

    public function test_wrong_pin_is_a_422_with_pin_error(): void
    {
        $teacher = User::factory()->create();
        $teacher->forceFill(['signature_pin' => '123456'])->save();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher->fresh())->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]), ['pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
    }

    public function test_page_receives_the_panel_prop(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->get(route('class-records.page.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('panel.quarters.1.state')->where('panel.quarters.1.state', 'draft')
                ->where('panel.quarters.1.can_submit', true));
    }

    public function test_old_manual_lock_endpoint_is_gone_and_unlock_is_admin_emergency_only(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record, 1);

        $this->actingAs($teacher)->postJson(route('class-records.quarters.lock', [$record->id, 1]))->assertStatus(410);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.unlock', [$record->id, 1]))->assertForbidden();
    }

    public function test_legacy_submit_endpoint_tells_the_client_to_refresh(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertStatus(410);
    }

    public function test_legacy_check_endpoints_act_on_the_single_open_approval(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher);
        $this->actingAs($teacher)->postJson(route('class-records.quarters.approval.submit', [$record->id, 1]))->assertOk();

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->assertNotNull(Approval::first()->auh_at);
    }
}
```

- [ ] **Step 2: Run — expect FAIL.**

- [ ] **Step 3: Controller**

```php
<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ClassRecordQuarterApprovalController extends Controller
{
    public function __construct(private readonly QuarterApprovalService $approvals) {}

    private function out(string $message, ?ClassRecordQuarterApproval $a = null): JsonResponse
    {
        return response()->json(['message' => $message, 'approval' => $a?->fresh()]);
    }

    public function submit(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $request->validate(['pin' => 'nullable|string']);
        $a = $this->approvals->submit($classRecord, $q, Auth::user(), $request->input('pin'));

        return $this->out("Quarter {$q} submitted for approval and locked.", $a);
    }

    public function approve(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $request->validate(['pin' => 'nullable|string']);
        $this->approvals->approve($approval, Auth::user(), $request->input('pin'));

        return $this->out('Signed. '.($approval->fresh()->status === 'approved' ? 'Approval complete.' : 'Forwarded to the next approver.'), $approval);
    }

    public function return(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000']);
        $this->approvals->returnToTeacher($approval, Auth::user(), $data['reason']);

        return $this->out('Returned to the teacher.', $approval);
    }

    public function cancel(ClassRecordQuarterApproval $approval): JsonResponse
    {
        $this->approvals->cancel($approval, Auth::user());

        return $this->out('Withdrawn.', $approval);
    }

    public function requestUnlock(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000', 'pin' => 'nullable|string']);
        $a = $this->approvals->requestUnlock($classRecord, $q, Auth::user(), $data['reason'], $data['pin'] ?? null);

        return $this->out("Unlock request for Quarter {$q} filed.", $a);
    }

    public function emergencyUnlock(Request $request, ClassRecord $classRecord, int $q): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:1|max:1000', 'pin' => 'nullable|string']);
        $a = $this->approvals->emergencyUnlock($classRecord, $q, Auth::user(), $data['reason'], $data['pin'] ?? null);

        return $this->out("Quarter {$q} unlocked.", $a);
    }

    public function reassign(Request $request, ClassRecordQuarterApproval $approval): JsonResponse
    {
        $data = $request->validate(['stage' => 'required|in:auh,acidaa', 'user_id' => 'required|integer|exists:users,id']);
        $this->approvals->reassign($approval, $data['stage'], User::findOrFail($data['user_id']), Auth::user());

        return $this->out('Approver reassigned.', $approval);
    }
}
```

Routes (in the same auth group as the other class-record routes, after the `check-acidaa` line ~2842):

```php
Route::post('/class-records/{classRecord}/quarters/{q}/approval/submit', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'submit'])->name('class-records.quarters.approval.submit');
Route::post('/class-records/{classRecord}/quarters/{q}/approval/request-unlock', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'requestUnlock'])->name('class-records.quarters.approval.request-unlock');
Route::post('/class-records/{classRecord}/quarters/{q}/approval/emergency-unlock', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'emergencyUnlock'])->name('class-records.quarters.approval.emergency-unlock');
Route::post('/class-record-approvals/{approval}/approve', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'approve'])->name('class-records.quarters.approval.approve');
Route::post('/class-record-approvals/{approval}/return', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'return'])->name('class-records.quarters.approval.return');
Route::post('/class-record-approvals/{approval}/cancel', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'cancel'])->name('class-records.quarters.approval.cancel');
Route::post('/class-record-approvals/{approval}/reassign', [\App\Http\Controllers\ClassRecord\ClassRecordQuarterApprovalController::class, 'reassign'])->name('class-records.quarters.approval.reassign');
```
Route-model binding: `{approval}` must resolve `ClassRecordQuarterApproval` — add `Route::model('approval', \App\Models\ClassRecord\ClassRecordQuarterApproval::class);` in `app/Providers/RouteServiceProvider` if present, else rely on implicit binding by type-hinted parameter name `$approval` (implicit binding works because the controller type-hints `ClassRecordQuarterApproval $approval`).

- [ ] **Step 4: `panel()` in the service**

```php
public function panel(ClassRecord $record, User $user): array
{
    $isTeacher = in_array((int) $user->id, $record->allTeacherIds(), true) || $this->isAdmin($user);
    $quarters = ClassRecordQuarter::where('class_record_id', $record->id)->get()->keyBy('quarter');
    $rows = Approval::where('class_record_id', $record->id)->with(['requestedBy', 'auhUser', 'acidaaUser', 'auhBy', 'acidaaBy', 'cidBy'])
        ->orderBy('cycle')->get();
    $sigs = \App\Models\DigitalSignature::where('signable_type', Approval::class)
        ->whereIn('signable_id', $rows->pluck('id'))->get()->groupBy('signable_id');
    $out = [];

    foreach ([1, 2, 3, 4] as $q) {
        $qRows = $rows->where('quarter', $q);
        $sub = $qRows->where('type', Approval::TYPE_SUBMISSION)->sortByDesc('cycle')->first();
        $unlock = $qRows->where('type', Approval::TYPE_UNLOCK)->sortByDesc('id')->first();
        $openUnlock = $unlock && $unlock->isOpen() ? $unlock : null;
        $locked = (bool) ($quarters[$q]->is_locked ?? false);
        $open = $qRows->first(fn ($r) => $r->isOpen());
        $opens = $this->submitOpensOn($record, $q);

        $state = match (true) {
            $openUnlock !== null => 'unlock_pending',
            $sub && $sub->isOpen() => $sub->status,
            $sub && $sub->status === Approval::STATUS_APPROVED && $locked => 'approved',
            $sub && $sub->status === Approval::STATUS_APPROVED => 'reopened',
            $sub && $sub->status === Approval::STATUS_RETURNED => 'returned',
            default => 'draft',
        };

        $blocked = match (true) {
            ! $isTeacher => 'Only the teacher can submit.',
            ! $record->isCurrentSchoolYear() => 'Past school year — read-only.',
            $locked || $open !== null => 'Already submitted or locked.',
            $opens && now()->startOfDay()->lt($opens) => 'Opens on '.$opens->format('F j, Y').'.',
            default => null,
        };

        $show = $open ?? $sub;
        $out[$q] = [
            'quarter' => $q,
            'state' => $state,
            'cycle' => $sub?->cycle,
            'is_locked' => $locked,
            'opens_on' => $opens?->toDateString(),
            'can_submit' => $blocked === null,
            'submit_blocked_reason' => $blocked,
            'can_request_unlock' => $isTeacher && $state === 'approved' && $open === null && $record->isCurrentSchoolYear(),
            'can_emergency_unlock' => $this->isAdmin($user) && $locked && $record->isCurrentSchoolYear(),
            'can_cancel' => $open !== null && $open->status === Approval::STATUS_AWAITING_AUH && $open->auh_by_id === null
                && ((int) $open->requested_by_id === (int) $user->id || $this->isAdmin($user)),
            'acting_stage' => $open ? $this->actingStage($open, $user) : null,
            'open_approval_id' => $open?->id,
            'returned_reason' => $state === 'returned' ? $sub->reason : null,
            'unlock' => $openUnlock ? ['id' => $openUnlock->id, 'reason' => $openUnlock->reason, 'cascade' => $openUnlock->cascade_quarters ?? [], 'status' => $openUnlock->status] : null,
            'timeline' => $show ? $this->timeline($show, $sigs->get($show->id, collect())) : [],
            'history' => $qRows->sortByDesc('id')->values()->map(fn ($r) => [
                'cycle' => $r->cycle, 'type' => $r->type, 'status' => $r->status,
                'at' => ($r->cid_at ?? $r->requested_at)?->toISOString(), 'reason' => $r->reason,
            ])->all(),
        ];
    }

    return ['has_pin' => ! empty($user->signature_pin), 'quarters' => $out];
}

private function timeline(Approval $a, $sigs): array
{
    $token = fn (string $stage) => optional($sigs->first(fn ($s) => ($s->metadata['stage'] ?? null) === $stage))->verification_token;
    $stageState = function (bool $required, $done, string $status) {
        if (! $required) return 'skipped';
        if ($done) return 'done';
        return $status === 'current' ? 'current' : 'pending';
    };
    $cur = $a->status;

    return [
        ['key' => 'teacher', 'label' => 'Submitted by', 'position' => 'Subject Teacher', 'name' => $a->requestedBy?->name,
            'at' => $a->requested_at?->toISOString(), 'state' => 'done', 'note' => null, 'verify_token' => $token(self::STAGE_TEACHER)],
        ['key' => 'auh', 'label' => 'Checked by', 'position' => $this->resolver->auhPosition($a->classRecord),
            'name' => ($a->auhBy ?? $a->auhUser)?->name, 'at' => $a->auh_at?->toISOString(),
            'state' => $stageState(true, $a->auh_at, $cur === Approval::STATUS_AWAITING_AUH ? 'current' : 'pending'),
            'note' => $a->auh_user_id ? null : 'No approver assigned', 'verify_token' => $token(self::STAGE_AUH)],
        ['key' => 'acidaa', 'label' => 'Checked by', 'position' => 'Assistant CID Chief for Academic Affairs',
            'name' => ($a->acidaaBy ?? $a->acidaaUser)?->name, 'at' => $a->acidaa_at?->toISOString(),
            'state' => $stageState($a->acidaa_user_id !== null || $a->acidaa_at !== null, $a->acidaa_at, $cur === Approval::STATUS_AWAITING_ACIDAA ? 'current' : 'pending'),
            'note' => $a->acidaa_user_id === null && $a->acidaa_at === null ? 'Not required' : null, 'verify_token' => $token(self::STAGE_ACIDAA)],
        ['key' => 'cid', 'label' => 'Approved by', 'position' => 'Curriculum and Instruction Division Chief',
            'name' => $a->cidBy?->name, 'at' => $a->cid_at?->toISOString(),
            'state' => $stageState(true, $a->cid_at, $cur === Approval::STATUS_AWAITING_CID ? 'current' : 'pending'),
            'note' => null, 'verify_token' => $token(self::STAGE_CID)],
    ];
}
```

- [ ] **Step 5: Wire page props, legacy endpoints, lock/unlock**

In `ClassRecordPageController::show`: add `'panel' => app(QuarterApprovalService::class)->panel($classRecord, $user),` next to `'signoff'` (keep `signoff` for one release; remove in Task 9 when Show.vue stops reading it).

In `ClassRecordController`:
```php
public function submit(Request $request, ClassRecord $classRecord): JsonResponse
{
    return response()->json(['message' => 'Class records are now submitted per quarter. Please refresh the page.'], 410);
}
// checkAsUnitHead / checkAsAcidaa / check: resolve the record's single open submission and delegate
private function legacyApprove(Request $request, ClassRecord $classRecord): JsonResponse
{
    $open = \App\Models\ClassRecord\ClassRecordQuarterApproval::where('class_record_id', $classRecord->id)->open()->get();
    abort_if($open->count() !== 1, 410, 'Class records are now approved per quarter. Please refresh the page.');
    $request->validate(['pin' => 'nullable|string']);
    app(\App\Services\ClassRecord\QuarterApprovalService::class)->approve($open->first(), Auth::user(), $request->input('pin'));

    return response()->json(['message' => 'Signed.']);
}
```
Make `checkAsUnitHead`, `checkAsAcidaa` and `check` each `return $this->legacyApprove($request, $classRecord);` (delete their old bodies, the helper notify methods `notifyUnitHead/notifyAcidaa/notifyCidChiefs` stay only if still referenced; remove if unused).

In `ClassRecordQuarterController`: `lock()` body → `return response()->json(['message' => 'Quarters now lock automatically when submitted for approval.'], 410);`; `unlock()` stays admin-only (`abort_unless($this->isAdmin(), 403, …)`) but its body is replaced with a call to `QuarterApprovalService::emergencyUnlock($classRecord, $q, Auth::user(), request('reason', ''), request('pin'))` returning its message.

- [ ] **Step 6: Update `ClassRecordSignoffTest`.** Tests asserting record-level `submitted_at/auh_checked_at` columns on the old endpoints are obsolete: rewrite each to the new flow (copy the scenarios into `QuarterApprovalChainTest` where not already covered) and delete the ones that only exercised the removed behaviour. Keep `ClassRecordFooterTest` untouched until Task 16.
- [ ] **Step 7: Run `--filter=ClassRecord` — everything new passes; only the known 5 WAT failures remain.**
- [ ] **Step 8: Commit** (`feat(class-record): quarter approval endpoints, panel props, legacy endpoint shims`).

---

### Task 6: Close the remaining lock gaps

**Files:**
- Modify: `app/Services/Learn/ClassRecordPushService.php`, `app/Http/Controllers/ClassRecord/ClassRecordAssessmentController.php` (`approveDeletionRequest` ~L1295–1330), `app/Http/Controllers/ClassRecord/ClassRecordController.php` (`update()` L634), `app/Models/ClassRecord/ClassRecord.php` (`canChangeGradingOption` L96), `app/Services/ClassRecord/WatRuleService.php` (any score/assessment write), `app/Http/Controllers/ClassRecord/ClassRecordStudentController.php` (any write not already guarded)
- Test: `tests/Feature/ClassRecord/QuarterLockEnforcementTest.php`

**Interfaces:**
- Produces: `ClassRecordQuarter::assertEditable()`? — no new class. Use the existing pattern `abort_if($quarter->is_locked, 403, 'Quarter is locked.')` in each write path; add helper on the model for the push service: `ClassRecordQuarter::isEditable(): bool` (`return ! $this->is_locked;`).

Findings from exploration: Score, Assessment (upsert/plot/copy/apply/delete), Student (upsert/import/transfer), Attendance, ILA and grading-option writes **already** check `is_locked`. Still unguarded: **`ClassRecordPushService`** (Learn quiz/assignment/discussion → writes `ClassRecordScore`), **`approveDeletionRequest`** (deletes an assessment), `ClassRecordController::update` (blocks only on `status==='submitted'`), `ClassRecord::canChangeGradingOption`, and WAT writes. Audit each by grep (`ClassRecordScore::`, `->delete()`, `updateOrCreate` in `app/Services/ClassRecord/WatRuleService.php`, `WeeklyAssessmentTrackerController`) and guard every one that mutates a quarter's data.

- [ ] **Step 1: Failing tests** — a data-driven test hits each write route/service on a locked quarter and expects refusal:

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterLockEnforcementTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function lockedWorld(): array
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record, 1);
        $quarter->update(['is_locked' => true, 'locked_at' => now()]);

        return [$teacher, $record, $quarter];
    }

    public function test_every_quarter_write_route_refuses_a_locked_quarter(): void
    {
        [$teacher, $record] = $this->lockedWorld();
        $routes = [
            ['post', route('class-records.scores.upsert', [$record->id, 1]), ['scores' => []]],
            ['post', route('class-records.assessments.upsert', [$record->id, 1]), ['assessments' => []]],
            ['post', route('class-records.assessments.plot', [$record->id, 1]), []],
            ['post', route('class-records.students.upsert', [$record->id, 1]), ['students' => []]],
            ['post', route('class-records.students.import', [$record->id, 1]), ['rows' => []]],
            ['post', route('class-records.attendance.store-dates', [$record->id, 1]), ['dates' => []]],
            ['post', route('class-records.attendance.upsert', [$record->id, 1]), ['records' => []]],
            ['post', route('class-records.ila.store-date', [$record->id, 1]), []],
            ['put', route('class-records.quarters.grading-option', [$record->id, 1]), ['grading_option_id' => $this->option->id]],
        ];

        foreach ($routes as [$verb, $url, $payload]) {
            $res = $this->actingAs($teacher)->{$verb.'Json'}($url, $payload);
            $this->assertContains($res->getStatusCode(), [403, 422], "$verb $url returned {$res->getStatusCode()} on a locked quarter");
            $this->assertStringContainsStringIgnoringCase('lock', (string) $res->getContent(), "$verb $url did not mention the lock");
        }
    }

    public function test_learn_push_into_a_locked_quarter_is_refused(): void
    {
        // Build an assessment in the locked quarter and call ClassRecordPushService::push…()
        // with the same arguments ClassRecordPushService's existing tests use (see
        // tests/Feature/Learn/*ClassRecordPush*Test.php) and assert it throws / returns 403.
        $this->markTestIncomplete('Fill from the existing Learn push test fixtures during implementation — this scenario MUST be asserted, not skipped.');
    }

    public function test_approved_deletion_request_cannot_delete_from_a_locked_quarter(): void
    {
        [$teacher, $record, $quarter] = $this->lockedWorld();
        $acidaa = $this->makeAcidaa();
        $assessment = ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'title' => 'Quiz 1', 'assessment_number' => 1, 'max_score' => 10, 'is_graded' => true,
        ]);
        $req = \App\Models\ClassRecord\ClassRecordAssessmentDeletionRequest::create([
            'class_record_assessment_id' => $assessment->id, 'class_record_quarter_id' => $quarter->id,
            'title' => 'Quiz 1', 'requested_by_id' => $teacher->id, 'reason' => 'x', 'status' => 'pending',
        ]);

        $this->actingAs($acidaa)->postJson(route('approvals.approve', ['type' => 'assessment_deletion_requests', 'id' => $req->id]))
            ->assertStatus(422);
        $this->assertNotNull(ClassRecordAssessment::find($assessment->id));
    }

    public function test_record_meta_edit_no_longer_depends_on_record_level_status(): void
    {
        [$teacher, $record] = $this->lockedWorld();
        $record->update(['status' => 'submitted']);

        // Editing a record's name/category while only ONE quarter is in review must still be allowed.
        $this->actingAs($teacher)->putJson(route('class-records.update', $record->id), ['category_label' => 'Ongoing'])->assertOk();
    }
}
```

The `markTestIncomplete` placeholder is a hard instruction to the implementer: open `tests/Feature/Learn/` for the existing `ClassRecordPushService` tests, copy their fixture setup, and replace it with a real assertion **before** this task is complete.

- [ ] **Step 2: Run — expect FAIL** (push, deletion approval, update).
- [ ] **Step 3: Implement guards**
  - `ClassRecordPushService` (both the single and bulk push entry points around L47–L100): after loading `$assessment->quarter`, `abort_if($assessment->quarter->is_locked, 403, 'Quarter is locked.');`
  - `approveDeletionRequest` (before the `$assessment->delete()` at ~L1306/1311): load the quarter and `abort_if($quarter->is_locked, 422, 'Quarter is locked. Unlock it before deleting this assessment.');`
  - `ClassRecordController::update`: remove the `status === 'submitted'` abort; metadata (name/category) is not quarter data. If the update changes `grading_option_id`/`section_id`/`subject_id`, keep the existing `canChangeGradingOption` guard.
  - `ClassRecord::canChangeGradingOption`: replace `if ($this->status === 'submitted' && ! $isAdmin) return false;` with `if ($this->quarters()->where('is_locked', true)->exists() && ! $isAdmin) return false;` (add `quarters()` relation if absent — `hasMany(ClassRecordQuarter::class)`).
  - WAT: apply the same `is_locked` abort on every method that creates/updates/deletes `ClassRecordAssessment`/`ClassRecordScore` (grep result decides; list them in the commit message).
- [ ] **Step 4: Run `--filter=QuarterLockEnforcementTest` — PASS** (incl. the real Learn push assertion).
- [ ] **Step 5: Commit** (`fix(class-record): locked quarters reject Learn pushes, approved deletions and meta edits`).

---

### Task 7: Legacy backfill command

**Files:**
- Create: `app/Console/Commands/ClassRecord/BackfillQuarterApprovals.php`
- Test: `tests/Feature/ClassRecord/QuarterApprovalBackfillTest.php`

**Interfaces:**
- Produces: artisan `class-records:backfill-quarter-approvals {--dry-run}`; idempotent (skips a record that already has a `legacy_record_signoff` row).

Rule (spec §7 / D2): for every non-archived `class_records` row with `status='submitted'` (any school year? — current SY only, since past-SY records are read-only history; **include only `school_year_id` of the current SY**): create a Q1 `submission` cycle-1 row, `legacy_record_signoff=true`, `requested_by_id=teacher_id`, `requested_at=submitted_at`, `auh_by_id/auh_at` from `auh_checked_*`, `acidaa_by_id/acidaa_at` from `acidaa_checked_*`, status by the legacy stage (`submitted` + no AUH → `awaiting_auh`; AUH done and ACIDAA stage required but undone → `awaiting_acidaa`; else `awaiting_cid`), approvers snapshotted via `resolveRoute` (but if `auh_checked_by_id` is set use it as `auh_user_id`; same for ACIDAA); `content_hash = contentHash(record, 1)`; ensure the Q1 `class_record_quarters` row exists and set `is_locked=true`. Attach nothing to `digital_signatures` (legacy ones stay on `ClassRecord`; the footer falls back to them — Task 16).

- [ ] **Step 1: Failing tests** — a submitted record with no AUH check → `awaiting_auh`; with AUH check + ACIDAA seated → `awaiting_acidaa`; with AUH check and no ACIDAA → `awaiting_cid`; Q1 locked; Q2–Q4 untouched; draft records untouched; archived untouched; running twice creates one row; `--dry-run` writes nothing and prints counts per stage.

```php
public function test_backfill_maps_each_legacy_stage_and_is_idempotent(): void
{
    $t1 = User::factory()->create(); $auh1 = $this->unitHeadFor($t1);
    $r1 = $this->makeRecord($t1, status: 'submitted');            // stage 1: waiting for AUH
    $r1->update(['submitted_at' => now()->subDay()]);

    $t2 = User::factory()->create(); $auh2 = $this->unitHeadFor($t2); $this->makeAcidaa();
    $r2 = $this->makeRecord($t2, status: 'submitted');
    $r2->update(['submitted_at' => now()->subDay(), 'auh_checked_at' => now(), 'auh_checked_by_id' => $auh2->id]);

    $draft = $this->makeRecord(User::factory()->create());

    $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);
    $this->artisan('class-records:backfill-quarter-approvals')->assertExitCode(0);   // idempotent

    $this->assertSame(2, Approval::count());
    $this->assertSame('awaiting_auh', Approval::where('class_record_id', $r1->id)->value('status'));
    $this->assertSame('awaiting_acidaa', Approval::where('class_record_id', $r2->id)->value('status'));
    $this->assertSame(0, Approval::where('class_record_id', $draft->id)->count());
    $this->assertTrue((bool) ClassRecordQuarter::where('class_record_id', $r1->id)->where('quarter', 1)->value('is_locked'));
    $this->assertTrue(Approval::where('class_record_id', $r1->id)->value('legacy_record_signoff'));
}
```

- [ ] **Step 2–4:** implement the command (chunk by 100, `DB::transaction` per record, `--dry-run` prints `stage => count` table and returns before any write), run `--filter=QuarterApprovalBackfillTest` to PASS.
- [ ] **Step 5: Commit** (`feat(class-record): backfill legacy submitted records into Q1 approvals`).

> **Do not run this against prod.** Provide the user the command (`php /var/www/artisan class-records:backfill-quarter-approvals --dry-run` via ECS exec) and wait for their go-ahead after deploy.

---

# PHASE 2 — Record-page UX

> Before writing any Vue in Tasks 8–10, invoke the `frontend-design:frontend-design` skill for the visual pass, honouring the UI rules in Global Constraints. Verify visually with the repo's "UI preview without login" method (Vite preview + stub layout) — never forge a session.

### Task 8: Composable + presentational components

**Files:**
- Create: `resources/js/Composables/useQuarterApproval.js`, `QuarterStatusChip.vue`, `QuarterStatusStrip.vue`, `ApprovalTimeline.vue` (under `resources/js/Pages/ClassRecord/components/`)
- Test: `tests/js/` — add a vitest/jest case only if the repo already runs JS tests (check `tests/js` runner in `package.json`); otherwise verify in-browser in Task 9.

**Interfaces:**
- `useQuarterApproval(classRecordId)` returns `{ submit(q, pin), approve(id, pin), returnTo(id, reason), cancel(id), requestUnlock(q, reason, pin), emergencyUnlock(q, reason, pin), busy, error }` — **must return refs** (not plain values). Each action POSTs JSON via `axios` to the routes in Task 5, shows errors with the existing `showError(err, { fallback })` helper used by `Show.vue`, and on success calls `router.reload({ only: ['panel', 'classRecord'] })`. A 422 `pin` error is surfaced as `error.value = 'The digital signature PIN is incorrect.'` so the modal can stay open.
- `QuarterStatusChip` props: `state` (string from `panel.quarters[n].state`) → label/colour map: `draft` slate "Draft", `awaiting_auh|awaiting_acidaa|awaiting_cid` amber "In review", `approved` emerald "Approved · Locked" with `LockClosedIcon`, `returned` rose "Returned", `unlock_pending` amber "Unlock requested", `reopened` indigo "Reopened".
- `QuarterStatusStrip` props: `quarters` (panel.quarters), `modelValue` (active quarter, emits `update:modelValue`).
- `ApprovalTimeline` props: `steps` (timeline array), `compact` (bool). Renders a vertical list: circle (done = check, current = pulsing ring only via Tailwind `animate-pulse` on the ring, pending = hollow, skipped = dashed), name, position, `toLocaleDateString('en-PH', …)` time, and a "Verified signature" link using `route('document.verify.signature', token)` — **look up the actual verify route name** with `grep -n "verify" routes/web.php` / the `document.verify.doc` controller (Task 16) and use it; if none is token-based, link to `route('document.verify.doc', {type:'class-record-quarter', id: approvalId})` once Task 16 adds it.

- [ ] **Steps:** build the four files; mount each in isolation in the stub-layout preview with fixture props covering all seven states and all four timeline step states; screenshot at desktop (≥1280) and 375px phone width; fix overflow. Commit (`feat(class-record): quarter status strip, chip and approval timeline components`).

### Task 9: Panel, modals and Show.vue integration

**Files:**
- Create: `QuarterApprovalPanel.vue`, `SubmitQuarterModal.vue`, `UnlockRequestModal.vue`, `ReturnReasonModal.vue`
- Modify: `resources/js/Pages/ClassRecord/Show.vue` (header block ~L1300–1320 where the status badge and "Submit" button live; the lock controls ~L1443–1465; the `unlockQuarter`/lock functions ~L1087–1110), `ClassRecordPageController` (drop the `signoff` prop)

**Behaviour to build (all data from `panel.quarters[activeQuarter]`):**
- `QuarterApprovalPanel` (placed directly under the quarter tabs): strip, current-quarter `ApprovalTimeline`, and one primary action by `state`:
  - `draft`/`reopened`/`returned` & `can_submit` → **Submit Q{n} for approval** (opens `SubmitQuarterModal`); if `!can_submit`, show `submit_blocked_reason` (e.g. "Opens on October 31, 2025") as muted helper text instead of a dead button.
  - in review & `can_cancel` → **Withdraw**.
  - `approved` & `can_request_unlock` → **Request unlock** (opens `UnlockRequestModal`); `can_emergency_unlock` → secondary **Emergency unlock (admin)** using the same modal with `mode="emergency"`.
  - `acting_stage` non-null (approver viewing) → sticky bottom bar: **Approve & sign** (PIN via the existing `DigitalSignaturePin` component) and **Return with reason** (`ReturnReasonModal`).
  - `returned_reason` → rose banner with the reason; `unlock_pending` → amber banner with the reason + cascade list; `approved` → locked banner.
- `SubmitQuarterModal`: shows readiness checks computed client-side from the already-loaded quarter data (count of students with empty scores, assessments with no scores, quarter has ≥1 assessment) as **warnings only**, quarter stats, the PIN field when `panel.has_pin` (reuse `DigitalSignaturePin` fields), Confirm → `submit(q, pin)`.
- `UnlockRequestModal`: required reason textarea (≥10 chars client-side hint), shows "These quarters will reopen together: Q1, Q2, Q3" computed from later quarters whose `is_locked` is true (server also computes; show the server's `unlock.cascade` once pending), PIN field, Confirm.
- Remove from `Show.vue`: the old `signoff`-driven buttons (submit / AUH / ACIDAA / CID check) and the manual lock/unlock controls + `lockQuarter/unlockQuarter` functions and their confirm dialogs. The score grid already reads `quarter.is_locked` for read-only styling — keep that; add a visible locked banner via the panel.
- Approver read-only access: unchanged (`ClassRecordMonitorScopeService::canView` extended in Task 11).

- [ ] **Steps:** implement; preview-screenshot every state at desktop and 375px; click through submit → approve → return → unlock modals against the dev server using seeded records (no real mail: dev mailer must be `log` — confirm `MAIL_MAILER` in the container `.env` before any manual run). Commit (`feat(class-record): quarter approval panel, submit and unlock modals on the record page`).

### Task 10: Records list pips

**Files:** Modify `ClassRecordController::index` (or `ClassRecordPageController::index`, whichever feeds `Index.vue`) to add `quarter_states` (`[1=>'approved',2=>'draft',…]`, computed by one grouped query — no N+1: load `quarterApprovals` for the page's record ids and the quarters' `is_locked`, derive state with the same rules as `panel()` via a small public `QuarterApprovalService::stateMap(Collection $records): array`), `resources/js/Pages/ClassRecord/Index.vue` (status cell at ~L88 and ~L124: replace the single status text with four `QuarterStatusChip`-style pips labelled Q1–Q4; the status filter at ~L58 becomes "Quarter state" filtering rows that have any quarter in that state).

- [ ] **Test:** `ClassRecordControllerTest` — index JSON includes `quarter_states` for each record and the query count does not grow with record count (assert with `DB::getQueryLog()` for 3 vs 30 records). Commit.

---

# PHASE 3 — Approval Inbox

### Task 11: Inbox types, scoping and read-only access

**Files:**
- Modify: `app/Services/ApprovalInboxService.php`, `app/Http/Controllers/ApprovalInboxController.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/Layouts/navigation.js`, `app/Services/ClassRecord/ClassRecordMonitorScopeService.php`
- Test: `tests/Feature/ClassRecord/QuarterApprovalInboxTest.php`

**Interfaces:**
- Produces: inbox types `class_record_quarters` and `class_record_unlock_requests` (strings), a shared Inertia prop `isClassRecordApprover` (bool, cached 60 s per user), `ClassRecordMonitorScopeService::canView` granting read access when the user is a snapshotted approver on any approval of the record or holds the CID Chief role with an open stage.

Edits (mirror the existing `assessment_deletion_requests` entries at the line numbers found in exploration):
1. `ApprovalInboxController::VALID_TYPES` (+2 types).
2. `resolveRecord` — add cases: `ClassRecordQuarterApproval::with('classRecord')->where('type','submission')->find($id)` / `where('type','unlock')`, `abort(404)` if missing.
3. `isApprover($user)` — add `|| $this->holdsClassRecordApproval($user)` where
```php
private function holdsClassRecordApproval($user): bool
{
    return $user->hasRole('CID Chief')
        || ClassRecordQuarterApproval::open()->where(fn ($q) => $q->where('auh_user_id', $user->id)->orWhere('acidaa_user_id', $user->id))->exists();
}
```
4. `authoriseApprove` — new cases:
```php
case 'class_record_quarters':
case 'class_record_unlock_requests':
    if (app(\App\Services\ClassRecord\QuarterApprovalService::class)->actingStage($record, $user) !== null) {
        break;
    }
    abort(403);
```
5. `checkPending` map: both types → `['awaiting_auh','awaiting_acidaa','awaiting_cid']`.
6. `delegateApprove`:
```php
case 'class_record_quarters':
case 'class_record_unlock_requests':
    app(\App\Services\ClassRecord\QuarterApprovalService::class)->approve($record, $user, $request->input('pin'));

    return back()->with('success', $record->fresh()->status === 'approved' ? 'Approved and signed.' : 'Signed and forwarded to the next approver.');
```
   (A wrong PIN throws `ValidationException` with key `pin`, which Inertia turns into the `errors.pin` the Inbox already handles.)
7. `delegateDecline`:
```php
case 'class_record_quarters':
case 'class_record_unlock_requests':
    app(\App\Services\ClassRecord\QuarterApprovalService::class)->returnToTeacher($record, $user, (string) $request->input('reason'));

    return back()->with('success', 'Returned to the teacher.');
```
8. `ApprovalInboxService::getPendingItems()` — new block (before HR Officer):
```php
// ── Class record quarters (AUH / ACIDAA / CID Chief) ────────────────────
$approvalsQuery = ClassRecordQuarterApproval::open()
    ->with(['classRecord.section', 'classRecord.teacher:id,name', 'requestedBy:id,name', 'auhUser:id,name', 'acidaaUser:id,name', 'auhBy:id,name', 'acidaaBy:id,name'])
    ->latest('id');
$svc = app(\App\Services\ClassRecord\QuarterApprovalService::class);
$mine = $approvalsQuery->get()->filter(fn ($a) => $isAdmin || $svc->actingStage($a, $user) !== null);
$this->addTab($tabs, 'class_record_quarters', 'Class Records for Check',
    $mine->where('type', 'submission')->map(fn ($a) => $this->normaliseClassRecordQuarter($a))->values()->all());
$this->addTab($tabs, 'class_record_unlock_requests', 'Unlock Requests',
    $mine->where('type', 'unlock')->map(fn ($a) => $this->normaliseClassRecordQuarter($a))->values()->all());
```
   `normaliseClassRecordQuarter(Approval $a)` returns the standard card (`id`, `type` = `class_record_quarters`|`class_record_unlock_requests`, `reference_no` = `"CR-{id} · Q{n}"`, `requester_name`, `filed_at`, `status` = human stage label, `summary` = `"{subject} — {section} · Q{n}"`, `view_url` = `route('class-records.page.show', …)`, `sections` = Quarter details + (for unlock) Reason + Quarters to reopen) **plus** two extra keys the Inbox UI renders in Task 12: `stats` (`enrolled`, `assessments`, `completeness_pct`, `class_average`, `at_risk`) from `QuarterApprovalService::quarterStats(ClassRecord $r, int $q): array` (add this method: count active `ClassRecordStudent` rows, assessments, scored cells ÷ (students × graded assessments), average of the computed quarter grade via `GradeComputationService` — read its public API first; if a cheap class average is not exposed, compute `class_average = null` and hide the tile rather than inventing a number) and `timeline` (reuse the private `timeline()` — make it public as `timelineFor(Approval $a)` that loads its own signatures), plus `overdue` (bool: stage pending > 5 days, from Task 14's helper — default `false` until then).
9. `HandleInertiaRequests`: add `'isClassRecordApprover'` closure cached 60 s: CID Chief role OR `ClassRecordQuarterApproval::open()->where(...)->exists()` for the user; `resources/js/Layouts/navigation.js`: find the `approvals.inbox` item and OR the new prop into its visibility condition (read how `isAUH` is consumed in `AdminLayout.vue` ~L46 and follow the same path).
10. `ClassRecordMonitorScopeService::canView`: after the existing `isAcidaaApprover` check add
```php
if (\App\Models\ClassRecord\ClassRecordQuarterApproval::where('class_record_id', $classRecord->id)
        ->where(fn ($q) => $q->where('auh_user_id', $user->id)->orWhere('acidaa_user_id', $user->id))->exists()
    || ($user->hasRole('CID Chief') && \App\Models\ClassRecord\ClassRecordQuarterApproval::where('class_record_id', $classRecord->id)->exists())) {
    return true;
}
```

- [ ] **Step 1: Failing tests** — AUH sees exactly their awaiting_auh items and not others'; ACIDAA only at their stage; CID Chief only at `awaiting_cid`; Administrator sees all; teacher sees none; `POST approvals/class_record_quarters/{id}/approve` with the right user returns a redirect with success and the row advances; wrong user → 403; already-acted row → 409; wrong PIN → session error `pin` and no state change; `decline` without a reason → validation error, with reason → returned; approver can open `class-records.page.show` read-only (200) while a stranger gets 403; badge count increments (`totalPendingCount`); unlock-type items appear in their own tab.
- [ ] **Steps 2–4:** implement edits 1–10 and run `--filter=QuarterApprovalInboxTest` plus the existing inbox tests (`--filter=Approval`) to PASS. Commit (`feat(approvals): class record quarter approvals and unlock requests in the inbox`).

### Task 12: Inbox UI

**Files:** Modify `resources/js/Pages/Approvals/Inbox.vue` (detail drawer/section rendering ~L150–230; read the file to find where `item.sections` are rendered).

- When `item.stats` exists, render a row of 4–5 compact stat tiles (Enrolled · Assessments · Scores complete % · Class average · At-risk) using the existing card/typography tokens (`text-xs font-semibold text-slate-500 uppercase tracking-wide` labels, `text-lg font-semibold text-slate-900` values, no gradients).
- When `item.timeline` exists, render `ApprovalTimeline` (imported from `../ClassRecord/components/ApprovalTimeline.vue`) beneath the sections.
- `item.overdue` → small rose "Overdue" pill next to the status.
- `view_url` button reads "Open record (read-only)" for these two types.
- Approve uses the existing PIN modal path unchanged; decline uses the existing reason modal unchanged. Add the two types to whatever per-type icon/label map the file keeps (search for `assessment_deletion_requests` in the file and mirror it).
- [ ] Screenshot via the stub-layout preview (both tabs, one overdue item, desktop + 375px). Commit (`feat(approvals): stats and timeline for class record approvals in the inbox`).

---

# PHASE 4 — Admin tools (unlock & reassign UI)

### Task 13: Reassign + emergency unlock surfaces

**Files:** Modify `QuarterApprovalPanel.vue` (admin-only "Reassign approver" popover on the current step: user picker restricted to active users, calls `class-records.quarters.approval.reassign`), reuse `UnlockRequestModal` `mode="emergency"` (already wired in Task 9), add a "Stranded approvals" list to `Monitor/Index.vue` (Task 17) rows where the current stage's approver is null/inactive. Backend already done in Task 4–5.
- [ ] Test: HTTP test that a non-admin gets 403 on reassign and an admin succeeds and the new approver then appears in their inbox (extend `QuarterApprovalInboxTest`). Commit.

---

# PHASE 5 — Reminders & escalation (D6)

### Task 14: `class-records:send-approval-reminders`

**Files:**
- Create: `app/Console/Commands/ClassRecord/SendApprovalReminders.php`
- Modify: `routes/console.php` (add `Schedule::command('class-records:send-approval-reminders')->dailyAt('06:45')->withoutOverlapping();` next to the other daily entries)
- Modify: `app/Services/ClassRecord/QuarterApprovalService.php` (add `isOverdue(Approval $a): bool` = `$a->isOpen() && $a->updated_at->lt(now()->subDays(5))` — "stage entered" time: use `max(requested_at, auh_at, acidaa_at)` of the current stage), and `Cache::put('class-records.reminders.last-run', now())` is written by the command
- Test: `tests/Feature/ClassRecord/QuarterApprovalRemindersTest.php`

Behaviour (constants at top of the command class: `TEACHER_EVERY_DAYS=3`, `APPROVER_AFTER_DAYS=2`, `APPROVER_EVERY_DAYS=2`, `ESCALATE_AFTER_DAYS=5`, `ESCALATE_EVERY_DAYS=3`):
1. **Teachers:** for the current school year, each quarter whose calendar `end_date <= today` with no open/approved submission and not locked → bell to the record's teachers if `last reminder` is older than 3 days. Track in the cache (`class-records.remind.teacher.{recordId}.{q}` → date) — no schema addition.
2. **Approvers:** open approvals whose current stage was entered > 2 days ago → bell + **one digest email per approver** (queued) listing their pending items; stamp `last_reminded_at`, `reminder_count++`; skip if `last_reminded_at` within 2 days.
3. **Escalation:** open approvals > 5 days at a stage → bell to every CID Chief and the ACIDAA (once per 3 days via `last_reminded_at` window distinct from #2 — use `reminder_count >= 2` to mark escalation phase) and include "OVERDUE" in the notification text.
4. Writes `Cache::forever('class-records.reminders.last-run', now()->toISOString())` at the end.

- [ ] **Step 1: Failing tests** — with `Carbon::setTestNow` and `Notification::fake()`/`Mail::fake()`: (a) approval pending 1 day → nothing; (b) pending 3 days → approver notified once, running the command again the same day → no duplicate; (c) pending 6 days → CID Chief and ACIDAA also notified; (d) quarter ended with no submission → teacher notified on the end date and again only after 3 days; (e) no calendar row → no teacher reminder; (f) last-run cache key set.
- [ ] **Steps 2–4:** implement, PASS, commit (`feat(class-record): approval reminders and escalation`).

### Task 15: Overdue + last-run surfaces

**Files:** `ApprovalInboxService::normaliseClassRecordQuarter` (set `overdue` via `isOverdue`), `ClassRecordMonitorController` (pass `remindersLastRun` from the cache key and an `overdue` flag per row), `Monitor/Index.vue` (show "Reminders last ran {date}" in the header; warn in rose if > 36 hours ago or never). Test in `ClassRecordMonitorTest`. Commit.

---

# PHASE 6 — Outputs & polish

### Task 16: Per-quarter signatories in PDF/Excel footers + verify route

**Files:**
- Modify: `app/Services/ClassRecord/ClassRecordFooterBuilder.php`, the controller/service behind route `document.verify.doc` (find with `grep -rn "document.verify.doc" routes app`), `resources/views` verify page if it enumerates signatures by type
- Test: `tests/Feature/ClassRecord/QuarterApprovalFooterTest.php` (+ keep `ClassRecordFooterTest` green)

Change `build()` so the signatory block comes from a "signoff view" resolved per quarter:
```php
private function signoffFor(ClassRecord $record, ClassRecordQuarter $quarter): array
{
    $a = Approval::where('class_record_id', $record->id)->where('quarter', $quarter->quarter)
        ->where('type', Approval::TYPE_SUBMISSION)->orderByDesc('cycle')->first();
    if ($a === null) {       // never submitted: unsigned template, names from current holders
        return ['submitted_at' => null, 'auh_at' => null, 'acidaa_at' => null, 'cid_at' => null,
            'needsAcidaa' => $this->signoff->needsAcidaaStage($record), 'sigs' => collect(), 'approval' => null];
    }
    if ($a->legacy_record_signoff) {   // legacy: signatures live on the ClassRecord
        // fall back to the existing record-level logic (current code path) for $record
    }
    $sigs = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $a->id)->with('signer')->orderBy('signed_at')
        ->get()->keyBy(fn ($s) => $s->metadata['stage'] ?? '');
    $counts = $a->status === Approval::STATUS_APPROVED || $a->isOpen();
    return ['submitted_at' => $a->requested_at, 'auh_at' => $a->auh_at, 'acidaa_at' => $a->acidaa_at, 'cid_at' => $a->cid_at,
        'needsAcidaa' => $a->acidaa_user_id !== null || $a->acidaa_at !== null, 'sigs' => $sigs, 'approval' => $a];
}
```
Then replace the record-column reads (`submitted_at`, `auh_checked_at`, `acidaa_checked_at`, `checked_at`, `needsAcidaaStage`) in `build()` with the values from `signoffFor()`; use `$a->auhBy/auhUser`, etc. as the row `$fallback`/signer; an unapproved quarter prints `Pending approval` in the CID row's `signed_at` slot (add `'pending' => true` to the row array and have the PDF/Excel templates render the text — find the places that read `signed_at` in `ClassRecordPdfService` and `ClassRecordExcelService` and handle `pending`). The QR/`verify_url` becomes `route('document.verify.doc', ['type' => 'class-record-quarter', 'id' => $a->id])` when an approval exists, else the record URL as today; extend the verify handler to accept type `class-record-quarter` by loading the approval's signatures (`signable_type = Approval::class`).

- [ ] **Tests:** approved quarter footer lists 4 signatories signed with dates from the approval; Q2 (draft) of the same record prints unsigned with blank dates; a returned/unlocked cycle-2 in review shows only the stages signed in cycle 2 (not cycle 1's); legacy-backfilled Q1 falls back to record-level signatures; verify URL resolves for the new type. Commit.

### Task 17: Monitor matrix

**Files:** `ClassRecordMonitorController` (rows → add `quarters: {1:state,…}` using `QuarterApprovalService::stateMap`; summary counts per state replace `submitted/checked` counters), `Monitor/Index.vue` (table gets Q1–Q4 pip columns using `QuarterStatusChip` in compact form, state filter, "Stranded" list from Task 13, reminders last-run from Task 15). Update `ClassRecordMonitorTest` for the new payload (the old `status` filter options at L140 map to quarter states). Commit.

### Task 18: Annual-grade tab state (warning only)

**Files:** `ClassRecordFinalGradeController::index` passes `quarterStates`; its Vue tab shows a small notice listing quarters that are not Approved ("Q3 is still awaiting the CID Chief — annual grades are provisional"). No hard block (spec §9.3). Test: payload contains `quarterStates`. Commit.

### Task 19: Docs and release notes (no version bump, no deploy)

- [ ] Update the class-record user-guide page under `docs`/help center only if a class-record guide exists (`grep -rln "Class Record" resources/js/Pages/Docs* database/seeders | head`); describe the quarterly submit/approve/lock/unlock flow and the reminders.
- [ ] Update `.claude/skills/class-record-module-notes/SKILL.md` with the new gotchas (lock flag is the single enforced flag; panel prop; inbox types; legacy endpoint shims; reminders command).
- [ ] Prepare — but do not insert or run — the What's New text; **the user decides when to bump the version** (same-day hotfixes ship without a bump; a bump re-emails all employees).
- [ ] Run the full `--filter=ClassRecord` and `--filter=Approval` suites; report results verbatim (including the 5 known WAT failures). Run `npm run build` in the worktree to confirm the Vue compiles. Commit (`docs(class-record): quarterly approval guide and module notes`).

---

## Self-Review

**Spec coverage** — §1 goal & §2 D1: Tasks 2–4 (full chain, re-approval via cycle+1). D2: Task 7. D3: Task 4 (cascade) + Task 9 modal. D4: Tasks 4/5/9/13. D5: Task 2 (`submitOpensOn`, gate) + Task 9 helper text. D6: Tasks 14–15. §4 data model: Task 1. §5.1–5.3: Tasks 2–5. §5.2 lock enforcement: Task 6 (exploration showed most paths already guarded — gaps are the Learn push, deletion approval, meta edit, WAT). §5.4 inbox: Tasks 11–12. §5.5 notifications/email: Task 3. §6 signatures/hash: Tasks 2–3 (hash re-verification "defensive check" from the spec is intentionally limited to the stored `content_hash` + signature; an admin-facing "content changed since approval" indicator is not built — YAGNI because the lock makes drift impossible once Task 6 lands; say so if challenged). §7 legacy wrappers: implemented as 410-with-refresh for `submit` and delegating shims for `check*` (a deliberate refinement of the spec's "thin wrappers": a record-level `submit` has no unambiguous quarter). §9 UI: Tasks 8–10, 12, 13, 17, 18. §6 optional `SnapshotService` freeze: **not planned** (spec marked it optional).

**Placeholder scan** — one deliberate `markTestIncomplete` in Task 6 with an explicit instruction to replace it using the existing Learn push fixtures before the task can be called done; the Mailable step instructs reading the existing mailable for the exact view variables; the verify-route name is resolved by grep in Tasks 8/16 because it was not discoverable by name during planning. No other TBDs.

**Type consistency** — statuses/types/stage constants identical in Tasks 1–5; `panel()` shape in Task 5 is exactly what Tasks 8–10 consume; inbox type strings `class_record_quarters`/`class_record_unlock_requests` identical in Tasks 11–12; `actingStage` returns `'auh'|'acidaa'|'cid'|null` everywhere; `cascade_quarters` is an int array in Tasks 1, 4, 5, 9.

**Review Focus coverage** — items 1–2: Task 6; 3: Tasks 4, 11, 13; 4, 6, 7: Task 3; 5: Task 4; 8: Task 2; 9: Task 7.
