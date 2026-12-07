<?php

/*
| Atlas Digests — staff summary emails (daily … annual).
| Block classes are registered here; digest types (which blocks, cadence, rollout) live in the database.
*/
return [
    // While a type's rollout_mode is `owner_only`, only this account receives it.
    'owner_email' => env('DIGEST_OWNER_EMAIL'),

    // Seconds between queued sends, to stay gentle on the SES relay.
    'stagger_seconds' => (int) env('DIGEST_STAGGER_SECONDS', 1),

    // Email the owner when more than this share of an edition's sends fail.
    'fail_alert_ratio' => 0.05,

    // key => class implementing App\Services\Digest\Blocks\DigestBlock.
    'blocks' => [
        'approvals' => \App\Services\Digest\Blocks\ApprovalsBlock::class,
        'announcements' => \App\Services\Digest\Blocks\AnnouncementsBlock::class,
        'calendar' => \App\Services\Digest\Blocks\CalendarBlock::class,
        'my_work' => \App\Services\Digest\Blocks\MyWorkBlock::class,
        'hr_snapshot' => \App\Services\Digest\Blocks\HrSnapshotBlock::class,
        'campus_snapshot' => \App\Services\Digest\Blocks\CampusSnapshotBlock::class,
        'whats_new' => \App\Services\Digest\Blocks\WhatsNewBlock::class,
    ],
];
