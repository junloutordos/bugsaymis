<?php

namespace App\Services\Reports;

final class ReportCategory
{
    public const HR = 'hr';
    public const ATTENDANCE = 'attendance';
    public const LEAVE = 'leave';
    public const PAYROLL = 'payroll';

    public static function all(): array
    {
        return [
            self::HR         => ['label' => 'HR & Workforce',    'permission' => 'reports.hr'],
            self::ATTENDANCE => ['label' => 'Attendance & DTR',  'permission' => 'reports.attendance'],
            self::LEAVE      => ['label' => 'Leave',             'permission' => 'reports.leave'],
            self::PAYROLL    => ['label' => 'Payroll & Finance', 'permission' => 'reports.payroll'],
        ];
    }
}
