<?php

return [
    // A recording with no chunk for this long is treated as abandoned (tab closed / crash).
    'stale_minutes' => 10,
    'audio_retention_days_after_approval' => 90,
    'audio_retention_days_unapproved' => 30,
];
