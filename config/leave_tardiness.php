<?php

return [
    // First month HR processes through the Lates & Undertime workbench. Earlier months were
    // deducted by hand as ADJUSTMENTs, so preparing them would double-deduct.
    'first_month' => env('LEAVE_TARDINESS_FIRST_MONTH', '2026-09'),

    // Government LWOP daily rate = monthly salary / 22 working days.
    'daily_rate_divisor' => 22,
];
