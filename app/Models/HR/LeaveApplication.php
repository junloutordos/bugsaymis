<?php

namespace App\Models\HR;

use App\Models\User;
use App\Traits\HasApprovalSnapshots;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class LeaveApplication extends Model
{
    use SoftDeletes, HasApprovalSnapshots, HasFactory;

    protected $table = 'leave_applications';

    public const STALE_MESSAGE = 'This application was edited, please review it again.';

    protected $fillable = [
        'control_no',
        'user_id',
        'leave_type_id',
        'date_from',
        'date_to',
        'dates',
        'original_dates',
        'days_applied',
        'original_days_applied',
        'leave_details',
        'leave_details_specify',
        'reason',
        'reason_codes',
        'supporting_document',
        'status',
        'filing_flag',
        'emergency_declared',
        'revision',
        'edited_at',
        // Stage 1 — HR Officer (certifies leave credits)
        'hr_officer_id',
        'hr_officer_action',
        'hr_officer_at',
        'hr_officer_remarks',
        // Stage 2 — Academic Unit Head (recommends, CID teaching faculty only)
        'auh_id',
        'auh_action',
        'auh_at',
        'auh_remarks',
        // Stage 3 — Division Chief (recommends)
        'division_chief_id',
        'division_chief_action',
        'division_chief_at',
        'division_chief_remarks',
        // Stage 4 — Campus Director (final approval)
        'approved_by',
        'approval_action',
        'approved_at',
        'approval_remarks',
        'days_deducted',
        'is_without_pay',
        'source',
        // Cancellation — owner requests, Division Chief decides (or Administrator/
        // HR with hr.leave.cancel.force bypasses approval entirely)
        'cancellation_requested_by',
        'cancellation_requested_at',
        'cancellation_reason',
        'cancellation_status',
        'cancellation_dates',
        'cancellation_decided_by',
        'cancellation_decided_at',
        'cancellation_decision_remarks',
    ];

    protected $casts = [
        'date_from'                 => 'date:Y-m-d',
        'date_to'                   => 'date:Y-m-d',
        'dates'                     => 'array',
        'original_dates'            => 'array',
        'cancellation_dates'        => 'array',
        'original_days_applied'     => 'decimal:2',
        'days_applied'              => 'decimal:2',
        'days_deducted'             => 'decimal:2',
        'is_without_pay'            => 'boolean',
        'filed_at'                  => 'datetime',
        'hr_officer_at'             => 'datetime',
        'auh_at'                    => 'datetime',
        'division_chief_at'         => 'datetime',
        'approved_at'               => 'datetime',
        'emergency_declared'        => 'boolean',
        'reason_codes'              => 'array',
        'revision'                  => 'integer',
        'edited_at'                 => 'datetime',
        'cancellation_requested_at' => 'datetime',
        'cancellation_decided_at'   => 'datetime',
    ];

    protected $appends = ['is_auto_approved', 'filing_label', 'decline'];

    /** What approvers should see: a declared emergency, or a filing inside the notice period or after the date. */
    public function getFilingLabelAttribute(): ?string
    {
        $flag = $this->attributes['filing_flag'] ?? null;

        if (! empty($this->attributes['emergency_declared'])) {
            return 'Emergency — filed '.match ($flag) {
                'late'         => 'after the first leave date',
                'short_notice' => 'inside the notice period',
                default        => 'on the day of the leave',
            };
        }

        return match ($flag) {
            'late'         => 'Late filing — filed after the first leave date',
            'short_notice' => 'Short notice — filed inside the notice period',
            default        => null,
        };
    }

    /**
     * True when the applicant is recorded as their own final approver. Nobody can
     * approve their own leave (LeaveApplicationController::approve() blocks it), so
     * this only happens for the Head of Agency's automatic approval.
     */
    public function getIsAutoApprovedAttribute(): bool
    {
        $approvedBy = $this->attributes['approved_by'] ?? null;

        return $approvedBy !== null
            && (int) $approvedBy === (int) ($this->attributes['user_id'] ?? 0)
            && ($this->attributes['status'] ?? null) !== 'rejected';
    }

    /** Stage columns in workflow order: [label, action column, actor id column, time column, remarks column]. */
    private const STAGE_COLUMNS = [
        'hr_officer'         => ['HR Officer', 'hr_officer_action', 'hr_officer_id', 'hr_officer_at', 'hr_officer_remarks'],
        'academic_unit_head' => ['Academic Unit Head', 'auh_action', 'auh_id', 'auh_at', 'auh_remarks'],
        'division_chief'     => ['Division Chief', 'division_chief_action', 'division_chief_id', 'division_chief_at', 'division_chief_remarks'],
        'campus_director'    => ['Campus Director', 'approval_action', 'approved_by', 'approved_at', 'approval_remarks'],
    ];

    /** Who declined this application and why: null unless it is rejected. `reason` is null for a decline recorded without one. */
    public function getDeclineAttribute(): ?array
    {
        if (($this->attributes['status'] ?? null) !== 'rejected') {
            return null;
        }

        foreach (self::STAGE_COLUMNS as $stage => [$label, $action, $actor, $at, $remarks]) {
            if (($this->attributes[$action] ?? null) === 'rejected') {
                return [
                    'stage'    => $stage,
                    'label'    => $label,
                    'actor_id' => $this->attributes[$actor] ?? null,
                    'at'       => $this->{$at}?->toISOString(),
                    'reason'   => filled($this->attributes[$remarks] ?? null) ? trim($this->attributes[$remarks]) : null,
                ];
            }
        }

        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recalls(): HasMany
    {
        return $this->hasMany(LeaveRecall::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** Stage 1: HR Officer who certified the leave credits */
    public function hrOfficer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_officer_id');
    }

    /** Stage 2: Academic Unit Head who recommended (CID teaching faculty only) */
    public function academicUnitHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auh_id');
    }

    /** Stage 3: Division Chief who recommended */
    public function divisionChief(): BelongsTo
    {
        return $this->belongsTo(User::class, 'division_chief_id');
    }

    /** Stage 4: Campus Director who gave final approval */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function cancellationRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_requested_by');
    }

    public function cancellationDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancellation_decided_by');
    }

    /** Dates dropped from this leave through approved partial cancellations, newest first. */
    public function partialCancellations(): HasMany
    {
        return $this->hasMany(LeavePartialCancellation::class)->latest('decided_at')->latest('id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /** The owner may correct a filing until HR certifies it. Permission is checked by the controller. */
    public function isEditableBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id
            && $this->status === 'pending'
            && $this->hr_officer_id === null
            && $this->cancellation_status !== 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * The actual days on leave. `date_from`/`date_to` only bound the filing —
     * a non-contiguous filing (e.g. Sep 1, Nov 3, Dec 1) must not be read as
     * every day in between. Legacy rows without `dates` fall back to the range.
     *
     * @return string[] Y-m-d, sorted
     */
    public function leaveDates(): array
    {
        if (! empty($this->dates)) {
            return collect((array) $this->dates)
                ->map(fn ($d) => Carbon::parse($d)->toDateString())
                ->unique()->sort()->values()->all();
        }

        if (! $this->date_from || ! $this->date_to) {
            return [];
        }

        return collect(CarbonPeriod::create(Carbon::parse($this->date_from), Carbon::parse($this->date_to)))
            ->map(fn (Carbon $d) => $d->toDateString())
            ->all();
    }

    public function coversDate(string $date): bool
    {
        return in_array(Carbon::parse($date)->toDateString(), $this->leaveDates(), true);
    }

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->control_no)) {
                $year  = now()->year;
                $count = static::whereYear('filed_at', $year)->count() + 1;
                $model->control_no = sprintf('LVE-%d-%05d', $year, $count);
            }
        });
    }
}
