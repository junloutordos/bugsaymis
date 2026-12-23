<?php

namespace App\Models\IPCRV2;

use App\Models\EmployeeFunction;
use Illuminate\Database\Eloquent\Model;

/**
 * Added by a migration that builds its columns in a loop, which static analysis cannot read:
 * @property \Illuminate\Support\Carbon|null $na_confirmed_at
 * @property int|null $na_requested_by
 * @property \Illuminate\Support\Carbon|null $rated_at
 */
class IpcrV2SupportItem extends Model
{
    use \App\Models\IPCRV2\Concerns\ResetsRatingWhenEntriesChange;

    protected $table = 'ipcr_v2_support_items';

    protected $fillable = [
        'work_distribution_plan_id', 'rater_id', 'rater_reason', 'rated_by_id', 'rated_at',
        'plan_na_columns', 'na_columns', 'na_columns_by_id', 'na_reason', 'na_requested_by', 'na_confirmed_by', 'na_confirmed_at',
        'ipcr_v2_id', 'employee_function_id', 'label', 'output_outcome', 'weight_percent', 'success_indicator', 'target',
        'actual_accomplishment', 'mov_link',
        'quality_rating', 'efficiency_rating', 'timeliness_rating', 'row_average', 'remarks',
        'chair_remarks', 'chair_rated_by', 'chair_rated_at',
        'self_quality_rating', 'self_efficiency_rating', 'self_timeliness_rating', 'self_row_average',
    ];

    protected $casts = [
        'plan_na_columns' => 'array',
        'na_columns' => 'array',
        'rated_at' => 'datetime',
        'na_confirmed_at' => 'datetime',
        'weight_percent' => 'decimal:2',
        'row_average' => 'decimal:2',
        'self_row_average' => 'decimal:2',
        'chair_rated_at' => 'datetime',
    ];

    public function ipcr(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(IpcrV2Record::class, 'ipcr_v2_id');
    }

    public function milestones()
    {
        return $this->hasMany(IpcrV2Milestone::class, 'ipcr_v2_support_item_id')->orderBy('sort_order')->orderBy('due_date');
    }

    public function employeeFunction()
    {
        return $this->belongsTo(EmployeeFunction::class);
    }
}
