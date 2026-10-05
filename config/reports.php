<?php

// Every report available in the Report Center. One class per report.
// Add a class here and it appears in the catalog for viewers with its category permission.
return [
    'definitions' => [
        \App\Services\Reports\Definitions\Hr\EmployeeHeadcountReport::class,
        \App\Services\Reports\Definitions\Hr\DemographicsReport::class,
        \App\Services\Reports\Definitions\Hr\NewAppointmentsReport::class,
        \App\Services\Reports\Definitions\Hr\BirthdaysRetirementReport::class,
        \App\Services\Reports\Definitions\Attendance\DtrSummaryReport::class,
        \App\Services\Reports\Definitions\Attendance\TardinessRankingReport::class,
        \App\Services\Reports\Definitions\Attendance\AbsencesReport::class,
        \App\Services\Reports\Definitions\Attendance\OvertimeReport::class,
        \App\Services\Reports\Definitions\Attendance\WfhComplianceReport::class,
        \App\Services\Reports\Definitions\Leave\LeaveSummaryReport::class,
        \App\Services\Reports\Definitions\Leave\LeaveBalancesReport::class,
        \App\Services\Reports\Definitions\Leave\LeaveTurnaroundReport::class,
        \App\Services\Reports\Definitions\Payroll\PayrollCostByDivisionReport::class,
        \App\Services\Reports\Definitions\Payroll\DeductionsSummaryReport::class,
    ],
];
