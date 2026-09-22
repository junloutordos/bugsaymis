# Lates & Undertime Workbench (Phase 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give HR a monthly workbench that converts each Plantilla employee's DTR lates and undertime into a CSC-compliant deduction — charged to Vacation Leave credits (Track A) or to salary (Track B) — that HR reviews, posts with a confirmation, and can void.

**Architecture:** A pure `CscTimeConversion` lookup (CSC Table IV) feeds a `LeaveTardinessService` that builds one draft per employee per month from `dtr_records`, computes VL/LWOP/₱ charges, and posts/voids against the existing leave-credit ledger. Monthly salary comes from `EmployeeMonthlySalaryResolver` (cashier upload → `salary_grades` → HR manual entry). A thin controller and one Inertia page (`Tardiness.vue`) expose it. Two additive tables only.

**Tech Stack:** Laravel 12 / PHP 8.4 (Docker service `php`), Vue 3 `<script setup>` plain JS + Inertia 2 + Tailwind, SweetAlert2 for confirms, PHPUnit feature/unit tests with `RefreshDatabase`.

**Spec:** `docs/superpowers/specs/2026-09-21-leave-lates-undertime-deductions-design.md` — this plan implements §4 (Phase 1), as amended by Appendix A (Table IV) and Appendix B (salary source). Phase 2 (§5: summary PDF/Excel, habitual-tardiness watchlist, notification) is a separate plan.

## Global Constraints

- **Scope note (spec §4.6):** the ledger's "Lates/UT badge" is delivered as the transaction remark (`Lates/UT — Sep 2026: 245 min = 0.510 day`, plus the LWOP note when VL falls short), which the existing `TransactionTable` already renders; a dedicated badge component is intentionally not built (YAGNI). The employee-facing list is Task 10.
- **Deadline:** September 2026 is the go-live month (processed in early October). Phase 1 must be merged and deployed **before HR's October payroll processing**. Deploy only when the user says so.
- CSC Table IV is a **literal 60-row lookup**, never `minutes ÷ 480` (CSC rounds exact halves down: 6/18/30/42/54 min = .012/.037/.062/.087/.112). Minutes are **totalled for the month, then converted once**, using the same total the DTR print shows (`sum(late_minutes) + sum(undertime_minutes)`).
- **Track A** (VL-entitled: Plantilla Non-Teaching + SSD/CID Plantilla-Teaching chiefs, i.e. `LeaveCreditService::isEntitledToLeaveCredits()`): charge VL first via a `DEDUCTION` ledger row; shortfall → `lwop_days` and ₱; **never falls back to SL**; SL only for lines HR marks "charge to SL" that an approved SL application covers. **Track B** (all other Plantilla Teaching): no ledger rows; `lwop_days` = whole fraction; ₱ = fraction × daily rate.
- Daily rate = `round(monthly salary ÷ 22, 2)`; ₱ = `round(lwop_days × daily_rate, 2)`. Monthly salary chain: latest `payroll_items.basic_salary > 0` at or before the deduction month → `users.salary_grade/step` against the **current `salary_grades`** tranche (never `salary_schedules`) → HR manual entry (`salary_source = 'manual'`). A row with `lwop_days > 0` and no salary cannot be posted.
- Go-live guard: months before `config('leave_tardiness.first_month')` (`2026-09`) cannot be prepared (earlier months were deducted by hand as `ADJUSTMENT`s).
- Eligible employees: `User::employees()`, `emp_category` in `Plantilla Teaching` / `Plantilla Non-Teaching`, `status <> 'inactive'`. COS and no-category users never appear.
- Posting requires a confirmation dialog (SweetAlert2 — never browser `confirm()`); posting with warnings (month not ended, unlocked DTR days) additionally needs `override = true`. Posted deductions are voided (with reason), never edited; a void opens the next draft revision.
- **Not fed to the cashier CSV, `PayrollParserService`, `PayrollItem` writes or `PayrollRun`.** `payroll_items` is read-only input to the salary resolver.
- Migrations are **additive only** (blue-green safe). Use `Carbon::parse()` for date attributes, never `new DateTime()`.
- Before staging any file that already existed, run `git diff --stat <path>`: if it shows edits you did not make (another session works in this tree — it currently has uncommitted changes in `LeaveCreditService.php`, `LeaveCreditAdminController.php` and `LeaveCreditAdminEntitlementTest.php`), **stop and ask** instead of staging it.
- **Do not modify `app/Services/HR/LeaveCreditService.php`** — another session has uncommitted edits in it. All new logic lives in new files.
- Project rules: plain JS (no TypeScript), Inertia pages only, thin controllers, stage files **by path** (never `git add -A` / `.`), never `--no-verify`, never force-push. The working tree has unrelated modified/untracked files — leave them alone. Work on branch `feat/lates-undertime-workbench` cut from `main`; do not push or deploy.
- Every commit message ends with these two trailer lines:
  ```
  Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
  ```
- Test command (quiet). Replace `FILTER` with a class or method name:
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T -e OTEL_SDK_DISABLED=true php bash -c "cd /var/www/html/bugsaymis && php artisan test --filter=FILTER"`

## File Structure

| File | Responsibility |
|---|---|
| `app/Support/HR/CscTimeConversion.php` (create) | Table IV lookup: minutes → fraction of a day |
| `config/leave_tardiness.php` (create) | `first_month`, `daily_rate_divisor` |
| `database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php` (create) | The two tables |
| `app/Models/HR/LeaveTardinessDeduction.php`, `LeaveTardinessDeductionLine.php` (create) | Eloquent models |
| `app/Services/HR/EmployeeMonthlySalaryResolver.php` (create) | Salary source chain |
| `app/Services/HR/LeaveTardinessService.php` (create) | Prepare, recompute, edit lines, post, void, workbench payload |
| `app/Http/Controllers/HR/LeaveTardinessController.php` (create) | Thin HTTP layer |
| `routes/web.php`, `resources/js/Layouts/navigation.js` (modify) | Routes + sidebar entry |
| `resources/js/Pages/HR/Leave/Credits/Tardiness.vue` (create) | The workbench page |
| `app/Http/Controllers/HR/LeaveApplicationController.php`, `resources/js/Pages/HR/Leave/MyCredits.vue` (modify) | Employee's read-only Lates & Undertime list |
| `tests/Unit/CscTimeConversionTest.php`; `tests/Feature/HR/LeaveTardiness{Model,Salary,Prepare,Charge,Edit,Posting,Http}Test.php` (create) | Tests |

---

### Task 1: CSC Table IV conversion

**Files:**
- Create: `app/Support/HR/CscTimeConversion.php`
- Test: `tests/Unit/CscTimeConversionTest.php`

**Interfaces:**
- Produces: `App\Support\HR\CscTimeConversion::fractionOfDay(int|float $totalMinutes): float` — 3-decimal fraction of a day; `0.0` for ≤ 0; used by every later task.

- [ ] **Step 1: Create the branch and the failing test**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis && git checkout -b feat/lates-undertime-workbench && git status --short | grep -v '^??'
```

Create `tests/Unit/CscTimeConversionTest.php`:

```php
<?php

namespace Tests\Unit;

use App\Support\HR\CscTimeConversion;
use PHPUnit\Framework\TestCase;

class CscTimeConversionTest extends TestCase
{
    public function test_zero_and_negative_minutes_convert_to_zero(): void
    {
        $this->assertSame(0.0, CscTimeConversion::fractionOfDay(0));
        $this->assertSame(0.0, CscTimeConversion::fractionOfDay(-5));
    }

    public function test_official_anchor_values(): void
    {
        $this->assertSame(0.002, CscTimeConversion::fractionOfDay(1));
        $this->assertSame(0.031, CscTimeConversion::fractionOfDay(15));
        $this->assertSame(0.062, CscTimeConversion::fractionOfDay(30));
        $this->assertSame(0.094, CscTimeConversion::fractionOfDay(45));
        $this->assertSame(0.125, CscTimeConversion::fractionOfDay(60));
    }

    public function test_exact_half_points_round_down_like_csc_not_up(): void
    {
        $this->assertSame(0.012, CscTimeConversion::fractionOfDay(6));
        $this->assertSame(0.037, CscTimeConversion::fractionOfDay(18));
        $this->assertSame(0.062, CscTimeConversion::fractionOfDay(30));
        $this->assertSame(0.087, CscTimeConversion::fractionOfDay(42));
        $this->assertSame(0.112, CscTimeConversion::fractionOfDay(54));
    }

    public function test_hours_and_minutes_combine(): void
    {
        $this->assertSame(0.127, CscTimeConversion::fractionOfDay(61));   // 1 h + 1 min
        $this->assertSame(0.510, CscTimeConversion::fractionOfDay(245));  // 4 h + 5 min
        $this->assertSame(0.875, CscTimeConversion::fractionOfDay(420));  // 7 h
    }

    public function test_full_days_and_remainders(): void
    {
        $this->assertSame(1.0, CscTimeConversion::fractionOfDay(480));
        $this->assertSame(1.002, CscTimeConversion::fractionOfDay(481));
        $this->assertSame(2.0, CscTimeConversion::fractionOfDay(960));
        $this->assertSame(2.083, CscTimeConversion::fractionOfDay(1000)); // 2 days + 40 min
    }

    public function test_fractional_input_is_rounded_to_whole_minutes(): void
    {
        $this->assertSame(0.031, CscTimeConversion::fractionOfDay(14.6));
    }

    public function test_monthly_total_is_not_the_sum_of_per_day_conversions(): void
    {
        // 3 days x 7 min: converting the 21-minute total (.044) differs from 3 x .015 (.045).
        $this->assertSame(0.044, CscTimeConversion::fractionOfDay(21));
        $this->assertNotSame(round(3 * CscTimeConversion::fractionOfDay(7), 3), CscTimeConversion::fractionOfDay(21));
    }

    public function test_every_minute_row_is_within_rounding_of_minutes_over_480(): void
    {
        $previous = 0.0;
        foreach (range(1, 60) as $minutes) {
            $value = CscTimeConversion::fractionOfDay($minutes);
            $this->assertEqualsWithDelta($minutes / 480, $value, 0.00051, "row {$minutes}");
            $this->assertGreaterThanOrEqual($previous, $value, "row {$minutes} must not decrease");
            $previous = $value;
        }
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=CscTimeConversionTest`
Expected: FAIL — `Class "App\Support\HR\CscTimeConversion" not found`.

- [ ] **Step 3: Implement** — create `app/Support/HR/CscTimeConversion.php`:

```php
<?php

namespace App\Support\HR;

/**
 * CSC Table IV — Conversion of Working Hours/Minutes into Fractions of a Day
 * (CSC Memorandum Circular No. 14 s.1999, amending MC No. 41 s.1998; 8-hour day).
 *
 * A literal lookup, NOT a formula: the table is minutes/480 rounded to 3 decimals,
 * except that CSC rounds the exact halves DOWN (6, 18, 30, 42 and 54 minutes), so
 * round(minutes / 480, 3) would be off by .001 there.
 */
final class CscTimeConversion
{
    public const MINUTES_PER_DAY = 480;

    /** Hours (1–8) => equivalent day. */
    private const HOURS = [
        1 => 0.125, 2 => 0.250, 3 => 0.375, 4 => 0.500,
        5 => 0.625, 6 => 0.750, 7 => 0.875, 8 => 1.000,
    ];

    /** Minutes (1–60) => equivalent day. */
    private const MINUTES = [
        1 => 0.002,
        2 => 0.004,
        3 => 0.006,
        4 => 0.008,
        5 => 0.010,
        6 => 0.012,
        7 => 0.015,
        8 => 0.017,
        9 => 0.019,
        10 => 0.021,
        11 => 0.023,
        12 => 0.025,
        13 => 0.027,
        14 => 0.029,
        15 => 0.031,
        16 => 0.033,
        17 => 0.035,
        18 => 0.037,
        19 => 0.040,
        20 => 0.042,
        21 => 0.044,
        22 => 0.046,
        23 => 0.048,
        24 => 0.050,
        25 => 0.052,
        26 => 0.054,
        27 => 0.056,
        28 => 0.058,
        29 => 0.060,
        30 => 0.062,
        31 => 0.065,
        32 => 0.067,
        33 => 0.069,
        34 => 0.071,
        35 => 0.073,
        36 => 0.075,
        37 => 0.077,
        38 => 0.079,
        39 => 0.081,
        40 => 0.083,
        41 => 0.085,
        42 => 0.087,
        43 => 0.090,
        44 => 0.092,
        45 => 0.094,
        46 => 0.096,
        47 => 0.098,
        48 => 0.100,
        49 => 0.102,
        50 => 0.104,
        51 => 0.106,
        52 => 0.108,
        53 => 0.110,
        54 => 0.112,
        55 => 0.115,
        56 => 0.117,
        57 => 0.119,
        58 => 0.121,
        59 => 0.123,
        60 => 0.125,
    ];

    /**
     * Fraction of a day for a TOTAL number of minutes (e.g. the whole month's lates):
     * whole 480-minute days, then the hours row, then the minutes row.
     */
    public static function fractionOfDay(int|float $totalMinutes): float
    {
        $total = (int) round($totalMinutes);
        if ($total <= 0) {
            return 0.0;
        }

        $days      = intdiv($total, self::MINUTES_PER_DAY);
        $remainder = $total % self::MINUTES_PER_DAY;
        $hours     = intdiv($remainder, 60);
        $minutes   = $remainder % 60;

        return round(
            $days + (self::HOURS[$hours] ?? 0.0) + (self::MINUTES[$minutes] ?? 0.0),
            3
        );
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=CscTimeConversionTest`
Expected: PASS (7 tests).

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Support/HR/CscTimeConversion.php tests/Unit/CscTimeConversionTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): add CSC Table IV time-to-day conversion

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 2: Config, migrations and models

**Files:**
- Create: `config/leave_tardiness.php`
- Create: `database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php`
- Create: `app/Models/HR/LeaveTardinessDeduction.php`, `app/Models/HR/LeaveTardinessDeductionLine.php`
- Test: `tests/Feature/HR/LeaveTardinessModelTest.php`

**Interfaces:**
- Produces:
  - `config('leave_tardiness.first_month')` (`'2026-09'`), `config('leave_tardiness.daily_rate_divisor')` (`22`).
  - `LeaveTardinessDeduction` — `user()`, `lines()`, `poster()`, `vlTransaction()`, `slTransaction()`; all columns fillable; decimal casts; `status` ∈ `draft|posted|voided`; `basis` ∈ `leave_credit|salary`; `salary_source` ∈ `payroll_upload|salary_grade|manual|null`.
  - `LeaveTardinessDeductionLine` — `deduction()`, `dtrRecord()`; `work_date` cast `date:Y-m-d`; `charge_to` ∈ `VL|SL`.

- [ ] **Step 1: Write the failing test** — create `tests/Feature/HR/LeaveTardinessModelTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_config_defaults(): void
    {
        $this->assertSame('2026-09', config('leave_tardiness.first_month'));
        $this->assertSame(22, config('leave_tardiness.daily_rate_divisor'));
    }

    public function test_deduction_has_lines_and_defaults(): void
    {
        $user = User::factory()->create();
        $d = LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);
        $d->lines()->create(['work_date' => '2026-09-03', 'late_minutes' => 12.5, 'undertime_minutes' => 0]);

        $d->refresh();
        $this->assertSame('draft', $d->status);
        $this->assertSame('leave_credit', $d->basis);
        $this->assertSame(1, (int) $d->revision);
        $this->assertSame(1, $d->lines()->count());
        $this->assertSame('2026-09-03', $d->lines->first()->work_date->toDateString());
        $this->assertSame('VL', $d->lines->first()->charge_to);
        $this->assertFalse((bool) $d->lines->first()->is_excluded);
    }

    public function test_one_row_per_user_month_revision(): void
    {
        $user = User::factory()->create();
        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);

        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9, 'revision' => 2]);
        $this->assertSame(2, LeaveTardinessDeduction::where('user_id', $user->id)->count());

        $this->expectException(QueryException::class);
        LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9, 'revision' => 2]);
    }

    public function test_one_line_per_deduction_and_day(): void
    {
        $user = User::factory()->create();
        $d = LeaveTardinessDeduction::create(['user_id' => $user->id, 'year' => 2026, 'month' => 9]);
        $d->lines()->create(['work_date' => '2026-09-03', 'late_minutes' => 5]);

        $this->expectException(QueryException::class);
        LeaveTardinessDeductionLine::create(['deduction_id' => $d->id, 'work_date' => '2026-09-03', 'late_minutes' => 9]);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessModelTest`
Expected: FAIL — `Class "App\Models\HR\LeaveTardinessDeduction" not found`.

- [ ] **Step 3: Create the config** — `config/leave_tardiness.php`:

```php
<?php

return [
    // First month HR processes through the Lates & Undertime workbench. Earlier months were
    // deducted by hand as ADJUSTMENTs, so preparing them would double-deduct.
    'first_month' => env('LEAVE_TARDINESS_FIRST_MONTH', '2026-09'),

    // Government LWOP daily rate = monthly salary / 22 working days.
    'daily_rate_divisor' => 22,
];
```

- [ ] **Step 4: Create the migration** — `database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_tardiness_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('basis', 20)->default('leave_credit')->comment('leave_credit | salary');

            $table->unsignedSmallInteger('days_late')->default(0);
            $table->decimal('late_minutes', 8, 2)->default(0);
            $table->decimal('undertime_minutes', 8, 2)->default(0);
            $table->decimal('excluded_minutes', 8, 2)->default(0);
            $table->unsignedInteger('chargeable_minutes_vl')->default(0);
            $table->unsignedInteger('chargeable_minutes_sl')->default(0);

            $table->decimal('day_equivalent', 8, 3)->default(0);
            $table->decimal('charged_vl', 8, 3)->default(0);
            $table->decimal('charged_sl', 8, 3)->default(0);
            $table->decimal('lwop_days', 8, 3)->default(0);

            $table->decimal('monthly_salary', 12, 2)->nullable();
            $table->string('salary_source', 20)->nullable()->comment('payroll_upload | salary_grade | manual');
            $table->string('salary_source_ref', 100)->nullable();
            $table->decimal('daily_rate', 12, 2)->nullable();
            $table->decimal('salary_deduction_amount', 12, 2)->default(0);

            $table->string('status', 12)->default('draft')->comment('draft | posted | voided');
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('vl_transaction_id')->nullable()->constrained('leave_credit_transactions')->nullOnDelete();
            $table->foreignId('sl_transaction_id')->nullable()->constrained('leave_credit_transactions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'year', 'month', 'revision'], 'lt_deductions_unique');
            $table->index(['year', 'month', 'status'], 'lt_deductions_period_idx');
        });

        Schema::create('leave_tardiness_deduction_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deduction_id')->constrained('leave_tardiness_deductions')->cascadeOnDelete();
            $table->foreignId('dtr_record_id')->nullable()->constrained('dtr_records')->nullOnDelete();
            $table->date('work_date');
            $table->decimal('late_minutes', 6, 2)->default(0);
            $table->decimal('undertime_minutes', 6, 2)->default(0);
            $table->boolean('is_excluded')->default(false);
            $table->string('exclusion_reason')->nullable();
            $table->string('charge_to', 2)->default('VL')->comment('VL | SL');
            $table->foreignId('sl_application_id')->nullable()->constrained('leave_applications')->nullOnDelete();
            $table->timestamps();

            $table->unique(['deduction_id', 'work_date'], 'lt_lines_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_tardiness_deduction_lines');
        Schema::dropIfExists('leave_tardiness_deductions');
    }
};
```

- [ ] **Step 5: Create the models**

`app/Models/HR/LeaveTardinessDeduction.php`:

```php
<?php

namespace App\Models\HR;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveTardinessDeduction extends Model
{
    protected $table = 'leave_tardiness_deductions';

    protected $fillable = [
        'user_id', 'year', 'month', 'revision', 'basis',
        'days_late', 'late_minutes', 'undertime_minutes', 'excluded_minutes',
        'chargeable_minutes_vl', 'chargeable_minutes_sl',
        'day_equivalent', 'charged_vl', 'charged_sl', 'lwop_days',
        'monthly_salary', 'salary_source', 'salary_source_ref', 'daily_rate', 'salary_deduction_amount',
        'status', 'posted_by', 'posted_at', 'voided_by', 'voided_at', 'void_reason',
        'vl_transaction_id', 'sl_transaction_id',
    ];

    protected $casts = [
        'year'                    => 'integer',
        'month'                   => 'integer',
        'revision'                => 'integer',
        'late_minutes'            => 'decimal:2',
        'undertime_minutes'       => 'decimal:2',
        'excluded_minutes'        => 'decimal:2',
        'day_equivalent'          => 'decimal:3',
        'charged_vl'              => 'decimal:3',
        'charged_sl'              => 'decimal:3',
        'lwop_days'               => 'decimal:3',
        'monthly_salary'          => 'decimal:2',
        'daily_rate'              => 'decimal:2',
        'salary_deduction_amount' => 'decimal:2',
        'posted_at'               => 'datetime',
        'voided_at'               => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(LeaveTardinessDeductionLine::class, 'deduction_id')->orderBy('work_date');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function vlTransaction(): BelongsTo
    {
        return $this->belongsTo(LeaveCreditTransaction::class, 'vl_transaction_id');
    }

    public function slTransaction(): BelongsTo
    {
        return $this->belongsTo(LeaveCreditTransaction::class, 'sl_transaction_id');
    }
}
```

`app/Models/HR/LeaveTardinessDeductionLine.php`:

```php
<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveTardinessDeductionLine extends Model
{
    protected $table = 'leave_tardiness_deduction_lines';

    protected $fillable = [
        'deduction_id', 'dtr_record_id', 'work_date', 'late_minutes', 'undertime_minutes',
        'is_excluded', 'exclusion_reason', 'charge_to', 'sl_application_id',
    ];

    protected $casts = [
        'work_date'         => 'date:Y-m-d',
        'late_minutes'      => 'decimal:2',
        'undertime_minutes' => 'decimal:2',
        'is_excluded'       => 'boolean',
    ];

    public function deduction(): BelongsTo
    {
        return $this->belongsTo(LeaveTardinessDeduction::class, 'deduction_id');
    }

    public function dtrRecord(): BelongsTo
    {
        return $this->belongsTo(DtrRecord::class);
    }
}
```

- [ ] **Step 6: Run the migration in dev, then the test**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && php artisan migrate --path=database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php"
```
Expected: `DONE`. Then run the test command with `FILTER=LeaveTardinessModelTest` — Expected: PASS (4 tests).

- [ ] **Step 7: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add config/leave_tardiness.php database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php app/Models/HR/LeaveTardinessDeduction.php app/Models/HR/LeaveTardinessDeductionLine.php tests/Feature/HR/LeaveTardinessModelTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): add lates and undertime deduction tables and models

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 3: Monthly salary resolver

**Files:**
- Create: `app/Services/HR/EmployeeMonthlySalaryResolver.php`
- Test: `tests/Feature/HR/LeaveTardinessSalaryTest.php`

**Interfaces:**
- Produces: `EmployeeMonthlySalaryResolver::resolve(User $user, int $year, int $month): ?array{amount: float, source: 'payroll_upload'|'salary_grade', ref: string}` — `null` when no source has a salary.

- [ ] **Step 1: Write the failing test** — create `tests/Feature/HR/LeaveTardinessSalaryTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\SalaryGrade;
use App\Models\User;
use App\Services\HR\EmployeeMonthlySalaryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessSalaryTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): EmployeeMonthlySalaryResolver
    {
        return app(EmployeeMonthlySalaryResolver::class);
    }

    private function employee(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee']);
    }

    private function payrollItem(User $user, int $year, int $month, float $basic): PayrollItem
    {
        $batch = PayrollBatch::create([
            'payroll_no'   => 'T-'.uniqid(),
            'disbursement_type' => ['monthly_salary'],
            'period_start' => sprintf('%04d-%02d-01', $year, $month),
            'period_end'   => sprintf('%04d-%02d-28', $year, $month),
            'month'        => $month,
            'year'         => $year,
            'uploaded_by'  => User::factory()->create()->id,
        ]);

        return PayrollItem::create([
            'batch_id' => $batch->id, 'month' => $month, 'year' => $year,
            'matched_user_id' => $user->id, 'basic_salary' => $basic,
        ]);
    }

    public function test_uses_latest_payroll_upload_at_or_before_the_month(): void
    {
        $user = $this->employee();
        $this->payrollItem($user, 2026, 6, 28000);
        $this->payrollItem($user, 2026, 7, 30000);

        $aug = $this->resolver()->resolve($user, 2026, 8);
        $this->assertSame(30000.0, $aug['amount']);
        $this->assertSame('payroll_upload', $aug['source']);
        $this->assertSame('2026-07', $aug['ref']);

        $this->assertSame(28000.0, $this->resolver()->resolve($user, 2026, 6)['amount']);
    }

    public function test_ignores_payroll_months_after_the_deduction_month(): void
    {
        $user = $this->employee();
        $this->payrollItem($user, 2026, 7, 30000);

        $this->assertNull($this->resolver()->resolve($user, 2026, 6));
    }

    public function test_ignores_payroll_items_without_a_basic_salary(): void
    {
        // payroll_items.basic_salary is NOT NULL — "no salary" is stored as 0 (e.g. a bonus-only row).
        $user = $this->employee();
        $this->payrollItem($user, 2026, 6, 0);
        $this->payrollItem($user, 2026, 7, 0);

        $this->assertNull($this->resolver()->resolve($user, 2026, 8));
    }

    public function test_falls_back_to_current_salary_grades_tranche_for_grade_and_step(): void
    {
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 21349, 'tranche' => 'SSL V T4 2023', 'effective_date' => '2023-01-01', 'is_current' => false]);
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 31705, 'tranche' => 'SSL VI T3 2026', 'effective_date' => '2026-01-01', 'is_current' => true]);
        $user = $this->employee(['salary_grade' => 11, 'salary_step' => 1]);

        $resolved = $this->resolver()->resolve($user, 2026, 9);

        $this->assertSame(31705.0, $resolved['amount']);
        $this->assertSame('salary_grade', $resolved['source']);
        $this->assertSame('SG11-1', $resolved['ref']);
    }

    public function test_payroll_upload_wins_over_salary_grade(): void
    {
        SalaryGrade::create(['grade' => 11, 'step' => 1, 'monthly_rate' => 31705, 'tranche' => 'SSL VI T3 2026', 'effective_date' => '2026-01-01', 'is_current' => true]);
        $user = $this->employee(['salary_grade' => 11, 'salary_step' => 1]);
        $this->payrollItem($user, 2026, 7, 30000);

        $this->assertSame('payroll_upload', $this->resolver()->resolve($user, 2026, 9)['source']);
    }

    public function test_returns_null_when_no_source_has_a_salary(): void
    {
        $this->assertNull($this->resolver()->resolve($this->employee(), 2026, 9));
        $this->assertNull($this->resolver()->resolve($this->employee(['salary_grade' => 11]), 2026, 9)); // no step, no rate row
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessSalaryTest`
Expected: FAIL — `Class "App\Services\HR\EmployeeMonthlySalaryResolver" not found`.

- [ ] **Step 3: Implement** — create `app/Services/HR/EmployeeMonthlySalaryResolver.php`:

```php
<?php

namespace App\Services\HR;

use App\Models\Payroll\PayrollItem;
use App\Models\SalaryGrade;
use App\Models\User;

/**
 * Where an employee's monthly basic salary comes from (verified against prod 2026-09-21):
 *   1. the latest cashier-upload payroll item with basic_salary > 0 at or before the month
 *      (the salary accounting actually pays);
 *   2. users.salary_grade/salary_step against the CURRENT salary_grades tranche
 *      (never salary_schedules — that table is a stale 2023 schedule);
 *   3. otherwise null — HR enters the salary manually on the workbench row.
 */
class EmployeeMonthlySalaryResolver
{
    /** @return array{amount: float, source: string, ref: string}|null */
    public function resolve(User $user, int $year, int $month): ?array
    {
        $item = PayrollItem::where('matched_user_id', $user->id)
            ->where('basic_salary', '>', 0)
            ->where(fn ($q) => $q->where('year', '<', $year)
                ->orWhere(fn ($same) => $same->where('year', $year)->where('month', '<=', $month)))
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['basic_salary', 'year', 'month']);

        if ($item) {
            return [
                'amount' => (float) $item->basic_salary,
                'source' => 'payroll_upload',
                'ref'    => sprintf('%04d-%02d', $item->year, $item->month),
            ];
        }

        if ($user->salary_grade && $user->salary_step) {
            $rate = SalaryGrade::rateFor((int) $user->salary_grade, (int) $user->salary_step);

            if ($rate !== null && (float) $rate > 0) {
                return [
                    'amount' => (float) $rate,
                    'source' => 'salary_grade',
                    'ref'    => "SG{$user->salary_grade}-{$user->salary_step}",
                ];
            }
        }

        return null;
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardinessSalaryTest`
Expected: PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/HR/EmployeeMonthlySalaryResolver.php tests/Feature/HR/LeaveTardinessSalaryTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): resolve monthly salary from payroll uploads then salary grades

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 4: Prepare drafts from the DTR

**Files:**
- Create: `app/Services/HR/LeaveTardinessService.php`
- Test: `tests/Feature/HR/LeaveTardinessPrepareTest.php`

**Interfaces:**
- Consumes: `EmployeeMonthlySalaryResolver` (Task 3, injected but first used in Task 5), `LeaveCreditService::isEntitledToLeaveCredits(User)` (Phase 0), models from Task 2.
- Produces on `App\Services\HR\LeaveTardinessService`:
  - `firstMonth(): Carbon`, `assertMonthAllowed(int $year, int $month): void` (throws `RuntimeException` before the go-live month)
  - `periodBounds(int $year, int $month): array{0: Carbon, 1: Carbon}` (first and last day)
  - `eligibleEmployees(): Collection<User>`
  - `prepare(int $year, int $month): Collection<LeaveTardinessDeduction>` and `prepareFor(User $user, int $year, int $month): LeaveTardinessDeduction` (creates or refreshes the current draft; returns a posted row untouched; opens the next revision after a void)
  - `recompute(LeaveTardinessDeduction $d): LeaveTardinessDeduction` — in this task fills `days_late`, `late_minutes`, `undertime_minutes`, `excluded_minutes`, `chargeable_minutes_vl`, `chargeable_minutes_sl` from the lines.

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/HR/LeaveTardinessPrepareTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessPrepareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(?string $category = 'Plantilla Non-Teaching', array $attrs = []): User
    {
        return User::factory()->create($attrs + ['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function dtr(User $user, string $date, float $late, float $undertime = 0, bool $locked = true): DtrRecord
    {
        return DtrRecord::create([
            'user_id' => $user->id, 'work_date' => $date,
            'late_minutes' => $late, 'undertime_minutes' => $undertime, 'is_locked' => $locked,
        ]);
    }

    public function test_eligible_employees_are_active_plantilla_only(): void
    {
        $pnt      = $this->employee('Plantilla Non-Teaching');
        $pt       = $this->employee('Plantilla Teaching');
        $this->employee('COS Non Teaching');
        $this->employee('COS Teaching');
        $this->employee(null);
        $this->employee('Plantilla Non-Teaching', ['status' => 'inactive']);
        $this->employee('Plantilla Non-Teaching', ['account_type' => 'student']);

        $ids = $this->service()->eligibleEmployees()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$pnt->id, $pt->id], $ids);
    }

    public function test_prepare_builds_a_draft_with_lines_only_for_late_days_inside_the_month(): void
    {
        $user = $this->employee();
        $this->dtr($user, '2026-09-01', 10);
        $this->dtr($user, '2026-09-03', 12.5, 20);
        $this->dtr($user, '2026-09-05', 0, 0);       // on time — no line
        $this->dtr($user, '2026-08-31', 30);          // outside the month
        $this->dtr($user, '2026-10-01', 40);          // outside the month

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame('draft', $d->status);
        $this->assertSame(1, (int) $d->revision);
        $this->assertSame(2, $d->lines()->count());
        $this->assertEquals(22.5, (float) $d->late_minutes);
        $this->assertEquals(20.0, (float) $d->undertime_minutes);
        $this->assertSame(2, (int) $d->days_late);
        $this->assertSame(43, (int) $d->chargeable_minutes_vl);   // round(42.5)
        $this->assertSame(0, (int) $d->chargeable_minutes_sl);
    }

    public function test_basis_follows_vl_entitlement(): void
    {
        $pnt = $this->employee('Plantilla Non-Teaching');
        $pt  = $this->employee('Plantilla Teaching');
        $chief = $this->employee('Plantilla Teaching');
        Division::create(['division_name' => 'SSD Division', 'acronym' => 'SSD', 'division_chief_id' => $chief->id, 'status' => 'active']);

        $this->assertSame('leave_credit', $this->service()->prepareFor($pnt, 2026, 9)->basis);
        $this->assertSame('salary', $this->service()->prepareFor($pt, 2026, 9)->basis);
        $this->assertSame('leave_credit', $this->service()->prepareFor($chief, 2026, 9)->basis);
    }

    public function test_preparing_again_refreshes_minutes_but_keeps_hr_edits_and_never_duplicates(): void
    {
        $user = $this->employee();
        $keep = $this->dtr($user, '2026-09-03', 12.5, 20);
        $gone = $this->dtr($user, '2026-09-01', 10);

        $d = $this->service()->prepareFor($user, 2026, 9);
        $d->lines()->where('work_date', '2026-09-03')->first()->update(['is_excluded' => true, 'exclusion_reason' => 'OB']);

        $keep->update(['late_minutes' => 15]);           // DTR corrected
        $gone->update(['late_minutes' => 0]);            // no longer late
        $this->dtr($user, '2026-09-10', 5);              // new late day

        $again = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame($d->id, $again->id);
        $this->assertSame(1, LeaveTardinessDeduction::where('user_id', $user->id)->count());
        $this->assertSame(['2026-09-03', '2026-09-10'], $again->lines->map(fn ($l) => $l->work_date->toDateString())->all());

        $line = $again->lines->firstWhere(fn ($l) => $l->work_date->toDateString() === '2026-09-03');
        $this->assertTrue($line->is_excluded);
        $this->assertSame('OB', $line->exclusion_reason);
        $this->assertEquals(15.0, (float) $line->late_minutes);
        $this->assertEquals(35.0, (float) $again->excluded_minutes);   // 15 late + 20 undertime on the excluded day
        $this->assertSame(5, (int) $again->chargeable_minutes_vl);
    }

    public function test_prepare_covers_every_eligible_employee(): void
    {
        $a = $this->employee();
        $b = $this->employee('Plantilla Teaching');
        $this->employee('COS Teaching');

        $rows = $this->service()->prepare(2026, 9);

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $rows->pluck('user_id')->all());
    }

    public function test_months_before_go_live_cannot_be_prepared(): void
    {
        $user = $this->employee();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('September 2026');
        $this->service()->prepareFor($user, 2026, 8);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessPrepareTest`
Expected: FAIL — `Class "App\Services\HR\LeaveTardinessService" not found`.

- [ ] **Step 3: Implement** — create `app/Services/HR/LeaveTardinessService.php`:

```php
<?php

namespace App\Services\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Monthly Lates & Undertime deductions (CSC MC 41 s.1998 Sec. 34): one draft per
 * Plantilla employee per month, built from dtr_records, reviewed by HR, then posted
 * to the leave-credit ledger (Track A, VL) or advised as a salary deduction (Track B).
 */
class LeaveTardinessService
{
    public function __construct(
        private EmployeeMonthlySalaryResolver $salary,
        private LeaveCreditService $credits,
    ) {}

    // ── Period & eligibility ──────────────────────────────────────────────────

    public function firstMonth(): Carbon
    {
        return Carbon::parse(config('leave_tardiness.first_month').'-01')->startOfMonth();
    }

    public function assertMonthAllowed(int $year, int $month): void
    {
        if (Carbon::create($year, $month, 1)->startOfMonth()->lt($this->firstMonth())) {
            throw new RuntimeException(
                'Lates & Undertime processing starts with '.$this->firstMonth()->format('F Y')
                .'; earlier months were deducted manually.'
            );
        }
    }

    /** @return array{0: Carbon, 1: Carbon} first and last day of the month */
    public function periodBounds(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();

        return [$start, $start->copy()->endOfMonth()->startOfDay()];
    }

    public function eligibleEmployees(): Collection
    {
        return User::employees()
            ->whereIn('emp_category', LeaveCreditService::CREDIT_ADMIN_CATEGORIES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'inactive'))
            ->orderBy('name')
            ->get();
    }

    // ── Prepare ───────────────────────────────────────────────────────────────

    public function prepare(int $year, int $month): Collection
    {
        $this->assertMonthAllowed($year, $month);

        return $this->eligibleEmployees()
            ->map(fn (User $user) => $this->prepareFor($user, $year, $month))
            ->values();
    }

    /**
     * Create or refresh the current draft. A posted row is returned untouched; after a
     * void the next revision is opened as a fresh draft.
     */
    public function prepareFor(User $user, int $year, int $month): LeaveTardinessDeduction
    {
        $this->assertMonthAllowed($year, $month);

        return DB::transaction(function () use ($user, $year, $month) {
            $current = LeaveTardinessDeduction::where('user_id', $user->id)
                ->where('year', $year)->where('month', $month)
                ->orderByDesc('revision')
                ->lockForUpdate()
                ->first();

            if ($current && $current->status === 'posted') {
                return $current;
            }

            if (! $current || $current->status === 'voided') {
                $current = LeaveTardinessDeduction::create([
                    'user_id'  => $user->id,
                    'year'     => $year,
                    'month'    => $month,
                    'revision' => ($current->revision ?? 0) + 1,
                    'status'   => 'draft',
                ]);
            }

            $current->basis = $this->credits->isEntitledToLeaveCredits($user) ? 'leave_credit' : 'salary';
            $current->save();

            if ($current->basis === 'salary') {
                // Track B employees have no credits to charge — SL charging is not available.
                $current->lines()->where('charge_to', 'SL')->update(['charge_to' => 'VL', 'sl_application_id' => null]);
            }

            $this->syncLines($current);

            return $this->recompute($current);
        });
    }

    /** One line per DTR day that has lates/undertime; HR's exclusions and charge-to survive a refresh. */
    private function syncLines(LeaveTardinessDeduction $d): void
    {
        [$start, $end] = $this->periodBounds($d->year, $d->month);

        $records = DtrRecord::where('user_id', $d->user_id)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->filter(fn (DtrRecord $r) => (float) $r->late_minutes + (float) $r->undertime_minutes > 0);

        $existing = $d->lines()->get()->keyBy(fn ($l) => Carbon::parse($l->work_date)->toDateString());
        $keep     = [];

        foreach ($records as $record) {
            $date  = Carbon::parse($record->work_date)->toDateString();
            $attrs = [
                'dtr_record_id'     => $record->id,
                'late_minutes'      => $record->late_minutes,
                'undertime_minutes' => $record->undertime_minutes,
            ];

            if ($line = $existing->get($date)) {
                $line->update($attrs);
            } else {
                $d->lines()->create($attrs + ['work_date' => $date, 'charge_to' => 'VL']);
            }

            $keep[] = $date;
        }

        $d->lines()->whereNotIn('work_date', $keep)->delete();
    }

    // ── Totals ────────────────────────────────────────────────────────────────

    public function recompute(LeaveTardinessDeduction $d): LeaveTardinessDeduction
    {
        $lines  = $d->lines()->get();
        $active = $lines->where('is_excluded', false);
        $minutes = fn (Collection $c) => (float) $c->sum(fn ($l) => (float) $l->late_minutes + (float) $l->undertime_minutes);

        $d->fill([
            'days_late'             => $active->filter(fn ($l) => (float) $l->late_minutes > 0)->count(),
            'late_minutes'          => round((float) $lines->sum(fn ($l) => (float) $l->late_minutes), 2),
            'undertime_minutes'     => round((float) $lines->sum(fn ($l) => (float) $l->undertime_minutes), 2),
            'excluded_minutes'      => round($minutes($lines->where('is_excluded', true)), 2),
            'chargeable_minutes_vl' => (int) round($minutes($active->where('charge_to', 'VL'))),
            'chargeable_minutes_sl' => (int) round($minutes($active->where('charge_to', 'SL'))),
        ]);
        $d->save();

        return $d->fresh();
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardinessPrepareTest`
Expected: PASS (6 tests).

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/HR/LeaveTardinessService.php tests/Feature/HR/LeaveTardinessPrepareTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): prepare monthly lates and undertime drafts from the DTR

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 5: Charge computation (VL, LWOP, pesos)

**Files:**
- Modify: `app/Services/HR/LeaveTardinessService.php` (imports, `recompute()`, new `applyCharges()` and `balance()`)
- Test: `tests/Feature/HR/LeaveTardinessChargeTest.php`

**Interfaces:**
- Consumes: `CscTimeConversion::fractionOfDay` (Task 1), `EmployeeMonthlySalaryResolver::resolve` (Task 3), `recompute()` from Task 4.
- Produces: `recompute()` now also fills `day_equivalent`, `charged_vl`, `charged_sl`, `lwop_days`, `monthly_salary`, `salary_source`, `salary_source_ref`, `daily_rate`, `salary_deduction_amount`. A manually entered salary (`salary_source = 'manual'`) is never overwritten.

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/HR/LeaveTardinessChargeTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveType;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTardinessChargeTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2]] as [$code, $name, $sort]) {
            $type = LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
            $code === 'VL' ? $this->vl = $type : $this->sl = $type;
        }
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(string $category = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function dtr(User $user, string $date, float $late, float $undertime = 0): void
    {
        DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $undertime, 'is_locked' => true]);
    }

    /** Three late days totalling 245 minutes (100 + 90 + 15 + 40) → CSC 0.510 day. */
    private function lates245(User $user): void
    {
        $this->dtr($user, '2026-09-01', 100);
        $this->dtr($user, '2026-09-02', 90, 15);
        $this->dtr($user, '2026-09-03', 0, 40);
    }

    private function credit(User $user, LeaveType $type, float $earned): void
    {
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => 2026, 'earned' => $earned]);
    }

    private function payrollItem(User $user, int $year, int $month, float $basic): void
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => "{$year}-{$month}-01", 'period_end' => "{$year}-{$month}-28",
            'month' => $month, 'year' => $year, 'uploaded_by' => User::factory()->create()->id,
        ]);
        PayrollItem::create(['batch_id' => $batch->id, 'month' => $month, 'year' => $year, 'matched_user_id' => $user->id, 'basic_salary' => $basic]);
    }

    public function test_track_a_fully_covered_by_vl(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame(245, (int) $d->chargeable_minutes_vl);
        $this->assertSame(2, (int) $d->days_late);
        $this->assertEquals(0.510, (float) $d->day_equivalent);
        $this->assertEquals(0.510, (float) $d->charged_vl);
        $this->assertEquals(0.0, (float) $d->lwop_days);
        $this->assertEquals(0.0, (float) $d->salary_deduction_amount);
    }

    public function test_track_a_shortfall_becomes_lwop_pesos_at_monthly_salary_over_22(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->payrollItem($user, 2026, 8, 22000);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.300, (float) $d->charged_vl);
        $this->assertEquals(0.210, (float) $d->lwop_days);
        $this->assertEquals(22000.00, (float) $d->monthly_salary);
        $this->assertSame('payroll_upload', $d->salary_source);
        $this->assertSame('2026-08', $d->salary_source_ref);
        $this->assertEquals(1000.00, (float) $d->daily_rate);
        $this->assertEquals(210.00, (float) $d->salary_deduction_amount);
    }

    public function test_shortfall_without_any_salary_leaves_the_amount_at_zero(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.210, (float) $d->lwop_days);
        $this->assertNull($d->monthly_salary);
        $this->assertNull($d->salary_source);
        $this->assertEquals(0.0, (float) $d->salary_deduction_amount);
    }

    public function test_track_b_is_all_salary_and_touches_no_credits(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 33000);
        $this->lates245($user);

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame('salary', $d->basis);
        $this->assertEquals(0.0, (float) $d->charged_vl);
        $this->assertEquals(0.510, (float) $d->lwop_days);
        $this->assertEquals(1500.00, (float) $d->daily_rate);
        $this->assertEquals(765.00, (float) $d->salary_deduction_amount);
        $this->assertSame(0, LeaveCredit::count());
        $this->assertSame(0, LeaveCreditTransaction::count());
    }

    public function test_ssd_chief_is_charged_to_vl_like_track_a(): void
    {
        $chief = $this->employee('Plantilla Teaching');
        Division::create(['division_name' => 'SSD Division', 'acronym' => 'SSD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $this->credit($chief, $this->vl, 1);
        $this->lates245($chief);

        $d = $this->service()->prepareFor($chief, 2026, 9);

        $this->assertSame('leave_credit', $d->basis);
        $this->assertEquals(0.510, (float) $d->charged_vl);
        $this->assertEquals(0.0, (float) $d->lwop_days);
    }

    public function test_an_excluded_day_is_not_charged(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->lines()->where('work_date', '2026-09-03')->first()->update(['is_excluded' => true, 'exclusion_reason' => 'OB']);
        $d = $this->service()->recompute($d);

        $this->assertSame(205, (int) $d->chargeable_minutes_vl);
        $this->assertEquals(40.0, (float) $d->excluded_minutes);
        $this->assertEquals(0.427, (float) $d->charged_vl);   // 3 h (.375) + 25 min (.052)
    }

    public function test_lines_charged_to_sl_use_the_sl_bucket(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->credit($user, $this->sl, 5);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->lines()->where('work_date', '2026-09-03')->first()->update(['charge_to' => 'SL']);
        $d = $this->service()->recompute($d);

        $this->assertSame(205, (int) $d->chargeable_minutes_vl);
        $this->assertSame(40, (int) $d->chargeable_minutes_sl);
        $this->assertEquals(0.427, (float) $d->charged_vl);
        $this->assertEquals(0.083, (float) $d->charged_sl);   // 40 min
        $this->assertEquals(0.510, (float) $d->day_equivalent);
    }

    public function test_monthly_total_is_converted_once_not_per_day(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $date) {
            $this->dtr($user, $date, 7);
        }

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(0.044, (float) $d->day_equivalent);   // 21 min, not 3 x .015
    }

    public function test_daily_rate_and_amount_are_rounded_to_centavos(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 25000);
        $this->dtr($user, '2026-09-01', 0, 240);   // 4 h = .500 day

        $d = $this->service()->prepareFor($user, 2026, 9);

        $this->assertEquals(1136.36, (float) $d->daily_rate);
        $this->assertEquals(568.18, (float) $d->salary_deduction_amount);
    }

    public function test_a_manual_salary_survives_recompute(): void
    {
        $user = $this->employee('Plantilla Teaching');
        $this->payrollItem($user, 2026, 8, 33000);
        $this->lates245($user);
        $d = $this->service()->prepareFor($user, 2026, 9);

        $d->update(['monthly_salary' => 44000, 'salary_source' => 'manual', 'salary_source_ref' => 'HR entry']);
        $d = $this->service()->recompute($d);

        $this->assertSame('manual', $d->salary_source);
        $this->assertEquals(2000.00, (float) $d->daily_rate);
        $this->assertEquals(1020.00, (float) $d->salary_deduction_amount);   // .510 x 2000
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessChargeTest`
Expected: FAIL — `day_equivalent` / `charged_vl` are `0.000`.

- [ ] **Step 3: Implement.** In `app/Services/HR/LeaveTardinessService.php`:

Add imports below the existing `use` lines:
```php
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Support\HR\CscTimeConversion;
```

In `recompute()`, replace:
```php
        $d->save();

        return $d->fresh();
    }
}
```
with:
```php
        $this->applyCharges($d);

        return $d->fresh();
    }

    /**
     * Track A: VL first (never SL fallback), the shortfall is LWOP. Track B: everything is LWOP.
     * Pesos = lwop_days x daily rate, daily rate = monthly salary / 22 rounded to centavos.
     */
    private function applyCharges(LeaveTardinessDeduction $d): void
    {
        $fractionVl = CscTimeConversion::fractionOfDay($d->chargeable_minutes_vl);
        $fractionSl = CscTimeConversion::fractionOfDay($d->chargeable_minutes_sl);

        if ($d->basis === 'leave_credit') {
            $chargedVl = min($fractionVl, max($this->balance($d, 'VL'), 0.0));
            $chargedSl = min($fractionSl, max($this->balance($d, 'SL'), 0.0));
            $lwop      = round(($fractionVl - $chargedVl) + ($fractionSl - $chargedSl), 3);
        } else {
            $chargedVl = 0.0;
            $chargedSl = 0.0;
            $lwop      = round($fractionVl + $fractionSl, 3);
        }

        if ($d->salary_source !== 'manual') {
            $resolved = $this->salary->resolve($d->user, $d->year, $d->month);

            $d->monthly_salary     = $resolved['amount'] ?? null;
            $d->salary_source      = $resolved['source'] ?? null;
            $d->salary_source_ref  = $resolved['ref'] ?? null;
        }

        $daily = $d->monthly_salary !== null && (float) $d->monthly_salary > 0
            ? round((float) $d->monthly_salary / config('leave_tardiness.daily_rate_divisor'), 2)
            : null;

        $d->fill([
            'day_equivalent'          => round($fractionVl + $fractionSl, 3),
            'charged_vl'              => round($chargedVl, 3),
            'charged_sl'              => round($chargedSl, 3),
            'lwop_days'               => $lwop,
            'daily_rate'              => $daily,
            'salary_deduction_amount' => $daily !== null ? round($lwop * $daily, 2) : 0,
        ]);
        $d->save();
    }

    /** Current usable balance of a leave type for the deduction's year (0 when there is no row). */
    private function balance(LeaveTardinessDeduction $d, string $code): float
    {
        $type = LeaveType::where('code', $code)->first();
        if (! $type) {
            return 0.0;
        }

        return (float) (LeaveCredit::where('user_id', $d->user_id)
            ->where('leave_type_id', $type->id)
            ->where('year', $d->year)
            ->value('balance') ?? 0);
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardiness` (runs Model, Salary, Prepare and Charge suites).
Expected: PASS for all.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/HR/LeaveTardinessService.php tests/Feature/HR/LeaveTardinessChargeTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): compute VL, LWOP and peso charges for lates and undertime

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 6: HR edits — exclude a day, charge to SL, manual salary

**Files:**
- Modify: `app/Services/HR/LeaveTardinessService.php` (imports + three public methods + `assertDraft()`)
- Test: `tests/Feature/HR/LeaveTardinessEditTest.php`

**Interfaces:**
- Consumes: `recompute()` (Tasks 4–5), models (Task 2).
- Produces, all returning the recomputed `LeaveTardinessDeduction` and throwing `RuntimeException` on a rule violation or a non-draft row:
  - `excludeLine(LeaveTardinessDeductionLine $line, bool $excluded, ?string $reason = null)`
  - `chargeLineTo(LeaveTardinessDeductionLine $line, string $code)` — `'VL'|'SL'`
  - `setManualSalary(LeaveTardinessDeduction $d, float $monthlySalary)`

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/HR/LeaveTardinessEditTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveType;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessEditTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2]] as [$code, $name, $sort]) {
            $type = LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
            $code === 'VL' ? $this->vl = $type : $this->sl = $type;
        }
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function draftFor(string $category = 'Plantilla Non-Teaching'): array
    {
        $user = User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => 5]);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->sl->id, 'year' => 2026, 'earned' => 5]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-03', 'late_minutes' => 0, 'undertime_minutes' => 40, 'is_locked' => true]);
        DtrRecord::create(['user_id' => $user->id, 'work_date' => '2026-09-05', 'late_minutes' => 20, 'undertime_minutes' => 0, 'is_locked' => true]);

        $draft = $this->service()->prepareFor($user, 2026, 9);

        return [$user, $draft, $draft->lines()->where('work_date', '2026-09-03')->first()];
    }

    private function slApplication(User $user, string $date, string $status = 'approved'): LeaveApplication
    {
        return LeaveApplication::create([
            'user_id' => $user->id, 'leave_type_id' => $this->sl->id,
            'date_from' => $date, 'date_to' => $date, 'dates' => [$date],
            'days_applied' => 0.5, 'status' => $status,
        ]);
    }

    public function test_excluding_a_day_needs_a_reason_and_can_be_undone(): void
    {
        [, $draft, $line] = $this->draftFor();

        try {
            $this->service()->excludeLine($line, true, '   ');
            $this->fail('A blank reason must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $excluded = $this->service()->excludeLine($line, true, 'Work suspension');
        $this->assertSame(20, (int) $excluded->chargeable_minutes_vl);
        $this->assertSame('Work suspension', $line->fresh()->exclusion_reason);

        $restored = $this->service()->excludeLine($line->fresh(), false);
        $this->assertSame(60, (int) $restored->chargeable_minutes_vl);
        $this->assertNull($line->fresh()->exclusion_reason);
    }

    public function test_charging_to_sl_needs_an_approved_sl_application_that_covers_the_day(): void
    {
        [$user, , $line] = $this->draftFor();
        $this->slApplication($user, '2026-09-05');                       // covers a different day
        $this->slApplication($user, '2026-09-03', 'pending');            // not approved

        try {
            $this->service()->chargeLineTo($line, 'SL');
            $this->fail('No approved SL application covers 2026-09-03.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No approved Sick Leave application covers 2026-09-03', $e->getMessage());
        }

        $app = $this->slApplication($user, '2026-09-03');
        $draft = $this->service()->chargeLineTo($line, 'SL');

        $this->assertSame($app->id, $line->fresh()->sl_application_id);
        $this->assertSame(40, (int) $draft->chargeable_minutes_sl);
        $this->assertSame(20, (int) $draft->chargeable_minutes_vl);
    }

    public function test_switching_back_to_vl_clears_the_sl_link(): void
    {
        [$user, , $line] = $this->draftFor();
        $this->slApplication($user, '2026-09-03');
        $this->service()->chargeLineTo($line, 'SL');

        $draft = $this->service()->chargeLineTo($line->fresh(), 'VL');

        $this->assertNull($line->fresh()->sl_application_id);
        $this->assertSame(0, (int) $draft->chargeable_minutes_sl);
    }

    public function test_salary_track_employees_cannot_charge_sl(): void
    {
        [$teacher, , $line] = $this->draftFor('Plantilla Teaching');
        $this->slApplication($teacher, '2026-09-03');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no leave credits');
        $this->service()->chargeLineTo($line, 'SL');
    }

    public function test_only_vl_and_sl_are_valid_charge_targets(): void
    {
        [, , $line] = $this->draftFor();

        $this->expectException(RuntimeException::class);
        $this->service()->chargeLineTo($line, 'CTO');
    }

    public function test_manual_salary_is_recorded_and_used(): void
    {
        [, $draft] = $this->draftFor('Plantilla Teaching');

        $updated = $this->service()->setManualSalary($draft, 44000);

        $this->assertSame('manual', $updated->salary_source);
        $this->assertEquals(44000.00, (float) $updated->monthly_salary);
        $this->assertEquals(2000.00, (float) $updated->daily_rate);
        $this->assertGreaterThan(0, (float) $updated->salary_deduction_amount);

        $this->expectException(RuntimeException::class);
        $this->service()->setManualSalary($draft, 0);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessEditTest`
Expected: FAIL — `Call to undefined method ...::excludeLine()`.

- [ ] **Step 3: Implement.** In `app/Services/HR/LeaveTardinessService.php`, add imports:
```php
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveTardinessDeductionLine;
```
and add before the final closing brace of the class:

```php
    // ── HR edits (draft only) ─────────────────────────────────────────────────

    public function excludeLine(LeaveTardinessDeductionLine $line, bool $excluded, ?string $reason = null): LeaveTardinessDeduction
    {
        $d = $line->deduction;
        $this->assertDraft($d);

        if ($excluded && trim((string) $reason) === '') {
            throw new RuntimeException('A reason is required to exclude a day.');
        }

        $line->update([
            'is_excluded'      => $excluded,
            'exclusion_reason' => $excluded ? trim((string) $reason) : null,
        ]);

        return $this->recompute($d);
    }

    /**
     * Charge a day's minutes to VL (default) or, for VL-entitled employees only, to SL when an
     * approved Sick Leave application covers that date (health-related undertime, CSC Sec. 34).
     */
    public function chargeLineTo(LeaveTardinessDeductionLine $line, string $code): LeaveTardinessDeduction
    {
        $d = $line->deduction;
        $this->assertDraft($d);

        if (! in_array($code, ['VL', 'SL'], true)) {
            throw new RuntimeException('Lates and undertime can only be charged to VL or SL.');
        }

        if ($code === 'VL') {
            $line->update(['charge_to' => 'VL', 'sl_application_id' => null]);

            return $this->recompute($d);
        }

        if ($d->basis !== 'leave_credit') {
            throw new RuntimeException('This employee has no leave credits to charge — the deduction comes from salary.');
        }

        $date        = Carbon::parse($line->work_date)->toDateString();
        $application = LeaveApplication::where('user_id', $d->user_id)
            ->where('status', 'approved')
            ->whereHas('leaveType', fn ($q) => $q->where('code', 'SL'))
            ->whereDate('date_from', '<=', $date)
            ->whereDate('date_to', '>=', $date)
            ->get()
            ->first(fn (LeaveApplication $a) => empty($a->dates)
                || in_array($date, array_map(fn ($x) => Carbon::parse($x)->toDateString(), (array) $a->dates), true));

        if (! $application) {
            throw new RuntimeException("No approved Sick Leave application covers {$date}.");
        }

        $line->update(['charge_to' => 'SL', 'sl_application_id' => $application->id]);

        return $this->recompute($d);
    }

    /** HR types the monthly salary when neither the cashier upload nor a salary grade provides one. */
    public function setManualSalary(LeaveTardinessDeduction $d, float $monthlySalary): LeaveTardinessDeduction
    {
        $this->assertDraft($d);

        if ($monthlySalary <= 0) {
            throw new RuntimeException('Enter a monthly salary greater than zero.');
        }

        $d->update([
            'monthly_salary'    => round($monthlySalary, 2),
            'salary_source'     => 'manual',
            'salary_source_ref' => 'HR entry',
        ]);

        return $this->recompute($d);
    }

    private function assertDraft(LeaveTardinessDeduction $d): void
    {
        if ($d->status !== 'draft') {
            throw new RuntimeException('Only draft deductions can be edited.');
        }
    }
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardiness`
Expected: PASS for all suites so far.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/HR/LeaveTardinessService.php tests/Feature/HR/LeaveTardinessEditTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): let HR exclude days, charge to SL, and enter a manual salary

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 7: Post and void

**Files:**
- Modify: `app/Services/HR/LeaveTardinessService.php` (imports; `warnings()`, `post()`, `void()`, and private `debit()`, `restore()`, `monthLabel()`)
- Test: `tests/Feature/HR/LeaveTardinessPostingTest.php`

**Interfaces:**
- Consumes: `recompute()` and `prepareFor()` (Tasks 4–5), `LeaveTardinessDeduction` (Task 2).
- Produces:
  - `warnings(LeaveTardinessDeduction $d, ?Collection $unlockedDtrIds = null): array` — list of `['code' => 'month_not_ended'|'unlocked_dtr', 'message' => string]`. `$unlockedDtrIds` is an optional collection **keyed by** unlocked `dtr_records.id` (lets the workbench avoid one query per row).
  - `post(LeaveTardinessDeduction $d, int $postedBy, bool $override = false): LeaveTardinessDeduction` — throws `RuntimeException` (message starts with the employee name) when: not a draft; warnings and no `$override`; nothing chargeable; `lwop_days > 0` with no salary. Track A writes a `DEDUCTION` ledger row per charged bucket (`referenceable` = the deduction) and stores `vl_transaction_id` / `sl_transaction_id`. Track B writes no ledger rows.
  - `void(LeaveTardinessDeduction $d, int $by, string $reason): LeaveTardinessDeduction` — restores credits with `RESTORATION` rows, marks the row `voided`, and returns the **new draft revision**.

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/HR/LeaveTardinessPostingTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveCreditTransaction;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\Payroll\PayrollBatch;
use App\Models\Payroll\PayrollItem;
use App\Models\User;
use App\Services\HR\LeaveTardinessService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class LeaveTardinessPostingTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;
    private LeaveType $sl;
    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');   // September has ended

        foreach ([['VL', 'Vacation Leave', 1], ['SL', 'Sick Leave', 2]] as [$code, $name, $sort]) {
            $type = LeaveType::create([
                'code' => $code, 'name' => $name, 'is_creditable' => true, 'is_deductible' => true,
                'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => $sort,
            ]);
            $code === 'VL' ? $this->vl = $type : $this->sl = $type;
        }
        $this->hr = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): LeaveTardinessService
    {
        return app(LeaveTardinessService::class);
    }

    private function employee(string $category = 'Plantilla Non-Teaching'): User
    {
        return User::factory()->create(['emp_category' => $category, 'account_type' => 'employee', 'status' => 'active']);
    }

    private function credit(User $user, LeaveType $type, float $earned): void
    {
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $type->id, 'year' => 2026, 'earned' => $earned]);
    }

    /** 245 minutes over three days → CSC 0.510 day. */
    private function lates245(User $user, bool $locked = true): void
    {
        foreach ([['2026-09-01', 100, 0], ['2026-09-02', 90, 15], ['2026-09-03', 0, 40]] as [$date, $late, $ut]) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $ut, 'is_locked' => $locked]);
        }
    }

    private function payrollItem(User $user, float $basic): void
    {
        $batch = PayrollBatch::create([
            'payroll_no' => 'T-'.uniqid(), 'disbursement_type' => ['monthly_salary'], 'period_start' => '2026-08-01', 'period_end' => '2026-08-31',
            'month' => 8, 'year' => 2026, 'uploaded_by' => User::factory()->create()->id,
        ]);
        PayrollItem::create(['batch_id' => $batch->id, 'month' => 8, 'year' => 2026, 'matched_user_id' => $user->id, 'basic_salary' => $basic]);
    }

    private function draft(User $user): LeaveTardinessDeduction
    {
        return $this->service()->prepareFor($user, 2026, 9);
    }

    public function test_track_a_post_deducts_vl_and_links_the_ledger_row(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);

        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $this->assertSame('posted', $posted->status);
        $this->assertSame($this->hr->id, $posted->posted_by);
        $credit = LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->first();
        $this->assertEquals(0.51, (float) $credit->used);
        $this->assertEquals(4.49, (float) $credit->balance);

        $tx = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->sole();
        $this->assertEquals(-0.51, (float) $tx->amount);
        $this->assertSame(LeaveTardinessDeduction::class, $tx->referenceable_type);
        $this->assertSame($posted->id, (int) $tx->referenceable_id);
        $this->assertSame($tx->id, (int) $posted->vl_transaction_id);
        $this->assertStringContainsString('245 min = 0.510 day', $tx->remarks);
    }

    public function test_partial_vl_coverage_deducts_what_is_left_and_notes_the_lwop(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 0.3);
        $this->payrollItem($user, 22000);
        $this->lates245($user);

        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $tx = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->sole();
        $this->assertEquals(-0.3, (float) $tx->amount);
        $this->assertStringContainsString('0.210 day without pay', $tx->remarks);
        $this->assertEquals(210.00, (float) $posted->salary_deduction_amount);
        $this->assertEquals(0.0, (float) LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->value('balance'));
    }

    public function test_sl_charged_lines_post_a_separate_sl_deduction(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->credit($user, $this->sl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);
        $draft->lines()->where('work_date', '2026-09-03')->first()->update(['charge_to' => 'SL']);

        $posted = $this->service()->post($draft, $this->hr->id);

        $this->assertNotNull($posted->vl_transaction_id);
        $this->assertNotNull($posted->sl_transaction_id);
        $this->assertEquals(-0.083, (float) LeaveCreditTransaction::find($posted->sl_transaction_id)->amount);
        $this->assertEquals(-0.427, (float) LeaveCreditTransaction::find($posted->vl_transaction_id)->amount);
    }

    public function test_track_b_post_writes_no_ledger_rows(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $this->payrollItem($teacher, 33000);
        $this->lates245($teacher);

        $posted = $this->service()->post($this->draft($teacher), $this->hr->id);

        $this->assertSame('posted', $posted->status);
        $this->assertEquals(765.00, (float) $posted->salary_deduction_amount);
        $this->assertSame(0, LeaveCreditTransaction::count());
        $this->assertSame(0, LeaveCredit::count());
    }

    public function test_a_row_that_needs_a_salary_but_has_none_cannot_be_posted(): void
    {
        $teacher = $this->employee('Plantilla Teaching');
        $this->lates245($teacher);
        $draft = $this->draft($teacher);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('Posting without a salary must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no monthly salary', $e->getMessage());
        }

        $this->assertSame('draft', $draft->fresh()->status);

        $this->service()->setManualSalary($draft, 33000);
        $this->assertSame('posted', $this->service()->post($draft->fresh(), $this->hr->id)->status);
    }

    public function test_warnings_block_posting_until_overridden(): void
    {
        Carbon::setTestNow('2026-09-15 09:00:00');   // September has not ended
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user, locked: false);
        $draft = $this->draft($user);

        $codes = array_column($this->service()->warnings($draft), 'code');
        $this->assertEqualsCanonicalizing(['month_not_ended', 'unlocked_dtr'], $codes);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('Posting with warnings needs an override.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not ended', $e->getMessage());
        }
        $this->assertSame('draft', $draft->fresh()->status);

        $this->assertSame('posted', $this->service()->post($draft->fresh(), $this->hr->id, true)->status);
    }

    public function test_unlocked_dtr_days_alone_also_need_the_override(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user, locked: false);
        $draft = $this->draft($user);

        $this->assertSame(['unlocked_dtr'], array_column($this->service()->warnings($draft), 'code'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not locked');
        $this->service()->post($draft, $this->hr->id);
    }

    public function test_nothing_chargeable_cannot_be_posted(): void
    {
        $user = $this->employee();
        $this->lates245($user);
        $draft = $this->draft($user);
        foreach ($draft->lines as $line) {
            $this->service()->excludeLine($line, true, 'Work suspension');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nothing to post');
        $this->service()->post($draft->fresh(), $this->hr->id);
    }

    public function test_a_deduction_can_only_be_posted_once(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);
        $this->service()->post($draft, $this->hr->id);

        try {
            $this->service()->post($draft, $this->hr->id);
            $this->fail('A second post must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Only draft', $e->getMessage());
        }

        $this->assertSame(1, LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'DEDUCTION')->count());
    }

    public function test_posted_rows_are_frozen_and_prepare_leaves_them_alone(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        DtrRecord::where('user_id', $user->id)->where('work_date', '2026-09-01')->update(['late_minutes' => 999]);
        $again = $this->service()->prepareFor($user, 2026, 9);

        $this->assertSame($posted->id, $again->id);
        $this->assertSame('posted', $again->status);
        $this->assertSame(245, (int) $again->chargeable_minutes_vl);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Only draft');
        $this->service()->excludeLine($posted->lines->first(), true, 'too late');
    }

    public function test_void_restores_credits_and_opens_the_next_draft(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $posted = $this->service()->post($this->draft($user), $this->hr->id);

        $next = $this->service()->void($posted, $this->hr->id, 'DTR corrected');

        $old = $posted->fresh();
        $this->assertSame('voided', $old->status);
        $this->assertSame('DTR corrected', $old->void_reason);
        $this->assertSame($this->hr->id, $old->voided_by);

        $credit = LeaveCredit::where('user_id', $user->id)->where('leave_type_id', $this->vl->id)->first();
        $this->assertEquals(0.0, (float) $credit->used);
        $this->assertEquals(5.0, (float) $credit->balance);
        $restoration = LeaveCreditTransaction::where('user_id', $user->id)->where('type', 'RESTORATION')->sole();
        $this->assertEquals(0.51, (float) $restoration->amount);
        $this->assertSame($posted->id, (int) $restoration->referenceable_id);

        $this->assertSame('draft', $next->status);
        $this->assertSame(2, (int) $next->revision);
        $this->assertSame(3, $next->lines()->count());
        $this->assertSame($next->id, $this->service()->prepareFor($user, 2026, 9)->id);
    }

    public function test_void_needs_a_reason_and_a_posted_row(): void
    {
        $user = $this->employee();
        $this->credit($user, $this->vl, 5);
        $this->lates245($user);
        $draft = $this->draft($user);

        try {
            $this->service()->void($draft, $this->hr->id, 'because');
            $this->fail('A draft cannot be voided.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('posted', $e->getMessage());
        }

        $posted = $this->service()->post($draft, $this->hr->id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reason');
        $this->service()->void($posted, $this->hr->id, '  ');
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessPostingTest`
Expected: FAIL — `Call to undefined method ...::post()`.

- [ ] **Step 3: Implement.** In `app/Services/HR/LeaveTardinessService.php`, add the import:
```php
use App\Models\HR\LeaveCreditTransaction;
```
and add before the final closing brace of the class:

```php
    // ── Warnings ──────────────────────────────────────────────────────────────

    /**
     * @param  Collection|null  $unlockedDtrIds  collection keyed by unlocked dtr_records.id
     * @return list<array{code: string, message: string}>
     */
    public function warnings(LeaveTardinessDeduction $d, ?Collection $unlockedDtrIds = null): array
    {
        $warnings = [];
        [, $end]  = $this->periodBounds($d->year, $d->month);

        if ($end->toDateString() >= today()->toDateString()) {
            $warnings[] = ['code' => 'month_not_ended', 'message' => 'The month has not ended — more lates may still be recorded.'];
        }

        $dtrIds = $d->relationLoaded('lines')
            ? $d->lines->pluck('dtr_record_id')->filter()
            : $d->lines()->whereNotNull('dtr_record_id')->pluck('dtr_record_id');

        $unlocked = $unlockedDtrIds !== null
            ? $dtrIds->filter(fn ($id) => $unlockedDtrIds->has($id))->count()
            : DtrRecord::whereIn('id', $dtrIds)->where('is_locked', false)->count();

        if ($unlocked > 0) {
            $warnings[] = ['code' => 'unlocked_dtr', 'message' => "{$unlocked} DTR day(s) are not locked yet."];
        }

        return $warnings;
    }

    // ── Post & void ───────────────────────────────────────────────────────────

    public function post(LeaveTardinessDeduction $d, int $postedBy, bool $override = false): LeaveTardinessDeduction
    {
        return DB::transaction(function () use ($d, $postedBy, $override) {
            $d = LeaveTardinessDeduction::whereKey($d->id)->lockForUpdate()->firstOrFail();

            if ($d->status !== 'draft') {
                throw new RuntimeException('Only draft deductions can be posted.');
            }

            $d    = $this->recompute($d);          // fresh balances and salary
            $name = $d->user->name;

            if (! $override && ($warnings = $this->warnings($d))) {
                throw new RuntimeException("{$name}: ".implode(' ', array_column($warnings, 'message')).' Confirm the override to post anyway.');
            }
            if ((float) $d->day_equivalent <= 0) {
                throw new RuntimeException("{$name}: nothing to post — no chargeable lates or undertime.");
            }
            if ((float) $d->lwop_days > 0 && $d->monthly_salary === null) {
                throw new RuntimeException("{$name}: no monthly salary on file — enter it before posting.");
            }

            foreach (['VL' => 'vl', 'SL' => 'sl'] as $code => $key) {
                $charged = (float) $d->{'charged_'.$key};
                if ($charged > 0) {
                    $minutes  = (int) $d->{'chargeable_minutes_'.$key};
                    $fraction = CscTimeConversion::fractionOfDay($minutes);
                    $d->{$key.'_transaction_id'} = $this->debit($d, $code, $charged, $minutes, $fraction, $postedBy)->id;
                }
            }

            $d->fill(['status' => 'posted', 'posted_by' => $postedBy, 'posted_at' => now()])->save();

            return $d->fresh();
        });
    }

    /** Void a posted deduction (credits restored) and open the next draft revision for re-processing. */
    public function void(LeaveTardinessDeduction $d, int $by, string $reason): LeaveTardinessDeduction
    {
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required to void a posted deduction.');
        }

        return DB::transaction(function () use ($d, $by, $reason) {
            $d = LeaveTardinessDeduction::whereKey($d->id)->lockForUpdate()->firstOrFail();

            if ($d->status !== 'posted') {
                throw new RuntimeException('Only posted deductions can be voided.');
            }

            $this->restore($d, $d->vl_transaction_id, $reason, $by);
            $this->restore($d, $d->sl_transaction_id, $reason, $by);

            $d->fill([
                'status'      => 'voided',
                'voided_by'   => $by,
                'voided_at'   => now(),
                'void_reason' => trim($reason),
            ])->save();

            return $this->prepareFor($d->user, $d->year, $d->month);
        });
    }

    private function debit(LeaveTardinessDeduction $d, string $code, float $days, int $minutes, float $fraction, int $by): LeaveCreditTransaction
    {
        $type   = LeaveType::where('code', $code)->firstOrFail();
        // The stored `balance` column is only populated after a re-read.
        $credit = LeaveCredit::firstOrCreate(
            ['user_id' => $d->user_id, 'leave_type_id' => $type->id, 'year' => $d->year],
            ['earned' => 0, 'carried_over' => 0, 'used' => 0, 'forfeited' => 0, 'monetized' => 0],
        )->fresh();

        if ($days > (float) $credit->balance + 0.0005) {
            throw new RuntimeException("{$code} balance changed while posting — refresh and try again.");
        }

        $credit->increment('used', $days);
        $credit = $credit->fresh();
        $short  = round($fraction - $days, 3);

        return LeaveCreditTransaction::create([
            'user_id'            => $d->user_id,
            'leave_type_id'      => $type->id,
            'year'               => $d->year,
            'type'               => 'DEDUCTION',
            'amount'             => -$days,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveTardinessDeduction::class,
            'referenceable_id'   => $d->id,
            'remarks'            => sprintf(
                'Lates/UT — %s: %d min = %s day%s',
                $this->monthLabel($d),
                $minutes,
                number_format($fraction, 3),
                $short > 0 ? '; '.number_format($short, 3).' day without pay' : ''
            ),
            'recorded_by'        => $by,
        ]);
    }

    private function restore(LeaveTardinessDeduction $d, ?int $transactionId, string $reason, int $by): void
    {
        if (! $transactionId) {
            return;
        }

        $tx     = LeaveCreditTransaction::findOrFail($transactionId);
        $days   = abs((float) $tx->amount);
        $credit = LeaveCredit::where('user_id', $tx->user_id)
            ->where('leave_type_id', $tx->leave_type_id)
            ->where('year', $tx->year)
            ->firstOrFail();

        $credit->decrement('used', $days);
        $credit = $credit->fresh();

        LeaveCreditTransaction::create([
            'user_id'            => $tx->user_id,
            'leave_type_id'      => $tx->leave_type_id,
            'year'               => $tx->year,
            'type'               => 'RESTORATION',
            'amount'             => $days,
            'balance_after'      => (float) $credit->balance,
            'referenceable_type' => LeaveTardinessDeduction::class,
            'referenceable_id'   => $d->id,
            'remarks'            => sprintf('Voided lates/UT — %s: %s', $this->monthLabel($d), trim($reason)),
            'recorded_by'        => $by,
        ]);
    }

    private function monthLabel(LeaveTardinessDeduction $d): string
    {
        return Carbon::create($d->year, $d->month, 1)->format('M Y');
    }
```

- [ ] **Step 4: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardiness`
Expected: PASS for all suites so far.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Services/HR/LeaveTardinessService.php tests/Feature/HR/LeaveTardinessPostingTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): post and void lates and undertime deductions

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 8: Controller, routes and workbench payload

**Files:**
- Modify: `app/Services/HR/LeaveTardinessService.php` (add `defaultMonth()`, `workbench()`, private `rowPayload()`)
- Create: `app/Http/Controllers/HR/LeaveTardinessController.php`
- Modify: `routes/web.php` (insert before the `leave-credits.ledger` route)
- Test: `tests/Feature/HR/LeaveTardinessHttpTest.php`

**Interfaces:**
- Consumes: every service method from Tasks 4–7.
- Produces:
  - `LeaveTardinessService::defaultMonth(): Carbon` — the last completed month, but never before `firstMonth()`.
  - `LeaveTardinessService::workbench(int $year, int $month): array{rows: list<array>, kpis: array}` — only employees that have lines or a posted row. Row keys: `id, status, revision, basis, user{id,name,badge_id,position,emp_category}, days_late, late_minutes, undertime_minutes, excluded_minutes, total_minutes, day_equivalent, charged_vl, charged_sl, lwop_days, vl_balance, monthly_salary, salary_source, salary_source_ref, daily_rate, salary_deduction_amount, warnings, can_post, block_reason, posted_at, lines[{id,work_date,late_minutes,undertime_minutes,is_excluded,exclusion_reason,charge_to,sl_application_id}]`. KPI keys: `employees, posted, drafts, day_equivalent, charged_vl, lwop_days, amount`.
  - Routes (all under the `hr.` group, permission `hr.leave.credits.manage`): `hr.leave-credits.tardiness` (GET, `?month=YYYY-MM`), `.tardiness.prepare` (POST `month`), `.tardiness.post` (POST `ids[]`, `override`), `.tardiness.lines.update` (PATCH `{line}`: `is_excluded`, `exclusion_reason`, `charge_to`), `.tardiness.salary` (POST `{deduction}`: `monthly_salary`), `.tardiness.void` (POST `{deduction}`: `reason`).
  - Inertia component `HR/Leave/Credits/Tardiness` with props `rows, kpis, month, firstMonth, divisor`.

- [ ] **Step 1: Write the failing tests** — create `tests/Feature/HR/LeaveTardinessHttpTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\DtrRecord;
use App\Models\HR\LeaveCredit;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveTardinessHttpTest extends TestCase
{
    use RefreshDatabase;

    private LeaveType $vl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leave_tardiness.first_month' => '2026-09']);
        Carbon::setTestNow('2026-10-05 09:00:00');

        $this->vl = LeaveType::create([
            'code' => 'VL', 'name' => 'Vacation Leave', 'is_creditable' => true, 'is_deductible' => true,
            'requires_approval' => true, 'with_pay' => true, 'is_active' => true, 'sort_order' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hr(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.manage'], ['module' => 'HR', 'description' => 'manage']);
        $role = Role::create(['name' => 'Tardiness HR '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['account_type' => 'admin']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function lateEmployee(string $name = 'Late Employee', float $vl = 5): User
    {
        $user = User::factory()->create(['name' => $name, 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        LeaveCredit::create(['user_id' => $user->id, 'leave_type_id' => $this->vl->id, 'year' => 2026, 'earned' => $vl]);
        foreach ([['2026-09-01', 100, 0], ['2026-09-02', 90, 15], ['2026-09-03', 0, 40]] as [$date, $late, $ut]) {
            DtrRecord::create(['user_id' => $user->id, 'work_date' => $date, 'late_minutes' => $late, 'undertime_minutes' => $ut, 'is_locked' => true]);
        }

        return $user;
    }

    public function test_only_credit_managers_can_open_the_workbench(): void
    {
        $this->actingAs(User::factory()->create())->get(route('hr.leave-credits.tardiness'))->assertForbidden();
        $this->actingAs(User::factory()->create())->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09'])->assertForbidden();
    }

    public function test_index_defaults_to_the_last_completed_month_and_lists_only_employees_with_lates(): void
    {
        $this->lateEmployee('Late Employee');
        User::factory()->create(['name' => 'On Time', 'emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        $hr = $this->hr();

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09'])->assertSessionHas('success');

        $this->actingAs($hr)->get(route('hr.leave-credits.tardiness'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/Credits/Tardiness')
                ->where('month', '2026-09')
                ->where('firstMonth', '2026-09')
                ->where('divisor', 22)
                ->has('rows', 1)
                ->where('rows.0.user.name', 'Late Employee')
                ->where('rows.0.status', 'draft')
                ->where('rows.0.day_equivalent', 0.51)
                ->where('rows.0.charged_vl', 0.51)
                ->where('rows.0.vl_balance', 5)
                ->where('rows.0.can_post', true)
                ->has('rows.0.lines', 3)
                ->where('kpis.employees', 1)
                ->where('kpis.drafts', 1));
    }

    public function test_preparing_a_month_before_go_live_is_refused(): void
    {
        $this->actingAs($this->hr())->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-08'])
            ->assertSessionHas('error');
        $this->assertSame(0, LeaveTardinessDeduction::count());
    }

    public function test_hr_can_exclude_a_day_and_the_reason_is_required(): void
    {
        $this->lateEmployee();
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $line = LeaveTardinessDeduction::first()->lines()->where('work_date', '2026-09-03')->first();

        $this->actingAs($hr)->patch(route('hr.leave-credits.tardiness.lines.update', $line), ['is_excluded' => true])
            ->assertSessionHas('error');
        $this->assertFalse($line->fresh()->is_excluded);

        $this->actingAs($hr)->patch(route('hr.leave-credits.tardiness.lines.update', $line), ['is_excluded' => true, 'exclusion_reason' => 'Work suspension'])
            ->assertSessionMissing('error');
        $this->assertTrue($line->fresh()->is_excluded);
        $this->assertSame(205, (int) LeaveTardinessDeduction::first()->chargeable_minutes_vl);
    }

    public function test_posting_needs_the_override_when_there_are_warnings_and_reports_per_employee(): void
    {
        Carbon::setTestNow('2026-09-15 09:00:00');   // month not ended → warning
        $this->lateEmployee('Ana');
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $id = LeaveTardinessDeduction::first()->id;

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$id]])
            ->assertSessionHas('error');
        $this->assertSame('draft', LeaveTardinessDeduction::find($id)->status);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$id], 'override' => true])
            ->assertSessionHas('success');
        $this->assertSame('posted', LeaveTardinessDeduction::find($id)->status);
    }

    public function test_bulk_post_posts_what_it_can_and_reports_the_rest(): void
    {
        $good = $this->lateEmployee('Good Row');
        $teacher = User::factory()->create(['name' => 'No Salary Teacher', 'emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        DtrRecord::create(['user_id' => $teacher->id, 'work_date' => '2026-09-02', 'late_minutes' => 30, 'undertime_minutes' => 0, 'is_locked' => true]);
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $ids = LeaveTardinessDeduction::pluck('id')->all();

        $response = $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => $ids]);

        $response->assertSessionHas('success')->assertSessionHas('error');
        $this->assertStringContainsString('No Salary Teacher', session('error'));
        $this->assertSame('posted', LeaveTardinessDeduction::where('user_id', $good->id)->value('status'));
        $this->assertSame('draft', LeaveTardinessDeduction::where('user_id', $teacher->id)->value('status'));
    }

    public function test_manual_salary_then_void_flow(): void
    {
        $teacher = User::factory()->create(['emp_category' => 'Plantilla Teaching', 'account_type' => 'employee', 'status' => 'active']);
        DtrRecord::create(['user_id' => $teacher->id, 'work_date' => '2026-09-02', 'late_minutes' => 60, 'undertime_minutes' => 0, 'is_locked' => true]);
        $hr = $this->hr();
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.prepare'), ['month' => '2026-09']);
        $d = LeaveTardinessDeduction::first();

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.salary', $d), ['monthly_salary' => 44000])->assertSessionMissing('error');
        $this->assertSame('manual', $d->fresh()->salary_source);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.post'), ['ids' => [$d->id]])->assertSessionHas('success');
        $this->assertSame('posted', $d->fresh()->status);

        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.void', $d), [])->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post(route('hr.leave-credits.tardiness.void', $d), ['reason' => 'DTR corrected'])->assertSessionMissing('error');

        $this->assertSame('voided', $d->fresh()->status);
        $this->assertSame(2, LeaveTardinessDeduction::where('user_id', $teacher->id)->max('revision'));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessHttpTest`
Expected: FAIL — `Route [hr.leave-credits.tardiness] not defined.`

- [ ] **Step 3: Add the workbench payload to the service.** In `app/Services/HR/LeaveTardinessService.php` add before the final closing brace:

```php
    // ── Workbench payload ─────────────────────────────────────────────────────

    /** The last completed month, never earlier than the go-live month. */
    public function defaultMonth(): Carbon
    {
        $last = now()->startOfMonth()->subMonthNoOverflow();

        return $last->lt($this->firstMonth()) ? $this->firstMonth() : $last;
    }

    /** @return array{rows: list<array<string, mixed>>, kpis: array<string, mixed>} */
    public function workbench(int $year, int $month): array
    {
        $latest = LeaveTardinessDeduction::with(['user:id,name,badge_id,position,emp_category', 'lines'])
            ->where('year', $year)->where('month', $month)
            ->orderByDesc('revision')
            ->get()
            ->unique('user_id')
            ->filter(fn ($d) => $d->lines->isNotEmpty() || $d->status === 'posted')
            ->values();

        $vlType   = LeaveType::where('code', 'VL')->first();
        $balances = $vlType
            ? LeaveCredit::where('year', $year)->where('leave_type_id', $vlType->id)
                ->whereIn('user_id', $latest->pluck('user_id'))->pluck('balance', 'user_id')
            : collect();

        $dtrIds   = $latest->flatMap(fn ($d) => $d->lines->pluck('dtr_record_id'))->filter()->unique();
        $unlocked = DtrRecord::whereIn('id', $dtrIds)->where('is_locked', false)->pluck('id')->flip();

        $rows = $latest
            ->sortBy(fn ($d) => $d->user->name)
            ->map(fn ($d) => $this->rowPayload($d, (float) ($balances[$d->user_id] ?? 0), $unlocked))
            ->values()
            ->all();

        $live = $latest->filter(fn ($d) => $d->status !== 'voided');

        return [
            'rows' => $rows,
            'kpis' => [
                'employees'      => count($rows),
                'posted'         => $latest->where('status', 'posted')->count(),
                'drafts'         => $latest->where('status', 'draft')->count(),
                'day_equivalent' => round((float) $live->sum(fn ($d) => (float) $d->day_equivalent), 3),
                'charged_vl'     => round((float) $live->sum(fn ($d) => (float) $d->charged_vl), 3),
                'lwop_days'      => round((float) $live->sum(fn ($d) => (float) $d->lwop_days), 3),
                'amount'         => round((float) $live->sum(fn ($d) => (float) $d->salary_deduction_amount), 2),
            ],
        ];
    }

    private function rowPayload(LeaveTardinessDeduction $d, float $vlBalance, Collection $unlockedDtrIds): array
    {
        $blockReason = null;
        if ($d->status === 'draft') {
            if ((float) $d->day_equivalent <= 0) {
                $blockReason = 'Nothing chargeable.';
            } elseif ((float) $d->lwop_days > 0 && $d->monthly_salary === null) {
                $blockReason = 'No monthly salary — enter it first.';
            }
        }

        return [
            'id'       => $d->id,
            'status'   => $d->status,
            'revision' => (int) $d->revision,
            'basis'    => $d->basis,
            'user'     => $d->user->only('id', 'name', 'badge_id', 'position', 'emp_category'),

            'days_late'         => (int) $d->days_late,
            'late_minutes'      => (float) $d->late_minutes,
            'undertime_minutes' => (float) $d->undertime_minutes,
            'excluded_minutes'  => (float) $d->excluded_minutes,
            'total_minutes'     => (float) $d->late_minutes + (float) $d->undertime_minutes,
            'day_equivalent'    => (float) $d->day_equivalent,
            'charged_vl'        => (float) $d->charged_vl,
            'charged_sl'        => (float) $d->charged_sl,
            'lwop_days'         => (float) $d->lwop_days,
            'vl_balance'        => $vlBalance,

            'monthly_salary'          => $d->monthly_salary === null ? null : (float) $d->monthly_salary,
            'salary_source'           => $d->salary_source,
            'salary_source_ref'       => $d->salary_source_ref,
            'daily_rate'              => $d->daily_rate === null ? null : (float) $d->daily_rate,
            'salary_deduction_amount' => (float) $d->salary_deduction_amount,

            'warnings'     => $d->status === 'draft' ? $this->warnings($d, $unlockedDtrIds) : [],
            'can_post'     => $d->status === 'draft' && $blockReason === null,
            'block_reason' => $blockReason,
            'posted_at'    => $d->posted_at?->toDateTimeString(),

            'lines' => $d->lines->map(fn ($l) => [
                'id'                => $l->id,
                'work_date'         => $l->work_date->toDateString(),
                'late_minutes'      => (float) $l->late_minutes,
                'undertime_minutes' => (float) $l->undertime_minutes,
                'is_excluded'       => (bool) $l->is_excluded,
                'exclusion_reason'  => $l->exclusion_reason,
                'charge_to'         => $l->charge_to,
                'sl_application_id' => $l->sl_application_id,
            ])->values()->all(),
        ];
    }
```

- [ ] **Step 4: Create the controller** — `app/Http/Controllers/HR/LeaveTardinessController.php`:

```php
<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\HR\LeaveTardinessDeduction;
use App\Models\HR\LeaveTardinessDeductionLine;
use App\Services\HR\LeaveTardinessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use RuntimeException;

class LeaveTardinessController extends Controller
{
    private const MONTH_RULE = ['regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(private LeaveTardinessService $tardiness) {}

    /** GET /hr/leave-credits/tardiness?month=YYYY-MM */
    public function index(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data  = $request->validate(['month' => array_merge(['nullable'], self::MONTH_RULE)]);
        $month = $data['month'] ?? $this->tardiness->defaultMonth()->format('Y-m');
        [$year, $m] = array_map('intval', explode('-', $month));

        return Inertia::render('HR/Leave/Credits/Tardiness', $this->tardiness->workbench($year, $m) + [
            'month'      => $month,
            'firstMonth' => $this->tardiness->firstMonth()->format('Y-m'),
            'divisor'    => (int) config('leave_tardiness.daily_rate_divisor'),
        ]);
    }

    /** POST — build or refresh drafts for every eligible employee. */
    public function prepare(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['month' => array_merge(['required'], self::MONTH_RULE)]);
        [$year, $m] = array_map('intval', explode('-', $data['month']));

        try {
            $count = $this->tardiness->prepare($year, $m)->count();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Prepared drafts for {$count} employee(s).");
    }

    /** PATCH — exclude a day (with reason) and/or change what it is charged to. */
    public function updateLine(Request $request, LeaveTardinessDeductionLine $line)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate([
            'is_excluded'      => ['sometimes', 'boolean'],
            'exclusion_reason' => ['nullable', 'string', 'max:255'],
            'charge_to'        => ['sometimes', 'in:VL,SL'],
        ]);

        try {
            if (array_key_exists('is_excluded', $data)) {
                $this->tardiness->excludeLine($line, (bool) $data['is_excluded'], $data['exclusion_reason'] ?? null);
            }
            if (isset($data['charge_to'])) {
                $this->tardiness->chargeLineTo($line->fresh(), $data['charge_to']);
            }
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    /** POST — HR types the monthly salary when no source has one. */
    public function setSalary(Request $request, LeaveTardinessDeduction $deduction)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['monthly_salary' => ['required', 'numeric', 'min:1', 'max:9999999.99']]);

        try {
            $this->tardiness->setManualSalary($deduction, (float) $data['monthly_salary']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    /** POST — post one or many drafts; each is attempted independently. */
    public function post(Request $request)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate([
            'ids'      => ['required', 'array', 'min:1'],
            'ids.*'    => ['integer', 'exists:leave_tardiness_deductions,id'],
            'override' => ['sometimes', 'boolean'],
        ]);

        $posted = 0;
        $failed = [];

        foreach (LeaveTardinessDeduction::with('user')->whereIn('id', $data['ids'])->get() as $deduction) {
            try {
                $this->tardiness->post($deduction, Auth::id(), (bool) ($data['override'] ?? false));
                $posted++;
            } catch (RuntimeException $e) {
                $failed[] = $e->getMessage();
            }
        }

        $response = back();
        if ($posted > 0) {
            $response->with('success', "Posted {$posted} deduction(s).");
        }
        if ($failed) {
            $response->with('error', implode(' | ', $failed));
        }

        return $response;
    }

    /** POST — void a posted deduction; the next draft revision opens automatically. */
    public function void(Request $request, LeaveTardinessDeduction $deduction)
    {
        $this->authorize('hr.leave.credits.manage');

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->tardiness->void($deduction, Auth::id(), $data['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Deduction voided — a new draft is ready for re-processing.');
    }
}
```

- [ ] **Step 5: Add the routes.** In `routes/web.php`, insert directly **before** these two lines:
```php
    Route::get('/leave-credits/ledger/{user}', [\App\Http\Controllers\HR\LeaveCreditAdminController::class, 'ledger'])
        ->name('leave-credits.ledger');
```
the block:
```php
    // ── Lates & Undertime deductions (HR) ─────────────────────────────────────
    Route::get('/leave-credits/tardiness', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'index'])
        ->name('leave-credits.tardiness');
    Route::post('/leave-credits/tardiness/prepare', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'prepare'])
        ->name('leave-credits.tardiness.prepare');
    Route::post('/leave-credits/tardiness/post', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'post'])
        ->name('leave-credits.tardiness.post');
    Route::patch('/leave-credits/tardiness/lines/{line}', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'updateLine'])
        ->name('leave-credits.tardiness.lines.update');
    Route::post('/leave-credits/tardiness/{deduction}/salary', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'setSalary'])
        ->name('leave-credits.tardiness.salary');
    Route::post('/leave-credits/tardiness/{deduction}/void', [\App\Http\Controllers\HR\LeaveTardinessController::class, 'void'])
        ->name('leave-credits.tardiness.void');

```

- [ ] **Step 6: Run to verify it passes**

Run: the test command with `FILTER=LeaveTardiness`
Expected: PASS for all suites (Model, Salary, Prepare, Charge, Edit, Posting, Http).

- [ ] **Step 7: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git diff --stat routes/web.php   # must show ONLY the ~14 lines added above; if other changes appear, stop and ask
git add app/Services/HR/LeaveTardinessService.php app/Http/Controllers/HR/LeaveTardinessController.php routes/web.php tests/Feature/HR/LeaveTardinessHttpTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): add the lates and undertime workbench controller and routes

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 9: The workbench page and sidebar entry

**Files:**
- Create: `resources/js/Pages/HR/Leave/Credits/Tardiness.vue`
- Modify: `resources/js/Layouts/navigation.js` (add one entry after "Service Credit Approval")

**Interfaces:**
- Consumes: the Inertia props and routes from Task 8 (`rows`, `kpis`, `month`, `firstMonth`, `divisor`; `hr.leave-credits.tardiness*` routes); `fmtDays` from `@/Composables/useLeaveLedger.js`; `TH`, `TH_END`, `TD` from `@/Composables/useTableClasses`.
- Produces: the page at `/hr/leave-credits/tardiness` plus its sidebar link (permission `hr.leave.credits.manage`).

The project has no component-test harness for pages, so this task is verified by the build plus a browser check (Step 4). Flash messages are read per page (`$page.props.flash`) — there is no global listener — and requests deliberately do **not** use `only:` (a partial reload would drop `flash`).

- [ ] **Step 1: Create the page** — `resources/js/Pages/HR/Leave/Credits/Tardiness.vue`:

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { TH, TH_END, TD } from '@/Composables/useTableClasses'
import { fmtDays } from '@/Composables/useLeaveLedger.js'
import { ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import Swal from 'sweetalert2'

const props = defineProps({
  rows:       { type: Array, default: () => [] },
  kpis:       { type: Object, default: () => ({}) },
  month:      String,
  firstMonth: String,
  divisor:    { type: Number, default: 22 },
})

const monthInput     = ref(props.month)
const selected       = ref([])
const reviewId       = ref(null)
const busy           = ref(false)
const showSalaryEdit = ref(false)
const salaryInput    = ref('')

const review     = computed(() => props.rows.find((r) => r.id === reviewId.value) ?? null)
const postable   = computed(() => props.rows.filter((r) => r.can_post))
const allChecked = computed(() => postable.value.length > 0 && postable.value.every((r) => selected.value.includes(r.id)))
const monthLabel = computed(() => new Date(`${props.month}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' }))

// After every reload keep only selections that are still postable.
watch(() => props.rows, (rows) => {
  selected.value = selected.value.filter((id) => rows.some((r) => r.id === id && r.can_post))
})

// ── Formatting ───────────────────────────────────────────────────────────────
const peso = (v) => (v === null || v === undefined
  ? '—'
  : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

const hm = (minutes) => {
  const m = Math.round(Number(minutes) || 0)
  return m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`
}

const fmtDate = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })

const sourceLabel = (r) => ({
  payroll_upload: `Payroll upload ${r.salary_source_ref}`,
  salary_grade:   `Salary grade ${r.salary_source_ref}`,
  manual:         'Entered by HR',
}[r.salary_source] ?? null)

const esc = (t) => String(t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]))

const statusColor = { draft: 'amber', posted: 'green', voided: 'slate' }

// ── Requests ─────────────────────────────────────────────────────────────────
const visit = (method, url, data = {}, options = {}) => {
  busy.value = true
  router[method](url, data, {
    preserveScroll: true,
    preserveState:  true,
    onFinish: () => { busy.value = false },
    ...options,
  })
}

const changeMonth = () => {
  router.get(route('hr.leave-credits.tardiness'), { month: monthInput.value }, { preserveState: false })
}

const prepare = () => visit('post', route('hr.leave-credits.tardiness.prepare'), { month: props.month })

const toggleAll = () => {
  selected.value = allChecked.value ? [] : postable.value.map((r) => r.id)
}

// ── Review modal ─────────────────────────────────────────────────────────────
const openReview = (row) => {
  reviewId.value       = row.id
  showSalaryEdit.value = false
  salaryInput.value    = row.monthly_salary ?? ''
}

const setCharge = (line, code) => {
  visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), { charge_to: code })
}

const toggleExclude = async (line, event) => {
  if (line.is_excluded) {
    visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), { is_excluded: false })
    return
  }

  const res = await Swal.fire({
    title: 'Exclude this day?',
    text: `${fmtDate(line.work_date)} will not be charged.`,
    input: 'text',
    inputPlaceholder: 'Reason (e.g. approved OB, work suspension)',
    showCancelButton: true,
    confirmButtonText: 'Exclude',
    reverseButtons: true,
    inputValidator: (v) => (!v || !v.trim() ? 'A reason is required.' : undefined),
  })

  if (!res.isConfirmed) {
    if (event?.target) event.target.checked = false
    return
  }

  visit('patch', route('hr.leave-credits.tardiness.lines.update', line.id), {
    is_excluded: true,
    exclusion_reason: res.value.trim(),
  })
}

const saveSalary = () => {
  visit('post', route('hr.leave-credits.tardiness.salary', review.value.id), { monthly_salary: salaryInput.value }, {
    onSuccess: () => { showSalaryEdit.value = false },
  })
}

// ── Post / void (always behind a confirmation) ───────────────────────────────
const confirmPost = async (rows) => {
  if (!rows.length) return

  const warnings    = rows.flatMap((r) => r.warnings.map((w) => `${r.user.name}: ${w.message}`))
  const hasWarnings = warnings.length > 0
  const credits     = rows.reduce((sum, r) => sum + r.charged_vl + r.charged_sl, 0)
  const lwop        = rows.reduce((sum, r) => sum + r.lwop_days, 0)
  const amount      = rows.reduce((sum, r) => sum + r.salary_deduction_amount, 0)

  const html = `
    <div style="text-align:left;font-size:14px">
      <p><b>${rows.length}</b> employee(s) · <b>${fmtDays(credits)}</b> day(s) charged to leave credits ·
         <b>${fmtDays(lwop)}</b> day(s) without pay · <b>${peso(amount)}</b> salary deduction</p>
      <p style="margin-top:8px;color:#64748b;font-size:12px">This writes to the leave-credit ledger. Posted deductions can only be voided, not edited.</p>
      ${hasWarnings ? `<ul style="margin-top:8px;color:#b45309;font-size:12px;padding-left:18px;list-style:disc">${warnings.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>` : ''}
    </div>`

  const res = await Swal.fire({
    title: hasWarnings ? 'Post with warnings?' : 'Post these deductions?',
    html,
    icon: hasWarnings ? 'warning' : 'question',
    showCancelButton: true,
    confirmButtonText: hasWarnings ? 'Post anyway' : 'Post',
    reverseButtons: true,
  })
  if (!res.isConfirmed) return

  visit('post', route('hr.leave-credits.tardiness.post'), { ids: rows.map((r) => r.id), override: hasWarnings }, {
    onSuccess: () => { selected.value = [] },
  })
}

const voidRow = async (row) => {
  const res = await Swal.fire({
    title: 'Void this deduction?',
    html: `Credits charged to <b>${esc(row.user.name)}</b> will be restored and a new draft opened for re-processing.`,
    input: 'textarea',
    inputPlaceholder: 'Reason for voiding (e.g. DTR corrected)',
    showCancelButton: true,
    confirmButtonText: 'Void',
    confirmButtonColor: '#dc2626',
    reverseButtons: true,
    inputValidator: (v) => (!v || !v.trim() ? 'A reason is required.' : undefined),
  })
  if (!res.isConfirmed) return

  visit('post', route('hr.leave-credits.tardiness.void', row.id), { reason: res.value.trim() }, {
    onSuccess: () => { reviewId.value = null },
  })
}
</script>

<template>
  <Head title="Lates & Undertime" />
  <AdminLayout title="Lates & Undertime">
    <div class="space-y-6">
      <AppPageHeader
        title="Lates & Undertime Deductions"
        subtitle="Convert each employee's DTR lates and undertime into a CSC-compliant deduction — charged to Vacation Leave credits or to salary."
      >
        <template #actions>
          <input
            type="month" v-model="monthInput" :min="firstMonth" @change="changeMonth"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          />
          <AppButton variant="secondary" :loading="busy" @click="prepare">
            {{ rows.length ? 'Refresh drafts' : 'Prepare drafts' }}
          </AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm">{{ $page.props.flash.success }}</div>
      <div v-if="$page.props.flash?.error" class="bg-danger-50 border border-danger-100 text-danger-700 rounded-lg px-4 py-3 text-sm">{{ $page.props.flash.error }}</div>

      <!-- KPIs -->
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Employees with lates</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ kpis.employees ?? 0 }}</p>
          <p class="text-xs text-slate-400">{{ kpis.posted ?? 0 }} posted · {{ kpis.drafts ?? 0 }} draft</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">CSC day equivalent</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ fmtDays(kpis.day_equivalent) }}</p>
          <p class="text-xs text-slate-400">{{ monthLabel }}</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Charged to VL</p>
          <p class="mt-1 text-2xl font-semibold text-indigo-700">{{ fmtDays(kpis.charged_vl) }}</p>
          <p class="text-xs text-slate-400">day(s) from leave credits</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Without pay</p>
          <p class="mt-1 text-2xl font-semibold text-slate-800">{{ fmtDays(kpis.lwop_days) }}</p>
          <p class="text-xs text-slate-400">{{ peso(kpis.amount) }} salary deduction</p>
        </div>
      </div>

      <AppCard :padded="false">
        <template #header>
          <div>
            <h3 class="text-sm font-semibold text-slate-700">{{ monthLabel }}</h3>
            <p class="text-xs text-slate-400 mt-0.5">Minutes are totalled for the month, then converted once with CSC Table IV. Daily rate = monthly salary ÷ {{ divisor }}.</p>
          </div>
          <AppButton :disabled="!selected.length || busy" @click="confirmPost(rows.filter((r) => selected.includes(r.id)))">
            Post selected ({{ selected.length }})
          </AppButton>
        </template>

        <AppTable :is-empty="rows.length === 0" :skeleton-cols="9" :card="false">
          <template #head>
            <tr>
              <th :class="TH"><input type="checkbox" :checked="allChecked" :disabled="!postable.length" @change="toggleAll" /></th>
              <th :class="TH">Employee</th>
              <th :class="TH">Charged to</th>
              <th :class="TH_END">Days late</th>
              <th :class="TH_END">Lates + UT</th>
              <th :class="TH_END">CSC day eq.</th>
              <th :class="TH_END">VL balance</th>
              <th :class="TH">Charge</th>
              <th :class="TH">Status</th>
              <th :class="TH_END"></th>
            </tr>
          </template>

          <tr v-for="r in rows" :key="r.id" class="hover:bg-indigo-50/40">
            <td :class="TD"><input type="checkbox" v-model="selected" :value="r.id" :disabled="!r.can_post" :title="r.block_reason ?? ''" /></td>
            <td :class="TD">
              <p class="font-medium text-slate-800">{{ r.user.name }}</p>
              <p class="text-xs text-slate-400">{{ r.user.emp_category }}</p>
            </td>
            <td :class="TD"><AppBadge :color="r.basis === 'leave_credit' ? 'indigo' : 'slate'">{{ r.basis === 'leave_credit' ? 'Leave credits' : 'Salary' }}</AppBadge></td>
            <td :class="[TD, 'text-right tabular-nums']">{{ r.days_late }}</td>
            <td :class="[TD, 'text-right tabular-nums']">
              {{ hm(r.total_minutes) }}
              <p v-if="r.excluded_minutes" class="text-xs text-slate-400">{{ hm(r.excluded_minutes) }} excluded</p>
            </td>
            <td :class="[TD, 'text-right font-mono tabular-nums']">{{ fmtDays(r.day_equivalent) }}</td>
            <td :class="[TD, 'text-right font-mono tabular-nums']">{{ r.basis === 'leave_credit' ? fmtDays(r.vl_balance) : '—' }}</td>
            <td :class="TD">
              <p v-if="r.basis === 'leave_credit'" class="text-sm">VL {{ fmtDays(r.charged_vl) }}<span v-if="r.charged_sl"> · SL {{ fmtDays(r.charged_sl) }}</span></p>
              <p v-if="r.lwop_days > 0" class="text-xs" :class="r.monthly_salary === null ? 'text-warning-700' : 'text-slate-600'">
                Without pay {{ fmtDays(r.lwop_days) }} d ·
                <template v-if="r.monthly_salary !== null">{{ peso(r.salary_deduction_amount) }}</template>
                <button v-else class="underline" @click="openReview(r)">enter salary</button>
              </p>
            </td>
            <td :class="TD">
              <AppBadge :color="statusColor[r.status]">{{ r.status }}</AppBadge>
              <ExclamationTriangleIcon v-if="r.warnings.length" class="inline h-4 w-4 ml-1 text-warning-700" :title="r.warnings.map((w) => w.message).join(' ')" />
            </td>
            <td :class="[TD, 'text-right whitespace-nowrap']">
              <AppButton size="sm" variant="secondary" @click="openReview(r)">{{ r.status === 'draft' ? 'Review' : 'View' }}</AppButton>
              <AppButton v-if="r.status === 'posted'" size="sm" variant="ghost" @click="voidRow(r)">Void</AppButton>
            </td>
          </tr>

          <template #empty>
            <EmptyState
              title="No drafts for this month yet"
              description="Choose Prepare drafts to build them from the DTR. Only employees with lates or undertime are listed."
            />
          </template>
        </AppTable>
      </AppCard>
    </div>

    <!-- Review modal -->
    <AppModal
      :show="!!review"
      :title="review ? review.user.name : ''"
      :subtitle="review ? `${monthLabel} · ${review.basis === 'leave_credit' ? 'charged to leave credits' : 'deducted from salary'}` : ''"
      size="2xl"
      @close="reviewId = null"
    >
      <div v-if="review" class="space-y-5">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
          <div><p class="text-xs text-slate-400">Lates + undertime</p><p class="font-semibold text-slate-800">{{ hm(review.total_minutes) }}</p></div>
          <div><p class="text-xs text-slate-400">CSC equivalent</p><p class="font-semibold text-slate-800">{{ fmtDays(review.day_equivalent) }} day(s)</p></div>
          <div v-if="review.basis === 'leave_credit'"><p class="text-xs text-slate-400">Charged to VL</p><p class="font-semibold text-indigo-700">{{ fmtDays(review.charged_vl) }} of {{ fmtDays(review.vl_balance) }}</p></div>
          <div><p class="text-xs text-slate-400">Without pay</p><p class="font-semibold text-slate-800">{{ fmtDays(review.lwop_days) }} d · {{ peso(review.salary_deduction_amount) }}</p></div>
        </div>

        <div v-if="review.warnings.length" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <p v-for="w in review.warnings" :key="w.code">{{ w.message }}</p>
        </div>

        <table class="w-full text-sm">
          <thead>
            <tr>
              <th :class="TH">Date</th>
              <th :class="TH_END">Late (min)</th>
              <th :class="TH_END">Undertime (min)</th>
              <th :class="TH">Charge to</th>
              <th :class="TH">Exclude</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="l in review.lines" :key="l.id" :class="l.is_excluded ? 'bg-slate-50 text-slate-400' : ''">
              <td :class="TD">{{ fmtDate(l.work_date) }}</td>
              <td :class="[TD, 'text-right tabular-nums']">{{ l.late_minutes || '—' }}</td>
              <td :class="[TD, 'text-right tabular-nums']">{{ l.undertime_minutes || '—' }}</td>
              <td :class="TD">
                <select
                  v-if="review.status === 'draft' && review.basis === 'leave_credit'"
                  :value="l.charge_to" :disabled="l.is_excluded || busy"
                  class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm"
                  @change="setCharge(l, $event.target.value)"
                >
                  <option value="VL">VL</option>
                  <option value="SL">SL (medical)</option>
                </select>
                <span v-else>{{ l.charge_to }}</span>
              </td>
              <td :class="TD">
                <label v-if="review.status === 'draft'" class="inline-flex items-center gap-2">
                  <input type="checkbox" :checked="l.is_excluded" :disabled="busy" @change="toggleExclude(l, $event)" />
                  <span class="text-xs">Exclude</span>
                </label>
                <p v-if="l.is_excluded" class="text-xs">{{ l.exclusion_reason }}</p>
              </td>
            </tr>
          </tbody>
        </table>

        <div v-if="review.status === 'draft'" class="rounded-xl border border-slate-200 p-4 space-y-2">
          <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Monthly salary</p>
          <p v-if="review.monthly_salary !== null && !showSalaryEdit" class="text-sm text-slate-700">
            {{ peso(review.monthly_salary) }} · {{ sourceLabel(review) }} · daily rate {{ peso(review.daily_rate) }} (÷ {{ divisor }})
            <button class="ml-2 text-xs text-indigo-600 hover:underline" @click="showSalaryEdit = true">Override</button>
          </p>
          <div v-else class="flex items-center gap-2">
            <input
              type="number" step="0.01" min="1" v-model="salaryInput" placeholder="Monthly salary"
              class="w-48 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
            <AppButton size="sm" :loading="busy" @click="saveSalary">Save salary</AppButton>
          </div>
          <p v-if="review.monthly_salary === null" class="text-xs text-warning-700">
            No salary found in the cashier uploads or salary grades — enter it to compute the peso deduction.
          </p>
        </div>

        <div class="flex items-center justify-between">
          <p class="text-xs text-slate-500">{{ review.block_reason ?? '' }}</p>
          <div class="flex gap-2">
            <AppButton variant="secondary" @click="reviewId = null">Close</AppButton>
            <AppButton v-if="review.status === 'draft'" :disabled="!review.can_post || busy" @click="confirmPost([review])">Post this deduction</AppButton>
          </div>
        </div>
      </div>
    </AppModal>
  </AdminLayout>
</template>
```

- [ ] **Step 2: Add the sidebar entry.** In `resources/js/Layouts/navigation.js`, directly after the "Service Credit Approval" block:
```js
      {
        label: "Service Credit Approval",
        routeName: "hr.leave-credits.service-credits",
        href: route('hr.leave-credits.service-credits'),
        icon: CheckCircleIcon,
        permissions: ["hr.leave.approve"],
      },
```
add:
```js
      {
        label: "Lates & Undertime",
        routeName: "hr.leave-credits.tardiness",
        href: route('hr.leave-credits.tardiness'),
        icon: ClockIcon,
        permissions: ["hr.leave.credits.manage"],
      },
```
(`ClockIcon` is already imported in this file — it backs "My DTR".)

- [ ] **Step 3: Build**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis && npm run build 2>&1 | tail -6
```
Expected: `✓ built in …` with no errors (the chunk-size warning is pre-existing).

- [ ] **Step 4: Browser check** (dev login is Google-only — ask the user to log in in Chrome; never forge a session). Seed a few dev rows first:

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && php artisan tinker --execute='
\$u = App\Models\User::where(\"emp_category\",\"Plantilla Non-Teaching\")->first();
foreach ([[\"2026-09-01\",100,0],[\"2026-09-02\",90,15],[\"2026-09-03\",0,40]] as [\$d,\$l,\$t]) {
  App\Models\HR\DtrRecord::updateOrCreate([\"user_id\"=>\$u->id,\"work_date\"=>\$d],[\"late_minutes\"=>\$l,\"undertime_minutes\"=>\$t,\"is_locked\"=>true]);
}
echo \$u->name;'"
```
Then in the browser open **Leave Credits → Lates & Undertime**, month 2026-09, and confirm: Prepare drafts lists that employee with **4 h 5 min → 0.510**; the review modal's exclude prompts for a reason; Post shows the confirmation with totals; posting adds a `DEDUCTION` row visible in the employee's Full Ledger; Void restores it and re-opens a draft. Remove the seeded DTR rows afterwards if they should not stay in dev.

- [ ] **Step 5: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git diff --stat resources/js/Layouts/navigation.js   # must show only the added entry
git add resources/js/Pages/HR/Leave/Credits/Tardiness.vue resources/js/Layouts/navigation.js
git commit -m "$(cat <<'EOF'
feat(hr-leave): add the lates and undertime workbench page

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 10: Employee view — "Lates & Undertime Deductions" on My Credits

> **Cut line:** this is the last piece of Phase 1. If the deadline is at risk, ship Tasks 1–9 first; this task changes nothing HR needs to process October payroll.

**Files:**
- Modify: `app/Http/Controllers/HR/LeaveApplicationController.php` (`myCredits()` — one new prop)
- Modify: `resources/js/Pages/HR/Leave/MyCredits.vue`
- Test: `tests/Feature/HR/LeaveTardinessMyCreditsTest.php`

**Interfaces:**
- Consumes: `LeaveTardinessDeduction` (Task 2).
- Produces: Inertia prop `tardiness` on `HR/Leave/MyCredits` — the signed-in employee's **posted** deductions for the selected year, newest month first: `id, year, month, basis, late_minutes, undertime_minutes, day_equivalent, charged_vl, charged_sl, lwop_days, salary_deduction_amount, posted_at`.

- [ ] **Step 1: Write the failing test** — create `tests/Feature/HR/LeaveTardinessMyCreditsTest.php`:

```php
<?php

namespace Tests\Feature\HR;

use App\Models\HR\LeaveTardinessDeduction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LeaveTardinessMyCreditsTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'hr.leave.credits.view'], ['module' => 'HR', 'description' => 'view']);
        $role = Role::create(['name' => 'My Credits '.uniqid()]);
        $role->permissions()->attach($perm);
        $user = User::factory()->create(['emp_category' => 'Plantilla Non-Teaching', 'account_type' => 'employee', 'status' => 'active']);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function deduction(User $user, array $attrs): LeaveTardinessDeduction
    {
        return LeaveTardinessDeduction::create($attrs + [
            'user_id' => $user->id, 'year' => now()->year, 'month' => 9, 'late_minutes' => 200, 'undertime_minutes' => 45,
            'day_equivalent' => 0.510, 'charged_vl' => 0.510, 'status' => 'posted', 'posted_at' => now(),
        ]);
    }

    public function test_my_credits_lists_only_my_posted_deductions_for_the_year(): void
    {
        $me    = $this->employee();
        $other = $this->employee();
        $this->deduction($me, ['month' => 8]);
        $this->deduction($me, ['month' => 9]);
        $this->deduction($me, ['month' => 10, 'status' => 'draft']);
        $this->deduction($me, ['month' => 7, 'status' => 'voided']);
        $this->deduction($me, ['month' => 6, 'year' => now()->year - 1]);
        $this->deduction($other, ['month' => 9]);

        $this->actingAs($me)->get(route('hr.leave-credits.my'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/Leave/MyCredits')
                ->has('tardiness', 2)
                ->where('tardiness.0.month', 9)
                ->where('tardiness.1.month', 8)
                ->where('tardiness.0.charged_vl', '0.510'));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: the test command with `FILTER=LeaveTardinessMyCreditsTest`
Expected: FAIL — the `tardiness` prop is missing.

- [ ] **Step 3: Controller.** Before editing run `git diff --stat app/Http/Controllers/HR/LeaveApplicationController.php` — it must be empty (otherwise stop and ask). In `myCredits()`, replace:
```php
            'isTeaching'     => $isTeaching,
            'isCos'          => $isCos,
        ]);
```
with:
```php
            'isTeaching'     => $isTeaching,
            'isCos'          => $isCos,
            'tardiness'      => \App\Models\HR\LeaveTardinessDeduction::where('user_id', $userId)
                ->where('year', $year)
                ->where('status', 'posted')
                ->orderByDesc('month')
                ->get(['id', 'year', 'month', 'basis', 'late_minutes', 'undertime_minutes', 'day_equivalent',
                       'charged_vl', 'charged_sl', 'lwop_days', 'salary_deduction_amount', 'posted_at']),
        ]);
```

- [ ] **Step 4: Vue.** In `resources/js/Pages/HR/Leave/MyCredits.vue`:

(a) Add the prop after `  isCos:          Boolean,`:
```js
  tardiness:      { type: Array, default: () => [] },
```
(b) Add helpers directly below the props block (after the closing `})` of `defineProps`):
```js
const tardyMonth = (t) => new Date(t.year, t.month - 1, 1).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' })
const tardyMinutes = (t) => {
  const m = Math.round(Number(t.late_minutes) + Number(t.undertime_minutes))
  return m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`
}
const tardyPeso = (v) => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
```
(c) Insert directly above the line `<!-- ── Service Credit Records (Teaching only) ───────────────────────────── -->`:
```vue
      <!-- ── Lates & Undertime deductions (posted by HR) ───────────────────────── -->
      <AppCard v-if="tardiness.length" :padded="false">
        <template #header>
          <div>
            <h3 class="text-sm font-semibold text-slate-700">Lates &amp; Undertime Deductions</h3>
            <p class="text-xs text-slate-400 mt-0.5">
              Monthly lates and undertime, converted with the CSC time-conversion table and charged to Vacation Leave, or deducted from salary.
            </p>
          </div>
        </template>

        <AppTable :is-empty="false" :skeleton-cols="6" :card="false">
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Month</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Lates + UT</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Day equiv.</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Charged to VL</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Without pay</th>
              <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Salary deduction</th>
            </tr>
          </template>

          <tr v-for="t in tardiness" :key="t.id" class="hover:bg-indigo-50/40">
            <td class="px-4 py-3 text-slate-700 whitespace-nowrap">{{ tardyMonth(t) }}</td>
            <td class="px-4 py-3 text-right text-slate-600">{{ tardyMinutes(t) }}</td>
            <td class="px-4 py-3 text-right font-mono text-slate-700">{{ Number(t.day_equivalent).toFixed(3) }}</td>
            <td class="px-4 py-3 text-right font-mono text-slate-700">{{ Number(t.charged_vl).toFixed(3) }}</td>
            <td class="px-4 py-3 text-right font-mono text-slate-700">{{ Number(t.lwop_days).toFixed(3) }}</td>
            <td class="px-4 py-3 text-right font-semibold text-slate-800">{{ Number(t.salary_deduction_amount) > 0 ? tardyPeso(t.salary_deduction_amount) : '—' }}</td>
          </tr>
        </AppTable>
      </AppCard>

```

- [ ] **Step 5: Run to verify it passes, then build**

Run: the test command with `FILTER=LeaveTardinessMyCreditsTest` — Expected: PASS. Then `cd /Users/junlou/bugsaymis-docker/src/bugsaymis && npm run build 2>&1 | tail -3` — Expected: `✓ built`.

- [ ] **Step 6: Commit**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis
git add app/Http/Controllers/HR/LeaveApplicationController.php resources/js/Pages/HR/Leave/MyCredits.vue tests/Feature/HR/LeaveTardinessMyCreditsTest.php
git commit -m "$(cat <<'EOF'
feat(hr-leave): show posted lates and undertime deductions on My Credits

Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016dWmeHR9xyFpc3KwMe6AUf
EOF
)"
```

---

### Task 11: Verification and hand-off

**Files:** none new (memory update outside the repo).

- [ ] **Step 1: Run every affected suite**

Run the test command once per filter: `LeaveTardiness` (all seven Phase 1 classes), `CscTimeConversionTest`, `LeaveEntitlement`, `LeaveCreditLedgerTest`, `LeaveCreditAdminEntitlementTest`, `LeaveApprovalWorkflowTest`, `LeaveCancellationTest`, `LeaveApplicationPrintTest`, `CleanupCosLeaveCreditsTest`.
Expected: all PASS. (If `LeaveCreditAdminEntitlementTest` fails, check whether the other session's uncommitted edits to it are the cause before touching anything.)

- [ ] **Step 2: Lint the new PHP and run the full build**

```bash
cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && for f in app/Support/HR/CscTimeConversion.php app/Services/HR/EmployeeMonthlySalaryResolver.php app/Services/HR/LeaveTardinessService.php app/Http/Controllers/HR/LeaveTardinessController.php app/Models/HR/LeaveTardinessDeduction.php app/Models/HR/LeaveTardinessDeductionLine.php config/leave_tardiness.php database/migrations/2026_09_22_000001_create_leave_tardiness_deductions_tables.php; do php -l \$f; done"
cd src/bugsaymis && npm run build 2>&1 | tail -3
```
Expected: `No syntax errors detected` ×8; `✓ built`.

- [ ] **Step 3: Run the full PHP suite in the background** and compare with the known baseline (70 pre-existing failures in ClassRecord, FacultyLoading, PPMP, Auth, Profile, StudentIndex and `DtrPennedReviewAndHazardReportTest`): no new failing class may appear.

- [ ] **Step 4: Update memory** — in `project_leave_credits_module.md`, replace the "Next (planned, not built)" bullet with the shipped/committed status of Phase 1 (branch, commits, not deployed), the routes (`hr.leave-credits.tardiness*`), the new tables (`leave_tardiness_deductions`, `leave_tardiness_deduction_lines`), the config key `LEAVE_TARDINESS_FIRST_MONTH`, and that Phase 2 (summary PDF/Excel, MC 23 watchlist, notification) remains.

- [ ] **Step 5: Report to the user and stop.** Summarise the branch, commits and test results, and state plainly: nothing is merged, pushed or deployed. Remind them of the runbook, which needs their go at each step:
  1. Merge `feat/lates-undertime-workbench` to `main` (fast-forward) and push — the deploy workflow's pre-deploy task runs the additive migration.
  2. Verify the rollout (ECS `COMPLETED`, tasks on the new image) — a green GitHub run is not enough.
  3. Sanity-check in prod with HR: Prepare drafts for **2026-09** and compare 2–3 employees' **Lates + UT** against their printed DTR TOTAL row, and spot-check that `basic_salary` from the cashier upload is the gross monthly rate (not net of LAWOP).
  4. Do not regenerate `resources/js/ziggy.js` (the runtime uses `@routes`; a regeneration would add an unrelated, large diff).
