<?php

return [
    // First month the MIS computes payroll; earlier months stay in Accounting's Excel.
    'go_live' => env('PAYROLL_GO_LIVE', '2026-11'),

    'fund_cluster' => '01101101',

    'pera'    => 2000,
    'divisor' => 22,          // LWOP / PERA daily-rate divisor

    'gsis_rate'    => 0.09,   // GSIS RLIP employee share
    'phic_rate'    => 0.025,  // PhilHealth employee share
    'phic_floor'   => 10000,
    'phic_ceiling' => 100000,
    'pagibig_ee'   => 200,

    // Flag a line when its net changes by more than this fraction vs last month.
    'flag_change_threshold' => 0.15,
];
