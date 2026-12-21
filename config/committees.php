<?php

return [
    /*
     * Soft warning threshold (load units) for a member's total ACTIVE
     * committee load this term. Exceeding this never blocks a save — it
     * only surfaces an inline warning banner to the admin, since committee
     * load stacking is sometimes intentional (e.g., a senior faculty
     * chairing multiple committees).
     */
    'load_conflict_threshold' => env('COMMITTEE_LOAD_CONFLICT_THRESHOLD', 3.0),

    /*
     * Minimum active-member ratio (active / max_members) below which a
     * committee is flagged as having a vacancy, for the scheduled vacancy
     * alert command.
     */
    'vacancy_alert_enabled' => env('COMMITTEE_VACANCY_ALERTS_ENABLED', true),

    /*
     * Meeting Recorder integration for committee meetings (recording + transcription are billed per minute).
     * Keep false until the budget/quotas are agreed; see App\Services\Committee\MeetingRecorderBridge.
     */
    'meeting_recorder_enabled' => (bool) env('COMMITTEE_MEETING_RECORDER_ENABLED', false),

    // Send a reminder this many hours before a scheduled committee meeting.
    'meeting_reminder_hours' => (int) env('COMMITTEE_MEETING_REMINDER_HOURS', 24),

    /*
     * Words kept exactly as written when a committee name is put into Title Case (see NameCase::committee()).
     * Matched case-insensitively; the spelling here is the one stored, so mixed forms like DepEd work.
     * Add an acronym here when a committee name comes out wrong.
     */
    'name_acronyms' => [
        'ICT', 'HR', 'HRMO', 'IPCR', 'OPCR', 'PMS', 'PMT', 'SPMS', 'SALN', 'PSHS', 'CRC', 'QMS', 'ISO', 'DTS',
        'GAD', 'DRRM', 'SDRRM', 'PRAISE', 'MIS', 'GSU', 'SCM', 'WFH', 'DTR', 'PTA', 'CSC', 'DOST', 'DepEd',
        'BAC', 'TWG', 'PBB', 'COA', 'ALP', 'SOS', 'ARTA', 'PPE', 'NSTP', 'STEM', 'OJT', 'iHEAT',
        'GFPS', 'CODI', 'SCC', 'CTIP', 'DPO', 'NCE', 'HRMPSB', 'PMO', 'RMIC', 'REC', 'CNA', 'QMSO', 'IPR', 'HLI', 'PWD', 'SciMath',
    ],
];
