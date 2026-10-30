<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A standard Core/Support function for Non-Teaching personnel (the counterpart of Designations for
 * Teaching staff). Applied by FunctionCatalogService, which copies it into employee_functions rows.
 */
class EmployeeFunctionCatalog extends Model
{
    protected $table = 'employee_function_catalog';

    public const NON_TEACHING_CATEGORIES = ['Plantilla Non-Teaching', 'COS Non Teaching'];

    protected $fillable = [
        'function_type', 'label', 'output_outcome', 'default_weight_percent',
        'positions', 'office_ids', 'division_ids', 'emp_categories', 'is_active', 'created_by',
    ];

    protected $casts = [
        'default_weight_percent' => 'decimal:2',
        'positions' => 'array',
        'office_ids' => 'array',
        'division_ids' => 'array',
        'emp_categories' => 'array',
        'is_active' => 'boolean',
    ];

    public function plans()
    {
        return $this->belongsToMany(WorkDistributionPlan::class, 'employee_function_catalog_plan', 'employee_function_catalog_id', 'work_distribution_plan_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
