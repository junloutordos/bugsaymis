<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A standard Core/Support function for Non-Teaching personnel (the counterpart of Designations for
 * Teaching staff), or a Support function that applies to Teaching personnel too (`applies_to`).
 * Applied by FunctionCatalogService, which copies it into employee_functions rows.
 */
class EmployeeFunctionCatalog extends Model
{
    protected $table = 'employee_function_catalog';

    public const NON_TEACHING_CATEGORIES = ['Plantilla Non-Teaching', 'COS Non Teaching'];
    public const TEACHING_CATEGORIES = ['Plantilla Teaching', 'COS Teaching'];

    public const APPLIES_NON_TEACHING = 'non_teaching';
    public const APPLIES_TEACHING = 'teaching';
    public const APPLIES_BOTH = 'both';
    public const APPLIES_TO = [self::APPLIES_NON_TEACHING, self::APPLIES_TEACHING, self::APPLIES_BOTH];

    protected $fillable = [
        'function_type', 'label', 'output_outcome', 'default_weight_percent',
        'positions', 'office_ids', 'division_ids', 'emp_categories', 'applies_to', 'is_active', 'created_by',
    ];

    /** Employee categories an entry can target for the given applies_to value. */
    public static function categoriesFor(?string $appliesTo): array
    {
        return match ($appliesTo) {
            self::APPLIES_TEACHING => self::TEACHING_CATEGORIES,
            self::APPLIES_BOTH => array_merge(self::NON_TEACHING_CATEGORIES, self::TEACHING_CATEGORIES),
            default => self::NON_TEACHING_CATEGORIES,
        };
    }

    /**
     * Core functions are Non-Teaching only: Teaching staff get their Core functions from Designations and
     * Faculty Loading. Only Support entries can reach Teaching personnel.
     */
    public function effectiveAppliesTo(): string
    {
        if ($this->function_type === 'core' || ! in_array($this->applies_to, self::APPLIES_TO, true)) {
            return self::APPLIES_NON_TEACHING;
        }

        return $this->applies_to;
    }

    public function reachesTeaching(): bool
    {
        return $this->effectiveAppliesTo() !== self::APPLIES_NON_TEACHING;
    }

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
