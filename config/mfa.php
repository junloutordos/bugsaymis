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

    // Unlisted YouTube tutorial shown on the setup guide and in reminder emails. Set MFA_VIDEO_URL to change it; blank hides it.
    'video_url' => env('MFA_VIDEO_URL', 'https://youtu.be/gvLjbx1CBjc') ?: null,

    /*
    | Passkeys (WebAuthn) as an additional second factor. Off by default: with the flag off every passkey
    | route answers 404 and no passkey UI is shown.
    */
    'passkeys' => [
        'enabled' => (bool) env('MFA_PASSKEYS_ENABLED', false),

        // Relying-party id: the host the passkey is bound to. Defaults to the host of APP_URL.
        'rp_id' => env('MFA_PASSKEY_RP_ID') ?: parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST),

        // Origins a browser may report. Defaults to APP_URL exactly. Comma list in MFA_PASSKEY_ORIGINS.
        'origins' => env('MFA_PASSKEY_ORIGINS')
            ? array_values(array_filter(array_map('trim', explode(',', (string) env('MFA_PASSKEY_ORIGINS')))))
            : [rtrim((string) env('APP_URL', 'http://localhost'), '/')],

        // Roles that must register a passkey after normal verification. Empty = nobody (default).
        // Set without a deploy via MFA_PASSKEY_REQUIRED_ROLES="Administrator,HR" (comma-separated role names).
        'required_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('MFA_PASSKEY_REQUIRED_ROLES', ''))))),

        // Reserved: later, only accept device-bound (non-synced) passkeys for required roles.
        'require_device_bound' => false,

        'challenge_ttl_seconds' => 300,
        'timeout_ms' => 60000,
    ],
];
