<?php

namespace App\Services\SCM;

/** The 13 SCM documents: canonical order, titles, print orientation and the Excel sheet names used by the templates. */
final class ScmDocuments
{
    public const ORDER = [
        'class_profile', 'attendance_graph', 'attendance_infraction', 'attendance_summary', 'unexcused_summary',
        'grading_sheet', 'directors_list', 'low_grade_summary', 'low_grade_report', 'smct_gwa_summary',
        'anecdotal_report', 'academic_behavior_summary', 'character_rating',
    ];

    /** The CID Academic Performance Form: a packet document with its own PDF layout, so it is not part of ORDER. */
    public const FORM = 'academic_performance_form';

    public const TITLES = [
        'class_profile' => 'Class Profile',
        'attendance_graph' => 'Attendance Graph',
        'attendance_infraction' => 'Attendance Infraction Report',
        'attendance_summary' => 'Attendance & Punctuality',
        'unexcused_summary' => 'Unexcused Absences, Cutting & Tardies',
        'grading_sheet' => 'Summary of Grading Sheet',
        'directors_list' => "Director's List",
        'low_grade_summary' => 'Students with Low Grades',
        'low_grade_report' => 'Report on Low Grade',
        'smct_gwa_summary' => 'SMCT / GWA Below Standard',
        'anecdotal_report' => 'Anecdotal Report',
        'academic_behavior_summary' => 'Academic & Behavioral Problems',
        'character_rating' => 'Consolidated Character Rating Report',
        'academic_performance_form' => 'Academic Performance Form',
    ];

    /** Documents printed in landscape; the rest are portrait. */
    public const LANDSCAPE = [
        'attendance_summary', 'unexcused_summary', 'grading_sheet', 'low_grade_report', 'smct_gwa_summary',
        'academic_behavior_summary', 'character_rating',
    ];

    /** Sheet names of the original workbooks (≤ 31 chars, no : \ / ? * [ ]). */
    public const SHEET_NAMES = [
        'class_profile' => 'ClassPro', 'attendance_graph' => 'AtGraph', 'attendance_infraction' => 'AtInfra',
        'attendance_summary' => 'SAPRep', 'unexcused_summary' => 'SoUACT', 'grading_sheet' => 'SoG',
        'directors_list' => 'DL', 'low_grade_summary' => 'SoLG', 'low_grade_report' => 'LGReports',
        'smct_gwa_summary' => 'SoS(SMCT & GWA)', 'anecdotal_report' => 'AnecRep',
        'academic_behavior_summary' => 'SoS(Academic&Behavior)', 'character_rating' => 'Concha',
    ];
}
