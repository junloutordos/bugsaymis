<?php

namespace App\Models\IPCRV2;

use App\Models\EmployeeFunction;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\Rating\RowScoring;
use Illuminate\Database\Eloquent\Model;

/**
 * Added by a migration that builds its columns in a loop, which static analysis cannot read:
 * @property \Illuminate\Support\Carbon|null $na_confirmed_at
 * @property int|null $na_requested_by
 * @property \Illuminate\Support\Carbon|null $rated_at
 */
class IpcrV2CoreItem extends Model
{
    use \App\Models\IPCRV2\Concerns\ResetsRatingWhenEntriesChange;

    protected $table = 'ipcr_v2_core_items';

    protected $fillable = [
        'work_distribution_plan_id', 'rater_id', 'rater_reason', 'rated_by_id', 'rated_at',
        'plan_na_columns', 'na_columns', 'na_columns_by_id', 'na_reason', 'na_requested_by', 'na_confirmed_by', 'na_confirmed_at',
        'ipcr_v2_id', 'employee_function_id', 'label', 'output_outcome', 'weight_percent', 'success_indicator',
        'target', 'actual_accomplishment', 'mov_link',
        'student_feedback_rating', 'supervisor_feedback_rating',
        'im_development_rating', 'quality_rating', 'student_eval_q', 'efficiency_rating',
        'timeliness_rating', 'row_average', 'remarks',
        'self_quality_rating', 'self_efficiency_rating', 'self_student_feedback_rating',
        'self_supervisor_feedback_rating', 'self_im_development_rating',
        'self_timeliness_rating', 'self_row_average',
    ];

    protected $appends = ['student_eval_row'];

    protected $casts = [
        'plan_na_columns' => 'array',
        'na_columns' => 'array',
        'rated_at' => 'datetime',
        'na_confirmed_at' => 'datetime',
        'weight_percent' => 'decimal:2',
        'row_average' => 'decimal:2',
        'student_eval_q' => 'decimal:2',
        'self_row_average' => 'decimal:2',
    ];

    public function ipcr(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function milestones()
    {
        return $this->hasMany(IpcrV2Milestone::class, 'ipcr_v2_core_item_id')->orderBy('sort_order')->orderBy('due_date');
    }

    public function employeeFunction()
    {
        return $this->belongsTo(EmployeeFunction::class);
    }

    /** True for the "…Tool by Students" row, whose Quality rating comes from the CID student evaluation. */
    public function getStudentEvalRowAttribute(): bool
    {
        return app(IpcrV2StudentEvalService::class)->isStudentEvalRow($this);
    }

    /** On the by-Students row Q is the (visible, finalized) student evaluation, never a typed value. */
    public function getQualityRatingAttribute($value)
    {
        $service = app(IpcrV2StudentEvalService::class);
        if (! $service->isStudentEvalRow($this)) {
            return $value;
        }
        if ($this->ipcr?->usesRowRaters() && ! in_array('quality', app(RowScoring::class)->applicable($this), true)) {
            return null;
        }

        return $service->resolve($this);
    }

    public function getRowAverageAttribute($value)
    {
        if (! app(IpcrV2StudentEvalService::class)->isStudentEvalRow($this)) {
            return $value;
        }
        if ($this->ipcr?->usesRowRaters()) {
            return $this->na_confirmed_at ? null : app(RowScoring::class)->average($this);
        }
        $parts = [$this->quality_rating, $this->attributes['efficiency_rating'] ?? null, $this->attributes['timeliness_rating'] ?? null];

        return in_array(null, $parts, true) ? null : round(array_sum($parts) / 3, 2);
    }
}
