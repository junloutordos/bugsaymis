# AtlasGo Class Admission Slip Requests Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Students are notified in AtlasGo when attendance items need a Class Admission Slip, can request one (reason + optional image/PDF), and the Registrar reviews and issues it through the existing `AdmissionSlipService::issue()` workflow.

**Architecture:** Additive tables `admission_slip_requests` + `student_infraction_notices`. A student-scoped read (`AdmissionSlipService::pendingForStudent`) reuses the existing pending queries. `AdmissionSlipRequestService` owns submit/cancel/approve/reject (approve calls `issue()` per incident). A scheduled digest pushes FCM to students. New student API endpoints under `/api/mobile/student/portal/admission-slips`, a "Student Requests" tab on the Registrar page, and a new `admission_slips` feature in the Flutter app.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia + Vue 3 + Tailwind, MySQL, S3, FCM (kreait via `FcmService`), Flutter (Riverpod, dio, go_router, image_picker, file_picker).

**Spec:** `docs/superpowers/specs/2026-10-02-atlasgo-admission-slip-requests-design.md`

## Global Constraints

- Backend worktree: `/Users/junlou/bugsaymis-wt-slip-requests` (branch `feat/atlasgo-admission-slip-requests`, off `origin/main`). Flutter repo: `/Users/junlou/bugsaymis-mobile` (work on branch `feat/admission-slip-requests` there). Never edit `/Users/junlou/bugsaymis-docker/src/bugsaymis` (shared checkout, another session's files).
- Files go to the client as **base64 JSON only** — never `multipart/form-data` (Cloudflare WAF 403).
- S3: `Storage::disk('s3')` only, bucket private, serve via proxy routes bound to the owning record; S3 keys never come from client input.
- Controllers return `Inertia::render` for web pages; thin controllers, logic in `app/Services/`. No Blade views, no TypeScript, plain JS in Vue.
- Migrations: additive only (new tables), `down()` written, resumable (`Schema::hasTable` guard), no FK constraints (avoids MySQL 64-char FK name limit).
- Permissions: reuse `homeroom-attendance.admission-slip.issue` — **no new permission rows**.
- `Auth::user()->role_id` is never used; use `hasPermission()`.
- Dates Philippine locale on the frontend (`en-PH`); app timezone is `Asia/Manila`.
- Stage files **by name** (never `git add -A`/`.`), never `--no-verify`, never force push, **never merge to `main` or push** in this plan — deploy only when the user says so.
- Every commit message ends with:
  ```
  Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq
  ```
- Student infraction types seen by the app: `absence`, `tardy`, `cut_class`, `cutting_suspected` (shown to students as "Cut Class — for verification").
- `students` is a legacy non-transactional table: tests must keep student ids from the fixture, never look students up by name.

## Review Focus

1. **Science/Elective cut-class rows** (class record `section_id` is a synthetic section ≠ homeroom section) must appear in the student's list and be approvable — `pending($sectionId)` misses them. (Task 2, 5)
2. **Item resolved by the Registrar between submit and approve** → approve fails 422 with nothing partially issued and no stray notifications. (Task 5)
3. **Parent token on a student endpoint** — `ParentContact` and `Student` ids collide; endpoints must 403 for non-students. (Task 6)
4. **Bad documents**: non-base64, empty, SVG/HTML disguised as image, oversized → 422 and **no S3 write**. (Task 4)
5. **Students with no enrollment / no current SY / no FCM token**, and **re-running the digest** → empty list / silent skip / no duplicate push, never a 500. (Task 2, 3)

## Test command (used by every backend task)

Tests run in a throwaway container against a private scratch DB (the compose `php` container mounts only the shared checkout). One-time setup is Task 0. Define once per shell:

```bash
WT=/Users/junlou/bugsaymis-wt-slip-requests
SLIPTEST() { docker run --rm --network bugsaymis-docker_bugsaymis_network -e DB_DATABASE=bugsaymis_slipreq_scratch \
  -v $WT:/var/www/html/bugsaymis -v /Users/junlou/bugsaymis-docker/src/bugsaymis/vendor:/var/www/html/bugsaymis/vendor:ro \
  -w /var/www/html/bugsaymis bugsaymis-docker-php bash -c "echo 'memory_limit=1G' > /usr/local/etc/php/conf.d/zz-mem.ini; OTEL_SDK_DISABLED=true php artisan test $*"; }
```

First run of a session costs ~75s (migrate:fresh). `QueryException` "table already exists" means another session shares the DB — it should not, because of the scratch DB; if seen, re-check `DB_DATABASE`.

---

### Task 0: Worktree test harness

**Files:** none committed.

- [ ] **Step 1: Prepare the worktree**

```bash
cd /Users/junlou/bugsaymis-wt-slip-requests
cp /Users/junlou/bugsaymis-docker/src/bugsaymis/.env .env
mkdir -p storage/framework/{cache/data,sessions,views,testing} storage/logs bootstrap/cache
git status --short   # expect clean (spec + plan already committed)
```

- [ ] **Step 2: Create the scratch database**

```bash
docker compose -f /Users/junlou/bugsaymis-docker/docker-compose.yml exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS bugsaymis_slipreq_scratch"'
```

- [ ] **Step 3: Prove the harness with an existing test**

Define `SLIPTEST` (above), then: `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`
Expected: all pass (baseline). If `.env` is gitignored it stays untracked — do not stage it.

---

### Task 1: Schema, models, fixture trait

**Files:**
- Create: `database/migrations/2026_10_03_090000_create_admission_slip_requests_table.php`
- Create: `database/migrations/2026_10_03_090100_create_student_infraction_notices_table.php`
- Create: `app/Models/HomeroomAttendance/AdmissionSlipRequest.php`
- Create: `app/Models/HomeroomAttendance/StudentInfractionNotice.php`
- Create: `tests/Feature/HomeroomAttendance/Concerns/BuildsHomeroomFixtures.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipRequestSchemaTest.php`

**Interfaces:**
- Produces: `AdmissionSlipRequest` (table `admission_slip_requests`; fillable `student_id, section_id, school_year_id, items, reason, attachment_type, supporting_document_path, status, reviewed_by, reviewed_at, decision_note, admission_slip_ids`; casts `items` array, `admission_slip_ids` array, `reviewed_at` datetime; relations `student(): BelongsTo`, `reviewer(): BelongsTo`; scope `pending()`); `StudentInfractionNotice` (`$timestamps=false`, fillable `student_id,item_key,notified_at`).
- Produces: trait `BuildsHomeroomFixtures` with `setUpHomeroom(): void` (sets `$this->sy, $this->term, $this->option, $this->section`), `makeStudent(): Student`, `enrollInHomeroom(Student): void`, `makeHomeroomRecord(Student,string $date,string $status): AttendanceRecord`, `makeCutClass(Student,string $date,string $status='cut_class',?Section $classSection=null): ClassRecordAttendanceRecord`, `makeRegistrar(): User`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\HomeroomAttendance\StudentInfractionNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipRequestSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_have_expected_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('admission_slip_requests', [
            'student_id', 'section_id', 'school_year_id', 'items', 'reason', 'attachment_type',
            'supporting_document_path', 'status', 'reviewed_by', 'reviewed_at', 'decision_note', 'admission_slip_ids',
        ]));
        $this->assertTrue(Schema::hasColumns('student_infraction_notices', ['student_id', 'item_key', 'notified_at']));
    }

    public function test_request_casts_items_and_defaults_to_pending(): void
    {
        $req = AdmissionSlipRequest::create([
            'student_id' => 1, 'section_id' => 2, 'school_year_id' => 3,
            'items' => [['type' => 'homeroom', 'reference_id' => 9, 'date' => '2026-08-12', 'infraction_type' => 'absence']],
            'reason' => 'Fever',
        ])->fresh();

        $this->assertSame('pending', $req->status);
        $this->assertSame('absence', $req->items[0]['infraction_type']);
        $this->assertCount(1, AdmissionSlipRequest::pending()->get());
    }

    public function test_notice_is_unique_per_student_and_item(): void
    {
        StudentInfractionNotice::create(['student_id' => 1, 'item_key' => 'homeroom:5', 'notified_at' => now()]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        StudentInfractionNotice::create(['student_id' => 1, 'item_key' => 'homeroom:5', 'notified_at' => now()]);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipRequestSchemaTest.php`
Expected: FAIL (tables / class not found).

- [ ] **Step 3: Implement migrations**

`2026_10_03_090000_create_admission_slip_requests_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admission_slip_requests')) {
            return;
        }

        Schema::create('admission_slip_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('section_id');
            $table->unsignedBigInteger('school_year_id');
            $table->json('items');
            $table->string('reason', 255);
            $table->enum('attachment_type', ['medical_certificate', 'parent_letter'])->nullable();
            $table->string('supporting_document_path')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->json('admission_slip_ids')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'status']);
            $table->index(['section_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_slip_requests');
    }
};
```

`2026_10_03_090100_create_student_infraction_notices_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_infraction_notices')) {
            return;
        }

        Schema::create('student_infraction_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id');
            $table->string('item_key', 64);
            $table->timestamp('notified_at');

            $table->unique(['student_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_infraction_notices');
    }
};
```

- [ ] **Step 4: Implement models**

`app/Models/HomeroomAttendance/AdmissionSlipRequest.php`:

```php
<?php

namespace App\Models\HomeroomAttendance;

use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionSlipRequest extends Model
{
    protected $table = 'admission_slip_requests';

    protected $fillable = [
        'student_id', 'section_id', 'school_year_id', 'items', 'reason', 'attachment_type',
        'supporting_document_path', 'status', 'reviewed_by', 'reviewed_at', 'decision_note', 'admission_slip_ids',
    ];

    protected $casts = [
        'student_id'         => 'integer',
        'section_id'         => 'integer',
        'school_year_id'     => 'integer',
        'reviewed_by'        => 'integer',
        'items'              => 'array',
        'admission_slip_ids' => 'array',
        'reviewed_at'        => 'datetime',
    ];

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
```

`app/Models/HomeroomAttendance/StudentInfractionNotice.php`:

```php
<?php

namespace App\Models\HomeroomAttendance;

use Illuminate\Database\Eloquent\Model;

class StudentInfractionNotice extends Model
{
    public $timestamps = false;

    protected $table = 'student_infraction_notices';

    protected $fillable = ['student_id', 'item_key', 'notified_at'];

    protected $casts = ['student_id' => 'integer', 'notified_at' => 'datetime'];
}
```

- [ ] **Step 5: Create the shared fixture trait** (extracted from `AdmissionSlipTest`; the existing test is left untouched)

```php
<?php

namespace Tests\Feature\HomeroomAttendance\Concerns;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BuildsHomeroomFixtures
{
    protected SchoolYear $sy;

    protected AcademicTerm $term;

    protected GradingOption $option;

    protected Section $section;

    protected function setUpHomeroom(): void
    {
        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = $this->makeSection('Section-'.uniqid());
    }

    protected function makeSection(string $name): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => $name, 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    protected function makeStudent(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    protected function enrollInHomeroom(Student $student): void
    {
        StudentEnrollment::firstOrCreate(
            ['student_id' => $student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id],
            ['status' => 'enrolled', 'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01'],
        );
    }

    protected function makeHomeroomRecord(Student $student, string $date, string $status): AttendanceRecord
    {
        $taker = User::factory()->create();
        $attendanceDate = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $taker->id],
        );

        return AttendanceRecord::create([
            'homeroom_attendance_date_id' => $attendanceDate->id, 'student_id' => $student->id, 'status' => $status,
        ]);
    }

    /** Subject-level row. $classSection defaults to the homeroom; pass another Section to model Science Core/Elective synthetic sections. */
    protected function makeCutClass(Student $student, string $date, string $status = 'cut_class', ?Section $classSection = null, ?User $teacher = null): ClassRecordAttendanceRecord
    {
        $classSection ??= $this->section;
        $teacher ??= User::factory()->create();
        $subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject '.uniqid(),
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $classSection->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$classSection->levelid} {$classSection->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $crStudent = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
        ]);
        $attDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => $date, 'sort_order' => 1]);

        return ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $attDate->id, 'class_record_student_id' => $crStudent->id,
            'status' => $status, 'excused_status' => 'n_a',
        ]);
    }

    protected function makeRegistrar(): User
    {
        $user = User::factory()->create();
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.admission-slip.issue'],
            ['module' => 'HomeroomAttendance', 'description' => 'Issue Class Admission Slips'],
        );
        $role = \App\Models\Role::create(['name' => 'Registrar_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }
}
```

- [ ] **Step 6: Run to verify pass**

Run: `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipRequestSchemaTest.php`
Expected: 3 passed.

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_10_03_090000_create_admission_slip_requests_table.php database/migrations/2026_10_03_090100_create_student_infraction_notices_table.php app/Models/HomeroomAttendance/AdmissionSlipRequest.php app/Models/HomeroomAttendance/StudentInfractionNotice.php tests/Feature/HomeroomAttendance/Concerns/BuildsHomeroomFixtures.php tests/Feature/HomeroomAttendance/AdmissionSlipRequestSchemaTest.php
git commit -m "feat(slip-requests): schema + models for student admission slip requests" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 2: `pendingForStudent`

**Files:**
- Modify: `app/Services/HomeroomAttendance/AdmissionSlipService.php` (methods `pending`, `pendingAssertedCutClass`, `pendingSuspectedCuttingInstances`, `mapCuttingRows`; new `currentEnrollment`, `pendingForStudent`, `collectPending`)
- Test: `tests/Feature/HomeroomAttendance/PendingForStudentTest.php`

**Interfaces:**
- Consumes: `AdmissionSlipRequest` (Task 1).
- Produces: `AdmissionSlipService::currentEnrollment(int $studentId): ?StudentEnrollment` (current SY, status `enrolled`); `AdmissionSlipService::pendingForStudent(int $studentId): Collection` of arrays `{item_key, type, reference_id, student_id, student_name, date, infraction_type, subjects[], request_status: null|'pending'}`; and **every** item from `pending()` now also carries `item_key` (`"{type}:{reference_id}"`). Existing keys are unchanged.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class PendingForStudentTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    public function test_returns_only_this_students_items_with_item_keys(): void
    {
        $a = $this->makeStudent();
        $b = $this->makeStudent();
        $this->enrollInHomeroom($a);
        $this->enrollInHomeroom($b);
        $recA = $this->makeHomeroomRecord($a, '2026-08-12', 'absent');
        $this->makeHomeroomRecord($b, '2026-08-12', 'tardy');

        $items = app(AdmissionSlipService::class)->pendingForStudent($a->id);

        $this->assertCount(1, $items);
        $this->assertSame('homeroom:'.$recA->id, $items[0]['item_key']);
        $this->assertSame('absence', $items[0]['infraction_type']);
        $this->assertNull($items[0]['request_status']);
    }

    public function test_pending_for_section_also_carries_item_key(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $item = app(AdmissionSlipService::class)->pending($this->section->id)->first();

        $this->assertSame('homeroom:'.$rec->id, $item['item_key']);
    }

    public function test_teacher_marked_cut_class_in_a_synthetic_section_is_included(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $sci = $this->makeSection('SCI-'.uniqid());
        $car = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);

        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);

        $this->assertCount(1, $items);
        $this->assertSame('subject_cutting:'.$car->id, $items[0]['item_key']);
        $this->assertSame('cut_class', $items[0]['infraction_type']);
        // The section-wide Registrar queue never sees it (existing limitation).
        $this->assertCount(0, app(AdmissionSlipService::class)->pending($this->section->id));
    }

    public function test_suspected_cutting_is_included(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $this->makeHomeroomRecord($s, '2026-08-14', 'present');
        $this->makeCutClass($s, '2026-08-14', 'absent');

        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);

        $this->assertSame(['cutting_suspected'], $items->pluck('infraction_type')->all());
    }

    public function test_resolved_items_are_excluded(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $rec->update(['excused_status' => 'excused']);

        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }

    public function test_items_covered_by_a_pending_request_are_flagged(): void
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        AdmissionSlipRequest::create([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'items' => [['type' => 'homeroom', 'reference_id' => $rec->id, 'date' => '2026-08-12', 'infraction_type' => 'absence']],
            'reason' => 'Fever',
        ]);

        $this->assertSame('pending', app(AdmissionSlipService::class)->pendingForStudent($s->id)[0]['request_status']);
    }

    public function test_unenrolled_student_or_missing_school_year_yields_empty(): void
    {
        $s = $this->makeStudent();
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));

        $this->sy->update(['is_current' => false]);
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `SLIPTEST tests/Feature/HomeroomAttendance/PendingForStudentTest.php`
Expected: FAIL (`pendingForStudent` undefined; `item_key` missing).

- [ ] **Step 3: Implement.** In `AdmissionSlipService.php` add imports `use App\Models\FacultyLoading\SchoolYear; use App\Models\HomeroomAttendance\AdmissionSlipRequest; use App\Models\Registrar\StudentEnrollment;` then replace `pending()` through `mapCuttingRows()` with:

```php
    /** Infractions still awaiting a slip — whole-day (homeroom), teacher-asserted cut class, and detected mismatch, newest first. */
    public function pending(int $sectionId): Collection
    {
        return $this->collectPending($sectionId, null, null);
    }

    public function currentEnrollment(int $studentId): ?StudentEnrollment
    {
        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy) {
            return null;
        }

        return StudentEnrollment::where('student_id', $studentId)
            ->where('school_year_id', $sy->id)
            ->where('status', 'enrolled')
            ->first();
    }

    /**
     * The same queue scoped to one student. Subject-level rows are matched by
     * the student's own class-record membership, NOT by section, so Science
     * Core / Elective classes (whose class_records.section_id is a synthetic
     * section) are included. Each item carries request_status = 'pending'
     * when an open student request already covers it.
     */
    public function pendingForStudent(int $studentId): Collection
    {
        $enrollment = $this->currentEnrollment($studentId);
        if (! $enrollment) {
            return collect();
        }

        $openKeys = AdmissionSlipRequest::where('student_id', $studentId)->where('status', 'pending')->get()
            ->flatMap(fn ($r) => collect($r->items)->map(fn ($i) => $i['type'].':'.$i['reference_id']))
            ->all();

        return $this->collectPending((int) $enrollment->section_id, $studentId, (int) $enrollment->school_year_id)
            ->map(fn (array $item) => $item + ['request_status' => in_array($item['item_key'], $openKeys, true) ? 'pending' : null])
            ->values();
    }

    private function collectPending(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $homeroom = AttendanceRecord::query()
            ->whereIn('status', AttendanceRecord::INFRACTION_STATUSES)
            ->where('excused_status', 'n_a')
            ->when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId))
            ->with(['attendanceDate', 'student'])
            ->get()
            ->map(function (AttendanceRecord $r) {
                $infractionType = $r->status === 'absent' ? 'absence' : $r->status;
                $wholeDayStatus = $infractionType === 'absence' ? 'absent' : 'tardy';
                $date = $r->attendanceDate->date->toDateString();

                return [
                    'item_key' => 'homeroom:'.$r->id,
                    'type' => 'homeroom',
                    'reference_id' => $r->id,
                    'student_id' => $r->student_id,
                    'student_name' => trim("{$r->student->lastname}, {$r->student->firstname} {$r->student->middlename}"),
                    'date' => $date,
                    'infraction_type' => $infractionType,
                    'subjects' => $this->subjectTeacherRows($r->student_id, $date, $wholeDayStatus)
                        ->pluck('subject_name')->unique()->values()->all(),
                ];
            });

        return $homeroom
            ->concat($this->pendingAssertedCutClass($sectionId, $studentId, $schoolYearId))
            ->concat($this->pendingSuspectedCuttingInstances($sectionId, $studentId, $schoolYearId))
            ->sortByDesc('date')
            ->values();
    }

    /** Subject teacher directly marked Cut Class (CIM 3.6/3.6.2) — not yet resolved. */
    private function pendingAssertedCutClass(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->when(
                $studentId === null,
                fn ($q) => $q->where('cr.section_id', $sectionId),
                fn ($q) => $q->where('crs.student_id', $studentId)->where('cr.school_year_id', $schoolYearId),
            )
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', 'n_a')
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct()
            ->get();

        return $this->mapCuttingRows($rows, 'cut_class');
    }

    /** Subject Absent + Homeroom Present/Tardy on the same date, not yet resolved — a secondary safety net for a teacher who didn't use the Cut Class status directly. */
    private function pendingSuspectedCuttingInstances(int $sectionId, ?int $studentId, ?int $schoolYearId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->join('homeroom_attendance_dates as had', function ($join) use ($sectionId) {
                $join->on('had.date', '=', 'cad.date')->where('had.section_id', '=', $sectionId);
            })
            ->join('homeroom_attendance_records as har', function ($join) {
                $join->on('har.homeroom_attendance_date_id', '=', 'had.id')
                    ->on('har.student_id', '=', 'crs.student_id');
            })
            ->when($studentId !== null, fn ($q) => $q->where('crs.student_id', $studentId)->where('cr.school_year_id', $schoolYearId))
            ->where('car.status', 'absent')
            ->where('car.excused_status', 'n_a')
            ->whereIn('har.status', ['present', 'tardy'])
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct()
            ->get();

        return $this->mapCuttingRows($rows, 'cutting_suspected');
    }

    /** @param Collection<int, object{class_record_attendance_record_id:int, student_id:int, date:string, subject_name:string}> $rows */
    private function mapCuttingRows(Collection $rows, string $infractionType): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $students = Student::whereIn('id', $rows->pluck('student_id')->unique())->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'item_key' => 'subject_cutting:'.$row->class_record_attendance_record_id,
            'type' => 'subject_cutting',
            'reference_id' => $row->class_record_attendance_record_id,
            'student_id' => $row->student_id,
            'student_name' => $students->has($row->student_id)
                ? trim("{$students[$row->student_id]->lastname}, {$students[$row->student_id]->firstname} {$students[$row->student_id]->middlename}")
                : 'Unknown Student',
            'date' => $row->date,
            'infraction_type' => $infractionType,
            'subjects' => [$row->subject_name],
        ]);
    }
```

- [ ] **Step 4: Run new + existing tests**

Run: `SLIPTEST tests/Feature/HomeroomAttendance`
Expected: all pass (existing `AdmissionSlipTest`, `CutClassIntegrationTest` still green, proving `pending()` is unchanged).

- [ ] **Step 5: Commit**

```bash
git add app/Services/HomeroomAttendance/AdmissionSlipService.php tests/Feature/HomeroomAttendance/PendingForStudentTest.php
git commit -m "feat(slip-requests): student-scoped pending infractions with item keys" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 3: Student push + digest command + schedule

**Files:**
- Create: `app/Services/StudentAttendance/StudentPushService.php`
- Create: `app/Services/HomeroomAttendance/StudentInfractionDigestService.php`
- Create: `app/Console/Commands/NotifyStudentsOfAdmissionSlips.php`
- Modify: `routes/console.php` (append two `Schedule::command` lines after the `meetings:purge-audio` line)
- Test: `tests/Feature/HomeroomAttendance/StudentInfractionDigestTest.php`

**Interfaces:**
- Consumes: `AdmissionSlipService::pendingForStudent` (Task 2), `StudentInfractionNotice` (Task 1), `FcmService::send(string $token, string $title, string $body, array $data = []): bool`, `StudentCredential->fcm_device_token`, `SchoolCalendarService::isSchoolDay(string $date, ?int $gradeLevel = null): bool`.
- Produces: `StudentPushService::send(int $studentId, string $title, string $body, array $data = []): bool` (false when no token); `StudentInfractionDigestService::run(bool $morning, ?CarbonInterface $now = null): array{students:int, pushed:int, no_token:int}`; command `admission-slips:notify-students {--morning}`.

Behaviour: skip entirely on non-school days. Evening run pushes students having items whose key is not in `student_infraction_notices`, then records those keys. Morning run reminds students having items with `request_status === null` and `date` within the last 14 days (`REMINDER_WINDOW_DAYS`), regardless of notices. A student with no token counts toward `no_token`, and their notices are **not** recorded (so they are told once they register a token).

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\StudentInfractionNotice;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\StudentInfractionDigestService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class StudentInfractionDigestTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Carbon::setTestNow('2026-08-12 16:30:00'); // Wednesday

        $this->sent = [];
        $this->mock(FcmService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function ($token, $title, $body, $data = []) {
                $this->sent[] = compact('token', 'title', 'body', 'data');

                return true;
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function studentWithToken(?string $token = 'tok-1'): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        if ($token) {
            StudentCredential::create(['student_id' => $s->id, 'email' => "s{$s->id}@x.test", 'password' => 'secret123', 'status' => 'active', 'fcm_device_token' => $token]);
        }

        return $s;
    }

    public function test_evening_run_pushes_once_and_is_idempotent(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');

        $r1 = app(StudentInfractionDigestService::class)->run(false);
        $r2 = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(1, $r1['pushed']);
        $this->assertSame(0, $r2['pushed']);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('2', $this->sent[0]['body']);
        $this->assertSame('admission_slip_needed', $this->sent[0]['data']['type']);
        $this->assertSame(2, StudentInfractionNotice::where('student_id', $s->id)->count());
    }

    public function test_new_item_after_first_run_triggers_another_push(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        app(StudentInfractionDigestService::class)->run(false);
        $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(1, $r['pushed']);
        $this->assertCount(2, $this->sent);
    }

    public function test_morning_run_reminds_only_unrequested_recent_items(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $this->makeHomeroomRecord($s, '2026-07-01', 'absent'); // older than 14 days → ignored
        app(StudentInfractionDigestService::class)->run(false);
        $this->sent = [];

        $r = app(StudentInfractionDigestService::class)->run(true);

        $this->assertSame(1, $r['pushed']);
        $this->assertStringContainsString('1 attendance', $this->sent[0]['body']);
    }

    public function test_student_without_token_is_skipped_silently_and_not_marked_notified(): void
    {
        $s = $this->studentWithToken(null);
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(['students' => 1, 'pushed' => 0, 'no_token' => 1], $r);
        $this->assertSame(0, StudentInfractionNotice::count());
    }

    public function test_non_school_day_does_nothing(): void
    {
        $s = $this->studentWithToken();
        $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        Carbon::setTestNow('2026-08-15 16:30:00'); // Saturday

        $r = app(StudentInfractionDigestService::class)->run(false);

        $this->assertSame(['students' => 0, 'pushed' => 0, 'no_token' => 0], $r);
        $this->assertSame([], $this->sent);
    }

    public function test_command_runs_and_reports(): void
    {
        $this->artisan('admission-slips:notify-students')->assertExitCode(0);
        $this->artisan('admission-slips:notify-students --morning')->assertExitCode(0);
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `SLIPTEST tests/Feature/HomeroomAttendance/StudentInfractionDigestTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement `StudentPushService`**

```php
<?php

namespace App\Services\StudentAttendance;

use App\Models\StudentCredential;

/** Thin student-facing wrapper over FcmService — students store their token on student_credentials. */
class StudentPushService
{
    public function __construct(private FcmService $fcm)
    {
    }

    /** @return bool false when the student has no registered device token or the send failed */
    public function send(int $studentId, string $title, string $body, array $data = []): bool
    {
        $token = StudentCredential::where('student_id', $studentId)->value('fcm_device_token');
        if (! $token) {
            return false;
        }

        return $this->fcm->send($token, $title, $body, array_map('strval', $data));
    }
}
```

- [ ] **Step 4: Implement `StudentInfractionDigestService`**

```php
<?php

namespace App\Services\HomeroomAttendance;

use App\Models\FacultyLoading\SchoolYear;
use App\Models\HomeroomAttendance\StudentInfractionNotice;
use App\Models\Registrar\StudentEnrollment;
use App\Services\SchoolCalendarService;
use App\Services\StudentAttendance\StudentPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * End-of-day digest + morning reminder telling students they have attendance
 * items that need a Class Admission Slip. A digest (not a per-save push) so a
 * teacher correcting a mark within the day never notifies the student.
 */
class StudentInfractionDigestService
{
    public const REMINDER_WINDOW_DAYS = 14;

    public function __construct(
        private AdmissionSlipService $slips,
        private StudentPushService $push,
        private SchoolCalendarService $calendar,
    ) {
    }

    /** @return array{students:int, pushed:int, no_token:int} */
    public function run(bool $morning, ?Carbon $now = null): array
    {
        $now ??= now();
        $result = ['students' => 0, 'pushed' => 0, 'no_token' => 0];

        $sy = SchoolYear::where('is_current', true)->first();
        if (! $sy || ! $this->calendar->isSchoolDay($now->toDateString())) {
            return $result;
        }

        StudentEnrollment::where('school_year_id', $sy->id)->where('status', 'enrolled')
            ->pluck('student_id')->unique()
            ->each(function (int $studentId) use ($morning, $now, &$result) {
                $items = $this->itemsToTell($studentId, $morning, $now);
                if ($items->isEmpty()) {
                    return;
                }

                $result['students']++;
                $count = $items->count();
                $sent = $this->push->send(
                    $studentId,
                    'Class Admission Slip needed',
                    $morning
                        ? "Reminder: you still have {$count} attendance item(s) that need a Class Admission Slip."
                        : "You have {$count} attendance item(s) that need a Class Admission Slip.",
                    ['type' => 'admission_slip_needed'],
                );

                if (! $sent) {
                    $result['no_token']++;

                    return;
                }

                $result['pushed']++;
                if (! $morning) {
                    foreach ($items as $item) {
                        StudentInfractionNotice::firstOrCreate(
                            ['student_id' => $studentId, 'item_key' => $item['item_key']],
                            ['notified_at' => $now],
                        );
                    }
                }
            });

        return $result;
    }

    private function itemsToTell(int $studentId, bool $morning, Carbon $now): Collection
    {
        $items = $this->slips->pendingForStudent($studentId);

        if ($morning) {
            $cutoff = $now->copy()->subDays(self::REMINDER_WINDOW_DAYS)->toDateString();

            return $items->filter(fn ($i) => $i['request_status'] === null && $i['date'] >= $cutoff)->values();
        }

        $known = StudentInfractionNotice::where('student_id', $studentId)->pluck('item_key')->all();

        return $items->reject(fn ($i) => in_array($i['item_key'], $known, true))->values();
    }
}
```

Note: `SchoolCalendarService` namespace — confirm with `grep -rn "class SchoolCalendarService" app` and fix the `use` line if it is not `App\Services\SchoolCalendarService`.

- [ ] **Step 5: Implement the command**

```php
<?php

namespace App\Console\Commands;

use App\Services\HomeroomAttendance\StudentInfractionDigestService;
use Illuminate\Console\Command;

class NotifyStudentsOfAdmissionSlips extends Command
{
    protected $signature = 'admission-slips:notify-students {--morning : Send the morning reminder instead of the end-of-day digest}';

    protected $description = 'Push AtlasGo students who have attendance items that need a Class Admission Slip';

    public function handle(StudentInfractionDigestService $digest): int
    {
        $r = $digest->run((bool) $this->option('morning'));
        $this->info("students={$r['students']} pushed={$r['pushed']} no_token={$r['no_token']}");

        return self::SUCCESS;
    }
}
```

- [ ] **Step 6: Register the schedule** — in `routes/console.php`, after the `meetings:purge-audio` line add:

```php
// Class Admission Slip nudges to AtlasGo students (school days only — the service also checks the calendar).
Schedule::command('admission-slips:notify-students')->weekdays()->dailyAt('16:30')->withoutOverlapping();
Schedule::command('admission-slips:notify-students --morning')->weekdays()->dailyAt('07:30')->withoutOverlapping();
```

- [ ] **Step 7: Run tests** — `SLIPTEST tests/Feature/HomeroomAttendance/StudentInfractionDigestTest.php` → 6 passed. Also `SLIPTEST --filter=ScheduleTest` if a scheduler test exists (`grep -rl "Schedule" tests | head`); expect pass.

- [ ] **Step 8: Commit**

```bash
git add app/Services/StudentAttendance/StudentPushService.php app/Services/HomeroomAttendance/StudentInfractionDigestService.php app/Console/Commands/NotifyStudentsOfAdmissionSlips.php routes/console.php tests/Feature/HomeroomAttendance/StudentInfractionDigestTest.php
git commit -m "feat(slip-requests): evening digest + morning reminder push for students" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 4: Document store + request submit/cancel

**Files:**
- Create: `app/Services/HomeroomAttendance/AdmissionSlipDocumentStore.php`
- Create: `app/Services/HomeroomAttendance/AdmissionSlipRequestService.php`
- Modify: `app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php` (`DOCUMENT_TYPES` const and `storeDocument()` method)
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipRequestServiceTest.php`

**Interfaces:**
- Consumes: `pendingForStudent`, `currentEnrollment` (Task 2), models (Task 1), `NotificationService::notifyUser`.
- Produces: `AdmissionSlipDocumentStore::TYPES` (`['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg']`), `AdmissionSlipDocumentStore::store(string $dataUri, int $studentId): string` (S3 key; aborts 422 on bad input); `AdmissionSlipRequestService::submit(int $studentId, array $itemKeys, string $reason, ?string $attachmentType, ?string $documentBase64): AdmissionSlipRequest`; `AdmissionSlipRequestService::cancel(AdmissionSlipRequest $request, int $studentId): void`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestServiceTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function svc(): AdmissionSlipRequestService
    {
        return app(AdmissionSlipRequestService::class);
    }

    private function absentStudent(): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        return [$s, 'homeroom:'.$rec->id, $rec];
    }

    public function test_submit_creates_pending_request_and_notifies_registrars(): void
    {
        $registrar = $this->makeRegistrar();
        [$s, $key] = $this->absentStudent();

        $req = $this->svc()->submit($s->id, [$key], 'Fever', 'medical_certificate', 'data:image/png;base64,'.self::PNG);

        $this->assertSame('pending', $req->status);
        $this->assertSame($this->section->id, $req->section_id);
        $this->assertSame('absence', $req->items[0]['infraction_type']);
        $this->assertNotNull($req->supporting_document_path);
        Storage::disk('s3')->assertExists($req->supporting_document_path);
        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $registrar->id)->count());
    }

    public function test_submit_without_document_is_allowed(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $this->assertNull($req->supporting_document_path);
    }

    public function test_cannot_request_another_students_item(): void
    {
        [, $key] = $this->absentStudent();
        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);

        $this->expectException(HttpException::class);
        $this->svc()->submit($other->id, [$key], 'Not mine', null, null);
    }

    public function test_cannot_request_the_same_item_twice(): void
    {
        [$s, $key] = $this->absentStudent();
        $this->svc()->submit($s->id, [$key], 'Fever', null, null);

        $this->expectException(HttpException::class);
        $this->svc()->submit($s->id, [$key], 'Again', null, null);
    }

    public function test_empty_selection_is_rejected(): void
    {
        [$s] = $this->absentStudent();
        $this->expectException(HttpException::class);
        $this->svc()->submit($s->id, [], 'x', null, null);
    }

    /** @dataProvider badDocuments */
    public function test_bad_documents_are_rejected_and_nothing_is_written(string $payload): void
    {
        [$s, $key] = $this->absentStudent();

        try {
            $this->svc()->submit($s->id, [$key], 'Fever', 'parent_letter', $payload);
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, AdmissionSlipRequest::count());
    }

    public static function badDocuments(): array
    {
        return [
            'not base64' => ['data:image/png;base64,@@@not-base64@@@'],
            'empty' => ['data:image/png;base64,'],
            'svg disguised as png' => ['data:image/png;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
            'html' => ['data:text/html;base64,'.base64_encode('<html><script>1</script></html>')],
            'oversized' => ['data:image/png;base64,'.base64_encode(str_repeat("\x89PNG", 3_000_000))],
        ];
    }

    public function test_student_can_cancel_own_pending_request_only(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $stranger = $this->makeStudent();

        try {
            $this->svc()->cancel($req, $stranger->id);
            $this->fail('expected 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->svc()->cancel($req, $s->id);
        $this->assertSame('cancelled', $req->fresh()->status);

        $this->expectException(HttpException::class);
        $this->svc()->cancel($req->fresh(), $s->id); // no longer pending
    }

    public function test_cancelled_item_can_be_requested_again(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $this->svc()->cancel($req, $s->id);

        $again = $this->svc()->submit($s->id, [$key], 'Fever again', null, null);
        $this->assertSame('pending', $again->status);
    }
}
```

(`HttpResponseException` import above is unused — remove it when writing the file.)

- [ ] **Step 2: Run to verify failure** — `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipRequestServiceTest.php` → FAIL (classes not found).

- [ ] **Step 3: Implement `AdmissionSlipDocumentStore`**

```php
<?php

namespace App\Services\HomeroomAttendance;

use Illuminate\Support\Facades\Storage;

/** Validated storage for Class Admission Slip supporting documents (web Registrar upload + AtlasGo student upload). */
class AdmissionSlipDocumentStore
{
    /** Extension → Content-Type allowlist — no SVG/HTML, ever. */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
    ];

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @return string the private S3 key */
    public function store(string $dataUri, int $studentId): string
    {
        [, $base64] = str_contains($dataUri, ',') ? explode(',', $dataUri, 2) : [null, $dataUri];
        $data = base64_decode($base64, true);

        abort_if($data === false || $data === '', 422, 'The attached file could not be read.');
        abort_if(strlen($data) > self::MAX_BYTES, 422, 'The attached file is too large (max 8 MB).');

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $extension = array_search($mime, self::TYPES, true);
        abort_unless($extension, 422, 'Unsupported file type. Only PDF, PNG, and JPEG are allowed.');

        $s3Key = 'homeroom-attendance/admission-slips/'.$studentId.'/'.uniqid('doc_', true).'.'.$extension;
        Storage::disk('s3')->put($s3Key, $data);

        return $s3Key;
    }
}
```

- [ ] **Step 4: Point the web controller at it.** In `AdmissionSlipController.php` replace the `DOCUMENT_TYPES` constant with `private const DOCUMENT_TYPES = AdmissionSlipDocumentStore::TYPES;` (add `use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;`) and replace the whole `storeDocument()` body with `return app(AdmissionSlipDocumentStore::class)->store($dataUri, $studentId);`. Run `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipTest.php` → still green (documents, IDOR/XSS tests included).

- [ ] **Step 5: Implement `AdmissionSlipRequestService` (submit/cancel + registrar notification; approve/reject are added in Task 5)**

```php
<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;

class AdmissionSlipRequestService
{
    public const REGISTRAR_PERMISSION = 'homeroom-attendance.admission-slip.issue';

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipDocumentStore $documents,
    ) {
    }

    /** @param array<int,string> $itemKeys keys from AdmissionSlipService::pendingForStudent */
    public function submit(int $studentId, array $itemKeys, string $reason, ?string $attachmentType, ?string $documentBase64): AdmissionSlipRequest
    {
        $itemKeys = array_values(array_unique($itemKeys));
        abort_if($itemKeys === [], 422, 'Select at least one attendance item.');

        $enrollment = $this->slips->currentEnrollment($studentId);
        abort_if(! $enrollment, 422, 'You are not enrolled in the current school year.');

        $available = $this->slips->pendingForStudent($studentId)->keyBy('item_key');
        $items = [];
        foreach ($itemKeys as $key) {
            $item = $available->get($key);
            abort_if(! $item, 422, 'One or more selected items no longer need a slip.');
            abort_if($item['request_status'] === 'pending', 422, 'One or more selected items already have a pending request.');
            $items[] = [
                'type' => $item['type'],
                'reference_id' => $item['reference_id'],
                'date' => $item['date'],
                'infraction_type' => $item['infraction_type'],
            ];
        }

        // Validate + store the document only after every cheap check passed (no orphaned S3 objects on a 422).
        $path = $documentBase64 ? $this->documents->store($documentBase64, $studentId) : null;

        $request = AdmissionSlipRequest::create([
            'student_id' => $studentId,
            'section_id' => $enrollment->section_id,
            'school_year_id' => $enrollment->school_year_id,
            'items' => $items,
            'reason' => $reason,
            'attachment_type' => $attachmentType,
            'supporting_document_path' => $path,
        ]);

        $this->notifyRegistrars($request);

        return $request;
    }

    public function cancel(AdmissionSlipRequest $request, int $studentId): void
    {
        abort_unless($request->student_id === $studentId, 404);
        abort_unless($request->status === 'pending', 422, 'Only pending requests can be cancelled.');

        $request->update(['status' => 'cancelled']);
    }

    private function notifyRegistrars(AdmissionSlipRequest $request): void
    {
        $student = Student::find($request->student_id);
        $name = $student ? trim("{$student->lastname}, {$student->firstname}") : 'A student';
        $count = count($request->items);

        $registrars = User::where('status', '<>', 'inactive')
            ->whereIn('id', fn ($q) => $q->select('role_user.user_id')->from('role_user')
                ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('permissions.name', self::REGISTRAR_PERMISSION))
            ->get();

        foreach ($registrars as $user) {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip Request',
                referenceNo: 'Request #'.$request->id,
                newStatus: 'Pending',
                url: route('homeroom-attendance.admission-slips.index', ['section' => $request->section_id]),
                remarks: "{$name} — {$count} item(s)",
            );
        }
    }
}
```

- [ ] **Step 6: Run tests** — `SLIPTEST tests/Feature/HomeroomAttendance` → all pass.

- [ ] **Step 7: Commit**

```bash
git add app/Services/HomeroomAttendance/AdmissionSlipDocumentStore.php app/Services/HomeroomAttendance/AdmissionSlipRequestService.php app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php tests/Feature/HomeroomAttendance/AdmissionSlipRequestServiceTest.php
git commit -m "feat(slip-requests): student request submit/cancel + shared validated document store" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 5: Approve / reject

**Files:**
- Modify: `app/Services/HomeroomAttendance/AdmissionSlipRequestService.php` (constructor + two methods + helper)
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipRequestReviewTest.php`

**Interfaces:**
- Consumes: Task 4 service, `AdmissionSlipService::issue(array $data, int $issuedByUserId, int $academicTermId): AdmissionSlip`, `RosterService::currentSchoolYear()/currentAcademicTerm()`, `StudentPushService::send` (Task 3).
- Produces: `approve(AdmissionSlipRequest $request, int $reviewerId, string $excusedStatus, ?int $offenseCount = null, ?string $attachmentType = null, ?string $note = null): AdmissionSlipRequest`; `reject(AdmissionSlipRequest $request, int $reviewerId, string $note): AdmissionSlipRequest`.

Rules: one slip per distinct `(infraction_type, date)` group; default offense count — `absence` 1, `tardy` null, cut types = items in the group; an explicit `$offenseCount` is allowed only when the request has exactly one group (422 otherwise). All items must still be pending **before** anything is issued.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\StudentCredential;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\StudentAttendance\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestReviewTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
        $this->pushes = [];
        $this->mock(FcmService::class, function ($m) {
            $m->shouldReceive('send')->andReturnUsing(function ($token, $title, $body, $data = []) {
                $this->pushes[] = compact('title', 'body', 'data');

                return true;
            });
        });
    }

    private function svc(): AdmissionSlipRequestService
    {
        return app(AdmissionSlipRequestService::class);
    }

    private function student(): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        StudentCredential::create(['student_id' => $s->id, 'email' => "s{$s->id}@x.test", 'password' => 'secret123', 'status' => 'active', 'fcm_device_token' => 'tok']);

        return $s;
    }

    public function test_approve_issues_one_slip_per_incident_and_links_rows(): void
    {
        $s = $this->student();
        $r1 = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $r2 = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$r1->id, 'homeroom:'.$r2->id], 'Fever', 'medical_certificate', null);
        $registrar = $this->makeRegistrar();

        $approved = $this->svc()->approve($req, $registrar->id, 'excused');

        $this->assertSame('approved', $approved->status);
        $this->assertCount(2, $approved->admission_slip_ids);
        $this->assertSame(2, AdmissionSlip::where('student_id', $s->id)->where('excused_status', 'excused')->count());
        $this->assertSame('excused', $r1->fresh()->excused_status);
        $this->assertSame('excused', $r2->fresh()->excused_status);
        $this->assertSame($registrar->id, $approved->reviewed_by);
        $this->assertSame('Fever', AdmissionSlip::find($approved->admission_slip_ids[0])->reason);
        $this->assertSame('admission_slip_decision', $this->pushes[0]['data']['type']);
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($s->id));
    }

    public function test_cut_class_in_a_synthetic_section_is_approvable_with_default_count(): void
    {
        $s = $this->student();
        $sci = $this->makeSection('SCI-'.uniqid());
        $c1 = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);
        $c2 = $this->makeCutClass($s, '2026-08-13', 'cut_class', $sci);
        $req = $this->svc()->submit($s->id, ['subject_cutting:'.$c1->id, 'subject_cutting:'.$c2->id], 'Overslept', null, null);

        $approved = $this->svc()->approve($req, $this->makeRegistrar()->id, 'unexcused');

        $this->assertCount(1, $approved->admission_slip_ids); // same (type,date) → one slip
        $slip = AdmissionSlip::find($approved->admission_slip_ids[0]);
        $this->assertSame(2, $slip->offense_count);
        $this->assertSame($this->section->id, $slip->section_id);
        $this->assertSame('unexcused', $c1->fresh()->excused_status);
        $this->assertSame('unexcused', $c2->fresh()->excused_status);
    }

    public function test_explicit_offense_count_only_for_single_incident(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'tardy');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'tardy');
        $multi = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Traffic', null, null);

        try {
            $this->svc()->approve($multi, $this->makeRegistrar()->id, 'excused', 15);
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('pending', $multi->fresh()->status);

        $this->svc()->cancel($multi, $s->id);
        $single = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Traffic', null, null);
        $approved = $this->svc()->approve($single, $this->makeRegistrar()->id, 'excused', 15);
        $this->assertSame(15, AdmissionSlip::find($approved->admission_slip_ids[0])->offense_count);
    }

    public function test_item_resolved_meanwhile_fails_cleanly_with_nothing_issued(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $b = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id, 'homeroom:'.$b->id], 'Fever', null, null);
        $registrar = $this->makeRegistrar();

        // Registrar resolves item B directly in the meantime.
        app(AdmissionSlipService::class)->issue([
            'student_id' => $s->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);
        $before = AdmissionSlip::count();
        $notificationsBefore = DatabaseNotification::count();

        try {
            $this->svc()->approve($req, $registrar->id, 'excused');
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame($before, AdmissionSlip::count());
        $this->assertSame($notificationsBefore, DatabaseNotification::count());
        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame('n_a', AttendanceRecord::find($a->id)->excused_status);
    }

    public function test_cannot_review_twice(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);
        $this->svc()->reject($req, $this->makeRegistrar()->id, 'Need a medical certificate');

        $this->expectException(HttpException::class);
        $this->svc()->approve($req->fresh(), $this->makeRegistrar()->id, 'excused');
    }

    public function test_reject_requires_note_pushes_student_and_returns_items_to_needs_slip(): void
    {
        $s = $this->student();
        $a = $this->makeHomeroomRecord($s, '2026-08-11', 'absent');
        $req = $this->svc()->submit($s->id, ['homeroom:'.$a->id], 'Fever', null, null);

        try {
            $this->svc()->reject($req, $this->makeRegistrar()->id, '  ');
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $rejected = $this->svc()->reject($req, $this->makeRegistrar()->id, 'Attach a medical certificate');

        $this->assertSame('rejected', $rejected->status);
        $this->assertSame('Attach a medical certificate', $rejected->decision_note);
        $this->assertStringContainsString('Attach a medical certificate', $this->pushes[0]['body']);
        $items = app(AdmissionSlipService::class)->pendingForStudent($s->id);
        $this->assertNull($items[0]['request_status']);
    }
}
```

- [ ] **Step 2: Run to verify failure** — `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipRequestReviewTest.php` → FAIL (`approve` undefined).

- [ ] **Step 3: Implement.** Add to `AdmissionSlipRequestService` constructor: `private RosterService $roster, private StudentPushService $push,` (imports `App\Services\StudentAttendance\StudentPushService`), then add:

```php
    public function approve(
        AdmissionSlipRequest $request,
        int $reviewerId,
        string $excusedStatus,
        ?int $offenseCount = null,
        ?string $attachmentType = null,
        ?string $note = null,
    ): AdmissionSlipRequest {
        abort_unless($request->status === 'pending', 422, 'This request has already been reviewed.');

        $groups = collect($request->items)->groupBy(fn ($i) => $i['infraction_type'].'|'.$i['date']);
        abort_if($offenseCount !== null && $groups->count() > 1, 422, 'A count can only be set when the request covers a single incident.');

        // Every item must still be unresolved BEFORE issuing anything — issue() sends notifications.
        $stillPending = $this->slips->pendingForStudent($request->student_id)->pluck('item_key')->all();
        foreach ($request->items as $item) {
            abort_if(! in_array($item['type'].':'.$item['reference_id'], $stillPending, true), 422,
                'One or more items were already resolved. Review the student\'s list and reject or recreate the request.');
        }

        $term = $this->roster->currentAcademicTerm($this->roster->currentSchoolYear());

        $slipIds = DB::transaction(function () use ($request, $groups, $reviewerId, $excusedStatus, $offenseCount, $attachmentType, $term) {
            $ids = [];
            foreach ($groups as $items) {
                $first = $items->first();
                $slip = $this->slips->issue([
                    'student_id' => $request->student_id,
                    'section_id' => $request->section_id,
                    'infraction_date' => $first['date'],
                    'infraction_type' => $first['infraction_type'],
                    'excused_status' => $excusedStatus,
                    'reason' => $request->reason,
                    'offense_count' => $offenseCount ?? $this->defaultOffenseCount($first['infraction_type'], $items->count()),
                    'attachment_type' => $attachmentType ?? $request->attachment_type,
                    'supporting_document_path' => $request->supporting_document_path,
                ], $reviewerId, $term->id);
                $ids[] = $slip->id;
            }

            $request->update([
                'status' => 'approved',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'decision_note' => $note,
                'admission_slip_ids' => $ids,
            ]);

            return $ids;
        });

        $this->push->send(
            $request->student_id,
            'Class Admission Slip approved',
            'Your request was approved ('.ucfirst($excusedStatus).').'.($note ? " {$note}" : ''),
            ['type' => 'admission_slip_decision', 'request_id' => $request->id],
        );

        return $request->fresh();
    }

    public function reject(AdmissionSlipRequest $request, int $reviewerId, string $note): AdmissionSlipRequest
    {
        abort_unless($request->status === 'pending', 422, 'This request has already been reviewed.');
        abort_if(trim($note) === '', 422, 'A reason for rejecting is required.');

        $request->update([
            'status' => 'rejected',
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
            'decision_note' => trim($note),
        ]);

        $this->push->send(
            $request->student_id,
            'Class Admission Slip request not approved',
            trim($note),
            ['type' => 'admission_slip_decision', 'request_id' => $request->id],
        );

        return $request->fresh();
    }

    private function defaultOffenseCount(string $infractionType, int $itemsInGroup): ?int
    {
        return match ($infractionType) {
            'absence' => 1,
            'tardy' => null,
            default => $itemsInGroup, // cut_class / cutting_suspected
        };
    }
```

- [ ] **Step 4: Run** — `SLIPTEST tests/Feature/HomeroomAttendance` → all pass.

- [ ] **Step 5: Commit**

```bash
git add app/Services/HomeroomAttendance/AdmissionSlipRequestService.php tests/Feature/HomeroomAttendance/AdmissionSlipRequestReviewTest.php
git commit -m "feat(slip-requests): Registrar approve/reject issues slips via existing issue()" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 6: Mobile API

**Files:**
- Create: `app/Http/Controllers/StudentAttendance/Api/AdmissionSlipApiController.php`
- Modify: `routes/api.php` (import + routes inside the `prefix('portal')` group, after the `profile-update` routes)
- Modify: `app/Http/Controllers/StudentAttendance/Api/StudentPortalApiController.php` (`dashboard()`: add `admission_slip_badge`)
- Test: `tests/Feature/StudentAttendance/AdmissionSlipApiTest.php`

**Interfaces:**
- Consumes: Tasks 2, 4, 5 services; `AdmissionSlipPdfService::render(AdmissionSlip): StreamedResponse`.
- Produces (JSON contract the Flutter app consumes):
  - `GET /api/mobile/student/portal/admission-slips` → `{needs_slip:[{item_key,date,infraction_type,label,subjects[],request_status}], requests:[{id,status,reason,attachment_type,has_document,decision_note,reviewed_at,created_at,items:[{date,label}],slip_ids[]}], slips:[{id,infraction_date,label,excused_status,issued_at,has_document}], badge:int}`
  - `POST …/admission-slips/requests` body `{item_keys:string[],reason:string,attachment_type?:'medical_certificate'|'parent_letter',document_base64?:string}` → `201` request object
  - `DELETE …/admission-slips/requests/{id}` → `200 {message}`
  - `GET …/admission-slips/{slip}/pdf`, `GET …/admission-slips/requests/{id}/document` (own records only)
  - `dashboard` JSON gains `admission_slip_badge:int`.
- Labels: `absence→Absence`, `tardy→Tardy`, `cut_class→Cut Class`, `cutting_suspected→Cut Class — for verification`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\StudentAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\StudentAttendance\ParentContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipApiTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const BASE = '/api/mobile/student/portal/admission-slips';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function actingStudent(): \App\Models\Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        Sanctum::actingAs($s, ['*']);

        return $s;
    }

    public function test_index_lists_needs_slip_items_and_badge(): void
    {
        $s = $this->actingStudent();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $this->makeHomeroomRecord($s, '2026-08-11', 'present');
        $this->makeCutClass($s, '2026-08-11', 'absent'); // suspected cutting

        $json = $this->getJson(self::BASE)->assertOk()->json();

        $this->assertSame(2, $json['badge']);
        $labels = collect($json['needs_slip'])->pluck('label')->all();
        $this->assertContains('Absence', $labels);
        $this->assertContains('Cut Class — for verification', $labels);
        $this->assertArrayNotHasKey('reference_id', $json['needs_slip'][0]);
        $this->assertArrayNotHasKey('student_id', $json['needs_slip'][0]);
    }

    public function test_student_never_sees_another_students_data(): void
    {
        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);
        $this->makeHomeroomRecord($other, '2026-08-12', 'absent');
        $this->actingStudent();

        $this->getJson(self::BASE)->assertOk()->assertJsonPath('badge', 0);
    }

    public function test_parent_token_is_forbidden(): void
    {
        $parent = ParentContact::factory()->create();
        Sanctum::actingAs($parent, ['*']);

        $this->getJson(self::BASE)->assertForbidden();
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:1'], 'reason' => 'x'])->assertForbidden();
    }

    public function test_store_creates_request_with_base64_document_and_flags_item(): void
    {
        $s = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->postJson(self::BASE.'/requests', [
            'item_keys' => ['homeroom:'.$rec->id], 'reason' => 'Fever',
            'attachment_type' => 'medical_certificate', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('has_document', true);

        $json = $this->getJson(self::BASE)->json();
        $this->assertSame('pending', $json['needs_slip'][0]['request_status']);
        $this->assertSame(0, $json['badge']);
        $this->assertCount(1, $json['requests']);
    }

    public function test_store_validation_errors(): void
    {
        $s = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->postJson(self::BASE.'/requests', ['item_keys' => [], 'reason' => ''])->assertStatus(422);
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'attachment_type' => 'bogus'])->assertStatus(422);
        $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'document_base64' => 'data:text/html;base64,'.base64_encode('<b>x</b>')])->assertStatus(422);
        $this->assertSame(0, AdmissionSlipRequest::count());
    }

    public function test_cancel_only_own_request(): void
    {
        $owner = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($owner, '2026-08-12', 'absent');
        $id = $this->postJson(self::BASE.'/requests', ['item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x'])->json('id');

        $stranger = $this->makeStudent();
        Sanctum::actingAs($stranger, ['*']);
        $this->deleteJson(self::BASE.'/requests/'.$id)->assertNotFound();

        Sanctum::actingAs($owner, ['*']);
        $this->deleteJson(self::BASE.'/requests/'.$id)->assertOk();
        $this->assertSame('cancelled', AdmissionSlipRequest::find($id)->status);
    }

    public function test_request_document_and_slip_pdf_are_owner_only(): void
    {
        $owner = $this->actingStudent();
        $rec = $this->makeHomeroomRecord($owner, '2026-08-12', 'absent');
        $id = $this->postJson(self::BASE.'/requests', [
            'item_keys' => ['homeroom:'.$rec->id], 'reason' => 'x', 'document_base64' => 'data:image/png;base64,'.self::PNG,
        ])->json('id');
        $slip = AdmissionSlip::create([
            'student_id' => $owner->id, 'section_id' => $this->section->id, 'infraction_date' => '2026-08-12',
            'infraction_type' => 'absence', 'excused_status' => 'excused',
            'issued_by' => \App\Models\User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $this->get(self::BASE."/requests/{$id}/document")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(self::BASE."/{$slip->id}/pdf")->assertOk();

        Sanctum::actingAs($this->makeStudent(), ['*']);
        $this->get(self::BASE."/requests/{$id}/document")->assertNotFound();
        $this->get(self::BASE."/{$slip->id}/pdf")->assertNotFound();
    }

    public function test_dashboard_carries_badge(): void
    {
        $s = $this->actingStudent();
        $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        $this->getJson('/api/mobile/student/portal/dashboard')->assertOk()->assertJsonPath('admission_slip_badge', 1);
    }
}
```

If `ParentContact::factory()` does not exist, create the parent with `ParentContact::create([...required columns...])` (see `tests/Feature/StudentAttendance/MobileParentAuthenticatableTest.php` line ~36 for the exact attributes) and use that.

- [ ] **Step 2: Run to verify failure** — `SLIPTEST tests/Feature/StudentAttendance/AdmissionSlipApiTest.php` → FAIL (404 routes).

- [ ] **Step 3: Implement the controller**

```php
<?php

namespace App\Http\Controllers\StudentAttendance\Api;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Models\Student;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** AtlasGo (student) — see which attendance items need a Class Admission Slip, request one, track it. */
class AdmissionSlipApiController extends Controller
{
    private const LABELS = [
        'absence' => 'Absence',
        'tardy' => 'Tardy',
        'cut_class' => 'Cut Class',
        'cutting_suspected' => 'Cut Class — for verification',
        'cutting' => 'Cut Class',
    ];

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipRequestService $requests,
        private AdmissionSlipPdfService $pdf,
    ) {
    }

    /** Parents and students share Sanctum and overlapping ids — only a Student may use these endpoints. */
    private function studentId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof Student, 403);

        return (int) $user->id;
    }

    public function index(Request $request): JsonResponse
    {
        $studentId = $this->studentId($request);
        $needs = $this->slips->pendingForStudent($studentId);

        return response()->json([
            'needs_slip' => $needs->map(fn ($i) => [
                'item_key' => $i['item_key'],
                'date' => $i['date'],
                'infraction_type' => $i['infraction_type'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                'subjects' => $i['subjects'],
                'request_status' => $i['request_status'],
            ])->values(),
            'requests' => AdmissionSlipRequest::where('student_id', $studentId)->latest()->limit(50)->get()
                ->map(fn ($r) => $this->presentRequest($r))->values(),
            'slips' => AdmissionSlip::where('student_id', $studentId)->latest('issued_at')->limit(50)->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'infraction_date' => $s->infraction_date->toDateString(),
                    'label' => self::LABELS[$s->infraction_type] ?? $s->infraction_type,
                    'excused_status' => $s->excused_status,
                    'issued_at' => $s->issued_at?->toIso8601String(),
                    'has_document' => (bool) $s->supporting_document_path,
                ])->values(),
            'badge' => $needs->whereNull('request_status')->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $studentId = $this->studentId($request);
        $data = $request->validate([
            'item_keys' => ['required', 'array', 'min:1', 'max:20'],
            'item_keys.*' => ['string', 'max:64'],
            'reason' => ['required', 'string', 'max:255'],
            'attachment_type' => ['nullable', 'in:medical_certificate,parent_letter'],
            'document_base64' => ['nullable', 'string', 'max:12000000'],
        ]);

        $req = $this->requests->submit(
            $studentId, $data['item_keys'], $data['reason'],
            $data['attachment_type'] ?? null, $data['document_base64'] ?? null,
        );

        return response()->json($this->presentRequest($req), 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $studentId = $this->studentId($request);
        $this->requests->cancel(AdmissionSlipRequest::findOrFail($id), $studentId);

        return response()->json(['message' => 'Request cancelled.']);
    }

    public function slipPdf(Request $request, AdmissionSlip $slip): StreamedResponse
    {
        abort_unless($slip->student_id === $this->studentId($request), 404);

        return $this->pdf->render($slip);
    }

    public function requestDocument(Request $request, int $id): StreamedResponse
    {
        $req = AdmissionSlipRequest::findOrFail($id);
        abort_unless($req->student_id === $this->studentId($request), 404);

        $key = $req->supporting_document_path;
        abort_unless($key && Storage::disk('s3')->exists($key), 404);

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stream = Storage::disk('s3')->readStream($key);

        return new StreamedResponse(fn () => fpassthru($stream), 200, [
            'Content-Type' => AdmissionSlipDocumentStore::TYPES[$ext] ?? 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="request-'.$req->id.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function presentRequest(AdmissionSlipRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'attachment_type' => $r->attachment_type,
            'has_document' => (bool) $r->supporting_document_path,
            'decision_note' => $r->decision_note,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
            'items' => collect($r->items)->map(fn ($i) => [
                'date' => $i['date'],
                'label' => self::LABELS[$i['infraction_type']] ?? $i['infraction_type'],
            ])->values(),
            'slip_ids' => $r->admission_slip_ids ?? [],
        ];
    }
}
```

Check `AdmissionSlipPdfService::render()` returns a `StreamedResponse` (it is returned directly by `AdmissionSlipController::print`, typed `StreamedResponse`) — if it needs the slip's relations pre-loaded, mirror what `print()` does.

- [ ] **Step 4: Routes.** In `routes/api.php` add `use App\Http\Controllers\StudentAttendance\Api\AdmissionSlipApiController;` with the other imports, and after the `profile-update` POST route (inside the same `portal` group):

```php
                // Class Admission Slips — needs-slip list, student requests, issued slips.
                // Distinct throttle prefix: bare throttle:N,M keys only by user id (see sos routes above).
                Route::get('/admission-slips', [AdmissionSlipApiController::class, 'index'])->name('admission-slips.index');
                Route::post('/admission-slips/requests', [AdmissionSlipApiController::class, 'store'])->name('admission-slips.requests.store')
                    ->middleware('throttle:6,1,slip-request');
                Route::delete('/admission-slips/requests/{id}', [AdmissionSlipApiController::class, 'destroy'])->name('admission-slips.requests.destroy')
                    ->whereNumber('id')->middleware('throttle:20,1,slip-cancel');
                Route::get('/admission-slips/requests/{id}/document', [AdmissionSlipApiController::class, 'requestDocument'])->name('admission-slips.requests.document')
                    ->whereNumber('id');
                Route::get('/admission-slips/{slip}/pdf', [AdmissionSlipApiController::class, 'slipPdf'])->name('admission-slips.pdf')
                    ->whereNumber('slip');
```

- [ ] **Step 5: Dashboard badge.** In `StudentPortalApiController::dashboard()` after `$overview['student'] = …;` add:

```php
        $overview['admission_slip_badge'] = app(\App\Services\HomeroomAttendance\AdmissionSlipService::class)
            ->pendingForStudent((int) $student->id)->whereNull('request_status')->count();
```

- [ ] **Step 6: Run** — `SLIPTEST tests/Feature/StudentAttendance tests/Feature/HomeroomAttendance` → all pass. (`php artisan route:list --path=admission-slips` inside the container should list the 5 routes.)

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/StudentAttendance/Api/AdmissionSlipApiController.php app/Http/Controllers/StudentAttendance/Api/StudentPortalApiController.php routes/api.php tests/Feature/StudentAttendance/AdmissionSlipApiTest.php
git commit -m "feat(slip-requests): AtlasGo student admission-slip API" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 7: Registrar "Student Requests" tab

**Files:**
- Create: `app/Http/Controllers/HomeroomAttendance/AdmissionSlipRequestController.php`
- Modify: `routes/homeroom-attendance.php` (inside the group at line ~63 that already uses `permission:homeroom-attendance.admission-slip.issue`)
- Modify: `app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php` (`index()` — add `requests` prop)
- Modify: `resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipRequestWebTest.php`

**Interfaces:**
- Consumes: `AdmissionSlipRequestService::approve/reject` (Task 5), model (Task 1).
- Produces: routes `homeroom-attendance.admission-slip-requests.approve` (`POST /admission-slip-requests/{slipRequest}/approve`, body `excused_status` required in `excused,unexcused`, `offense_count?`, `attachment_type?`, `note?`), `.reject` (`POST …/reject`, `note` required), `.document` (`GET …/document`). `index` prop `requests`: `[{id, student_name, reason, attachment_type_label, document_url, created_at, items:[{date,label}]}]`.

- [ ] **Step 1: Write the failing tests**

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestWebTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function pendingRequest(): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

        return [$s, app(AdmissionSlipRequestService::class)->submit($s->id, ['homeroom:'.$rec->id], 'Fever', 'medical_certificate', 'data:image/png;base64,'.$png)];
    }

    public function test_index_exposes_pending_requests_for_the_section(): void
    {
        [, $req] = $this->pendingRequest();

        $this->actingAs($this->makeRegistrar())
            ->get(route('homeroom-attendance.admission-slips.index', ['section' => $this->section->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('requests', 1)->where('requests.0.id', $req->id));
    }

    public function test_registrar_can_approve_and_reject(): void
    {
        [, $req] = $this->pendingRequest();
        $registrar = $this->makeRegistrar();

        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused'])
            ->assertRedirect();

        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame(1, AdmissionSlip::count());

        [, $req2] = $this->pendingRequest();
        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.reject', $req2), ['note' => ''])
            ->assertSessionHasErrors('note');
        $this->actingAs($registrar)
            ->post(route('homeroom-attendance.admission-slip-requests.reject', $req2), ['note' => 'Need certificate'])
            ->assertRedirect();
        $this->assertSame('rejected', $req2->fresh()->status);
    }

    public function test_user_without_permission_is_forbidden(): void
    {
        [, $req] = $this->pendingRequest();
        $plain = User::factory()->create();

        $this->actingAs($plain)->post(route('homeroom-attendance.admission-slip-requests.approve', $req), ['excused_status' => 'excused'])->assertForbidden();
        $this->actingAs($plain)->get(route('homeroom-attendance.admission-slip-requests.document', $req))->assertForbidden();
    }

    public function test_document_downloads_with_safe_headers(): void
    {
        [, $req] = $this->pendingRequest();

        $this->actingAs($this->makeRegistrar())
            ->get(route('homeroom-attendance.admission-slip-requests.document', $req))
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/png');
    }
}
```

- [ ] **Step 2: Run to verify failure** — `SLIPTEST tests/Feature/HomeroomAttendance/AdmissionSlipRequestWebTest.php` → FAIL (route not defined).

- [ ] **Step 3: Controller**

```php
<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipDocumentStore;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipRequestController extends Controller
{
    public function __construct(private AdmissionSlipRequestService $requests)
    {
    }

    public function approve(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate([
            'excused_status' => ['required', 'in:excused,unexcused'],
            'offense_count' => ['nullable', 'integer', 'min:1'],
            'attachment_type' => ['nullable', 'in:medical_certificate,parent_letter'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $this->requests->approve(
            $slipRequest, Auth::id(), $data['excused_status'],
            $data['offense_count'] ?? null, $data['attachment_type'] ?? null, $data['note'] ?? null,
        );

        return back()->with('success', 'Request approved — Class Admission Slip issued.');
    }

    public function reject(Request $request, AdmissionSlipRequest $slipRequest)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        $this->requests->reject($slipRequest, Auth::id(), $data['note']);

        return back()->with('success', 'Request rejected.');
    }

    /** Streams THIS request's own document only — key from the DB column, type from our allowlist, always a download. */
    public function document(AdmissionSlipRequest $slipRequest): StreamedResponse
    {
        $key = $slipRequest->supporting_document_path;
        abort_unless($key && Storage::disk('s3')->exists($key), 404);

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stream = Storage::disk('s3')->readStream($key);

        return new StreamedResponse(fn () => fpassthru($stream), 200, [
            'Content-Type' => AdmissionSlipDocumentStore::TYPES[$ext] ?? 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="Slip-Request-'.$slipRequest->id.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
```

- [ ] **Step 4: Routes.** In `routes/homeroom-attendance.php` add `use App\Http\Controllers\HomeroomAttendance\AdmissionSlipRequestController;` and, in the group containing `admission-slips.store` (prefix/name already `homeroom-attendance.`), directly after the `store` route:

```php
        Route::post('/admission-slip-requests/{slipRequest}/approve', [AdmissionSlipRequestController::class, 'approve'])->name('admission-slip-requests.approve');
        Route::post('/admission-slip-requests/{slipRequest}/reject', [AdmissionSlipRequestController::class, 'reject'])->name('admission-slip-requests.reject');
        Route::get('/admission-slip-requests/{slipRequest}/document', [AdmissionSlipRequestController::class, 'document'])->name('admission-slip-requests.document');
```

- [ ] **Step 5: `index()` prop.** In `AdmissionSlipController::index()` build `$requests` next to `$issued` (add `use App\Models\HomeroomAttendance\AdmissionSlipRequest;`):

```php
        $requests = $sectionId
            ? AdmissionSlipRequest::pending()->where('section_id', $sectionId)->with('student')->oldest()->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'student_name' => $r->student ? trim("{$r->student->lastname}, {$r->student->firstname}") : 'Unknown Student',
                    'reason' => $r->reason,
                    'attachment_type' => $r->attachment_type,
                    'attachment_type_label' => \App\Models\HomeroomAttendance\AdmissionSlip::ATTACHMENT_TYPE_LABELS[$r->attachment_type] ?? null,
                    'document_url' => $r->supporting_document_path ? route('homeroom-attendance.admission-slip-requests.document', $r) : null,
                    'created_at' => $r->created_at?->toDateString(),
                    'items' => collect($r->items)->map(fn ($i) => [
                        'date' => $i['date'],
                        'label' => \App\Models\HomeroomAttendance\AdmissionSlip::INFRACTION_TYPE_LABELS[$i['infraction_type']] ?? $i['infraction_type'],
                    ])->values(),
                ])->values()
            : collect();
```

and add `'requests' => $requests,` to the `Inertia::render` props array.

- [ ] **Step 6: Vue.** In `Index.vue`: (a) add `requests: { type: Array, default: () => [] }` to `defineProps`; (b) in `<script setup>` add

```js
const activeTab = ref('queue')
const showReviewModal = ref(false)
const reviewing = ref(null)
const reviewDecision = ref('excused')
const reviewAttachment = ref('')
const reviewNote = ref('')
const reviewOffense = ref('')
const reviewSubmitting = ref(false)

function openReview(req) {
  reviewing.value = req
  reviewDecision.value = 'excused'
  reviewAttachment.value = req.attachment_type ?? ''
  reviewNote.value = ''
  reviewOffense.value = ''
  showReviewModal.value = true
}

function approveRequest() {
  reviewSubmitting.value = true
  router.post(route('homeroom-attendance.admission-slip-requests.approve', reviewing.value.id), {
    excused_status: reviewDecision.value,
    attachment_type: reviewAttachment.value || null,
    offense_count: reviewOffense.value || null,
    note: reviewNote.value || null,
  }, {
    preserveScroll: true,
    onSuccess: () => { showReviewModal.value = false },
    onFinish: () => { reviewSubmitting.value = false },
  })
}

function rejectRequest() {
  reviewSubmitting.value = true
  router.post(route('homeroom-attendance.admission-slip-requests.reject', reviewing.value.id), {
    note: reviewNote.value,
  }, {
    preserveScroll: true,
    onSuccess: () => { showReviewModal.value = false },
    onFinish: () => { reviewSubmitting.value = false },
  })
}

function viewRequestDocument(req) { window.open(req.document_url, '_blank') }
```
(import `router` from `@inertiajs/vue3` if not already imported — check the existing import line.) (c) In the template, directly above the "Awaiting Admission Slip" `<h2>` (inside the `<template v-if="sectionId">` block that holds the tables — keep the existing `v-if`), add the tab switch and wrap existing tables in `v-show="activeTab === 'queue'"`:

```vue
      <div class="flex gap-2 mb-4">
        <button type="button" @click="activeTab = 'queue'"
          :class="activeTab === 'queue' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200'"
          class="px-4 py-2 rounded-lg text-sm font-medium">Queue</button>
        <button type="button" @click="activeTab = 'requests'"
          :class="activeTab === 'requests' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200'"
          class="px-4 py-2 rounded-lg text-sm font-medium">
          Student Requests
          <span v-if="requests.length" class="ml-1 rounded-full bg-amber-100 text-amber-700 px-2 text-xs">{{ requests.length }}</span>
        </button>
      </div>

      <div v-show="activeTab === 'requests'">
        <AppTable :is-empty="!requests.length" :skeleton-cols="5" card>
          <template #head>
            <tr>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Student</th>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Items</th>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Reason</th>
              <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Attachment</th>
              <th class="px-4 py-2.5 text-right text-xs font-semibold text-slate-500 uppercase tracking-wide">Action</th>
            </tr>
          </template>
          <tr v-for="req in requests" :key="req.id" class="hover:bg-slate-50">
            <td class="px-4 py-2 text-slate-700">{{ req.student_name }}</td>
            <td class="px-4 py-2 text-slate-500 text-xs">
              <div v-for="(it, i) in req.items" :key="i">{{ formatDate(it.date) }} — {{ it.label }}</div>
            </td>
            <td class="px-4 py-2 text-slate-500 text-xs">{{ req.reason }}</td>
            <td class="px-4 py-2 text-slate-500 text-xs">
              <button v-if="req.document_url" type="button" class="text-indigo-600 hover:underline" @click="viewRequestDocument(req)">
                {{ req.attachment_type_label ?? 'View file' }}
              </button>
              <span v-else>—</span>
            </td>
            <td class="px-4 py-2 text-right">
              <AppButton @click="openReview(req)">Review</AppButton>
            </td>
          </tr>
        </AppTable>
      </div>

      <div v-show="activeTab === 'queue'">
```
…and close that `</div>` after the "Recently Issued" `AppTable`'s closing tag. (d) Add the review modal before `</AdminLayout>`:

```vue
    <AppModal :show="showReviewModal" @close="showReviewModal = false" title="Review Slip Request" size="lg">
      <div v-if="reviewing" class="space-y-3">
        <p class="text-sm text-slate-600">
          <span class="font-medium">{{ reviewing.student_name }}</span> — {{ reviewing.items.length }} item(s)
        </p>
        <p class="text-sm text-slate-500">Student's reason: {{ reviewing.reason }}</p>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Determination</label>
          <div class="flex gap-4 text-sm">
            <label class="flex items-center gap-1.5"><input type="radio" value="excused" v-model="reviewDecision" /> Excused</label>
            <label class="flex items-center gap-1.5"><input type="radio" value="unexcused" v-model="reviewDecision" /> Unexcused</label>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Attachment type</label>
            <select v-model="reviewAttachment" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option value="">None</option>
              <option value="medical_certificate">Medical Certificate</option>
              <option value="parent_letter">Letter from parent/guardian</option>
            </select>
          </div>
          <div v-if="reviewing.items.length === 1">
            <label class="block text-xs font-medium text-slate-600 mb-1">Count (optional, e.g. minutes late)</label>
            <input type="number" min="1" v-model="reviewOffense"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Note to student (required to reject)</label>
          <input type="text" v-model="reviewNote" maxlength="255"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showReviewModal = false">Cancel</AppButton>
        <AppButton variant="secondary" :loading="reviewSubmitting" :disabled="!reviewNote.trim()" @click="rejectRequest">Reject</AppButton>
        <AppButton :loading="reviewSubmitting" @click="approveRequest">Approve &amp; Issue</AppButton>
      </template>
    </AppModal>
```

- [ ] **Step 7: Run backend tests** — `SLIPTEST tests/Feature/HomeroomAttendance` → all pass.

- [ ] **Step 8: Frontend build check.** From the worktree, symlink deps once and build to a temp dir so `public/build` is untouched:

```bash
cd /Users/junlou/bugsaymis-wt-slip-requests
ln -sfn /Users/junlou/bugsaymis-docker/src/bugsaymis/node_modules node_modules
ln -sfn /Users/junlou/bugsaymis-docker/src/bugsaymis/vendor vendor
npx vite build --outDir /private/tmp/slipreq-build   # rerun once if the first attempt fails
```
Expected: build succeeds. Remove the symlinks before committing (`rm node_modules vendor`; they are untracked).

- [ ] **Step 9: Browser check.** Serve the worktree in the throwaway container is heavy; instead verify against the shared dev app after the user approves merging, or run the throwaway container with `php artisan serve` on port 8090 against the scratch DB, log in per `feedback_dev_verification_workflow` (Google-only login: do **not** forge a session — ask the user to sign in), and click through: Student Requests tab → Review → Approve/Reject. Record what was and wasn't clicked.

- [ ] **Step 10: Commit**

```bash
git add app/Http/Controllers/HomeroomAttendance/AdmissionSlipRequestController.php app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php routes/homeroom-attendance.php resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue tests/Feature/HomeroomAttendance/AdmissionSlipRequestWebTest.php
git commit -m "feat(slip-requests): Registrar Student Requests tab (review, approve, reject)" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 8: AtlasGo — models, provider, list screen, entry points

Work in `/Users/junlou/bugsaymis-mobile` on a new branch: `git checkout -b feat/admission-slip-requests` (the repo has an untracked `ios/fastlane/README.md` — leave it).

**Files:**
- Create: `lib/src/features/admission_slips/admission_slips_provider.dart`
- Create: `lib/src/features/admission_slips/admission_slips_screen.dart`
- Modify: `lib/src/core/router.dart` (import + two routes near the other `/student/portal/...` routes)
- Modify: `lib/src/features/portal/services_screen.dart` (new tile under a new `CLASS ADMISSION` section label, before `CAMPUS`)
- Modify: `lib/src/features/student/student_dashboard_screen.dart` (banner when badge > 0 — read the file first and add the banner at the top of the scrolling content, using the same card widgets that file already uses)
- Test: `test/features/admission_slips/admission_slips_provider_test.dart`, `test/features/admission_slips/admission_slips_screen_test.dart`

**Interfaces:**
- Consumes: Task 6 JSON contract, `apiClientProvider` (`.get/.post/.delete`, `.getBytes`), `PortalSubScreen`, `PortalStatusChip.forStatus`, `friendlyError`, `ErrorRetryView`, `EmptyState`, `ShimmerList`.
- Produces: `class SlipItem {itemKey,date,label,subjects,requestStatus}`, `class SlipRequest {id,status,reason,attachmentType,hasDocument,decisionNote,items(List<SlipRequestItem{date,label}>),slipIds}`, `class IssuedSlip {id,infractionDate,label,excusedStatus,hasDocument}`, `class AdmissionSlipsData {needsSlip,requests,slips,badge}` each with `fromJson`; `admissionSlipsProvider` (`FutureProvider.autoDispose<AdmissionSlipsData>`); `AdmissionSlipsRepository` with `submit({itemKeys, reason, attachmentType, documentDataUri})`, `cancel(int id)`, `downloadSlipPdf(int id): Future<List<int>>`; `admissionSlipsRepositoryProvider`; routes `/student/portal/admission-slips` and `/student/portal/admission-slips/request` (selected `item_keys` passed via `extra: List<String>`).

- [ ] **Step 1: Write the failing provider/model test**

```dart
import 'package:flutter_test/flutter_test.dart';
import 'package:atlasgo/src/features/admission_slips/admission_slips_provider.dart';

void main() {
  test('AdmissionSlipsData parses the API contract', () {
    final data = AdmissionSlipsData.fromJson({
      'needs_slip': [
        {'item_key': 'homeroom:5', 'date': '2026-08-12', 'infraction_type': 'absence', 'label': 'Absence', 'subjects': ['Filipino'], 'request_status': null},
        {'item_key': 'subject_cutting:9', 'date': '2026-08-13', 'infraction_type': 'cut_class', 'label': 'Cut Class', 'subjects': [], 'request_status': 'pending'},
      ],
      'requests': [
        {'id': 3, 'status': 'rejected', 'reason': 'Fever', 'attachment_type': 'medical_certificate', 'has_document': true,
         'decision_note': 'Attach certificate', 'reviewed_at': '2026-08-14T01:00:00+08:00', 'created_at': '2026-08-13T01:00:00+08:00',
         'items': [{'date': '2026-08-12', 'label': 'Absence'}], 'slip_ids': []},
      ],
      'slips': [
        {'id': 7, 'infraction_date': '2026-08-01', 'label': 'Tardy', 'excused_status': 'excused', 'issued_at': '2026-08-02T01:00:00+08:00', 'has_document': false},
      ],
      'badge': 1,
    });

    expect(data.badge, 1);
    expect(data.needsSlip.first.itemKey, 'homeroom:5');
    expect(data.needsSlip.first.canRequest, isTrue);
    expect(data.needsSlip[1].canRequest, isFalse); // already has a pending request
    expect(data.requests.single.decisionNote, 'Attach certificate');
    expect(data.requests.single.items.single.label, 'Absence');
    expect(data.slips.single.excusedStatus, 'excused');
  });

  test('AdmissionSlipsData tolerates missing optional fields', () {
    final data = AdmissionSlipsData.fromJson({'needs_slip': [], 'requests': [], 'slips': []});
    expect(data.badge, 0);
    expect(data.needsSlip, isEmpty);
  });
}
```

- [ ] **Step 2: Run** — `cd /Users/junlou/bugsaymis-mobile && flutter test test/features/admission_slips/admission_slips_provider_test.dart` → FAIL (file missing).

- [ ] **Step 3: Implement provider/models** — `admission_slips_provider.dart`:

```dart
import 'package:flutter_riverpod/flutter_riverpod.dart';
import '../../core/api_client.dart';

class SlipItem {
  final String itemKey;
  final String date;
  final String label;
  final List<String> subjects;
  final String? requestStatus;

  const SlipItem({
    required this.itemKey,
    required this.date,
    required this.label,
    required this.subjects,
    this.requestStatus,
  });

  bool get canRequest => requestStatus == null;

  factory SlipItem.fromJson(Map<String, dynamic> j) => SlipItem(
        itemKey: j['item_key'] as String,
        date: j['date'] as String,
        label: j['label'] as String,
        subjects: ((j['subjects'] as List?) ?? const []).map((e) => e.toString()).toList(),
        requestStatus: j['request_status'] as String?,
      );
}

class SlipRequestItem {
  final String date;
  final String label;
  const SlipRequestItem({required this.date, required this.label});
  factory SlipRequestItem.fromJson(Map<String, dynamic> j) =>
      SlipRequestItem(date: j['date'] as String, label: j['label'] as String);
}

class SlipRequest {
  final int id;
  final String status;
  final String reason;
  final String? attachmentType;
  final bool hasDocument;
  final String? decisionNote;
  final String? createdAt;
  final List<SlipRequestItem> items;
  final List<int> slipIds;

  const SlipRequest({
    required this.id,
    required this.status,
    required this.reason,
    this.attachmentType,
    required this.hasDocument,
    this.decisionNote,
    this.createdAt,
    required this.items,
    required this.slipIds,
  });

  factory SlipRequest.fromJson(Map<String, dynamic> j) => SlipRequest(
        id: j['id'] as int,
        status: j['status'] as String,
        reason: j['reason'] as String? ?? '',
        attachmentType: j['attachment_type'] as String?,
        hasDocument: j['has_document'] == true,
        decisionNote: j['decision_note'] as String?,
        createdAt: j['created_at'] as String?,
        items: ((j['items'] as List?) ?? const [])
            .map((e) => SlipRequestItem.fromJson(e as Map<String, dynamic>))
            .toList(),
        slipIds: ((j['slip_ids'] as List?) ?? const []).map((e) => e as int).toList(),
      );
}

class IssuedSlip {
  final int id;
  final String infractionDate;
  final String label;
  final String excusedStatus;
  final bool hasDocument;

  const IssuedSlip({
    required this.id,
    required this.infractionDate,
    required this.label,
    required this.excusedStatus,
    required this.hasDocument,
  });

  factory IssuedSlip.fromJson(Map<String, dynamic> j) => IssuedSlip(
        id: j['id'] as int,
        infractionDate: j['infraction_date'] as String,
        label: j['label'] as String,
        excusedStatus: j['excused_status'] as String,
        hasDocument: j['has_document'] == true,
      );
}

class AdmissionSlipsData {
  final List<SlipItem> needsSlip;
  final List<SlipRequest> requests;
  final List<IssuedSlip> slips;
  final int badge;

  const AdmissionSlipsData({
    required this.needsSlip,
    required this.requests,
    required this.slips,
    required this.badge,
  });

  factory AdmissionSlipsData.fromJson(Map<String, dynamic> j) => AdmissionSlipsData(
        needsSlip: ((j['needs_slip'] as List?) ?? const [])
            .map((e) => SlipItem.fromJson(e as Map<String, dynamic>))
            .toList(),
        requests: ((j['requests'] as List?) ?? const [])
            .map((e) => SlipRequest.fromJson(e as Map<String, dynamic>))
            .toList(),
        slips: ((j['slips'] as List?) ?? const [])
            .map((e) => IssuedSlip.fromJson(e as Map<String, dynamic>))
            .toList(),
        badge: (j['badge'] as int?) ?? 0,
      );
}

class AdmissionSlipsRepository {
  final ApiClient _api;
  AdmissionSlipsRepository(this._api);

  static const _base = '/student/portal/admission-slips';

  Future<AdmissionSlipsData> load() async {
    final r = await _api.get(_base);
    return AdmissionSlipsData.fromJson(r.data as Map<String, dynamic>);
  }

  Future<void> submit({
    required List<String> itemKeys,
    required String reason,
    String? attachmentType,
    String? documentDataUri,
  }) async {
    await _api.post('$_base/requests', data: {
      'item_keys': itemKeys,
      'reason': reason,
      if (attachmentType != null) 'attachment_type': attachmentType,
      if (documentDataUri != null) 'document_base64': documentDataUri,
    });
  }

  Future<void> cancel(int id) async {
    await _api.delete('$_base/requests/$id');
  }

  Future<List<int>> downloadSlipPdf(int slipId) async =>
      (await _api.getBytes('$_base/$slipId/pdf')).data ?? const [];
}

final admissionSlipsRepositoryProvider =
    Provider<AdmissionSlipsRepository>((ref) => AdmissionSlipsRepository(ref.read(apiClientProvider)));

final admissionSlipsProvider = FutureProvider.autoDispose<AdmissionSlipsData>(
    (ref) => ref.read(admissionSlipsRepositoryProvider).load());
```

(Verify the type name `ApiClient` and that `apiClientProvider` is exported from `core/api_client.dart`: `grep -n "class ApiClient\|apiClientProvider" lib/src/core/api_client.dart`. `getBytes` returns `Response<List<int>>`.)

- [ ] **Step 4: Run** — provider test → PASS.

- [ ] **Step 5: Write the screen test**

```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:atlasgo/src/features/admission_slips/admission_slips_provider.dart';
import 'package:atlasgo/src/features/admission_slips/admission_slips_screen.dart';

AdmissionSlipsData _data() => const AdmissionSlipsData(
      needsSlip: [
        SlipItem(itemKey: 'homeroom:5', date: '2026-08-12', label: 'Absence', subjects: ['Filipino']),
        SlipItem(itemKey: 'homeroom:6', date: '2026-08-13', label: 'Tardy', subjects: [], requestStatus: 'pending'),
      ],
      requests: [
        SlipRequest(id: 3, status: 'rejected', reason: 'Fever', hasDocument: false, decisionNote: 'Attach certificate',
            items: [SlipRequestItem(date: '2026-08-12', label: 'Absence')], slipIds: []),
      ],
      slips: [
        IssuedSlip(id: 7, infractionDate: '2026-08-01', label: 'Tardy', excusedStatus: 'excused', hasDocument: false),
      ],
      badge: 1,
    );

Widget _app(AdmissionSlipsData data) => ProviderScope(
      overrides: [admissionSlipsProvider.overrideWith((ref) async => data)],
      child: const MaterialApp(home: AdmissionSlipsScreen()),
    );

void main() {
  testWidgets('Needs Slip tab lists items and disables ones already requested', (tester) async {
    await tester.pumpWidget(_app(_data()));
    await tester.pumpAndSettle();

    expect(find.text('Absence'), findsWidgets);
    expect(find.text('Request pending'), findsOneWidget);
    expect(find.text('Request Slip'), findsOneWidget); // one selectable item → CTA visible
  });

  testWidgets('My Requests tab shows the Registrar note on a rejected request', (tester) async {
    await tester.pumpWidget(_app(_data()));
    await tester.pumpAndSettle();
    await tester.tap(find.text('My Requests'));
    await tester.pumpAndSettle();

    expect(find.text('Attach certificate'), findsOneWidget);
  });

  testWidgets('Empty state when nothing needs a slip', (tester) async {
    await tester.pumpWidget(_app(const AdmissionSlipsData(needsSlip: [], requests: [], slips: [], badge: 0)));
    await tester.pumpAndSettle();

    expect(find.text('You are all caught up'), findsOneWidget);
  });
}
```

- [ ] **Step 6: Implement `admission_slips_screen.dart`.** `ConsumerStatefulWidget` using `DefaultTabController(length: 3)` inside `PortalSubScreen(title: 'Admission Slips', ...)`. Required behavior (all asserted by the test above):
  - Tabs titled exactly `Needs Slip`, `My Requests`, `Issued`.
  - Needs Slip: `RefreshIndicator` → `ref.invalidate(admissionSlipsProvider)`; each item a card showing `label` (bold), date via `DateFormat('MMM d, y', 'en_PH')`-style formatting (`intl` is already a dependency; use `DateFormat.yMMMd()` if the `en_PH` locale is not initialised — check how `leave_passes_screen.dart` formats dates and copy it), subjects joined by `, `. Items with `canRequest` show a `Checkbox` (selection kept in a `Set<String>` in state); items with `requestStatus == 'pending'` show the text `Request pending` (a `PortalStatusChip.forStatus('pending')` plus that label) and no checkbox.
  - When ≥1 item is selected a bottom `FilledButton` labelled `Request Slip` → `context.push('/student/portal/admission-slips/request', extra: selected.toList())`. For the test's one selectable item the button must be visible **without** selection being required to render — render the button whenever `data.needsSlip.any((i) => i.canRequest)`, but `onPressed: selected.isEmpty ? null : …` and label stays `Request Slip`.
  - Empty state (no needs-slip items): `EmptyState` with title `You are all caught up` and message "No attendance items need a Class Admission Slip."
  - My Requests: card per request with `PortalStatusChip.forStatus(status)`, items (`label · date`), the student's reason, and `decisionNote` (when present) in its own text line; pending requests have a `Cancel request` `TextButton` → confirm dialog → `ref.read(admissionSlipsRepositoryProvider).cancel(id)` then `ref.invalidate(admissionSlipsProvider)`; errors surface with `friendlyError(e)` in a `SnackBar` (never swallowed).
  - Issued: card per slip: label, date, chip `Excused`/`Unexcused`, and a `Download PDF` button that mirrors `clearance_screen.dart`'s `_downloadPdf` exactly (`getBytes` → `path_provider` temp file `Admission_Slip_<id>.pdf` → `Share.shareXFiles`), using `downloadSlipPdf(id)`.
  - Loading → `ShimmerList(count: 4, itemHeight: 92)`; error → `ErrorRetryView(message: friendlyError(e), onRetry: () => ref.invalidate(admissionSlipsProvider))` (same as `leave_passes_screen.dart`).

- [ ] **Step 7: Routes + entry points.**
  - `router.dart`: add `import '../features/admission_slips/admission_slips_screen.dart'; import '../features/admission_slips/request_slip_screen.dart';` and next to the `leave-passes` route:
    ```dart
          GoRoute(path: '/student/portal/admission-slips', builder: (ctx, st) => const AdmissionSlipsScreen()),
          GoRoute(
            path: '/student/portal/admission-slips/request',
            builder: (ctx, st) => RequestSlipScreen(itemKeys: (st.extra as List?)?.cast<String>() ?? const []),
          ),
    ```
    (`RequestSlipScreen` is created in Task 9; to keep this task compiling, create a stub `request_slip_screen.dart` with `class RequestSlipScreen extends StatelessWidget { final List<String> itemKeys; const RequestSlipScreen({super.key, required this.itemKeys}); @override Widget build(BuildContext c) => const Scaffold(); }` and replace it in Task 9.)
  - `services_screen.dart`: before `const SectionLabel('CAMPUS')` add `const SectionLabel('CLASS ADMISSION')` and a `_ServiceTile(icon: Icons.assignment_turned_in_rounded, iconColor: const Color(0xFFD97706), iconBg: const Color(0xFFFEF3C7), title: 'Class Admission Slips', subtitle: 'See what needs a slip and request one', onTap: () => context.push('/student/portal/admission-slips'))` followed by `const SizedBox(height: 20)`. Show the count in `trailing:` as a small amber `PortalStatusChip` when `ref.watch(admissionSlipsProvider).value?.badge ?? 0 > 0` (label `"$n"`); keep the existing `services_screen_test.dart` green by overriding nothing — the provider call must not throw when the API is unavailable (`.value` is null while loading/erroring).
  - `student_dashboard_screen.dart`: read the file; at the top of the main scroll content add a tappable amber banner (`Action needed — N attendance item(s) need a Class Admission Slip`) shown only when `badge > 0`, navigating to `/student/portal/admission-slips`. Source the badge from `admissionSlipsProvider`'s `.value?.badge`.

- [ ] **Step 8: Run all Flutter tests + analyze** — `flutter analyze && flutter test` → no new analyzer issues, all tests pass (including `services_screen_test.dart`).

- [ ] **Step 9: Commit (Flutter repo)**

```bash
cd /Users/junlou/bugsaymis-mobile
git add lib/src/features/admission_slips lib/src/core/router.dart lib/src/features/portal/services_screen.dart lib/src/features/student/student_dashboard_screen.dart test/features/admission_slips
git commit -m "feat(admission-slips): Needs Slip / My Requests / Issued screens" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 9: AtlasGo — request form (image/PDF), FCM deep link, version bump

**Files:**
- Modify (replace stub): `lib/src/features/admission_slips/request_slip_screen.dart`
- Create: `lib/src/features/admission_slips/slip_attachment.dart`
- Modify: `pubspec.yaml` (add `file_picker`, bump version), `lib/main.dart` (notification tap routing)
- Test: `test/features/admission_slips/slip_attachment_test.dart`, `test/features/admission_slips/request_slip_screen_test.dart`

**Interfaces:**
- Consumes: `AdmissionSlipsRepository.submit` (Task 8), `image_picker`, `file_picker`.
- Produces: `class SlipAttachment {name, dataUri}` with `static SlipAttachment fromBytes({required String name, required List<int> bytes})` that picks the MIME from the file extension (`pdf`→`application/pdf`, `png`→`image/png`, `jpg`/`jpeg`→`image/jpeg`; anything else throws `FormatException('Only PDF, PNG or JPEG files can be attached.')`), enforces `maxBytes = 8 * 1024 * 1024` (throws `FormatException('The file is too large (max 8 MB).')`) and returns `dataUri = 'data:<mime>;base64,<b64>'`; `RequestSlipScreen({required List<String> itemKeys})`.

- [ ] **Step 1: Failing attachment test**

```dart
import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:atlasgo/src/features/admission_slips/slip_attachment.dart';

void main() {
  test('encodes a PDF as a base64 data URI', () {
    final a = SlipAttachment.fromBytes(name: 'cert.pdf', bytes: [1, 2, 3]);
    expect(a.dataUri, 'data:application/pdf;base64,${base64Encode([1, 2, 3])}');
    expect(a.name, 'cert.pdf');
  });

  test('maps jpg/jpeg/png', () {
    expect(SlipAttachment.fromBytes(name: 'a.JPG', bytes: [1]).dataUri, startsWith('data:image/jpeg;base64,'));
    expect(SlipAttachment.fromBytes(name: 'a.jpeg', bytes: [1]).dataUri, startsWith('data:image/jpeg;base64,'));
    expect(SlipAttachment.fromBytes(name: 'a.png', bytes: [1]).dataUri, startsWith('data:image/png;base64,'));
  });

  test('rejects other types and oversize files', () {
    expect(() => SlipAttachment.fromBytes(name: 'a.svg', bytes: [1]), throwsFormatException);
    expect(() => SlipAttachment.fromBytes(name: 'a.docx', bytes: [1]), throwsFormatException);
    expect(
      () => SlipAttachment.fromBytes(name: 'big.png', bytes: List.filled(SlipAttachment.maxBytes + 1, 0)),
      throwsFormatException,
    );
  });
}
```

- [ ] **Step 2: Run to verify failure**, then implement `slip_attachment.dart`:

```dart
import 'dart:convert';

class SlipAttachment {
  static const maxBytes = 8 * 1024 * 1024;
  static const _mimeByExt = {
    'pdf': 'application/pdf',
    'png': 'image/png',
    'jpg': 'image/jpeg',
    'jpeg': 'image/jpeg',
  };

  final String name;
  final String dataUri;
  const SlipAttachment({required this.name, required this.dataUri});

  /// Cloudflare WAF blocks multipart uploads on this app — files travel as base64 JSON.
  factory SlipAttachment.fromBytes({required String name, required List<int> bytes}) {
    final ext = name.contains('.') ? name.split('.').last.toLowerCase() : '';
    final mime = _mimeByExt[ext];
    if (mime == null) throw const FormatException('Only PDF, PNG or JPEG files can be attached.');
    if (bytes.length > maxBytes) throw const FormatException('The file is too large (max 8 MB).');
    return SlipAttachment(name: name, dataUri: 'data:$mime;base64,${base64Encode(bytes)}');
  }
}
```
Run → PASS.

- [ ] **Step 3: pubspec.** Add under the `image_picker` block: `  # Class admission slip supporting document (PDF) — base64 JSON upload\n  file_picker: ^8.1.2`; bump `version: 1.3.0+7` → `1.4.0+8`. Run `flutter pub get`. If `file_picker` pins conflict, use the newest version `flutter pub add file_picker` resolves and keep the resolved constraint. iOS needs no Info.plist key for the document picker; Android needs none.

- [ ] **Step 4: Failing screen test**

```dart
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:atlasgo/src/core/api_client.dart';
import 'package:atlasgo/src/features/admission_slips/admission_slips_provider.dart';
import 'package:atlasgo/src/features/admission_slips/request_slip_screen.dart';

class _FakeRepo implements AdmissionSlipsRepository {
  Map<String, dynamic>? submitted;
  @override
  Future<void> submit({required List<String> itemKeys, required String reason, String? attachmentType, String? documentDataUri}) async {
    submitted = {'keys': itemKeys, 'reason': reason, 'type': attachmentType, 'doc': documentDataUri};
  }

  @override
  dynamic noSuchMethod(Invocation i) => super.noSuchMethod(i);
}

void main() {
  testWidgets('reason is required before submit', (tester) async {
    final repo = _FakeRepo();
    await tester.pumpWidget(ProviderScope(
      overrides: [admissionSlipsRepositoryProvider.overrideWithValue(repo)],
      child: const MaterialApp(home: RequestSlipScreen(itemKeys: ['homeroom:5'])),
    ));

    await tester.tap(find.text('Submit Request'));
    await tester.pump();

    expect(find.text('Please tell the Registrar why you were absent, late or out of class.'), findsOneWidget);
    expect(repo.submitted, isNull);
  });

  testWidgets('submits keys and reason', (tester) async {
    final repo = _FakeRepo();
    await tester.pumpWidget(ProviderScope(
      overrides: [admissionSlipsRepositoryProvider.overrideWithValue(repo)],
      child: const MaterialApp(home: RequestSlipScreen(itemKeys: ['homeroom:5', 'subject_cutting:9'])),
    ));

    await tester.enterText(find.byType(TextFormField), 'I had a fever');
    await tester.tap(find.text('Submit Request'));
    await tester.pumpAndSettle();

    expect(repo.submitted!['keys'], ['homeroom:5', 'subject_cutting:9']);
    expect(repo.submitted!['reason'], 'I had a fever');
    expect(repo.submitted!['doc'], isNull);
  });
}
```
(`_FakeRepo` must satisfy the constructor: `implements` avoids it. If the unused `api_client.dart` import errors under lints, delete it.)

- [ ] **Step 5: Implement `request_slip_screen.dart`** — `ConsumerStatefulWidget`, `PortalSubScreen(title: 'Request Admission Slip')`. Fields: a `Form` with `TextFormField` (maxLength 255, `validator` returns exactly `Please tell the Registrar why you were absent, late or out of class.` when blank); an attachment-type `DropdownButtonFormField<String?>` (None / Medical Certificate → `medical_certificate` / Letter from parent/guardian → `parent_letter`); an "Attach file" row with three actions — `Take photo` and `Choose photo` (`ImagePicker`, `imageQuality: 80`, `maxWidth: 1600`; bytes → `SlipAttachment.fromBytes(name: file.name, bytes: …)`, mirroring `lost_found_screen.dart` lines ~420-430) and `Choose PDF` (`FilePicker.platform.pickFiles(type: FileType.custom, allowedExtensions: ['pdf'], withData: true)`; use `result.files.single.bytes`); show the chosen file name with a remove (×) button; catch `FormatException` and show its message in a `SnackBar`. Submit button text `Submit Request` (disabled while submitting): validates the form, calls `ref.read(admissionSlipsRepositoryProvider).submit(itemKeys: widget.itemKeys, reason: …, attachmentType: …, documentDataUri: attachment?.dataUri)`; on success `ref.invalidate(admissionSlipsProvider)`, show `SnackBar('Request sent to the Registrar')`, and `context.pop()` (use `Navigator.of(context).maybePop()` if no go_router is in scope so the widget test passes); on error show `friendlyError(e)` in a `SnackBar` and keep the form (never swallow). Show a read-only summary line `"${itemKeys.length} item(s) selected"` at the top.

- [ ] **Step 6: FCM deep link.** In `lib/main.dart` inside the `pendingNotificationProvider` listener add two branches before the final `state = null`:

```dart
      } else if (data['type'] == 'admission_slip_needed' || data['type'] == 'admission_slip_decision') {
        router.go('/student/portal/admission-slips');
      }
```
(placed as `else if` after the existing `announcement` branch).

- [ ] **Step 7: Run** — `flutter analyze && flutter test` → all pass.

- [ ] **Step 8: Device/emulator check.** `flutter run` against the dev backend is not possible until the backend is merged and reachable; at minimum run the app on a simulator pointed at a local build if the user has one, otherwise state explicitly in the handoff that the screens were verified by widget tests only.

- [ ] **Step 9: Commit (Flutter repo)**

```bash
cd /Users/junlou/bugsaymis-mobile
git add lib/src/features/admission_slips lib/main.dart pubspec.yaml pubspec.lock test/features/admission_slips
git commit -m "feat(admission-slips): request form with image/PDF attachment, push deep link, v1.4.0" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_01RA2TTD17s22gjMNTjpLxkq"
```

---

### Task 10: Final verification and handoff (no deploy)

**Files:** none (memory note only).

- [ ] **Step 1: Full backend suite on the scratch DB** — `SLIPTEST tests/Feature/HomeroomAttendance tests/Feature/StudentAttendance tests/Feature/ClassRecord` → all pass. Note any failure that also fails on `origin/main` (pre-existing: "5 stale WAT-deadline tests fail pre-existing" per memory) and confirm it is unrelated by `git stash`-free comparison (run the same test on a clean `origin/main` worktree if needed).
- [ ] **Step 2: Lint changed PHP** — `docker run … php -l` on each new/modified PHP file, or `php artisan about` boot check inside the container.
- [ ] **Step 3: Prod-data sanity (read-only, via ECS exec per memory recipes)** — before relying on push: count `student_credentials` rows with non-null `fcm_device_token` for currently enrolled students (one query, verified by a second query); report the reach to the user. Also count currently-pending items via `pendingForStudent` for a sample of 3 students to validate the Science/Elective path against real data. Do not write anything in prod.
- [ ] **Step 4: Review the whole branch** — `git log --oneline origin/main..HEAD` in the backend worktree and in the Flutter repo; run the `superpowers:requesting-code-review` flow (one fresh reviewer on the complete diff of each repo).
- [ ] **Step 5: Save a project memory** (`project_atlasgo_admission_slip_requests.md` + one-line index entry) recording: branches/worktree path, what shipped vs. not, the Parent/Student id-collision guard, the 14-day reminder window decision, the scratch-DB test recipe, and "NOT merged/deployed — user must say so".
- [ ] **Step 6: Report to the user** with: branch names + head SHAs for both repos, test counts, what was only unit-tested (device flow, Registrar click-through), the FCM-token reach number, and the exact merge/deploy steps (merge `feat/atlasgo-admission-slip-requests` → `main` from a worktree, push, wait for the ECS rollout, then verify via query; Flutter build/TestFlight/APK is a separate owner-triggered release). **Do not merge or push either repo.**
