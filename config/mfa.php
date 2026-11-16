<?php

return [
    // Days a "trust this device" cookie stays valid.
    'trust_days' => 30,

    // A step-up (sensitive action) check stays fresh this long.
    'step_up_minutes' => 10,

    // Failed code attempts allowed per user inside the lockout window.
    'lockout_attempts' => 5,
    'lockout_minutes' => 5,

    // Default length of an admin-granted exemption when no end date is given.
    'exemption_default_days' => 90,

    // Roles that may never be exempted from MFA (checked server-side).
    'non_exemptible_roles' => ['Administrator', 'HR', 'Payroll Officer', 'OCD'],

    'issuer' => 'Atlas PSHS-CRC',
];
