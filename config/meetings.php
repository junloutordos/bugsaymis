<?php

return [
    // A recording with no chunk for this long is treated as abandoned (tab closed / crash).
    'stale_minutes' => 10,
    'audio_retention_days_after_approval' => 90,
    'audio_retention_days_unapproved' => 30,

    // Cost controls (see docs/superpowers/specs/2026-10-01-meeting-cost-controls-design.md).
    'hard_max_minutes' => 240,            // Amazon Transcribe rejects audio longer than 4 hours
    'silence_max_volume_db' => -50,       // a recording whose loudest moment is quieter than this is treated as silent
    'idle_grace_minutes' => 2,            // time to answer "Still recording?" before the recorder stops itself
    'usd_per_minute' => 0.024,            // AWS Transcribe standard batch, for the usage estimate only
    'php_per_usd' => 58,
];
