<?php

/*
 * System Settings definitions. Each entry drives the store (App\Services\SystemSettings)
 * and request validation. 'default_config' names a config() key resolved at read time
 * (config files must stay closure-free for config:cache). 'item_rules' validates array elements.
 */
return [
    'settings' => [
        'maintenance.enabled' => [
            'group' => 'maintenance', 'type' => 'bool', 'default' => false,
            'rules' => ['required', 'boolean'], 'label' => 'Maintenance mode enabled',
        ],
        'maintenance.message' => [
            'group' => 'maintenance', 'type' => 'string',
            'default' => 'The system is undergoing scheduled maintenance. Please check back shortly.',
            'rules' => ['required', 'string', 'max:500'], 'label' => 'Maintenance message',
        ],
        'maintenance.ends_at' => [
            'group' => 'maintenance', 'type' => 'datetime', 'default' => null,
            'rules' => ['nullable', 'date'], 'label' => 'Maintenance ends at',
        ],
        'maintenance.starts_at' => [
            'group' => 'maintenance', 'type' => 'datetime', 'default' => null,
            'rules' => ['nullable', 'date'], 'label' => 'Maintenance starts at',
        ],
        'maintenance.bypass_user_ids' => [
            'group' => 'maintenance', 'type' => 'array', 'default' => [],
            'rules' => ['array'], 'item_rules' => ['integer', 'min:1'], 'item_cast' => 'int', 'label' => 'Users who bypass maintenance',
        ],
        'maintenance.bypass_ips' => [
            'group' => 'maintenance', 'type' => 'array', 'default' => [],
            'rules' => ['array'], 'item_rules' => ['ip_or_cidr'], 'item_cast' => 'trim', 'label' => 'IP addresses that bypass maintenance',
        ],
        'banner.text' => [
            'group' => 'banner', 'type' => 'string', 'default' => null,
            'rules' => ['nullable', 'string', 'max:500'], 'label' => 'Banner text',
        ],
        'banner.level' => [
            'group' => 'banner', 'type' => 'string', 'default' => 'info',
            'rules' => ['required', 'in:info,warning,critical'], 'label' => 'Banner level',
        ],
        'banner.expires_at' => [
            'group' => 'banner', 'type' => 'datetime', 'default' => null,
            'rules' => ['nullable', 'date'], 'label' => 'Banner expires at',
        ],
        'holiday.enabled' => [
            'group' => 'holiday', 'type' => 'bool', 'default' => false,
            'rules' => ['required', 'boolean'], 'label' => 'Holiday break on',
        ],
        'holiday.starts_at' => [
            'group' => 'holiday', 'type' => 'datetime', 'default' => null,
            'rules' => ['nullable', 'date'], 'label' => 'Holiday break starts at',
        ],
        'holiday.ends_at' => [
            'group' => 'holiday', 'type' => 'datetime', 'default' => '2026-12-28T00:00:00+08:00',
            'rules' => ['required', 'date'], 'label' => 'Atlas opens again at',
        ],
        'holiday.message' => [
            'group' => 'holiday', 'type' => 'string',
            'default' => 'It’s time to pause from work and enjoy the season with your family.',
            'rules' => ['required', 'string', 'max:200'], 'label' => 'Holiday message',
        ],
        'holiday.bypass_user_ids' => [
            'group' => 'holiday', 'type' => 'array', 'default' => [],
            'rules' => ['array'], 'item_rules' => ['integer', 'min:1'], 'item_cast' => 'int', 'label' => 'Users who can continue to Atlas',
        ],
        'security.session_lifetime_minutes' => [
            'group' => 'security', 'type' => 'int', 'default' => 120, 'default_config' => 'session.lifetime',
            'rules' => ['required', 'integer', 'min:15', 'max:1440'], 'label' => 'Session lifetime (minutes)',
        ],
        'security.idle_timeout_minutes' => [
            'group' => 'security', 'type' => 'int', 'default' => null,
            'rules' => ['nullable', 'integer', 'min:5', 'max:480'], 'label' => 'Idle timeout (minutes)',
        ],
        // Kill switch for Atlas Digests (Newsletter Studio). Not in SystemSettingsController::GROUPS on purpose: it has its own control.
        'digests.paused' => [
            'group' => 'digests', 'type' => 'bool', 'default' => false,
            'rules' => ['required', 'boolean'], 'label' => 'Digests paused',
        ],
        // IPCR row raters. Like digests, these have their own control (the Rating Chain screen).
        'ipcr.row_raters_enabled' => [
            'group' => 'ipcr', 'type' => 'bool', 'default' => false,
            'rules' => ['required', 'boolean'], 'label' => 'Each IPCR row is rated by its own rater',
        ],
        'ipcr.require_all_rows_rated' => [
            'group' => 'ipcr', 'type' => 'bool', 'default' => true,
            'rules' => ['required', 'boolean'], 'label' => 'Every row must be rated before Submit to PMT',
        ],
        'ipcr.allow_not_applicable' => [
            'group' => 'ipcr', 'type' => 'bool', 'default' => true,
            'rules' => ['required', 'boolean'], 'label' => 'Raters may mark not applicable',
        ],
        'ipcr.rating_reminder_days' => [
            'group' => 'ipcr', 'type' => 'int', 'default' => 3,
            'rules' => ['required', 'integer', 'min:0', 'max:30'], 'label' => 'Days between rater reminders',
        ],
        'notifications.email_enabled' => [
            'group' => 'notifications', 'type' => 'bool', 'default' => true,
            'rules' => ['required', 'boolean'], 'label' => 'Email notifications enabled',
        ],
        'notifications.error_alerts' => [
            'group' => 'notifications', 'type' => 'bool', 'default' => false,
            'rules' => ['required', 'boolean'], 'label' => 'Email MIS about production errors',
        ],
    ],
];
