<?php

namespace App\Models\HomeroomAttendance;

use Illuminate\Database\Eloquent\Model;

class AttendanceSetting extends Model
{
    protected $table = 'homeroom_attendance_settings';

    protected $fillable = [
        'setting_key',
        'value',
        'updated_by',
    ];

    protected $casts = [
        'value' => 'array',
    ];

    public const DEDUCTION_POINTS_KEY = 'deduction_points';

    /** CIM 7.0 defaults — used whenever no row exists for the key. */
    public const DEDUCTION_POINTS_DEFAULT = [
        'tardy'   => 0.2,
        'cutting' => 0.5,
        'absence' => 1.0,
    ];

    public const COMPLIANCE_REMINDERS_KEY = 'compliance_reminders';

    /** Daily 5:00 PM subject-teacher reminder behaviour (the run time itself is fixed in routes/console.php). */
    public const COMPLIANCE_REMINDERS_DEFAULT = [
        'enabled'         => true,
        'min_missing'     => 1,   // missing class meetings a teacher needs before the first reminder
        'escalation_days' => 3,   // consecutive school days missing before the adviser/coordinator is told
    ];

    public static function complianceReminders(): array
    {
        $setting = static::where('setting_key', self::COMPLIANCE_REMINDERS_KEY)->first();

        return $setting ? array_merge(self::COMPLIANCE_REMINDERS_DEFAULT, $setting->value) : self::COMPLIANCE_REMINDERS_DEFAULT;
    }

    /** Current deduction points, falling back to the CIM 7.0 defaults. */
    public static function deductionPoints(): array
    {
        $setting = static::where('setting_key', self::DEDUCTION_POINTS_KEY)->first();

        return $setting ? array_merge(self::DEDUCTION_POINTS_DEFAULT, $setting->value) : self::DEDUCTION_POINTS_DEFAULT;
    }
}
