# Class Record — Print, Template Footer & Digital Signatures Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a Print action, the template's signatories/certifications/legend footer (PDF + Excel), and a Teacher → Academic Unit Head → CID Chief digital-signature sign-off to the class record.

**Architecture:** One `ClassRecordSignoffService` owns the three sign-off stages (authorization, PIN gate, state change, `DigitalSignature` rows). One `ClassRecordFooterBuilder` produces the footer data (signatories, certifications, legend) consumed by both the PDF (Blade partial) and Excel writers so they cannot drift. Status values are unchanged; the AUH stage is recorded in two new nullable columns.

**Tech Stack:** Laravel 12 / PHP 8.4, mPDF 8, PhpSpreadsheet, Vue 3 + Inertia 2, existing `DigitalSignatureService` / `DigitalSignaturePin` / `usePinConfirm`.

**Spec:** `docs/superpowers/specs/2026-10-02-class-record-print-signatories-design.md`

**Deviation from spec (decided during planning):** the spec says Print = `?print=1` + mPDF `SetJS('print();')`. PDF-embedded JS is unreliable in browser PDF viewers, so Print is done client-side: a hidden same-origin `<iframe>` loads the existing PDF URL and calls `contentWindow.print()`. Task 6 amends the spec accordingly. No server change is needed for print.

## Global Constraints

- Dev service name is `php`. Run artisan/tests with: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true php artisan test <args>"`. (All `php artisan test` commands below mean this wrapper.)
- Plain JS Vue (`<script setup>`), no TypeScript. Controllers return JSON for these endpoints (existing pattern) — Show page is Inertia.
- Migration is **additive only** (blue-green safe), with a `down()`. Never `migrate --force` on boot.
- mPDF `tempDir` = `sys_get_temp_dir()`. PDF/document styling: neutral slate/black, **no purple/indigo, no gradient/AI-template look**.
- Stage metadata keys (exact): `teacher_submission`, `auh_check`, `cid_chief_check`. Signable type: `App\Models\ClassRecord\ClassRecord`.
- Template wording (verbatim): positions "Subject Teacher", "Academic Unit Head", "Curriculum and Instruction Division Chief"; certifications (a) "I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide." (b) "I certify that this class record has been checked to ascertain the correctness of the sequence of names of students, the grade breakdown, and the formula in order to generate the correct grades of students."
- Dates printed as `F j, Y` in `Asia/Manila`.
- Stage by git: stage files by explicit path, never `git add -A`/`.`; the working tree contains unrelated uncommitted DocumentTracking work — do not stage it. Commit messages end with the two attribution lines from the session reminder.
- Branch: `devoct2026`. Do not push or deploy.
- Pre-existing failures to ignore (not caused by this work): 20 ILA/WAT/print tests in `tests/Feature/ClassRecord` (`ClassRecordAssessmentControllerTest`, `ClassRecordIlaGradingTest`, `ClassRecordMonitorTest::cid chief can view scores…`, `QuarterExamWindowTest`, `WeeklyAssessmentTrackerTest`, `ClassRecordPehmCoTeachingTest`).

## Review Focus

1. **Own-teacher sign-off:** an AUH or CID Chief who is also a teacher on the record must not check their own record (Task 2 test).
2. **Wrong PIN must not mutate state:** a user with a PIN who sends none/wrong gets 422 and the record is unchanged — no half-transitioned status (Task 2 test).
3. **Shared (PEHM) records:** AUH eligibility must consider every co-teacher, not only `teacher_id`; footer "Prepared by" must not crash when co-teachers exist (Tasks 2, 3 tests).
4. **No AUH / no CID Chief on file:** footer builder and PDF/Excel must render with blank names instead of erroring when no unit head or CID Chief resolves (Task 3 test).
5. **Records with no assessments / no students:** legend and activity list must render empty, not error, in PDF and Excel (Tasks 3, 4, 5 tests).

---

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_10_02_170000_add_auh_check_to_class_records.php` (create) | `auh_checked_at`, `auh_checked_by_id` |
| `app/Models/ClassRecord/ClassRecord.php` (modify) | fillable, cast, `auhCheckedBy()` relation |
| `app/Services/ClassRecord/ClassRecordSignoffService.php` (create) | stages, eligibility, PIN gate, signing, content hash |
| `app/Http/Controllers/ClassRecord/ClassRecordController.php` (modify) | `submit`, `check` use service; new `checkAsUnitHead` |
| `app/Http/Controllers/ClassRecord/ClassRecordPageController.php` (modify) | `signoff` + `hasPin` props |
| `routes/web.php` (modify) | `class-records.check-auh` route |
| `app/Http/Controllers/DocumentVerificationController.php` (modify) | `class-record` doc type |
| `app/Services/ClassRecord/ClassRecordFooterBuilder.php` (create) | footer data for PDF + Excel |
| `resources/views/class-record/quarter-footer.blade.php` (create) | PDF footer markup |
| `app/Services/ClassRecord/ClassRecordPdfService.php` (modify) | render footer (numeric + compliance) |
| `app/Services/ClassRecord/ClassRecordExcelService.php` (modify) | template footer on sheets |
| `resources/js/Pages/ClassRecord/Show.vue` (modify) | Print button, PIN prompts, AUH button, stage text |
| `tests/Feature/ClassRecord/Concerns/BuildsClassRecordWorld.php` (create) | shared test helpers |
| `tests/Feature/ClassRecord/ClassRecordSignoffTest.php` (create) | sign-off tests |
| `tests/Feature/ClassRecord/ClassRecordFooterTest.php` (create) | footer/PDF/Excel/verify tests |

---

### Task 1: Schema, model fields, verification doc type, shared test helpers

**Files:**
- Create: `database/migrations/2026_10_02_170000_add_auh_check_to_class_records.php`
- Modify: `app/Models/ClassRecord/ClassRecord.php` (fillable ~line 30, casts ~line 40, relations near `checkedBy` ~line 262)
- Modify: `app/Http/Controllers/DocumentVerificationController.php` (`DOC_CONFIGS`)
- Create: `tests/Feature/ClassRecord/Concerns/BuildsClassRecordWorld.php`
- Test: `tests/Feature/ClassRecord/ClassRecordSignoffTest.php` (first test only)

**Interfaces:**
- Produces: columns `class_records.auh_checked_at` (timestamp null), `auh_checked_by_id` (unsignedBigInteger null); `ClassRecord::auhCheckedBy(): BelongsTo`; verify type `class-record`; test trait `BuildsClassRecordWorld` with `setUpWorld()`, `makeSection(): Section`, `makeSubject(): Subject`, `makeRecord(User $teacher, ?Section $s=null, ?Subject $sub=null): ClassRecord`, `makeQuarter(ClassRecord $r, int $q=1): ClassRecordQuarter`, `cidChief(): User`, `unitHeadFor(User $teacher): User` (creates Office with unit_head, sets teacher->office_id), `adminUser(): User`.

- [ ] **Step 1: Write the test trait** — create `tests/Feature/ClassRecord/Concerns/BuildsClassRecordWorld.php`:

```php
<?php

namespace Tests\Feature\ClassRecord\Concerns;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\GradingCategory;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Office;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

trait BuildsClassRecordWorld
{
    private SchoolYear $sy;
    private GradingOption $option;
    private GradingCategory $category;

    protected function setUpWorld(): void
    {
        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2026-01-15', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->category = GradingCategory::create([
            'grading_option_id' => $this->option->id, 'name' => 'Formative', 'code' => 'FA',
            'weight' => 1.0, 'max_assessments' => 10, 'sort_order' => 1,
        ]);
    }

    protected function makeSection(): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    protected function makeSubject(): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject 1',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    protected function makeRecord(User $teacher, ?Section $section = null, ?Subject $subject = null, string $status = 'draft'): ClassRecord
    {
        $section ??= $this->makeSection();
        $subject ??= $this->makeSubject();

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$section->levelid} {$section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => $status,
        ]);
    }

    protected function makeQuarter(ClassRecord $record, int $q = 1): ClassRecordQuarter
    {
        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id,
            'quarter' => $q, 'is_locked' => false,
        ]);
    }

    protected function cidChief(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'CID Chief'])->id);

        return $user->fresh();
    }

    /** An Academic Unit Head — an Office whose unit_head is this user — with $teacher placed in that office. */
    protected function unitHeadFor(User $teacher): User
    {
        $head = User::factory()->create();
        $office = Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $head->id]);
        $teacher->forceFill(['office_id' => $office->id])->save();

        return $head;
    }

    protected function adminUser(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'class-records.admin']);
        $role = Role::firstOrCreate(['name' => 'Class Record Admin Test']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user->fresh();
    }
}
```

> If `Permission`/`Role` attach APIs differ, mirror how existing tests grant `class-records.admin` (`grep -rn "class-records.admin" tests | head`) and adapt `adminUser()` only.

- [ ] **Step 2: Write the failing test** — create `tests/Feature/ClassRecord/ClassRecordSignoffTest.php`:

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordSignoffTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_auh_check_columns_exist_and_default_to_null(): void
    {
        $record = $this->makeRecord(User::factory()->create());

        $this->assertNull($record->fresh()->auh_checked_at);
        $this->assertNull($record->fresh()->auh_checked_by_id);
    }
}
```

- [ ] **Step 3: Run to verify it fails**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordSignoffTest.php`
Expected: FAIL — `Unknown column 'auh_checked_at'` (or attribute missing).

- [ ] **Step 4: Migration** — create `database/migrations/2026_10_02_170000_add_auh_check_to_class_records.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_records', function (Blueprint $table) {
            $table->timestamp('auh_checked_at')->nullable()->after('submitted_at');
            $table->unsignedBigInteger('auh_checked_by_id')->nullable()->after('auh_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('class_records', function (Blueprint $table) {
            $table->dropColumn(['auh_checked_at', 'auh_checked_by_id']);
        });
    }
};
```

- [ ] **Step 5: Model** — in `ClassRecord.php` add `'auh_checked_at', 'auh_checked_by_id',` to `$fillable` right after `'submitted_at',`; add `'auh_checked_at' => 'datetime',` to `$casts` after `'submitted_at' => 'datetime',`; next to the existing `checkedBy()` relation add:

```php
    public function auhCheckedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auh_checked_by_id');
    }
```

- [ ] **Step 6: Verification doc type** — in `DocumentVerificationController::DOC_CONFIGS` add (after the `'alp-activity'` line):

```php
        'class-record' => ['class' => \App\Models\ClassRecord\ClassRecord::class, 'signable_type' => \App\Models\ClassRecord\ClassRecord::class, 'label' => 'Class Record', 'title_field' => 'subject_name'],
```

- [ ] **Step 7: Migrate dev DB + run the test**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_10_02_170000_add_auh_check_to_class_records.php"` then `php artisan test tests/Feature/ClassRecord/ClassRecordSignoffTest.php`
Expected: migration DONE; test PASS.

- [ ] **Step 8: Commit**

```bash
git add database/migrations/2026_10_02_170000_add_auh_check_to_class_records.php app/Models/ClassRecord/ClassRecord.php app/Http/Controllers/DocumentVerificationController.php tests/Feature/ClassRecord/Concerns/BuildsClassRecordWorld.php tests/Feature/ClassRecord/ClassRecordSignoffTest.php
git commit -m "feat(class-record): AUH check columns, class-record verify type, test helpers"
```

---

### Task 2: Sign-off service, endpoints, page props

**Files:**
- Create: `app/Services/ClassRecord/ClassRecordSignoffService.php`
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordController.php` (constructor, `submit` ~line 740, `check` ~line 756, new `checkAsUnitHead`)
- Modify: `app/Http/Controllers/ClassRecord/ClassRecordPageController.php` (Inertia props ~line 280)
- Modify: `routes/web.php` (after line 2833, the `class-records.check` route)
- Test: `tests/Feature/ClassRecord/ClassRecordSignoffTest.php`

**Interfaces:**
- Consumes: `DigitalSignatureService::assertSigningPin(User, ?string): void` (throws `ValidationException` key `pin`), `::sign(signer:, signableType:, signableId:, documentTitle:, contentToHash:, metadata:)`; `ClassRecordMonitorScopeService::isUnitHead(User)`, `::canView(User, ClassRecord)`; `ClassRecord::allTeacherIds(): array`.
- Produces: `ClassRecordSignoffService` with constants `STAGE_TEACHER='teacher_submission'`, `STAGE_AUH='auh_check'`, `STAGE_CID='cid_chief_check'`; `stage(ClassRecord): string` (`draft|awaiting_auh|awaiting_cid|checked|archived`); `canAuhCheck(ClassRecord, User): bool`; `canFinalCheck(ClassRecord, User): bool`; `submit(ClassRecord, User, ?string $pin): void`; `auhCheck(ClassRecord, User, ?string $pin): void`; `finalCheck(ClassRecord, User, ?string $pin): void`; `contentHash(ClassRecord): string`. Route `class-records.check-auh` (POST). Page props `signoff: {stage, canAuhCheck, canFinalCheck}`, `hasPin: bool`.

- [ ] **Step 1: Write the failing tests** — append to `ClassRecordSignoffTest.php` (add imports `App\Models\DigitalSignature`, `App\Models\ClassRecord\ClassRecord`, `Illuminate\Support\Facades\Hash` at top):

```php
    private function pinUser(string $pin = '123456'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['signature_pin' => $pin])->save();   // 'hashed' cast

        return $user->fresh();
    }

    private function stages(ClassRecord $record): array
    {
        return DigitalSignature::where('signable_type', ClassRecord::class)
            ->where('signable_id', $record->id)->get()->pluck('metadata.stage')->all();
    }

    public function test_teacher_submit_signs_and_moves_to_submitted(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $this->assertNotNull($record->submitted_at);
        $this->assertSame(['teacher_submission'], $this->stages($record));
    }

    public function test_wrong_or_missing_pin_returns_422_and_changes_nothing(): void
    {
        $teacher = $this->pinUser('123456');
        $record = $this->makeRecord($teacher);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertStatus(422);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id), ['pin' => '000000'])->assertStatus(422);

        $this->assertSame('draft', $record->fresh()->status);
        $this->assertSame([], $this->stages($record));

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id), ['pin' => '123456'])->assertOk();
        $this->assertSame('submitted', $record->fresh()->status);
    }

    public function test_unit_head_checks_then_cid_chief_finalizes(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher, status: 'submitted');
        $record->update(['submitted_at' => now()]);

        // CID Chief cannot finalize before the AUH has checked.
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertForbidden();

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $record->refresh();
        $this->assertNotNull($record->auh_checked_at);
        $this->assertSame($auh->id, (int) $record->auh_checked_by_id);
        $this->assertSame('submitted', $record->status);

        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();
        $record->refresh();
        $this->assertSame('checked', $record->status);
        $this->assertSame($cid->id, (int) $record->checked_by_id);
        $this->assertSame(['auh_check', 'cid_chief_check'], $this->stages($record));
    }

    public function test_auh_outside_the_unit_and_a_second_auh_check_are_rejected(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $otherTeacher = User::factory()->create();
        $strangerAuh = $this->unitHeadFor($otherTeacher);   // heads a different unit
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($strangerAuh)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();
    }

    public function test_a_teacher_cannot_check_their_own_record_as_auh_or_cid_chief(): void
    {
        $auhTeacher = User::factory()->create();
        $office = \App\Models\Office::create(['name' => 'Unit '.uniqid(), 'unit_head' => $auhTeacher->id]);
        $auhTeacher->forceFill(['office_id' => $office->id])->save();
        $record = $this->makeRecord($auhTeacher, status: 'submitted');

        $this->actingAs($auhTeacher)->postJson(route('class-records.check-auh', $record->id))->assertForbidden();

        $cidTeacher = $this->cidChief();
        $own = $this->makeRecord($cidTeacher, status: 'submitted');
        $own->update(['auh_checked_at' => now()]);
        $this->actingAs($cidTeacher)->postJson(route('class-records.check', $own->id))->assertForbidden();
    }

    public function test_auh_on_a_shared_record_is_checked_against_every_co_teacher(): void
    {
        $primary = User::factory()->create();
        $coTeacher = User::factory()->create();
        $auh = $this->unitHeadFor($coTeacher);              // only the co-teacher is in this unit
        $record = $this->makeRecord($primary, status: 'submitted');
        \App\Models\ClassRecord\ClassRecordTeacher::create([
            'class_record_id' => $record->id, 'user_id' => $coTeacher->id, 'subject_id' => $record->subject_id,
        ]);

        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
    }

    public function test_admin_can_finalize_without_the_auh_stage(): void
    {
        $teacher = User::factory()->create();
        $admin = $this->adminUser();
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($admin)->postJson(route('class-records.check', $record->id))->assertOk();

        $record->refresh();
        $this->assertSame('checked', $record->status);
        $this->assertNull($record->auh_checked_at);
        $sig = DigitalSignature::where('signable_type', ClassRecord::class)->where('signable_id', $record->id)->first();
        $this->assertSame('admin', $sig->metadata['acting_as'] ?? null);
    }

    public function test_admin_check_on_a_draft_record_is_422(): void
    {
        $record = $this->makeRecord(User::factory()->create());

        $this->actingAs($this->adminUser())->postJson(route('class-records.check', $record->id))->assertStatus(422);
    }

    public function test_page_exposes_signoff_state_for_the_viewer(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $record = $this->makeRecord($teacher, status: 'submitted');

        $this->actingAs($auh)->get(route('class-records.page.show', $record->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('signoff.stage', 'awaiting_auh')
                ->where('signoff.canAuhCheck', true)
                ->where('signoff.canFinalCheck', false)
                ->where('hasPin', false));
    }
```

> `ClassRecordTeacher::create` columns: check `app/Models/ClassRecord/ClassRecordTeacher.php` `$fillable` and adapt the keys in the shared-record test only.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordSignoffTest.php`
Expected: FAIL — `Route [class-records.check-auh] not defined` and signature assertions.

- [ ] **Step 3: Create the service** — `app/Services/ClassRecord/ClassRecordSignoffService.php`:

```php
<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\DB;

/**
 * Teacher → Academic Unit Head → CID Chief sign-off for a class record.
 * Status values stay draft/submitted/checked; the AUH stage lives in
 * auh_checked_at/auh_checked_by_id. Every stage verifies the signer's PIN
 * (when they have one) BEFORE any state change, then signs the record's
 * score hash. A signing failure (e.g. dev has a KMS ARN but no AWS
 * credentials) is logged and never blocks the workflow — the stage prints
 * as unsigned, same as ITJobRequestController::trySign().
 */
class ClassRecordSignoffService
{
    public const STAGE_TEACHER = 'teacher_submission';
    public const STAGE_AUH = 'auh_check';
    public const STAGE_CID = 'cid_chief_check';

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly ClassRecordMonitorScopeService $monitorScope,
    ) {}

    /** draft | awaiting_auh | awaiting_cid | checked | archived */
    public function stage(ClassRecord $record): string
    {
        return match (true) {
            $record->status === 'submitted' && $record->auh_checked_at !== null => 'awaiting_cid',
            $record->status === 'submitted' => 'awaiting_auh',
            default => (string) $record->status,
        };
    }

    public function canAuhCheck(ClassRecord $record, User $user): bool
    {
        return $record->status === 'submitted'
            && $record->auh_checked_at === null
            && ! in_array((int) $user->id, $record->allTeacherIds(), true)
            && $this->monitorScope->isUnitHead($user)
            && $this->monitorScope->canView($user, $record);
    }

    public function canFinalCheck(ClassRecord $record, User $user): bool
    {
        if ($record->status !== 'submitted') {
            return false;
        }
        if ($user->hasPermission('class-records.admin')) {
            return true;
        }

        return $user->hasRole('CID Chief')
            && $record->auh_checked_at !== null
            && ! in_array((int) $user->id, $record->allTeacherIds(), true);
    }

    public function submit(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['status' => 'submitted', 'submitted_at' => now()]);
        $this->sign($record, $user, self::STAGE_TEACHER);
    }

    public function auhCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['auh_checked_at' => now(), 'auh_checked_by_id' => $user->id]);
        $this->sign($record, $user, self::STAGE_AUH);
    }

    public function finalCheck(ClassRecord $record, User $user, ?string $pin): void
    {
        $this->signatures->assertSigningPin($user, $pin);

        $record->update(['status' => 'checked', 'checked_at' => now(), 'checked_by_id' => $user->id]);

        $actingAsAdmin = $user->hasPermission('class-records.admin') && ! $user->hasRole('CID Chief');
        $this->sign($record, $user, self::STAGE_CID, $actingAsAdmin ? ['acting_as' => 'admin'] : []);
    }

    /** sha256 input: record id + per quarter every assessment's max score and every active student's scores. */
    public function contentHash(ClassRecord $record): string
    {
        $quarters = ClassRecordQuarter::where('class_record_id', $record->id)
            ->orderBy('quarter')
            ->with(['assessments', 'students.scores'])
            ->get()
            ->map(fn (ClassRecordQuarter $q) => [
                'quarter' => $q->quarter,
                'assessments' => $q->assessments->sortBy('id')->map(fn ($a) => [$a->id, (float) $a->max_score])->values()->all(),
                'scores' => $q->students->sortBy('id')->map(fn ($s) => [
                    $s->id,
                    $s->scores->sortBy('class_record_assessment_id')
                        ->map(fn ($sc) => [$sc->class_record_assessment_id, $sc->score === null ? null : (float) $sc->score])
                        ->values()->all(),
                ])->values()->all(),
            ])->all();

        return json_encode(['record' => $record->id, 'quarters' => $quarters]);
    }

    private function sign(ClassRecord $record, User $user, string $stage, array $extra = []): void
    {
        try {
            $this->signatures->sign(
                signer: $user,
                signableType: ClassRecord::class,
                signableId: $record->id,
                documentTitle: "Class Record — {$record->subject_name} — {$record->year_level_section}",
                contentToHash: $this->contentHash($record),
                metadata: array_merge(['stage' => $stage], $extra),
            );
        } catch (\Throwable $e) {
            logger()->error('Class record sign failed', [
                'class_record_id' => $record->id, 'stage' => $stage, 'error' => $e->getMessage(),
            ]);
        }
    }
}
```

- [ ] **Step 4: Controller** — in `ClassRecordController`:

Constructor: add `private readonly ClassRecordSignoffService $signoff,` after `$signatures`, and `use App\Services\ClassRecord\ClassRecordSignoffService;` + `use App\Models\Office;`.

Replace `submit()` (lines ~740-752) with:

```php
    public function submit(Request $request, ClassRecord $classRecord): JsonResponse
    {
        abort_unless($classRecord->canEdit(Auth::user()), 403);
        abort_if(! $classRecord->isCurrentSchoolYear(), 403, 'This class record is from a past school year and is read-only.');
        abort_if($classRecord->status !== 'draft', 422, 'Only draft records can be submitted.');

        $request->validate(['pin' => 'nullable|string']);
        $this->signoff->submit($classRecord, Auth::user(), $request->input('pin'));

        $this->notifyUnitHead($classRecord);

        return response()->json(['message' => 'Class record submitted for checking.']);
    }

    // ── POST /class-records/{classRecord}/check-auh ───────────────────────────

    public function checkAsUnitHead(Request $request, ClassRecord $classRecord): JsonResponse
    {
        abort_unless($this->signoff->canAuhCheck($classRecord, Auth::user()), 403, 'You cannot check this class record as Academic Unit Head.');

        $request->validate(['pin' => 'nullable|string']);
        $this->signoff->auhCheck($classRecord, Auth::user(), $request->input('pin'));

        $this->notifyCidChiefs($classRecord);

        return response()->json(['message' => 'Checked as Academic Unit Head. Forwarded to the CID Chief.']);
    }
```

Replace the head of `check()` (the two `abort_*` lines and the `update([...])` call, lines ~756-765) with:

```php
    public function check(Request $request, ClassRecord $classRecord): JsonResponse
    {
        abort_if($classRecord->status !== 'submitted' && $this->isAdmin(), 422, 'Record must be submitted first.');
        abort_unless($this->signoff->canFinalCheck($classRecord, Auth::user()), 403, 'You cannot mark this class record as checked.');

        $request->validate(['pin' => 'nullable|string']);
        $this->signoff->finalCheck($classRecord, Auth::user(), $request->input('pin'));
```

(keep everything after it — `$classRecord->load('teacher', 'coTeachers.user'); $checker = Auth::user(); …` — unchanged.)

Add two private helpers at the end of the class (before the final `}`):

```php
    private function notifyUnitHead(ClassRecord $classRecord): void
    {
        $classRecord->loadMissing('teacher');
        $officeId = $classRecord->teacher?->office_id;       // column, NOT the ->office relation (shadowed on User)
        $headId = $officeId ? Office::whereKey($officeId)->value('unit_head') : null;
        $head = $headId ? User::find($headId) : null;
        if (! $head || $head->id === Auth::id()) {
            return;
        }

        NotificationService::notifyUser(
            user: $head,
            requestType: 'Class Record',
            referenceNo: "{$classRecord->subject_name} — {$classRecord->year_level_section}",
            newStatus: 'Submitted — awaiting your check',
            url: route('class-records.page.show', $classRecord),
        );
    }

    private function notifyCidChiefs(ClassRecord $classRecord): void
    {
        User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))
            ->where('status', '<>', 'inactive')
            ->get()
            ->each(fn (User $chief) => NotificationService::notifyUser(
                user: $chief,
                requestType: 'Class Record',
                referenceNo: "{$classRecord->subject_name} — {$classRecord->year_level_section}",
                newStatus: 'Checked by Academic Unit Head — awaiting your check',
                url: route('class-records.page.show', $classRecord),
            ));
    }
```

- [ ] **Step 5: Route** — in `routes/web.php` after the `class-records.check` line (2833) add:

```php
    Route::post('/class-records/{classRecord}/check-auh', [\App\Http\Controllers\ClassRecord\ClassRecordController::class, 'checkAsUnitHead'])->name('class-records.check-auh');
```

- [ ] **Step 6: Page props** — in `ClassRecordPageController::show()` add `use App\Services\ClassRecord\ClassRecordSignoffService;`, inject it in the constructor (`private readonly ClassRecordSignoffService $signoff`) and add to the `Inertia::render` props array (after `'isMonitorView' => $isMonitorView,`):

```php
            'hasPin' => ! empty($user->signature_pin),
            'signoff' => [
                'stage' => $this->signoff->stage($classRecord),
                'canAuhCheck' => $this->signoff->canAuhCheck($classRecord, $user),
                'canFinalCheck' => $this->signoff->canFinalCheck($classRecord, $user),
            ],
```

> The page controller already has `$user = Auth::user();` at the top of `show()`. Check its constructor with `grep -n "__construct" -A8 app/Http/Controllers/ClassRecord/ClassRecordPageController.php` and add the new dependency in the existing style.

- [ ] **Step 7: Run tests**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordSignoffTest.php tests/Feature/ClassRecord/ClassRecordMonitorTest.php`
Expected: signoff tests PASS; `ClassRecordMonitorTest` — same pass/fail set as before (its `cid_chief_cannot_update_or_check` still 403 because the record is `draft`).

- [ ] **Step 8: Commit**

```bash
git add app/Services/ClassRecord/ClassRecordSignoffService.php app/Http/Controllers/ClassRecord/ClassRecordController.php app/Http/Controllers/ClassRecord/ClassRecordPageController.php routes/web.php tests/Feature/ClassRecord/ClassRecordSignoffTest.php
git commit -m "feat(class-record): teacher/AUH/CID Chief digital sign-off stages"
```

---

### Task 3: Footer data builder

**Files:**
- Create: `app/Services/ClassRecord/ClassRecordFooterBuilder.php`
- Test: `tests/Feature/ClassRecord/ClassRecordFooterTest.php`

**Interfaces:**
- Consumes: `DigitalSignature` rows (stage in `metadata.stage`), `DigitalSignatureService::getSignatureDataUri(User): ?string`, `PersonNameFormatter::formal(User): string`, `GradingOption::leafCategories()`, `isComplianceMode()`, `ClassRecordAssessment::activityDateStrings(): Collection`.
- Produces: `ClassRecordFooterBuilder::build(ClassRecord $record, ClassRecordQuarter $quarter): array` returning:
  - `signatories`: list of 3 arrays `['key' => 'prepared'|'auh'|'cid', 'label' => 'Prepared by:'|'Checked by:'|'Checked by:', 'name' => string (UPPERCASE, '' if unresolved), 'position' => string, 'signed' => bool, 'signature_uri' => ?string, 'signed_at' => ?string, 'dates' => list<array{label:string,value:string}>]`
  - `certifications`: `list<string>` (the two verbatim strings)
  - `legend`: `['abbreviations' => list<array{abbr:string,meaning:string}>, 'activities' => list<array{label:string,title:string,date:string}>]`
  - `verify_url`: `string`, `qr_svg_base64`: `string`, `has_signature`: `bool`.

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/ClassRecord/ClassRecordFooterTest.php`:

```php
<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordAssessment;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordFooterTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function footer($record, $quarter): array
    {
        return app(ClassRecordFooterBuilder::class)->build($record->fresh(), $quarter);
    }

    public function test_unsigned_record_resolves_names_from_current_holders_with_blank_dates(): void
    {
        $teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertCount(3, $f['signatories']);
        [$prepared, $auhRow, $cidRow] = $f['signatories'];
        $this->assertSame('prepared', $prepared['key']);
        $this->assertSame('Subject Teacher', $prepared['position']);
        $this->assertStringContainsStringIgnoringCase('TESS', $prepared['name']);
        $this->assertSame(mb_strtoupper($auhRow['name']), $auhRow['name']);
        $this->assertNotSame('', $auhRow['name']);
        $this->assertSame('Academic Unit Head', $auhRow['position']);
        $this->assertSame('Curriculum and Instruction Division Chief', $cidRow['position']);
        $this->assertNotSame('', $cidRow['name']);
        $this->assertFalse($prepared['signed']);
        $this->assertFalse($f['has_signature']);
        $this->assertSame(['Date submitted:'], array_column($prepared['dates'], 'label'));
        $this->assertSame('', $prepared['dates'][0]['value']);
    }

    public function test_no_unit_head_and_no_cid_chief_renders_blank_names_without_error(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('', $f['signatories'][1]['name']);
        $this->assertSame('', $f['signatories'][2]['name']);
    }

    public function test_signed_stages_show_signer_and_stage_dates(): void
    {
        $teacher = User::factory()->create();
        $auh = $this->unitHeadFor($teacher);
        $cid = $this->cidChief();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();
        $this->actingAs($auh)->postJson(route('class-records.check-auh', $record->id))->assertOk();
        $this->actingAs($cid)->postJson(route('class-records.check', $record->id))->assertOk();

        $f = $this->footer($record, $quarter);

        $this->assertTrue($f['has_signature']);
        foreach ($f['signatories'] as $row) {
            $this->assertTrue($row['signed'], $row['key']);
            $this->assertNotNull($row['signed_at']);
        }
        $this->assertSame(['Date received:', 'Date checked:'], array_column($f['signatories'][1]['dates'], 'label'));
        $this->assertNotSame('', $f['signatories'][1]['dates'][1]['value']);
        $this->assertStringContainsString('/verify/doc/class-record/'.$record->id, $f['verify_url']);
    }

    public function test_shared_record_prepared_by_does_not_crash_with_co_teachers(): void
    {
        $primary = User::factory()->create();
        $co = User::factory()->create();
        $record = $this->makeRecord($primary);
        \App\Models\ClassRecord\ClassRecordTeacher::create([
            'class_record_id' => $record->id, 'user_id' => $co->id, 'subject_id' => $record->subject_id,
        ]);

        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('prepared', $f['signatories'][0]['key']);
    }

    public function test_certifications_are_verbatim(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame('I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide.', $f['certifications'][0]);
        $this->assertStringStartsWith('I certify that this class record has been checked to ascertain', $f['certifications'][1]);
    }

    public function test_legend_lists_category_abbreviations_and_activities(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $quarter = $this->makeQuarter($record);
        foreach ([1, 2] as $n) {
            ClassRecordAssessment::create([
                'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
                'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
                'assessment_number' => $n, 'title' => "Module {$n}", 'activity_date' => '2025-08-1'.$n,
                'max_score' => 10, 'sort_order' => $n,
            ]);
        }

        $f = $this->footer($record, $quarter->fresh());

        $abbr = collect($f['legend']['abbreviations']);
        $this->assertTrue($abbr->contains(fn ($r) => $r['abbr'] === 'FA1,2' && $r['meaning'] === 'Formative'));
        foreach (['T' => 'Total', 'TW%' => 'Total Weighted Percentage', 'GE' => 'General Equivalent', 'AE' => 'Adjectival Equivalent'] as $k => $v) {
            $this->assertTrue($abbr->contains(fn ($r) => $r['abbr'] === $k && $r['meaning'] === $v), $k);
        }
        $this->assertSame('FA1', $f['legend']['activities'][0]['label']);
        $this->assertSame('Module 1', $f['legend']['activities'][0]['title']);
        $this->assertStringContainsString('2025-08-11', $f['legend']['activities'][0]['date']);
    }

    public function test_quarter_without_assessments_has_an_empty_activity_list(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $f = $this->footer($record, $this->makeQuarter($record));

        $this->assertSame([], $f['legend']['activities']);
        $this->assertSame('FA', collect($f['legend']['abbreviations'])->firstWhere('meaning', 'Formative')['abbr']);
    }
}
```

> Expected activity date format: whatever `activityDateStrings()` returns (spec: use it verbatim). If it returns a different format than `Y-m-d`, change only the `assertStringContainsString` date literal.

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php`
Expected: FAIL — `Target class [App\Services\ClassRecord\ClassRecordFooterBuilder] does not exist`.

- [ ] **Step 3: Implement** — create `app/Services/ClassRecord/ClassRecordFooterBuilder.php`:

```php
<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\DigitalSignature;
use App\Models\Office;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Carbon;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Footer shown under the grid on every class-record export (PDF/print and
 * Excel): signatories with stage dates, the two template certifications, and
 * the legend + activity list. One builder feeds both writers so they cannot
 * drift apart. Unsigned stages resolve a name from the current holder
 * (teacher / unit head of the teacher's office / CID Chief role) and leave the
 * signature line and dates blank.
 */
class ClassRecordFooterBuilder
{
    public const CERTIFICATIONS = [
        'I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide.',
        'I certify that this class record has been checked to ascertain the correctness of the sequence of names of students, the grade breakdown, and the formula in order to generate the correct grades of students.',
    ];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly PersonNameFormatter $names,
    ) {}

    public function build(ClassRecord $record, ClassRecordQuarter $quarter): array
    {
        $record->loadMissing('teacher');
        $sigs = DigitalSignature::where('signable_type', ClassRecord::class)
            ->where('signable_id', $record->id)
            ->with('signer')
            ->orderBy('signed_at')
            ->get()
            ->keyBy(fn ($s) => $s->metadata['stage'] ?? '');

        $teacherSig = $sigs->get(ClassRecordSignoffService::STAGE_TEACHER);
        $auhSig = $sigs->get(ClassRecordSignoffService::STAGE_AUH);
        $cidSig = $sigs->get(ClassRecordSignoffService::STAGE_CID);

        $auhHolder = $this->unitHeadOf($record->teacher);
        $cidHolder = User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))
            ->where('status', '<>', 'inactive')->first();

        $signatories = [
            $this->row('prepared', 'Prepared by:', 'Subject Teacher', $teacherSig, $record->teacher, [
                ['Date submitted:', $record->submitted_at],
            ]),
            $this->row('auh', 'Checked by:', 'Academic Unit Head', $auhSig, $auhHolder, [
                ['Date received:', $record->submitted_at],
                ['Date checked:', $record->auh_checked_at],
            ]),
            $this->row('cid', 'Checked by:', 'Curriculum and Instruction Division Chief', $cidSig, $cidHolder, [
                ['Date received:', $record->auh_checked_at],
                ['Date checked:', $record->checked_at],
            ]),
        ];

        $url = route('document.verify.doc', ['type' => 'class-record', 'id' => $record->id]);

        return [
            'signatories' => $signatories,
            'certifications' => self::CERTIFICATIONS,
            'legend' => $this->legend($record, $quarter),
            'verify_url' => $url,
            'qr_svg_base64' => base64_encode(QrCode::format('svg')->size(90)->margin(1)->generate($url)),
            'has_signature' => $sigs->isNotEmpty(),
        ];
    }

    private function row(string $key, string $label, string $position, ?DigitalSignature $sig, ?User $fallback, array $dates): array
    {
        $person = $sig?->signer ?? $fallback;

        return [
            'key' => $key,
            'label' => $label,
            'name' => $person ? mb_strtoupper($this->names->formal($person)) : '',
            'position' => $position,
            'signed' => $sig !== null,
            'signature_uri' => $sig?->signer ? $this->signatures->getSignatureDataUri($sig->signer) : null,
            'signed_at' => $sig?->signed_at?->timezone('Asia/Manila')->format('F j, Y'),
            'dates' => array_map(fn ($d) => [
                'label' => $d[0],
                'value' => $d[1] instanceof Carbon ? $d[1]->timezone('Asia/Manila')->format('F j, Y') : '',
            ], $dates),
        ];
    }

    /** The unit head of the Office the teacher belongs to (users.office_id — the ->office relation is shadowed on User). */
    private function unitHeadOf(?User $teacher): ?User
    {
        $officeId = $teacher?->office_id;
        $headId = $officeId ? Office::whereKey($officeId)->value('unit_head') : null;

        return $headId ? User::find($headId) : null;
    }

    private function legend(ClassRecord $record, ClassRecordQuarter $quarter): array
    {
        $quarter->loadMissing(['assessments.dates', 'gradingOption.categories']);
        $record->loadMissing('gradingOption.categories');
        $option = $quarter->gradingOption ?? $record->gradingOption;

        $abbreviations = [];
        $activities = [];
        foreach ($option?->leafCategories() ?? [] as $category) {
            $assessments = $quarter->assessments
                ->where('grading_category_id', $category->id)
                ->sortBy('assessment_number')
                ->values();

            $n = $assessments->count();
            $abbreviations[] = [
                'abbr' => $category->code.($n > 1 ? implode(',', range(1, $n)) : ''),
                'meaning' => $category->name,
            ];
            foreach ($assessments as $a) {
                $activities[] = [
                    'label' => $category->code.$a->assessment_number,
                    'title' => (string) $a->title,
                    'date' => $a->activityDateStrings()->implode(', '),
                ];
            }
        }

        $fixed = [['T', 'Total'], ['%', 'Percent'], ['W%', 'Weighted Percentage']];
        if (! $option?->isComplianceMode()) {
            array_push($fixed, ['TW%', 'Total Weighted Percentage'], ['GE', 'General Equivalent'], ['AE', 'Adjectival Equivalent']);
        }
        foreach ($fixed as [$abbr, $meaning]) {
            $abbreviations[] = ['abbr' => $abbr, 'meaning' => $meaning];
        }

        return ['abbreviations' => $abbreviations, 'activities' => $activities];
    }
}
```

- [ ] **Step 4: Run tests**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php`
Expected: PASS (7 tests). If `leafCategories()` returns a plain array/collection mismatch, adapt only the `foreach` source.

- [ ] **Step 5: Commit**

```bash
git add app/Services/ClassRecord/ClassRecordFooterBuilder.php tests/Feature/ClassRecord/ClassRecordFooterTest.php
git commit -m "feat(class-record): footer data builder (signatories, certifications, legend)"
```

---

### Task 4: PDF footer (numeric + compliance)

**Files:**
- Create: `resources/views/class-record/quarter-footer.blade.php`
- Modify: `app/Services/ClassRecord/ClassRecordPdfService.php` (constructor line 16; `buildHtml` ~line 355; `buildComplianceHtml` ~line 507)
- Test: `tests/Feature/ClassRecord/ClassRecordFooterTest.php`

**Interfaces:**
- Consumes: `ClassRecordFooterBuilder::build(...)` (Task 3).
- Produces: `ClassRecordPdfService::footerHtml(ClassRecord, ClassRecordQuarter): string` (public) — footer HTML used by both HTML builders.

- [ ] **Step 1: Write the failing tests** — append to `ClassRecordFooterTest.php`:

```php
    public function test_pdf_footer_html_contains_signatories_certifications_and_legend(): void
    {
        $teacher = User::factory()->create(['name' => 'Tess Teacher']);
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($record->fresh(), $quarter);

        foreach (['Prepared by:', 'Checked by:', 'Subject Teacher', 'Academic Unit Head',
            'Curriculum and Instruction Division Chief', 'Date submitted:', 'Date received:', 'Date checked:',
            'BOT approved Curriculum Guide', 'Legend:', 'Total Weighted Percentage'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('page-break-inside: avoid', $html);
        $this->assertStringNotContainsString('Scan to verify', $html);   // no signature yet → no QR
    }

    public function test_pdf_footer_shows_qr_once_something_is_signed(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($record->fresh(), $quarter);

        $this->assertStringContainsString('Digitally signed', $html);
        $this->assertStringContainsString('Scan to verify', $html);
    }

    public function test_quarter_pdf_renders_with_the_footer_for_an_empty_quarter(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        $this->makeQuarter($record);

        $bytes = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->exportQuarter($record->fresh(), 1);

        $this->assertStringStartsWith('%PDF', $bytes);
    }
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php --filter=pdf`
Expected: FAIL — `Call to undefined method …::footerHtml()`.

- [ ] **Step 3: Blade partial** — create `resources/views/class-record/quarter-footer.blade.php`:

```blade
{{-- Template footer for a class-record quarter. Neutral document styling; mPDF-safe (tables, no flex). --}}
@php
    $cell = 'vertical-align:top; padding:0 6px;';
    $line = 'border-top:0.6pt solid #222; margin-top:2px;';
@endphp
<div style="page-break-inside: avoid; margin-top:10px; font-size:7pt; color:#111;">
    <table style="width:100%; border-collapse:collapse;" autosize="1">
        <tr>
            <td style="{{ $cell }} width:34%;"><b>{{ $footer['signatories'][0]['label'] }}</b></td>
            <td style="{{ $cell }} width:66%;" colspan="2"><b>{{ $footer['signatories'][1]['label'] }}</b></td>
        </tr>
        <tr>
            @foreach ($footer['signatories'] as $s)
                <td style="{{ $cell }} padding-top:6px;">
                    <div style="height:30px;">
                        @if ($s['signature_uri'])
                            <img src="{{ $s['signature_uri'] }}" style="max-height:28px; max-width:150px;">
                        @endif
                    </div>
                    <div style="{{ $line }} font-weight:bold; text-transform:uppercase;">{{ $s['name'] ?: ' ' }}</div>
                    <div>{{ $s['position'] }}</div>
                    @if ($s['signed'])
                        <div style="font-size:6pt; color:#444;">Digitally signed{{ $s['signed_at'] ? ' · '.$s['signed_at'] : '' }}</div>
                    @endif
                    @foreach ($s['dates'] as $d)
                        <div>{{ $d['label'] }} <span style="border-bottom:0.4pt solid #666;">{{ $d['value'] ?: str_repeat('&nbsp;', 22) }}</span></div>
                    @endforeach
                </td>
            @endforeach
        </tr>
    </table>

    <div style="margin-top:8px; line-height:1.5;">
        @foreach ($footer['certifications'] as $i => $text)
            <div>{{ chr(97 + $i) }}. {{ $text }}</div>
        @endforeach
    </div>

    <table style="width:100%; border-collapse:collapse; margin-top:8px;" autosize="1">
        <tr>
            <td style="width:30%; vertical-align:top; padding-right:10px;">
                <b>Legend:</b>
                <table style="border-collapse:collapse; margin-top:2px;">
                    @foreach ($footer['legend']['abbreviations'] as $a)
                        <tr><td style="padding:0 8px 0 0; font-weight:bold;">{{ $a['abbr'] }}</td><td style="padding:0;">{{ $a['meaning'] }}</td></tr>
                    @endforeach
                </table>
            </td>
            @foreach (collect($footer['legend']['activities'])->chunk((int) max(1, ceil(count($footer['legend']['activities']) / 2))) as $chunk)
                <td style="width:30%; vertical-align:top; padding-right:10px;">
                    <table style="border-collapse:collapse; width:100%;">
                        <tr style="font-weight:bold;"><td style="padding-right:6px;">Activity</td><td style="padding-right:6px;">Title</td><td>Date</td></tr>
                        @foreach ($chunk as $act)
                            <tr><td style="padding-right:6px;">{{ $act['label'] }}</td><td style="padding-right:6px;">{{ $act['title'] }}</td><td>{{ $act['date'] }}</td></tr>
                        @endforeach
                    </table>
                </td>
            @endforeach
            @if ($footer['has_signature'])
                <td style="vertical-align:top; text-align:right; width:10%;">
                    <img src="data:image/svg+xml;base64,{{ $footer['qr_svg_base64'] }}" style="width:70px; height:70px;">
                    <div style="font-size:5.5pt; color:#444;">Scan to verify authenticity</div>
                </td>
            @endif
        </tr>
    </table>
</div>
```

- [ ] **Step 4: Wire into the PDF service** — in `ClassRecordPdfService.php`:

Constructor: `public function __construct(private readonly GradeComputationService $grader, private readonly ClassRecordFooterBuilder $footer) {}` (same namespace — no import needed).

Add the public method (above `buildStanineLegend`):

```php
    /** Template footer (signatories, certifications, legend) for a quarter's PDF/print. */
    public function footerHtml(ClassRecord $classRecord, ClassRecordQuarter $quarter): string
    {
        return view('class-record.quarter-footer', [
            'footer' => $this->footer->build($classRecord, $quarter),
        ])->render();
    }
```

In `buildHtml()` replace

```php
        // ── Stanine legend ────────────────────────────────────────────────────
        $out .= $this->buildStanineLegend($stanine);
```

with

```php
        // ── Template footer: signatories → certifications → legend ───────────
        $out .= $this->footerHtml($classRecord, $quarter);

        // ── Stanine legend ────────────────────────────────────────────────────
        $out .= $this->buildStanineLegend($stanine);
```

In `buildComplianceHtml()` insert `$out .= $this->footerHtml($classRecord, $quarter);` right after the `Compliance Rule` `</div>` (just before `$out .= '</body></html>';`). Confirm the compliance builder's parameter names with `sed -n 367,380p app/Services/ClassRecord/ClassRecordPdfService.php` and use its `ClassRecord`/`ClassRecordQuarter` variables.

- [ ] **Step 5: Run tests**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php`
Expected: all PASS (10 tests).

- [ ] **Step 6: Commit**

```bash
git add resources/views/class-record/quarter-footer.blade.php app/Services/ClassRecord/ClassRecordPdfService.php tests/Feature/ClassRecord/ClassRecordFooterTest.php
git commit -m "feat(class-record): template footer with signatures and legend in the quarter PDF"
```

---

### Task 5: Excel footer (numeric + compliance, single + Export All)

**Files:**
- Modify: `app/Services/ClassRecord/ClassRecordExcelService.php` (constructor line 22; numeric footer lines ~348-375; compliance footer lines ~602-633)
- Test: `tests/Feature/ClassRecord/ClassRecordFooterTest.php`

**Interfaces:**
- Consumes: `ClassRecordFooterBuilder::build(...)`.
- Produces: private `writeFooter(Worksheet $ws, int $startRow, array $footer, ?string $extraLine = null): int` in the Excel service (returns the next free row).

- [ ] **Step 1: Write the failing tests** — append to `ClassRecordFooterTest.php`:

```php
    private function sheetText(string $path): string
    {
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $text = [];
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, false, false, false) as $row) {
                foreach ($row as $v) {
                    if ($v !== null && $v !== '') {
                        $text[] = (string) $v;
                    }
                }
            }
        }

        return implode("\n", $text);
    }

    public function test_excel_quarter_has_the_template_footer(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $quarter = $this->makeQuarter($record);
        ClassRecordAssessment::create([
            'class_record_quarter_id' => $quarter->id, 'grading_category_id' => $this->category->id,
            'assessment_type' => 'formative', 'is_graded' => true, 'is_major' => false,
            'assessment_number' => 1, 'title' => 'Module 1', 'activity_date' => '2025-08-11',
            'max_score' => 10, 'sort_order' => 1,
        ]);

        $path = app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1);
        $text = $this->sheetText($path);

        foreach (['Prepared by:', 'Checked by:', 'Subject Teacher', 'Academic Unit Head',
            'Curriculum and Instruction Division Chief', 'Date submitted:', 'Date received:', 'Date checked:',
            'BOT approved Curriculum Guide', 'Legend:', 'Activity', 'Module 1'] as $needle) {
            $this->assertStringContainsString($needle, $text, $needle);
        }
        $this->assertStringNotContainsString('Approved by:', $text);
        $this->assertStringNotContainsString('Assessment Log:', $text);
    }

    public function test_excel_footer_marks_signed_stages_and_gives_the_verify_url(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeRecord($teacher);
        $this->makeQuarter($record);
        $this->actingAs($teacher)->postJson(route('class-records.submit', $record->id))->assertOk();

        $text = $this->sheetText(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportQuarter($record->fresh(), 1));

        $this->assertStringContainsString('Digitally signed', $text);
        $this->assertStringContainsString('/verify/doc/class-record/'.$record->id, $text);
    }

    public function test_export_all_puts_the_footer_on_every_quarter_sheet(): void
    {
        $record = $this->makeRecord(User::factory()->create());
        foreach ([1, 2, 3, 4] as $q) {
            $this->makeQuarter($record, $q);
        }

        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load(app(\App\Services\ClassRecord\ClassRecordExcelService::class)->exportAll($record->fresh()));

        $withFooter = collect($book->getAllSheets())->filter(
            fn ($s) => str_contains(json_encode($s->toArray(null, false, false, false)), 'BOT approved Curriculum Guide')
        );
        $this->assertCount(4, $withFooter);
    }
```

- [ ] **Step 2: Run to verify they fail**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php --filter=excel`
Expected: FAIL — old `Approved by:` / `Assessment Log:` still present, template text absent.

- [ ] **Step 3: Implement** — in `ClassRecordExcelService.php`:

Constructor: `public function __construct(private readonly GradeComputationService $grader, private readonly ClassRecordFooterBuilder $footer) {}`

Add this private method (above `addStanineSheet`):

```php
    /**
     * Template footer under the grid: signatories with date lines, the two
     * certifications, then the legend and Activity/Title/Date list. Mirrors
     * the layout of the Class Record Template workbooks (names at B/H/P,
     * legend at C/D, activity columns at I/K/Q and T/V/AB). Text only —
     * signature images and the QR live in the PDF; Excel gets a
     * "Digitally signed" note and the verification URL.
     */
    private function writeFooter(Worksheet $ws, int $row, array $footer, ?string $extraLine = null): int
    {
        $cols = ['prepared' => 'B', 'auh' => 'H', 'cid' => 'P'];
        $bold = fn (string $cell) => $ws->getStyle($cell)->getFont()->setBold(true);

        $ws->setCellValue("B{$row}", 'Prepared by:');
        $ws->setCellValue("F{$row}", 'Checked by:');
        $bold("B{$row}");
        $bold("F{$row}");

        $nameRow = $row + 2;
        foreach ($footer['signatories'] as $s) {
            $c = $cols[$s['key']];
            $ws->setCellValue("{$c}{$nameRow}", $s['name']);
            $bold("{$c}{$nameRow}");
            $ws->setCellValue($c.($nameRow + 1), $s['position']);
            $r = $nameRow + 2;
            if ($s['signed']) {
                $ws->setCellValue("{$c}{$r}", 'Digitally signed'.($s['signed_at'] ? ' · '.$s['signed_at'] : ''));
                $r++;
            }
            foreach ($s['dates'] as $d) {
                $ws->setCellValue("{$c}{$r}", trim($d['label'].' '.$d['value']));
                $r++;
            }
        }
        $row = $nameRow + 7;

        if ($footer['has_signature']) {
            $ws->setCellValue("B{$row}", 'Verify authenticity: '.$footer['verify_url']);
            $row++;
        }
        $row++;

        foreach ($footer['certifications'] as $i => $text) {
            $ws->setCellValue("B{$row}", chr(97 + $i).'. '.$text);
            $ws->mergeCells("B{$row}:AC{$row}");
            $ws->getStyle("B{$row}")->getAlignment()->setWrapText(true);
            $ws->getRowDimension($row)->setRowHeight($i === 0 ? 16 : 30);
            $row++;
        }
        $row++;

        $legendTop = $row;
        $ws->setCellValue("B{$row}", 'Legend:');
        $bold("B{$row}");
        $r = $row;
        foreach ($footer['legend']['abbreviations'] as $a) {
            $ws->setCellValue("C{$r}", $a['abbr']);
            $ws->setCellValue("D{$r}", $a['meaning']);
            $r++;
        }

        $activities = $footer['legend']['activities'];
        $half = (int) max(1, ceil(count($activities) / 2));
        foreach ([[0, ['I', 'K', 'Q']], [1, ['T', 'V', 'AB']]] as [$chunkIdx, [$cLabel, $cTitle, $cDate]]) {
            $ws->setCellValue("{$cLabel}{$legendTop}", 'Activity');
            $ws->setCellValue("{$cTitle}{$legendTop}", 'Title');
            $ws->setCellValue("{$cDate}{$legendTop}", 'Date');
            $bold("{$cLabel}{$legendTop}:{$cDate}{$legendTop}");
            $rr = $legendTop + 1;
            foreach (array_slice($activities, $chunkIdx * $half, $half) as $act) {
                $ws->setCellValue("{$cLabel}{$rr}", $act['label']);
                $ws->setCellValue("{$cTitle}{$rr}", $act['title']);
                $ws->setCellValue("{$cDate}{$rr}", $act['date']);
                $rr++;
            }
            $r = max($r, $rr);
        }

        if ($extraLine !== null) {
            $r++;
            $ws->setCellValue("B{$r}", $extraLine);
            $bold("B{$r}");
            $r++;
        }

        return $r;
    }
```

In `addQuarterSheet`, replace everything from `// ── Signature block (footer) ──` through the end of the `// Activity log` `foreach` loop (the block ending just before the column-width / freezePane code — view lines ~347-375 first) with:

```php
        // ── Template footer: signatories, certifications, legend ─────────────
        $footerRow = 13 + $students->count() + 3;
        $quarterModel = $classRecord->quarters->firstWhere('quarter', $quarter);
        $this->writeFooter($ws, $footerRow, $this->footer->build($classRecord, $quarterModel));
```

In `addComplianceQuarterSheet`, replace from `$footerRow = 13 + $students->count() + 3;` through the end of its `Activity Log` `foreach` loop (lines ~602-633) with:

```php
        $footerRow = 13 + $students->count() + 3;
        $quarterModel = $classRecord->quarters->firstWhere('quarter', $quarter);
        $this->writeFooter(
            $ws,
            $footerRow,
            $this->footer->build($classRecord, $quarterModel),
            'Compliance Rule: Pass threshold '.round($passThreshold * 100)."% — {$passLabel} / {$failLabel}",
        );
```

> Before editing, `grep -n "\$quarterModel\|\$qModel\|quarters->firstWhere" app/Services/ClassRecord/ClassRecordExcelService.php` — each sheet builder already has the `ClassRecordQuarter` row in a local variable; use that variable instead of re-deriving it when present.

- [ ] **Step 4: Run tests**

Run: `php artisan test tests/Feature/ClassRecord/ClassRecordFooterTest.php`
Expected: all PASS (13 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Services/ClassRecord/ClassRecordExcelService.php tests/Feature/ClassRecord/ClassRecordFooterTest.php
git commit -m "feat(class-record): template footer in the Excel export"
```

---

### Task 6: UI — Print button, PIN prompts, AUH button; amend spec; verify

**Files:**
- Modify: `resources/js/Pages/ClassRecord/Show.vue` (imports ~line 35; props ~line 42; workflow funcs ~1096-1119; header buttons ~1262-1270; quarter export links ~1333-1342; template end for the PIN modal)
- Modify: `docs/superpowers/specs/2026-10-02-class-record-print-signatories-design.md` (§4.4 print mechanism)

**Interfaces:**
- Consumes: page props `signoff {stage, canAuhCheck, canFinalCheck}`, `hasPin`; routes `class-records.submit|check-auh|check|quarters.pdf`; `usePinConfirm()` → `{ showPinModal, requestPin, confirmPin, cancelPin }`; `DigitalSignaturePin` props `show, hasPin, loading, confirmLabel, serverError` and events `confirm(pin|null)`, `cancel`.

- [ ] **Step 1: Imports + props** — in `Show.vue` `<script setup>` add:

```js
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import { usePinConfirm } from '@/Composables/usePinConfirm.js'
import { PrinterIcon } from '@heroicons/vue/24/outline'   // merge into the existing heroicons import if one exists
```

and to `defineProps({...})`:

```js
  hasPin:             { type: Boolean, default: false },
  signoff:            { type: Object,  default: () => ({ stage: 'draft', canAuhCheck: false, canFinalCheck: false }) },
```

- [ ] **Step 2: Workflow functions** — replace the existing `submitRecord()` and `checkRecord()` (lines ~1097-1119) with:

```js
const { showPinModal, requestPin, confirmPin, cancelPin } = usePinConfirm()
const signing = ref(false)
const signError = ref('')

// Every sign-off asks for the signer's PIN (if they have one) and posts it with the action.
async function postSignoff(routeName, pin, failMessage) {
  signing.value = true
  signError.value = ''
  try {
    await axios.post(route(routeName, props.classRecord.id), { pin })
    router.reload()
  } catch (err) {
    Swal.fire('Error', err.response?.data?.errors?.pin?.[0] ?? err.response?.data?.message ?? failMessage, 'error')
  } finally {
    signing.value = false
  }
}

async function submitRecord() {
  const confirmed = await confirmAction({
    title: 'Submit for Review?',
    text: 'The class record will be signed, locked for editing, and sent to the Academic Unit Head for review.',
    confirmText: 'Yes, Submit',
  })
  if (!confirmed) return
  requestPin((pin) => postSignoff('class-records.submit', pin, 'Failed to submit.'))
}

function checkAsUnitHead() {
  requestPin((pin) => postSignoff('class-records.check-auh', pin, 'Failed to check as Academic Unit Head.'))
}

function checkRecord() {
  requestPin((pin) => postSignoff('class-records.check', pin, 'Failed to mark as checked.'))
}

// Print = the same server-rendered PDF, sent to the browser's print dialog via a hidden same-origin iframe.
function printQuarter() {
  const url = route('class-records.quarters.pdf', { classRecord: props.classRecord.id, q: activeQuarter.value })
  const frame = document.createElement('iframe')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;'
  frame.onload = () => {
    try {
      frame.contentWindow.focus()
      frame.contentWindow.print()
    } catch {
      window.open(url, '_blank')   // fallback: open the PDF and print from its viewer
    }
    setTimeout(() => frame.remove(), 60000)
  }
  frame.src = url
  document.body.appendChild(frame)
}
```

> `confirmAction` and `activeQuarter` already exist in this file (used by the old `submitRecord` and the export links). If `activeQuarter` is a plain ref use `.value` as above; if it is a prop/reactive getter, use it without `.value`.

- [ ] **Step 3: Header buttons** — replace the two workflow buttons (lines ~1265-1270, `Submit for Review` and `Mark as Checked`) with:

```vue
          <AppButton v-if="classRecord.status === 'draft' && isCurrentSY && !isMonitorView" @click="submitRecord">
            Submit for Review
          </AppButton>
          <AppButton v-if="signoff.canAuhCheck" variant="success" @click="checkAsUnitHead">
            <CheckCircleIcon class="h-4 w-4" /> Check as Academic Unit Head
          </AppButton>
          <AppButton v-if="signoff.canFinalCheck" variant="success" @click="checkRecord">
            <CheckCircleIcon class="h-4 w-4" /> Mark as Checked
          </AppButton>
          <AppBadge v-if="signoff.stage === 'awaiting_auh'" color="amber">Awaiting Academic Unit Head</AppBadge>
          <AppBadge v-else-if="signoff.stage === 'awaiting_cid'" color="amber">Awaiting CID Chief</AppBadge>
```

> Keep the original `v-if` for the Submit button if it differs from the above (it was `classRecord.status === 'draft' && isCurrentSY`); only keep `&& !isMonitorView` if `isMonitorView` is a defined prop (it is: line 43). `AppBadge` `color="amber"` — confirm the supported colors with `grep -n "color" resources/js/Components/AppBadge.vue | head`; use an existing amber/yellow/slate value.

- [ ] **Step 4: Print link** — in the quarter export links block (~1333) add after the PDF link:

```vue
          <button type="button" @click="printQuarter"
            class="inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-slate-800 px-2 py-1 rounded hover:bg-slate-50">
            <PrinterIcon class="h-3.5 w-3.5" /> Print Q{{ activeQuarter }}
          </button>
```

- [ ] **Step 5: PIN modal** — near the end of the template (alongside the other modals, outside `AdminLayout` content if that is where siblings live) add:

```vue
    <DigitalSignaturePin
      :show="showPinModal"
      :has-pin="hasPin"
      :loading="signing"
      confirm-label="Sign & Continue"
      :server-error="signError"
      @confirm="confirmPin"
      @cancel="cancelPin"
    />
```

- [ ] **Step 6: Amend the spec** — in `docs/superpowers/specs/2026-10-02-class-record-print-signatories-design.md` §4.4 replace the "**Print:** …" bullet with:

```
- **Print:** client-side. A "Print Q#" button loads the existing quarter PDF URL into a hidden same-origin iframe and calls `contentWindow.print()` (fallback: open the PDF in a new tab). No server change; print output is identical to the PDF. (PDF-embedded JS via mPDF `SetJS` was rejected as unreliable in browser PDF viewers.)
```

- [ ] **Step 7: Build and manual verification**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && npm run build 2>&1 | tail -5"` — if `public/build` is shared with another session (see memory), use a worktree/throwaway container as in `feedback_scm_release_workflow.md` instead and do not overwrite `public/build` in the shared checkout.
Expected: build succeeds with no Vue compile errors.

Manual checks in the browser at `http://localhost:8080` (dev login is Google-only — do NOT forge a session; ask the user to log in or to run the click-through): open a class record → "Print Q1" opens the print dialog showing the A3 landscape page with the footer; "PDF Q1" and "Excel Q1" show the new footer; Submit prompts for the PIN when the user has one.

- [ ] **Step 8: Full regression**

Run: `php artisan test tests/Feature/ClassRecord tests/Unit/GradeComputationServiceTest.php`
Expected: only the 20 pre-existing failures listed in Global Constraints; all new tests PASS.

- [ ] **Step 9: Commit**

```bash
git add resources/js/Pages/ClassRecord/Show.vue docs/superpowers/specs/2026-10-02-class-record-print-signatories-design.md
git commit -m "feat(class-record): Print button, PIN-gated sign-off buttons, stage badges"
```

---

## Self-Review (done)

- **Spec coverage:** §4.1 workflow → Task 2 (service, endpoints, notifications, admin override, own-teacher block, shared record). §4.2 data + verify type → Task 1. §4.3 footer data → Task 3. §4.4 PDF/print → Task 4 + Task 6 (print mechanism amended, deviation documented). §4.5 Excel → Task 5. §4.6 UI → Task 6. §4.7 routes/props → Task 2. §5 testing → tests in Tasks 1-5 plus Task 6 manual/visual. Non-goals (return path, backfill, per-quarter, re-sign) intentionally absent.
- **Placeholders:** none; the only "adapt" notes are bounded (permission-attach API, `ClassRecordTeacher` columns, date format literal, local variable name for the quarter) and name exactly what to adjust.
- **Type consistency:** stage constants and strings (`teacher_submission`/`auh_check`/`cid_chief_check`), `build()` keys (`signatories`, `certifications`, `legend`, `verify_url`, `qr_svg_base64`, `has_signature`), `signoff` prop keys, route names (`class-records.check-auh`) match across tasks.
- **Review Focus coverage:** own-teacher (Task 2 test), wrong-PIN no-mutation (Task 2), shared records (Tasks 2, 3), no AUH/CID on file (Task 3), no assessments/students (Tasks 3, 4, 5).
