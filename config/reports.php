<?php

// Every report available in the Report Center. One class per report.
// Add a class here and it appears in the catalog for viewers with its category permission.
return [
    'definitions' => [
        \App\Services\Reports\Definitions\Hr\EmployeeHeadcountReport::class,
        \App\Services\Reports\Definitions\Hr\DemographicsReport::class,
        \App\Services\Reports\Definitions\Hr\NewAppointmentsReport::class,
        \App\Services\Reports\Definitions\Hr\BirthdaysRetirementReport::class,
    ],
];
