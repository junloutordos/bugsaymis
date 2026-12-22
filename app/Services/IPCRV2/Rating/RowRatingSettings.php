<?php

namespace App\Services\IPCRV2\Rating;

use App\Services\SystemSettings;

/** The switches HR controls for row raters. */
class RowRatingSettings
{
    public const GROUP = 'ipcr';

    public const KEYS = [
        'ipcr.row_raters_enabled',
        'ipcr.require_all_rows_rated',
        'ipcr.allow_not_applicable',
        'ipcr.rating_reminder_days',
    ];

    public function __construct(private SystemSettings $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('ipcr.row_raters_enabled');
    }

    public function requireAllRows(): bool
    {
        return (bool) $this->settings->get('ipcr.require_all_rows_rated');
    }

    public function allowNa(): bool
    {
        return (bool) $this->settings->get('ipcr.allow_not_applicable');
    }

    /** 0 turns automatic reminders off. */
    public function reminderDays(): int
    {
        return (int) $this->settings->get('ipcr.rating_reminder_days');
    }
}
