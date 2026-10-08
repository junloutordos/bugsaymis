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

    // Amazon Transcribe custom vocabularies (see MeetingVocabularyService). Off until `meetings:sync-vocabulary` has run
    // successfully in an environment whose task role allows transcribe:CreateVocabulary/UpdateVocabulary/GetVocabulary.
    'vocabulary_enabled' => env('MEETINGS_VOCABULARY_ENABLED', false),
    'vocabulary_prefix' => 'pshs-crc-meetings',

    // LLM clean-up of the transcript (fixes Filipino/Bisaya mis-hearings using meeting context) and speaker-name suggestions.
    'cleanup_enabled' => env('MEETINGS_CLEANUP_ENABLED', true),

    // Spelled-out terms the transcript and the minutes should get right (fed to the minutes prompt and, in
    // phase 2, to the speech engine's custom vocabulary).
    'glossary' => 'PSHS-CRC, Philippine Science High School – Caraga Region Campus, DOST, DepEd, CSC, COA, '
        .'CID (Curriculum and Instruction Division), FAD (Finance and Administrative Division), OCD (Office of the Campus Director), '
        .'AUH (Academic Unit Head), IPCR, OPCR, SALN, PDS, DTR, PPMP, QMS, ALP, ILA, WAT, GAD, Bayugan City, Agusan del Sur.',
];
