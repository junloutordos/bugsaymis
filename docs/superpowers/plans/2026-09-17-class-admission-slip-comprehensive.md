# Class Admission Slip — Comprehensive Rebuild Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rebuild the Class Admission Slip module (Homeroom Attendance / Registrar) to capture and print the full QMS form (`PSHS-00-F-REG-22-Ver02-Rev0`), automatically notify the homeroom adviser and affected subject teacher(s) when a slip is issued, let those notified users open the specific slip they were named on, and rebuild the index page to the site's current "premium" table conventions.

**Architecture:** Additive migration on the existing `class_admission_slips` table; extend the existing `AdmissionSlipService` (no new service classes) to capture an immutable subjects/adviser snapshot at issue time and fire the existing `NotificationService`; move print/document authorization from route-level permission middleware to a controller-level check that also allows a user named on that specific slip; rebuild the print Blade view and the Vue index page in place.

**Tech Stack:** Laravel 12 / PHP 8.4, raw query builder joins (matching this file's existing style — no new Eloquent relations invented for a schema that doesn't have direct FKs), Vue 3 `<script setup>` + Inertia, existing `AppTable`/`AppFilterBar`/`AppIconButton`/`AppBadge`/`AppCard`/`PaginationControl` components, mPDF via `AdmissionSlipPdfService`.

**Spec:** `docs/superpowers/specs/2026-09-17-class-admission-slip-comprehensive-design.md`

## Global Constraints

- All new `class_admission_slips` columns are nullable/additive — no expand/contract split needed (per `CLAUDE.md` migration discipline).
- `Storage::disk('s3')` only, never `disk('public')` — the existing `storeDocument()` already does this; do not change it.
- No `FormData`/multipart uploads — the existing base64 JSON pattern in `store()` stays as-is.
- No new permission is created. Advisers/subject teachers gain access to exactly one slip via `notified_user_ids`, not the issuing permission.
- `Carbon::parse($value)->format(...)`, never `new DateTime()`, for any Eloquent date-cast attribute.
- Run PHP tests via: `docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test <path>"` (see `CLAUDE.md` — dev service is `php`, not `app`), from `/Users/junlou/bugsaymis-docker`.

---

## File Map

| File | Change |
|---|---|
| `database/migrations/2026_09_17_120000_add_form_fields_to_class_admission_slips.php` | Create — new nullable columns |
| `app/Models/HomeroomAttendance/AdmissionSlip.php` | Modify — fillable/casts/relation/label maps |
| `app/Services/HomeroomAttendance/AdmissionSlipService.php` | Modify — subject/teacher resolution, snapshot capture, notification dispatch |
| `app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php` | Modify — validation, scoped view auth, pass academic term |
| `routes/homeroom-attendance.php` | Modify — print/document routes move to controller-level auth |
| `app/Services/HomeroomAttendance/AdmissionSlipPdfService.php` | Modify — A5 portrait, pass adviser/subjects to view |
| `resources/views/homeroom-attendance/admission-slip-pdf.blade.php` | Modify — full QMS-form layout |
| `resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue` | Modify — premium UI rebuild |
| `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php` | Create — new test file for everything in this plan |

---

### Task 1: Migration — new `class_admission_slips` columns

**Files:**
- Create: `database/migrations/2026_09_17_120000_add_form_fields_to_class_admission_slips.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php` (new file)

**Interfaces:**
- Produces: columns `offense_count` (int, nullable), `inclusive_start_date` (date, nullable), `inclusive_end_date` (date, nullable), `attachment_type` (enum, nullable), `subjects_snapshot` (json, nullable), `adviser_id` (int, nullable), `notified_user_ids` (json, nullable) on `class_admission_slips`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`:

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_form_fields_exist_on_class_admission_slips(): void
    {
        $this->assertTrue(Schema::hasColumns('class_admission_slips', [
            'offense_count',
            'inclusive_start_date',
            'inclusive_end_date',
            'attachment_type',
            'subjects_snapshot',
            'adviser_id',
            'notified_user_ids',
        ]));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run (from `/Users/junlou/bugsaymis-docker`):
```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: FAIL — `offense_count` etc. do not exist.

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_09_17_120000_add_form_fields_to_class_admission_slips.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive-only (blue-green safe) — brings class_admission_slips up to
     * the full PSHS-00-F-REG-22 form: offense count, inclusive date range,
     * a typed attachment (Medical Certificate / Letter from parent-guardian),
     * an immutable subjects/teacher snapshot for the "SUBJECT/S" + "Noted
     * by: Subject Teachers" print lines, the resolved homeroom adviser for
     * the "Noted by: Homeroom Adviser" line, and the full notified-user list
     * (adviser + subject teachers) used to authorize viewing this one slip.
     */
    public function up(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->unsignedSmallInteger('offense_count')->nullable()->after('reason');
            $table->date('inclusive_start_date')->nullable()->after('offense_count');
            $table->date('inclusive_end_date')->nullable()->after('inclusive_start_date');
            $table->enum('attachment_type', ['medical_certificate', 'parent_letter'])->nullable()->after('inclusive_end_date');
            $table->json('subjects_snapshot')->nullable()->after('issued_at');
            $table->unsignedInteger('adviser_id')->nullable()->comment('FK to users.id, resolved at issue time; no constraint')->after('subjects_snapshot');
            $table->json('notified_user_ids')->nullable()->after('adviser_id');
        });
    }

    public function down(): void
    {
        Schema::table('class_admission_slips', function (Blueprint $table) {
            $table->dropColumn([
                'offense_count',
                'inclusive_start_date',
                'inclusive_end_date',
                'attachment_type',
                'subjects_snapshot',
                'adviser_id',
                'notified_user_ids',
            ]);
        });
    }
};
```

- [ ] **Step 4: Run migration in the dev container**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_17_120000_add_form_fields_to_class_admission_slips.php"
```

- [ ] **Step 5: Run test to verify it passes**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_09_17_120000_add_form_fields_to_class_admission_slips.php tests/Feature/HomeroomAttendance/AdmissionSlipTest.php
git commit -m "feat(homeroom-attendance): add QMS form fields to class_admission_slips"
```

---

### Task 2: Model — `AdmissionSlip` fillable/casts/labels

**Files:**
- Modify: `app/Models/HomeroomAttendance/AdmissionSlip.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`

**Interfaces:**
- Consumes: columns from Task 1.
- Produces: `AdmissionSlip::ATTACHMENT_TYPE_LABELS` (array), `$slip->attachment_type_label` (string|null), `$slip->offense_unit_label` (string), `$slip->adviser()` (BelongsTo User), `subjects_snapshot`/`notified_user_ids` cast to `array`.

- [ ] **Step 1: Write the failing test**

Add to `AdmissionSlipTest`:

```php
    public function test_admission_slip_exposes_offense_unit_and_attachment_type_labels(): void
    {
        $slip = \App\Models\HomeroomAttendance\AdmissionSlip::create([
            'student_id' => 1,
            'section_id' => 1,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'tardy',
            'excused_status' => 'excused',
            'attachment_type' => 'medical_certificate',
            'issued_by' => \App\Models\User::factory()->create()->id,
            'issued_at' => now(),
        ]);

        $this->assertSame('min/s', $slip->offense_unit_label);
        $this->assertSame('Medical Certificate', $slip->attachment_type_label);
        $this->assertIsArray($slip->subjects_snapshot ?? []);
    }

    public function test_admission_slip_notified_user_ids_cast_to_array(): void
    {
        $slip = \App\Models\HomeroomAttendance\AdmissionSlip::create([
            'student_id' => 1,
            'section_id' => 1,
            'infraction_date' => '2026-08-06',
            'infraction_type' => 'absence',
            'excused_status' => 'unexcused',
            'notified_user_ids' => [5, 9],
            'issued_by' => \App\Models\User::factory()->create()->id,
            'issued_at' => now(),
        ]);

        $slip->refresh();

        $this->assertSame([5, 9], $slip->notified_user_ids);
    }
```

- [ ] **Step 2: Run test to verify it fails**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: FAIL — `offense_count`/`attachment_type` etc. not mass-assignable, `offense_unit_label` undefined.

- [ ] **Step 3: Update the model**

Replace `app/Models/HomeroomAttendance/AdmissionSlip.php` in full:

```php
<?php

namespace App\Models\HomeroomAttendance;

use App\Models\FacultyLoading\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdmissionSlip extends Model
{
    protected $table = 'class_admission_slips';

    protected $fillable = [
        'student_id',
        'section_id',
        'infraction_date',
        'infraction_type',
        'excused_status',
        'reason',
        'offense_count',
        'inclusive_start_date',
        'inclusive_end_date',
        'attachment_type',
        'supporting_document_path',
        'issued_by',
        'issued_at',
        'subjects_snapshot',
        'adviser_id',
        'notified_user_ids',
    ];

    protected $casts = [
        'student_id'            => 'integer',
        'section_id'            => 'integer',
        'infraction_date'       => 'date:Y-m-d',
        'inclusive_start_date'  => 'date:Y-m-d',
        'inclusive_end_date'    => 'date:Y-m-d',
        'issued_at'             => 'datetime',
        'offense_count'         => 'integer',
        'adviser_id'            => 'integer',
        'subjects_snapshot'     => 'array',
        'notified_user_ids'     => 'array',
    ];

    protected $appends = ['infraction_type_label', 'offense_unit_label', 'attachment_type_label'];

    /**
     * Human-readable label per infraction_type — 'cutting' is the legacy
     * value (pre-dates the cut_class/cutting_suspected split, kept in the
     * enum only so historical rows still display correctly); 'cut_class' is
     * a direct teacher assertion (CIM 3.6/3.6.2), 'cutting_suspected' is the
     * system-detected mismatch safety net (subject Absent + homeroom
     * Present/Tardy).
     */
    public const INFRACTION_TYPE_LABELS = [
        'absence'           => 'Absence',
        'tardy'             => 'Tardy',
        'cutting'           => 'Cut Class',
        'cut_class'         => 'Cut Class',
        'cutting_suspected' => 'Cut Class (suspected)',
    ];

    /** The QMS form's offense-count unit per infraction type ("2 day/s", "15 min/s", "1 class/es"). */
    public const OFFENSE_UNIT_LABELS = [
        'absence'           => 'day/s',
        'tardy'             => 'min/s',
        'cutting'           => 'class/es',
        'cut_class'         => 'class/es',
        'cutting_suspected' => 'class/es',
    ];

    public const ATTACHMENT_TYPE_LABELS = [
        'medical_certificate' => 'Medical Certificate',
        'parent_letter'       => 'Letter from parent/guardian',
    ];

    public function getInfractionTypeLabelAttribute(): string
    {
        return self::INFRACTION_TYPE_LABELS[$this->infraction_type] ?? ucfirst($this->infraction_type);
    }

    public function getOffenseUnitLabelAttribute(): string
    {
        return self::OFFENSE_UNIT_LABELS[$this->infraction_type] ?? '';
    }

    public function getAttachmentTypeLabelAttribute(): ?string
    {
        return $this->attachment_type ? (self::ATTACHMENT_TYPE_LABELS[$this->attachment_type] ?? null) : null;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** The homeroom adviser resolved at issue time — pre-printed on the "Noted by" line. */
    public function adviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adviser_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'admission_slip_id');
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS (all tests in the file so far)

- [ ] **Step 5: Commit**

```bash
git add app/Models/HomeroomAttendance/AdmissionSlip.php tests/Feature/HomeroomAttendance/AdmissionSlipTest.php
git commit -m "feat(homeroom-attendance): expose offense unit and attachment type labels on AdmissionSlip"
```

---

### Task 3: `AdmissionSlipService` — subjects/adviser snapshot + notifications

**Files:**
- Modify: `app/Services/HomeroomAttendance/AdmissionSlipService.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`

**Interfaces:**
- Consumes: `AdvisoryScheduleScopeService::adviserUserIdsBySection(int $academicTermId, array $sectionIds): Collection` (keyed by section ID, existing — `app/Services/FacultyLoading/AdvisoryScheduleScopeService.php`); `NotificationService::notifyUser(User $user, string $requestType, string $referenceNo, string $newStatus, string $url, ?string $remarks = null): void` (existing, static — `app/Services/NotificationService.php`).
- Produces: `AdmissionSlipService::issue(array $data, int $issuedByUserId, int $academicTermId): AdmissionSlip` (signature changes — **adds the `$academicTermId` parameter**, third position). `pending(int $sectionId): Collection` — each item gains a `'subjects'` key (`array<string>` of subject names).

This task replaces the entire body of `AdmissionSlipService`.

- [ ] **Step 1: Write the failing tests**

Add to `AdmissionSlipTest` (this reuses the exact fixture-building style already established in `tests/Feature/HomeroomAttendance/CutClassIntegrationTest.php` — same `SchoolYear`/`GradingOption`/`Section`/`Subject`/`ClassRecord` setup):

```php
    // ── put these near the top of the class, replacing individual inline setup ──

    use \Illuminate\Support\Facades\DB as DBFacade;
```

Actually keep imports at the top of the file instead — replace the file's `use` block and add a private fixture helper section. Rewrite `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php` in full:

```php
<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdmissionSlipTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;

    private AcademicTerm $term;

    private GradingOption $option;

    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function makeSubject(string $name = 'Subject 1'): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeClassRecord(User $teacher, string $subjectName = 'Subject 1'): ClassRecord
    {
        $subject = $this->makeSubject($subjectName);

        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $this->section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$this->section->levelid} {$this->section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
    }

    private function makeStudent(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    private function enroll(Student $student, ClassRecordQuarter $quarter): ClassRecordStudent
    {
        StudentEnrollment::create([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'school_year_id' => $this->sy->id, 'status' => 'enrolled',
            'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01',
        ]);

        return ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
        ]);
    }

    private function quarterFor(ClassRecord $record): ClassRecordQuarter
    {
        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
    }

    private function makeHomeroomRecord(Student $student, string $date, string $status, ?User $adviser = null): AttendanceRecord
    {
        $adviser ??= User::factory()->create();

        $attendanceDate = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $adviser->id],
        );

        return AttendanceRecord::create([
            'homeroom_attendance_date_id' => $attendanceDate->id,
            'student_id' => $student->id,
            'status' => $status,
        ]);
    }

    private function assignAdviser(User $user, Section $section): LoadAssignment
    {
        $category = DesignationCategory::firstOrCreate(
            ['code' => 'HR_ADV'],
            ['name' => 'HR_ADV', 'is_active' => true],
        );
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

    // ── Task 1/2 coverage ────────────────────────────────────────────────────

    public function test_new_form_fields_exist_on_class_admission_slips(): void
    {
        $this->assertTrue(Schema::hasColumns('class_admission_slips', [
            'offense_count', 'inclusive_start_date', 'inclusive_end_date', 'attachment_type',
            'subjects_snapshot', 'adviser_id', 'notified_user_ids',
        ]));
    }

    public function test_admission_slip_exposes_offense_unit_and_attachment_type_labels(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => 1, 'infraction_date' => '2026-08-06',
            'infraction_type' => 'tardy', 'excused_status' => 'excused',
            'attachment_type' => 'medical_certificate',
            'issued_by' => User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $this->assertSame('min/s', $slip->offense_unit_label);
        $this->assertSame('Medical Certificate', $slip->attachment_type_label);
    }

    public function test_admission_slip_notified_user_ids_cast_to_array(): void
    {
        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => 1, 'infraction_date' => '2026-08-06',
            'infraction_type' => 'absence', 'excused_status' => 'unexcused',
            'notified_user_ids' => [5, 9],
            'issued_by' => User::factory()->create()->id, 'issued_at' => now(),
        ]);

        $slip->refresh();

        $this->assertSame([5, 9], $slip->notified_user_ids);
    }

    // ── Task 3 coverage ──────────────────────────────────────────────────────

    public function test_issue_whole_day_absence_captures_subjects_adviser_and_notified_ids(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $mathTeacher = User::factory()->create();
        $mathRecord = $this->makeClassRecord($mathTeacher, 'Math');
        $mathQuarter = $this->quarterFor($mathRecord);

        $scienceTeacher = User::factory()->create();
        $scienceRecord = $this->makeClassRecord($scienceTeacher, 'Science');
        $scienceQuarter = $this->quarterFor($scienceRecord);

        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $mathStudent = $this->enroll($student, $mathQuarter);
        $scienceStudent = $this->enroll($student, $scienceQuarter);

        $mathDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $mathQuarter->id, 'date' => '2026-08-10', 'sort_order' => 1]);
        $scienceDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $scienceQuarter->id, 'date' => '2026-08-10', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create(['class_record_attendance_date_id' => $mathDate->id, 'class_record_student_id' => $mathStudent->id, 'status' => 'absent', 'excused_status' => 'n_a']);
        ClassRecordAttendanceRecord::create(['class_record_attendance_date_id' => $scienceDate->id, 'class_record_student_id' => $scienceStudent->id, 'status' => 'absent', 'excused_status' => 'n_a']);
        $this->makeHomeroomRecord($student, '2026-08-10', 'absent', $adviser);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-10',
            'infraction_type' => 'absence',
            'excused_status' => 'excused',
            'offense_count' => 1,
        ], $registrar->id, $this->term->id);

        $subjectNames = collect($slip->subjects_snapshot)->pluck('subject_name')->sort()->values()->all();
        $this->assertSame(['Math', 'Science'], $subjectNames);
        $this->assertSame($adviser->id, $slip->adviser_id);
        $this->assertEqualsCanonicalizing(
            [$adviser->id, $mathTeacher->id, $scienceTeacher->id],
            $slip->notified_user_ids
        );
    }

    public function test_issue_cut_class_captures_only_the_asserting_teacher(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-11', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-11',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $this->assertSame([['subject_name' => 'PE', 'teacher_id' => $teacher->id]], $slip->subjects_snapshot);
        $this->assertEqualsCanonicalizing([$adviser->id, $teacher->id], $slip->notified_user_ids);
    }

    public function test_issue_notifies_adviser_and_subject_teacher_in_app(): void
    {
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $registrar = User::factory()->create();
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-12', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-12',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $adviser->id)->count());
        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $teacher->id)->count());
        $notification = DatabaseNotification::where('notifiable_id', $teacher->id)->first();
        $this->assertSame('Class Admission Slip', $notification->data['request_type']);
        $this->assertStringContainsString((string) $slip->id, $notification->data['reference_no']);
    }

    public function test_pending_includes_subjects_preview_for_whole_day_infraction(): void
    {
        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'Filipino');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-13', 'sort_order' => 1]);

        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'tardy', 'excused_status' => 'n_a',
        ]);
        $this->makeHomeroomRecord($student, '2026-08-13', 'tardy');

        $pending = app(AdmissionSlipService::class)->pending($this->section->id);
        $item = $pending->firstWhere('student_id', $student->id);

        $this->assertNotNull($item);
        $this->assertSame(['Filipino'], $item['subjects']);
    }
}
```

- [ ] **Step 2: Run tests to verify the new ones fail**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: FAIL on the Task 3 tests — `issue()` doesn't accept a third argument yet, `subjects` key doesn't exist on pending items, `DatabaseNotification` never created.

- [ ] **Step 3: Rewrite the service**

Replace `app/Services/HomeroomAttendance/AdmissionSlipService.php` in full:

```php
<?php

namespace App\Services\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * School Registrar workflow: a student returning from an absence, tardy, or
 * cut class needs a Class Admission Slip before being let back into class
 * (CIM 7.0 policy 3.7). Issuing the slip records Excused/Unexcused, links
 * back to the originating attendance row(s) so the monthly report picks up
 * the right classification automatically, captures which subjects/teachers
 * and homeroom adviser are concerned (for the printed "SUBJECT/S" and
 * "Noted by" lines), and notifies all of them in-app.
 *
 * Cut Class (CIM 3.6/3.6.2) can only be witnessed by the subject teacher —
 * the student is on campus but skips or leaves that specific class period —
 * so it is asserted directly on the Class Record Attendance grid
 * (status = 'cut_class'). As a secondary safety net, in case a teacher marks
 * a student Absent instead of using that status, cutting is also still
 * detected here by cross-referencing a subject's Absent record against the
 * same date's Homeroom whole-day record (Present/Tardy) for that student.
 * Both signals are surfaced to the Registrar, tagged separately so it's
 * clear which is a direct teacher assertion and which is a system-detected
 * mismatch. See SubjectAttendanceSyncService for how subject/homeroom stay
 * in sync in the first place.
 */
class AdmissionSlipService
{
    public function __construct(private AdvisoryScheduleScopeService $advisoryScope)
    {
    }

    /** Infractions still awaiting a slip — whole-day (homeroom), teacher-asserted cut class, and detected mismatch, newest first. */
    public function pending(int $sectionId): Collection
    {
        $homeroom = AttendanceRecord::query()
            ->whereIn('status', AttendanceRecord::INFRACTION_STATUSES)
            ->where('excused_status', 'n_a')
            ->whereHas('attendanceDate', fn ($q) => $q->where('section_id', $sectionId))
            ->with(['attendanceDate', 'student'])
            ->get()
            ->map(function (AttendanceRecord $r) {
                $infractionType = $r->status === 'absent' ? 'absence' : $r->status;
                $wholeDayStatus = $infractionType === 'absence' ? 'absent' : 'tardy';
                $date = $r->attendanceDate->date->toDateString();

                return [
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
            ->concat($this->pendingAssertedCutClass($sectionId))
            ->concat($this->pendingSuspectedCuttingInstances($sectionId))
            ->sortByDesc('date')
            ->values();
    }

    /** Subject teacher directly marked Cut Class (CIM 3.6/3.6.2) — not yet resolved. */
    private function pendingAssertedCutClass(int $sectionId): Collection
    {
        $rows = DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('cr.section_id', $sectionId)
            ->where('car.status', 'cut_class')
            ->where('car.excused_status', 'n_a')
            ->select('car.id as class_record_attendance_record_id', 'crs.student_id', 'cad.date', 'cr.subject_name')
            ->distinct()
            ->get();

        return $this->mapCuttingRows($rows, 'cut_class');
    }

    /** Subject Absent + Homeroom Present/Tardy on the same date, not yet resolved — a secondary safety net for a teacher who didn't use the Cut Class status directly. */
    private function pendingSuspectedCuttingInstances(int $sectionId): Collection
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

    /**
     * Subject/teacher rows still unresolved for one student on one date and
     * status — the source for both the pending-list subjects preview and
     * the issue()-time subjects/notified-teacher snapshot. Deliberately a
     * raw join (matching the rest of this file) since
     * ClassRecordAttendanceRecord has no direct Eloquent relation reaching
     * class_records — see ClassRecordAttendanceRecord's own doc comment.
     *
     * @return Collection<int, object{record_id:int, subject_name:string, teacher_id:int}>
     */
    private function subjectTeacherRows(int $studentId, string $date, string $status): Collection
    {
        return DB::table('class_record_attendance_records as car')
            ->join('class_record_attendance_dates as cad', 'cad.id', '=', 'car.class_record_attendance_date_id')
            ->join('class_record_students as crs', 'crs.id', '=', 'car.class_record_student_id')
            ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
            ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
            ->where('crs.student_id', $studentId)
            ->where('cad.date', $date)
            ->where('car.status', $status)
            ->where('car.excused_status', 'n_a')
            ->select('car.id as record_id', 'cr.subject_name', 'cr.teacher_id')
            ->get();
    }

    public function issue(array $data, int $issuedByUserId, int $academicTermId): AdmissionSlip
    {
        $slip = DB::transaction(function () use ($data, $issuedByUserId) {
            $slip = AdmissionSlip::create([
                'student_id' => $data['student_id'],
                'section_id' => $data['section_id'],
                'infraction_date' => $data['infraction_date'],
                'infraction_type' => $data['infraction_type'],
                'excused_status' => $data['excused_status'],
                'reason' => $data['reason'] ?? null,
                'offense_count' => $data['offense_count'] ?? null,
                'inclusive_start_date' => $data['inclusive_start_date'] ?? $data['infraction_date'],
                'inclusive_end_date' => $data['inclusive_end_date'] ?? $data['infraction_date'],
                'attachment_type' => $data['attachment_type'] ?? null,
                'supporting_document_path' => $data['supporting_document_path'] ?? null,
                'issued_by' => $issuedByUserId,
                'issued_at' => now(),
            ]);

            if (in_array($data['infraction_type'], ['cut_class', 'cutting_suspected'], true)) {
                $subjectStatus = $data['infraction_type'] === 'cut_class' ? 'cut_class' : 'absent';
                $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $subjectStatus);

                abort_if($rows->isEmpty(), 422, $data['infraction_type'] === 'cut_class'
                    ? 'This Cut Class incident has already been resolved.'
                    : 'This suspected Cut Class incident has already been resolved.');

                ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);
            } else {
                $wholeDayStatus = $data['infraction_type'] === 'absence' ? 'absent' : 'tardy';

                AttendanceRecord::whereHas(
                    'attendanceDate',
                    fn ($q) => $q->where('section_id', $data['section_id'])->where('date', $data['infraction_date']),
                )
                    ->where('student_id', $data['student_id'])
                    ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);

                $rows = $this->subjectTeacherRows($data['student_id'], $data['infraction_date'], $wholeDayStatus);

                if ($rows->isNotEmpty()) {
                    ClassRecordAttendanceRecord::whereIn('id', $rows->pluck('record_id'))
                        ->update(['excused_status' => $data['excused_status'], 'admission_slip_id' => $slip->id]);
                }
            }

            $subjectsSnapshot = $rows
                ->unique(fn ($r) => $r->subject_name.'|'.$r->teacher_id)
                ->map(fn ($r) => ['subject_name' => $r->subject_name, 'teacher_id' => (int) $r->teacher_id])
                ->values()->all();

            $adviserId = $this->advisoryScope
                ->adviserUserIdsBySection($academicTermId, [$data['section_id']])
                ->get($data['section_id']);

            $notifiedUserIds = collect([$adviserId])
                ->concat($rows->pluck('teacher_id'))
                ->filter()
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()->all();

            $slip->update([
                'subjects_snapshot' => $subjectsSnapshot,
                'adviser_id' => $adviserId,
                'notified_user_ids' => $notifiedUserIds,
            ]);

            return $slip;
        });

        $this->notifyRecipients($slip);

        return $slip;
    }

    private function notifyRecipients(AdmissionSlip $slip): void
    {
        if (empty($slip->notified_user_ids)) {
            return;
        }

        $student = Student::find($slip->student_id);
        $studentName = $student
            ? trim("{$student->lastname}, {$student->firstname} {$student->middlename}")
            : 'Unknown Student';
        $formattedDate = Carbon::parse($slip->infraction_date)->format('M j, Y');

        foreach (User::whereIn('id', $slip->notified_user_ids)->get() as $user) {
            NotificationService::notifyUser(
                user: $user,
                requestType: 'Class Admission Slip',
                referenceNo: 'Slip #'.$slip->id,
                newStatus: ucfirst($slip->excused_status),
                url: route('homeroom-attendance.admission-slips.print', $slip),
                remarks: "{$studentName} — {$slip->infraction_type_label} ({$formattedDate})",
            );
        }
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS (all tests in the file so far)

- [ ] **Step 5: Run the pre-existing cut-class integration tests to confirm no regression**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/CutClassIntegrationTest.php"
```
Expected: PASS — note `CutClassIntegrationTest::test_issue_resolves_teacher_asserted_cut_class` and
`test_registrar_cannot_issue_a_stale_slip_after_cut_class_was_excused` call
`AdmissionSlipService::issue()` with **two** arguments (no `$academicTermId`).
Since the signature now requires a third argument, **update those two call
sites** in `tests/Feature/HomeroomAttendance/CutClassIntegrationTest.php` to
pass a term ID — add `AcademicTerm` creation to that test's `setUp()` and
pass `$this->term->id` as the third argument, mirroring the `AdmissionSlipTest::setUp()`
pattern above. Re-run this command until it passes.

- [ ] **Step 6: Commit**

```bash
git add app/Services/HomeroomAttendance/AdmissionSlipService.php tests/Feature/HomeroomAttendance/AdmissionSlipTest.php tests/Feature/HomeroomAttendance/CutClassIntegrationTest.php
git commit -m "feat(homeroom-attendance): capture subjects/adviser snapshot and notify on admission slip issue"
```

---

### Task 4: Controller — validation, scoped view access, route changes

**Files:**
- Modify: `app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php`
- Modify: `routes/homeroom-attendance.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`

**Interfaces:**
- Consumes: `RosterService::currentAcademicTerm(SchoolYear $sy): AcademicTerm` (existing, already used pattern in `RosterService`), `AdmissionSlipService::issue()` new 3-arg signature from Task 3.
- Produces: `AdmissionSlipController::assertCanView(AdmissionSlip $slip): void` (private) — used by both `print()` and `document()`.

- [ ] **Step 1: Write the failing tests**

Add to `AdmissionSlipTest`:

```php
    private function grantIssuePermission(User $user): void
    {
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.admission-slip.issue'],
            ['module' => 'HomeroomAttendance', 'description' => 'Issue Class Admission Slips'],
        );
        $role = \App\Models\Role::create(['name' => 'Registrar_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
    }

    public function test_store_persists_offense_count_inclusive_dates_and_attachment_type(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-14', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $response = $this->actingAs($registrar)->post(route('homeroom-attendance.admission-slips.store'), [
            'student_id' => $student->id,
            'section_id' => $this->section->id,
            'infraction_date' => '2026-08-14',
            'infraction_type' => 'cut_class',
            'excused_status' => 'unexcused',
            'offense_count' => 1,
            'inclusive_start_date' => '2026-08-14',
            'inclusive_end_date' => '2026-08-14',
            'attachment_type' => 'parent_letter',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('class_admission_slips', [
            'student_id' => $student->id,
            'offense_count' => 1,
            'attachment_type' => 'parent_letter',
        ]);
    }

    public function test_notified_subject_teacher_can_view_print_route(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-15', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-15', 'infraction_type' => 'cut_class', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $response = $this->actingAs($teacher)->get(route('homeroom-attendance.admission-slips.print', $slip));

        $response->assertOk();
    }

    public function test_unrelated_faculty_gets_403_on_print_and_document(): void
    {
        $registrar = User::factory()->create();
        $this->grantIssuePermission($registrar);
        $adviser = User::factory()->create();
        $this->assignAdviser($adviser, $this->section);

        $teacher = User::factory()->create();
        $record = $this->makeClassRecord($teacher, 'PE');
        $quarter = $this->quarterFor($record);
        $student = $this->makeStudent();
        $crStudent = $this->enroll($student, $quarter);
        $date = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => '2026-08-16', 'sort_order' => 1]);
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $date->id, 'class_record_student_id' => $crStudent->id,
            'status' => 'cut_class', 'excused_status' => 'n_a',
        ]);

        $slip = app(AdmissionSlipService::class)->issue([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-16', 'infraction_type' => 'cut_class', 'excused_status' => 'unexcused',
        ], $registrar->id, $this->term->id);

        $unrelatedFaculty = User::factory()->create();

        $this->actingAs($unrelatedFaculty)->get(route('homeroom-attendance.admission-slips.print', $slip))->assertForbidden();
        $this->actingAs($unrelatedFaculty)->get(route('homeroom-attendance.admission-slips.document', $slip))->assertForbidden();
    }
```

- [ ] **Step 2: Run tests to verify they fail**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: FAIL — `store()` doesn't accept the new fields (validation strips them / controller doesn't pass academic term to `issue()`, which now requires 3 args and will error), and print/document are still gated by route middleware so the teacher gets 403 instead of 200.

- [ ] **Step 3: Update the controller**

Replace `app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php` in full:

```php
<?php

namespace App\Http\Controllers\HomeroomAttendance;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Services\HomeroomAttendance\AdmissionSlipPdfService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\RosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipController extends Controller
{
    /** Extension → Content-Type allowlist for supporting documents — no SVG/HTML, ever. */
    private const DOCUMENT_TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
    ];

    public function __construct(
        private AdmissionSlipService $slips,
        private AdmissionSlipPdfService $pdf,
        private RosterService $roster,
    ) {
    }

    // ── GET /homeroom-attendance/admission-slips ───────────────────────────────

    public function index(Request $request)
    {
        $sectionId = $request->query('section') ? (int) $request->query('section') : null;
        $sy = $this->roster->currentSchoolYear();

        $sections = Section::where('school_year_id', $sy->id)
            ->where('is_active', true)
            ->where('sectionname', 'not like', 'SCI-%')
            ->where('sectionname', 'not like', 'ELEC-%')
            ->orderBy('levelid')->orderBy('sectionname')
            ->get(['id', 'sectionname', 'levelid']);

        $pending = $sectionId ? $this->slips->pending($sectionId) : collect();

        $issued = $sectionId
            ? AdmissionSlip::where('section_id', $sectionId)
                ->with('student')
                ->latest('issued_at')
                ->get()
            : collect();

        return Inertia::render('HomeroomAttendance/AdmissionSlips/Index', [
            'sections'  => $sections,
            'sectionId' => $sectionId,
            'pending'   => $pending->map(fn ($item) => [
                ...$item,
                'infraction_type_label' => AdmissionSlip::INFRACTION_TYPE_LABELS[$item['infraction_type']] ?? ucfirst($item['infraction_type']),
                'offense_unit_label' => AdmissionSlip::OFFENSE_UNIT_LABELS[$item['infraction_type']] ?? '',
            ])->values(),
            'issued'    => $issued->map(fn (AdmissionSlip $slip) => [
                'id'                     => $slip->id,
                'student_name'           => trim("{$slip->student->lastname}, {$slip->student->firstname} {$slip->student->middlename}"),
                'infraction_date'        => $slip->infraction_date->toDateString(),
                'infraction_type'        => $slip->infraction_type,
                'infraction_type_label'  => $slip->infraction_type_label,
                'excused_status'         => $slip->excused_status,
                'attachment_type_label'  => $slip->attachment_type_label,
                'print_url'              => route('homeroom-attendance.admission-slips.print', $slip),
                'document_url'           => $slip->supporting_document_path
                    ? route('homeroom-attendance.admission-slips.document', $slip)
                    : null,
            ])->values(),
        ]);
    }

    // ── POST /homeroom-attendance/admission-slips ──────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id'            => ['required', 'integer'],
            'section_id'            => ['required', 'integer'],
            'infraction_date'       => ['required', 'date'],
            'infraction_type'       => ['required', 'in:absence,tardy,cut_class,cutting_suspected'],
            'excused_status'        => ['required', 'in:excused,unexcused'],
            'reason'                => ['nullable', 'string', 'max:255'],
            'offense_count'         => ['nullable', 'integer', 'min:1'],
            'inclusive_start_date'  => ['nullable', 'date'],
            'inclusive_end_date'    => ['nullable', 'date', 'after_or_equal:inclusive_start_date'],
            'attachment_type'       => ['nullable', 'in:medical_certificate,parent_letter'],
            'document_base64'       => ['nullable', 'string'],
        ]);

        if (! empty($data['document_base64'])) {
            $data['supporting_document_path'] = $this->storeDocument($data['document_base64'], $data['student_id']);
        }
        unset($data['document_base64']);

        $sy = $this->roster->currentSchoolYear();
        $term = $this->roster->currentAcademicTerm($sy);

        $slip = $this->slips->issue($data, Auth::id(), $term->id);

        return redirect()
            ->route('homeroom-attendance.admission-slips.index', ['section' => $data['section_id']])
            ->with('success', 'Class Admission Slip issued.')
            ->with('slip_id', $slip->id);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/print ──────────────────

    public function print(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        return $this->pdf->render($slip);
    }

    // ── GET /homeroom-attendance/admission-slips/{slip}/document ────────────────

    /**
     * Streams the document attached to THIS slip only — the S3 key always
     * comes from the slip's own DB column, never from client input, so there
     * is no way to walk this endpoint into an arbitrary S3 path.
     *
     * Content-Type is looked up from our own extension allowlist, never from
     * S3/client-supplied metadata, and the response always forces a download
     * (Content-Disposition: attachment) — otherwise a browser could sniff an
     * uploaded file as HTML/SVG and execute it in this app's origin (stored XSS).
     */
    public function document(AdmissionSlip $slip): StreamedResponse
    {
        $this->assertCanView($slip);

        $s3Key = $slip->supporting_document_path;
        abort_unless($s3Key && Storage::disk('s3')->exists($s3Key), 404);

        $extension = strtolower(pathinfo($s3Key, PATHINFO_EXTENSION));
        $contentType = self::DOCUMENT_TYPES[$extension] ?? 'application/octet-stream';

        $stream = Storage::disk('s3')->readStream($s3Key);

        return new StreamedResponse(function () use ($stream) {
            fpassthru($stream);
        }, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => 'attachment; filename="Admission-Slip-Document-'.$slip->id.'.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Print/document are viewable by whoever may issue slips (Registrar) or
     * has oversight (Administrator/CID Chief via homeroom-attendance.admin),
     * OR by a user named in THIS slip's own notified_user_ids — the
     * homeroom adviser and subject teacher(s) it concerns. That per-record
     * check can't be expressed as route middleware, hence it lives here;
     * see routes/homeroom-attendance.php for the corresponding route change.
     */
    private function assertCanView(AdmissionSlip $slip): void
    {
        $user = Auth::user();
        abort_unless(
            $user->hasAnyPermission(['homeroom-attendance.admission-slip.issue', 'homeroom-attendance.admin'])
                || in_array($user->id, $slip->notified_user_ids ?? [], true),
            403
        );
    }

    private function storeDocument(string $dataUri, int $studentId): string
    {
        [, $base64] = str_contains($dataUri, ',') ? explode(',', $dataUri, 2) : [null, $dataUri];
        $imageData = base64_decode($base64);

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($imageData);
        $extension = array_search($mimeType, self::DOCUMENT_TYPES, true);
        abort_unless($extension, 422, 'Unsupported file type. Only PDF, PNG, and JPEG are allowed.');

        $s3Key = 'homeroom-attendance/admission-slips/'.$studentId.'/'.uniqid('doc_', true).'.'.$extension;
        Storage::disk('s3')->put($s3Key, $imageData);

        return $s3Key;
    }
}
```

- [ ] **Step 4: Update the routes**

In `routes/homeroom-attendance.php`, replace lines 63–79 (the
`admission-slip.issue`-gated group containing `index`/`store`/`print`, plus
the separate `document` route below it) with:

```php
Route::middleware(['auth', 'permission:homeroom-attendance.admission-slip.issue'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/admission-slips', [AdmissionSlipController::class, 'index'])->name('admission-slips.index');
        Route::post('/admission-slips', [AdmissionSlipController::class, 'store'])->name('admission-slips.store');
    });

// Print/document are viewable either by the issuing permission or
// oversight permission (checked in the controller) OR by a user named in
// the slip's own notified_user_ids (the adviser/subject teacher(s) this
// specific slip concerns) — a per-record check that can't be expressed as
// route middleware, so both routes only require `auth` here and
// AdmissionSlipController::assertCanView() does the real authorization.
Route::middleware(['auth'])
    ->prefix('homeroom-attendance')
    ->name('homeroom-attendance.')
    ->group(function () {
        Route::get('/admission-slips/{slip}/print', [AdmissionSlipController::class, 'print'])->name('admission-slips.print');
        Route::get('/admission-slips/{slip}/document', [AdmissionSlipController::class, 'document'])->name('admission-slips.document');
    });
```

- [ ] **Step 5: Run tests to verify they pass**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS (all tests so far)

- [ ] **Step 6: Run the full Homeroom Attendance test folder to confirm no regression**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance"
```
Expected: PASS

- [ ] **Step 7: Commit**

```bash
git add app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php routes/homeroom-attendance.php tests/Feature/HomeroomAttendance/AdmissionSlipTest.php
git commit -m "feat(homeroom-attendance): validate new admission slip fields, scope print/document to notified users"
```

---

### Task 5: PDF rebuild — A5 QMS-form layout

**Files:**
- Modify: `app/Services/HomeroomAttendance/AdmissionSlipPdfService.php`
- Modify: `resources/views/homeroom-attendance/admission-slip-pdf.blade.php`
- Test: `tests/Feature/HomeroomAttendance/AdmissionSlipTest.php`

**Interfaces:**
- Consumes: `AdmissionSlip` with `subjects_snapshot` (array of `{subject_name, teacher_id}`), `adviser_id`, `offense_count`, `offense_unit_label`, `inclusive_start_date`/`inclusive_end_date`, `attachment_type_label` from Tasks 2–3.
- Produces: no new public interface — same `AdmissionSlipPdfService::render(AdmissionSlip $slip): StreamedResponse` signature, richer view.

Because rendering through mPDF is slow/heavy to assert on in a unit test,
this task tests the **Blade view directly** (the same technique
`AdmissionSlipPdfService::render()` already uses internally — render the
view to a string before ever touching mPDF).

- [ ] **Step 1: Write the failing test**

Add to `AdmissionSlipTest`:

```php
    public function test_admission_slip_pdf_view_renders_offense_subjects_attachment_and_signatories(): void
    {
        $adviser = User::factory()->create(['name' => 'Adviser Person']);
        $teacher = User::factory()->create(['name' => 'Teacher Person']);
        $registrar = User::factory()->create();

        $slip = AdmissionSlip::create([
            'student_id' => 1, 'section_id' => $this->section->id,
            'infraction_date' => '2026-08-20', 'infraction_type' => 'absence',
            'excused_status' => 'excused', 'offense_count' => 2,
            'inclusive_start_date' => '2026-08-18', 'inclusive_end_date' => '2026-08-19',
            'attachment_type' => 'medical_certificate', 'reason' => 'Fever',
            'subjects_snapshot' => [['subject_name' => 'Math', 'teacher_id' => $teacher->id]],
            'adviser_id' => $adviser->id,
            'issued_by' => $registrar->id, 'issued_at' => now(),
        ]);
        $slip->setRelation('student', (object) [
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '',
        ]);

        $html = app(\App\Services\HomeroomAttendance\AdmissionSlipPdfService::class)->renderHtml($slip);

        $this->assertStringContainsString('2 day/s', $html);
        $this->assertStringContainsString('Math', $html);
        $this->assertStringContainsString('Teacher Person', $html);
        $this->assertStringContainsString('Adviser Person', $html);
        $this->assertStringContainsString('Medical Certificate', $html);
    }
```

- [ ] **Step 2: Run test to verify it fails**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php --filter=test_admission_slip_pdf_view_renders_offense_subjects_attachment_and_signatories"
```
Expected: FAIL — `renderHtml()` doesn't exist yet, and none of the new fields are in the current view.

- [ ] **Step 3: Update the PDF service**

Replace `app/Services/HomeroomAttendance/AdmissionSlipPdfService.php` in full — splits HTML rendering out of `render()` into a public `renderHtml()` so it's directly testable, resizes to A5 portrait, and resolves the adviser/subject-teacher names for the view:

```php
<?php

namespace App\Services\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlip;
use App\Models\User;
use App\Services\PersonNameFormatter;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdmissionSlipPdfService
{
    public function __construct(private PersonNameFormatter $nameFormatter)
    {
    }

    public function renderHtml(AdmissionSlip $slip): string
    {
        $slip->loadMissing(['student', 'section', 'issuedBy', 'adviser']);

        $teacherIds = collect($slip->subjects_snapshot ?? [])->pluck('teacher_id')->unique()->filter();
        $teacherNames = User::whereIn('id', $teacherIds)->pluck('name', 'id');

        $subjects = collect($slip->subjects_snapshot ?? [])->map(fn ($row) => [
            'subject_name' => $row['subject_name'],
            'teacher_name' => $teacherNames->get($row['teacher_id']),
        ]);

        return view('homeroom-attendance.admission-slip-pdf', [
            'slip'          => $slip,
            'registrarName' => $slip->issuedBy ? $this->nameFormatter->formal($slip->issuedBy) : null,
            // Deliberately the plain User::name here (not PersonNameFormatter::formal(),
            // which upper-cases and reorders into "SURNAME FIRST M." — that convention
            // is reserved for the Registrar's own official signature line above; the
            // adviser/subject-teacher "Noted by" lines just need a readable name to
            // match against a physical signature, same as $teacherNames below).
            'adviserName'   => $slip->adviser?->name,
            'subjects'      => $subjects,
        ])->render();
    }

    public function render(AdmissionSlip $slip): StreamedResponse
    {
        $html = $this->renderHtml($slip);

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A5',
            'orientation'   => 'P',
            'margin_top'    => 8,
            'margin_bottom' => 8,
            'margin_left'   => 10,
            'margin_right'  => 10,
            'tempDir'       => sys_get_temp_dir(),
        ]);

        $mpdf->SetTitle('Class Admission Slip #'.$slip->id);
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');

        return new StreamedResponse(function () use ($pdfBytes) {
            echo $pdfBytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Class-Admission-Slip-'.$slip->id.'.pdf"',
            'Content-Length'      => strlen($pdfBytes),
        ]);
    }
}
```

- [ ] **Step 4: Rewrite the Blade view**

Replace `resources/views/homeroom-attendance/admission-slip-pdf.blade.php` in full:

```blade
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body { font-family: Arial, Helvetica, sans-serif; font-size: 9pt; color: #0f172a; }

    .header { text-align: center; margin-bottom: 2mm; }
    .header .system { font-size: 11pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 9pt; }
    .title { text-align: center; font-size: 12pt; font-weight: bold; text-transform: uppercase; margin: 2mm 0 3mm; }

    .to-line { margin-bottom: 2mm; }
    .admit-line { margin-bottom: 3mm; }
    .admit-line .sub { font-size: 7pt; color: #64748b; }

    table.split { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
    table.split td { vertical-align: top; padding: 0 2mm; }
    table.split .divider { border-left: 1px solid #cbd5e1; }

    .box-label { font-weight: bold; font-size: 8pt; text-transform: uppercase; margin-bottom: 1mm; }
    .offense-row { margin: 0.5mm 0; }
    .check { display: inline-block; width: 3mm; }
    .checked { font-weight: bold; }

    .registrar-box { border: 1px solid #0f172a; padding: 2mm; }
    .excused-row span { margin-right: 4mm; }
    .stamp { font-weight: bold; text-transform: uppercase; }
    .excused { color: #15803d; }
    .unexcused { color: #b91c1c; }

    .field-line { margin: 2mm 0; }
    .field-label { font-weight: bold; }

    .sig { margin-top: 4mm; font-size: 8pt; }
    .sig-line { border-top: 1px solid #0f172a; width: 60mm; margin-top: 6mm; padding-top: 1mm; }
    .sig-name { font-weight: bold; margin-top: 6mm; }

    .footer-note { margin-top: 4mm; font-size: 7pt; color: #334155; }
    .footer-code { margin-top: 1mm; font-size: 7pt; font-weight: bold; }
  </style>
</head>
<body>
  <div class="header">
    <div class="system">Philippine Science High School System</div>
    <div class="campus">Campus: Caraga Region Campus</div>
  </div>
  <div class="title">Class Admission Slip</div>

  <div class="to-line">To all teachers concerned:</div>
  <div class="admit-line">
    Please admit <strong>{{ $slip->student->lastname }}, {{ $slip->student->firstname }} {{ $slip->student->middlename }}</strong>
    — Year &amp; Section: <strong>Grade {{ $slip->section->levelid }} - {{ $slip->section->sectionname }}</strong>
    <div class="sub">Last Name, Given Name M.I.</div>
  </div>

  <table class="split">
    <tr>
      <td style="width: 55%">
        <div class="box-label">Offense</div>
        <div class="offense-row"><span class="check">{{ $slip->infraction_type === 'absence' ? '☒' : '☐' }}</span> Absent @if($slip->infraction_type === 'absence' && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>
        <div class="offense-row"><span class="check">{{ $slip->infraction_type === 'tardy' ? '☒' : '☐' }}</span> Tardy @if($slip->infraction_type === 'tardy' && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>
        <div class="offense-row"><span class="check">{{ in_array($slip->infraction_type, ['cut_class', 'cutting_suspected', 'cutting']) ? '☒' : '☐' }}</span> Cutting @if(in_array($slip->infraction_type, ['cut_class', 'cutting_suspected', 'cutting']) && $slip->offense_count) — <strong>{{ $slip->offense_count }} {{ $slip->offense_unit_label }}</strong> @endif</div>

        <div class="box-label" style="margin-top: 3mm">Subject/s</div>
        @forelse ($subjects as $subject)
          <div class="offense-row">{{ $subject['subject_name'] }}</div>
        @empty
          <div class="offense-row">—</div>
        @endforelse
      </td>
      <td class="divider" style="width: 45%">
        <div class="registrar-box">
          <div class="box-label">For Registrar's Use Only</div>
          <div class="excused-row">
            <span><span class="check">{{ $slip->excused_status === 'excused' ? '☒' : '☐' }}</span> Excused</span>
            <span><span class="check">{{ $slip->excused_status === 'unexcused' ? '☒' : '☐' }}</span> Unexcused</span>
          </div>
          <div class="stamp {{ $slip->excused_status }}">{{ strtoupper($slip->excused_status) }}</div>
          <div style="margin-top: 3mm">Date issued: <strong>{{ $slip->issued_at->format('F j, Y') }}</strong></div>
          <div>Time issued: <strong>{{ $slip->issued_at->format('g:i A') }}</strong></div>
        </div>
      </td>
    </tr>
  </table>

  <div class="field-line"><span class="field-label">Inclusive Date/s:</span>
    @if ($slip->inclusive_start_date && $slip->inclusive_end_date && $slip->inclusive_start_date->ne($slip->inclusive_end_date))
      {{ $slip->inclusive_start_date->format('M j, Y') }} – {{ $slip->inclusive_end_date->format('M j, Y') }}
    @else
      {{ ($slip->inclusive_start_date ?? $slip->infraction_date)->format('M j, Y') }}
    @endif
  </div>

  <div class="field-line">
    <span class="field-label">Attachments:</span>
    <span class="check">{{ $slip->attachment_type === 'medical_certificate' ? '☒' : '☐' }}</span> Medical Certificate
    &nbsp;&nbsp;
    <span class="check">{{ $slip->attachment_type === 'parent_letter' ? '☒' : '☐' }}</span> Letter from parent/guardian
  </div>
  <div class="field-line"><span class="field-label">Reason:</span> {{ $slip->reason ?: '—' }}</div>

  <div class="sig">
    <div class="box-label">Certified by</div>
    <table class="split"><tr>
      <td style="width:50%">
        <div class="sig-line">&nbsp;</div>
        Health Services Unit
      </td>
      <td style="width:50%">
        <div class="sig-line">&nbsp;</div>
        Guidance Unit
      </td>
    </tr></table>
  </div>

  <div class="sig">
    <div class="box-label">Noted by</div>
    <div class="sig-name">{{ $adviserName ?? '&nbsp;' }}</div>
    <div class="sig-line">&nbsp;</div>
    Homeroom Adviser

    @foreach ($subjects as $subject)
      @if ($subject['teacher_name'])
        <div class="sig-name" style="margin-top: 4mm">{{ $subject['teacher_name'] }}</div>
        <div class="sig-line">&nbsp;</div>
        Subject Teacher — {{ $subject['subject_name'] }}
      @endif
    @endforeach
  </div>

  <div class="sig">
    <div class="sig-name">{{ $registrarName ?? '&nbsp;' }}</div>
    <div class="sig-line">&nbsp;</div>
    School Registrar
  </div>

  <div class="footer-note">Note: This admission slip is valid only if signed by the registrar. The student must see to it that all concerned PSHS employees sign on this slip.</div>
  <div class="footer-code">PSHS-00-F-REG-22-Ver02-Rev0-12/05/20</div>
</body>
</html>
```

- [ ] **Step 5: Run test to verify it passes**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS (all tests so far)

- [ ] **Step 6: Manually verify the PDF renders in the browser**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan tinker --execute='echo \App\Models\HomeroomAttendance\AdmissionSlip::first()?->id;'"
```
Then visit `http://localhost:8080/homeroom-attendance/admission-slips/{id}/print` while logged in as a Registrar to confirm the A5 PDF looks correct (no field cut off, checkboxes render, sig lines aligned). This is exploratory — if no slip exists yet in dev data, skip and rely on Task 7's full manual pass instead.

- [ ] **Step 7: Commit**

```bash
git add app/Services/HomeroomAttendance/AdmissionSlipPdfService.php resources/views/homeroom-attendance/admission-slip-pdf.blade.php tests/Feature/HomeroomAttendance/AdmissionSlipTest.php
git commit -m "feat(homeroom-attendance): rebuild admission slip PDF as full QMS form replica"
```

---

### Task 6: Frontend — premium `Index.vue` rebuild

**Files:**
- Modify: `resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue`

**Interfaces:**
- Consumes props from Task 4's `index()`: `sections: Array<{id, sectionname, levelid}>`, `sectionId: number|string|null`, `pending: Array<{type, reference_id, student_id, student_name, date, infraction_type, infraction_type_label, offense_unit_label, subjects: string[]}>`, `issued: Array<{id, student_name, infraction_date, infraction_type_label, excused_status, attachment_type_label, print_url, document_url}>`.
- Consumes existing components: `AppTable`, `AppFilterBar`, `AppIconButton` (`label` + heroicon slot), `AppBadge` (`color` prop: `green`/`red`), `AppCard`, `PaginationControl` (local mode: `current-page`/`total-pages`/`total` + `@prev`/`@next`/`@page`), `AppSelect`, `AppModal`, `AppButton`.
- Posts to `homeroom-attendance.admission-slips.store` with the same payload shape as today plus `offense_count`, `inclusive_start_date`, `inclusive_end_date`, `attachment_type`.

This is a frontend-only task with no PHPUnit coverage; verification is a
successful Vite build plus a manual browser check (no JS test runner is
configured in this project — `package.json` has no `test` script).

- [ ] **Step 1: Replace the file**

Replace `resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue` in full:

```vue
<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import {
  ClipboardDocumentCheckIcon,
  PrinterIcon,
  PaperClipIcon,
} from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTable from '@/Components/AppTable.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppBadge from '@/Components/AppBadge.vue'
import PaginationControl from '@/Components/PaginationControl.vue'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String, null], default: null },
  pending: { type: Array, default: () => [] },
  issued: { type: Array, default: () => [] },
})

const sectionModel = ref(props.sectionId ? String(props.sectionId) : '')

function goto() {
  router.get(route('homeroom-attendance.admission-slips.index'), { section: sectionModel.value }, { preserveState: false })
}

// ── Search (client-side, over the current section's data) ──────────────────
const pendingSearch = ref('')
const issuedSearch = ref('')

const filteredPending = computed(() => {
  const q = pendingSearch.value.trim().toLowerCase()
  if (!q) return props.pending
  return props.pending.filter((r) => r.student_name.toLowerCase().includes(q) || r.infraction_type_label.toLowerCase().includes(q))
})

const filteredIssued = computed(() => {
  const q = issuedSearch.value.trim().toLowerCase()
  if (!q) return props.issued
  return props.issued.filter((s) => s.student_name.toLowerCase().includes(q) || s.infraction_type_label.toLowerCase().includes(q))
})

// ── Issued list pagination (local) ──────────────────────────────────────────
const PER_PAGE = 15
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filteredIssued.value.length / PER_PAGE)))
const displayedIssued = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE
  return filteredIssued.value.slice(start, start + PER_PAGE)
})

// ── Stat tiles ───────────────────────────────────────────────────────────────
const stats = computed(() => [
  { label: 'Awaiting Slip', value: props.pending.length, color: 'text-amber-600' },
  { label: 'Issued (this section)', value: props.issued.length, color: 'text-indigo-600' },
])

// ── Issue modal ──────────────────────────────────────────────────────────────
const showModal = ref(false)
const submitting = ref(false)
const active = ref(null)
const excusedStatus = ref('unexcused')
const reason = ref('')
const offenseCount = ref('')
const inclusiveStart = ref('')
const inclusiveEnd = ref('')
const attachmentType = ref('')
const documentBase64 = ref(null)
const documentName = ref('')

function openSlipModal(record) {
  active.value = record
  excusedStatus.value = 'unexcused'
  reason.value = ''
  offenseCount.value = ''
  inclusiveStart.value = record.date
  inclusiveEnd.value = record.date
  attachmentType.value = ''
  documentBase64.value = null
  documentName.value = ''
  showModal.value = true
}

function onFileChange(e) {
  const file = e.target.files?.[0]
  if (!file) return
  documentName.value = file.name
  const reader = new FileReader()
  reader.onload = () => { documentBase64.value = reader.result }
  reader.readAsDataURL(file)
}

async function issueSlip() {
  submitting.value = true
  try {
    await axios.post(route('homeroom-attendance.admission-slips.store'), {
      student_id: active.value.student_id,
      section_id: Number(sectionModel.value),
      infraction_date: active.value.date,
      infraction_type: active.value.infraction_type,
      excused_status: excusedStatus.value,
      reason: reason.value || null,
      offense_count: offenseCount.value ? Number(offenseCount.value) : null,
      inclusive_start_date: inclusiveStart.value || null,
      inclusive_end_date: inclusiveEnd.value || null,
      attachment_type: attachmentType.value || null,
      document_base64: documentBase64.value,
    })
    showModal.value = false
    router.reload()
    await Swal.fire({ icon: 'success', title: 'Admission slip issued', timer: 1000, showConfirmButton: false })
  } catch (err) {
    Swal.fire('Error', err.response?.data?.message ?? 'Failed to issue slip.', 'error')
  } finally {
    submitting.value = false
  }
}

function printSlip(slip) {
  window.open(slip.print_url, '_blank')
}

function viewDocument(slip) {
  window.open(slip.document_url, '_blank')
}

function formatDate(d) {
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}
</script>

<template>
  <Head title="Class Admission Slips" />
  <AdminLayout title="Class Admission Slips">
    <AppPageHeader title="Class Admission Slips" subtitle="Determine Excused/Unexcused for students returning from an absence, tardy, or cut class" />

    <AppCard class="mb-4">
      <AppSelect v-model="sectionModel" label="Section" @update:modelValue="goto">
        <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.levelid }} - {{ s.sectionname }}</option>
      </AppSelect>
    </AppCard>

    <template v-if="sectionId">
      <div class="grid grid-cols-2 gap-3 mb-4 sm:max-w-md">
        <AppCard v-for="item in stats" :key="item.label">
          <p class="text-2xl font-bold" :class="item.color">{{ item.value }}</p>
          <p class="text-xs text-slate-500">{{ item.label }}</p>
        </AppCard>
      </div>

      <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Awaiting Admission Slip</h2>
      <AppFilterBar class="mb-2">
        <input v-model="pendingSearch" type="text" placeholder="Search student or infraction..."
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </AppFilterBar>

      <AppTable :is-empty="!filteredPending.length" :skeleton-cols="5" card class="mb-6">
        <template #head>
          <tr>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Student</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Date</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Infraction</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Subjects</th>
            <th class="px-4 py-2.5 text-right text-xs font-semibold text-slate-500 uppercase tracking-wide">Action</th>
          </tr>
        </template>
        <tr v-for="record in filteredPending" :key="`${record.type}_${record.reference_id}`" class="hover:bg-slate-50">
          <td class="px-4 py-2 text-slate-700">{{ record.student_name }}</td>
          <td class="px-4 py-2 text-slate-500">{{ formatDate(record.date) }}</td>
          <td class="px-4 py-2 text-slate-500">
            <span :class="record.infraction_type === 'cutting_suspected' ? 'text-slate-400' : ''">
              {{ record.infraction_type_label }}
            </span>
            <span v-if="record.infraction_type === 'cut_class'" class="ml-1 text-[10px] text-orange-500 normal-case">(marked by subject teacher)</span>
            <span v-else-if="record.infraction_type === 'cutting_suspected'" class="ml-1 text-[10px] text-slate-400 normal-case">(detected — subject absent, homeroom present)</span>
          </td>
          <td class="px-4 py-2 text-slate-500 text-xs">{{ record.subjects?.length ? record.subjects.join(', ') : '—' }}</td>
          <td class="px-4 py-2 text-right">
            <AppIconButton label="Issue Slip" variant="primary" @click="openSlipModal(record)">
              <ClipboardDocumentCheckIcon class="h-4 w-4" />
            </AppIconButton>
          </td>
        </tr>
      </AppTable>

      <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Recently Issued</h2>
      <AppFilterBar class="mb-2">
        <input v-model="issuedSearch" type="text" placeholder="Search student or infraction..."
          class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </AppFilterBar>

      <AppTable :is-empty="!displayedIssued.length" :skeleton-cols="5">
        <template #head>
          <tr>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Student</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Date</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Status</th>
            <th class="px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Attachment</th>
            <th class="px-4 py-2.5 text-right text-xs font-semibold text-slate-500 uppercase tracking-wide">Actions</th>
          </tr>
        </template>
        <tr v-for="slip in displayedIssued" :key="slip.id" class="hover:bg-slate-50">
          <td class="px-4 py-2 text-slate-700">{{ slip.student_name }}</td>
          <td class="px-4 py-2 text-slate-500">{{ formatDate(slip.infraction_date) }}</td>
          <td class="px-4 py-2">
            <AppBadge :color="slip.excused_status === 'excused' ? 'green' : 'red'">{{ slip.excused_status }}</AppBadge>
          </td>
          <td class="px-4 py-2 text-slate-500 text-xs">{{ slip.attachment_type_label ?? '—' }}</td>
          <td class="px-4 py-2 text-right">
            <div class="flex items-center justify-end gap-1.5">
              <AppIconButton label="Print" @click="printSlip(slip)">
                <PrinterIcon class="h-4 w-4" />
              </AppIconButton>
              <AppIconButton v-if="slip.document_url" label="View Document" @click="viewDocument(slip)">
                <PaperClipIcon class="h-4 w-4" />
              </AppIconButton>
            </div>
          </td>
        </tr>
        <template #footer>
          <PaginationControl :current-page="currentPage" :total-pages="totalPages" :total="filteredIssued.length"
            @prev="currentPage--" @next="currentPage++" @page="currentPage = $event" />
        </template>
      </AppTable>
    </template>

    <AppModal :show="showModal" @close="showModal = false" title="Issue Class Admission Slip" size="lg">
      <div v-if="active" class="space-y-3">
        <p class="text-sm text-slate-600">
          <span class="font-medium">{{ active.student_name }}</span> — {{ formatDate(active.date) }} ({{ active.infraction_type_label }})
        </p>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Determination</label>
          <div class="flex gap-4 text-sm">
            <label class="flex items-center gap-1.5"><input type="radio" value="excused" v-model="excusedStatus" /> Excused</label>
            <label class="flex items-center gap-1.5"><input type="radio" value="unexcused" v-model="excusedStatus" /> Unexcused</label>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Number of {{ active.offense_unit_label }}</label>
            <input type="number" min="1" v-model="offenseCount"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Attachment</label>
            <select v-model="attachmentType" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
              <option value="">None</option>
              <option value="medical_certificate">Medical Certificate</option>
              <option value="parent_letter">Letter from parent/guardian</option>
            </select>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Inclusive Start Date</label>
            <input type="date" v-model="inclusiveStart"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Inclusive End Date</label>
            <input type="date" v-model="inclusiveEnd"
              class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Reason</label>
          <input type="text" v-model="reason" placeholder="e.g. EA - DSPC Training & Competition"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Supporting Document (optional)</label>
          <input type="file" accept="image/*,application/pdf" @change="onFileChange"
            class="text-sm text-slate-600" />
          <p v-if="documentName" class="text-xs text-slate-400 mt-1">{{ documentName }}</p>
        </div>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="showModal = false">Cancel</AppButton>
        <AppButton :loading="submitting" @click="issueSlip">Issue Slip</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Build the frontend to verify no compile errors**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && npm run build"
```
Expected: build succeeds with no errors. (If `npm` isn't runnable in the `php` container in this environment, run it on the host from the project root instead: `cd /Users/junlou/bugsaymis-docker/src/bugsaymis && npm run build`.)

- [ ] **Step 3: Manual smoke test in the browser**

Log in as a user with the `Registrar` role (or Administrator), navigate to
`/homeroom-attendance/admission-slips`, pick a section with a pending
infraction, and confirm:
- Stat tiles show correct pending/issued counts
- The pending table shows a Subjects column
- Clicking the issue icon opens the modal with offense count / attachment
  type / inclusive date fields
- Issuing a slip succeeds and the issued table shows a badge + print/document
  icon buttons
- Pagination control appears once there are more than 15 issued slips for
  the section

- [ ] **Step 4: Commit**

```bash
git add resources/js/Pages/HomeroomAttendance/AdmissionSlips/Index.vue
git commit -m "feat(homeroom-attendance): rebuild admission slips index with premium UI kit"
```

---

### Task 7: Final verification pass

**Files:** none (verification only)

- [ ] **Step 1: Run the full new test file**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance/AdmissionSlipTest.php"
```
Expected: PASS, all tests.

- [ ] **Step 2: Run the whole Homeroom Attendance and Class Record test folders**

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php artisan test tests/Feature/HomeroomAttendance tests/Feature/ClassRecord"
```
Expected: PASS — confirms no regression in the attendance-sync behavior this module reads from.

- [ ] **Step 3: PHP syntax-check all modified files**

Use the `lint` skill (PHP syntax-check on the current git diff), or manually:

```bash
docker compose exec php bash -c "cd /var/www/html/bugsaymis && php -l app/Models/HomeroomAttendance/AdmissionSlip.php && php -l app/Services/HomeroomAttendance/AdmissionSlipService.php && php -l app/Services/HomeroomAttendance/AdmissionSlipPdfService.php && php -l app/Http/Controllers/HomeroomAttendance/AdmissionSlipController.php && php -l routes/homeroom-attendance.php"
```
Expected: `No syntax errors detected` for each file.

- [ ] **Step 4: Confirm the frontend build is clean**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis && npm run build
```
Expected: build succeeds.

- [ ] **Step 5: Final manual walkthrough**

Repeat the Task 6 Step 3 smoke test end-to-end, this time also confirming:
- A user acting as the section's homeroom adviser or the subject teacher
  named on an issued slip receives an in-app bell notification and can
  click through to view (not edit) the printed slip.
- A Faculty user with no connection to the slip gets a 403 if they try the
  print/document URL directly.
- The printed PDF (A5) shows the offense checkbox+count, subjects list,
  inclusive dates, attachment checkboxes, and pre-printed adviser/teacher
  names above their signature lines.

No commit for this task — it's verification only. If any step fails, fix
forward in the task where the regression was introduced and re-commit
there.
