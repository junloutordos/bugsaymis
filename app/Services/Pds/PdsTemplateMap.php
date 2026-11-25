<?php

namespace App\Services\Pds;

/**
 * Cell addresses of templates/pds_template2026.xlsx (CS Form 212 Revised 2026).
 * Derived from the template's merged ranges, its form-control links (vmlDrawing) and a rendered copy —
 * PdsTemplateIntegrityTest pins the label cells so a template swap fails loudly.
 */
final class PdsTemplateMap
{
    public const TEMPLATE_PATH = 'templates/pds_template2026.xlsx';

    public const SHEETS = [
        'C1', 'C2', 'C3', 'C4', 'C5_L&D cont.', 'C6_Work Exp cont.', 'C7_Family Background cont. ',
        'C8_Educ. Background cont.', 'C9_Elig cont.', 'C10_Vol. Work cont.', 'C11_Other Info cont.',
    ];

    // ---- C1: single-value fields (input cell = top-left of the merged box right of the label) ----
    public const C1_FIELDS = [
        'surname' => 'D10', 'first_name' => 'D11', 'name_ext' => 'N11', 'middle_name' => 'D12',
        'date_of_birth' => 'D13', 'place_of_birth' => 'D15',
        'height' => 'D22', 'weight' => 'D24', 'blood_type' => 'D25',
        'umid_id_no' => 'D27', 'pagibig_id_no' => 'D29', 'philhealth_no' => 'D31',
        'philsys_no' => 'D32', 'tin_no' => 'D33', 'agency_employee_no' => 'D34',
        'residential_house' => 'I17', 'residential_street' => 'L17',
        'residential_subdivision' => 'I19', 'residential_barangay' => 'L19',
        'residential_city' => 'I22', 'residential_province' => 'L22', 'residential_zip_code' => 'I24',
        'permanent_house' => 'I25', 'permanent_street' => 'L25',
        'permanent_subdivision' => 'I27', 'permanent_barangay' => 'L27',
        'permanent_city' => 'I29', 'permanent_province' => 'L29', 'permanent_zip_code' => 'I31',
        'telephone_no' => 'I32', 'mobile_no' => 'I33', 'email_address' => 'I34',
        'spouse_surname' => 'D36', 'spouse_first_name' => 'D37', 'spouse_name_ext' => 'H37', 'spouse_middle_name' => 'D38',
        'spouse_occupation' => 'D39', 'spouse_employer' => 'D40', 'spouse_business_address' => 'D41', 'spouse_telephone_no' => 'D42',
        'father_surname' => 'D44', 'father_first_name' => 'D45', 'father_name_ext' => 'H45', 'father_middle_name' => 'D46',
        'mother_maiden_surname' => 'D48', 'mother_maiden_first_name' => 'D49', 'mother_maiden_middle_name' => 'D50',
    ];

    // Checkbox cells (form controls are dropped by PhpSpreadsheet, so the exporter writes ☑/☐ text into these link cells).
    public const SEX = ['Male' => 'D16', 'Female' => 'E16'];
    public const CIVIL = ['Single' => 'D17', 'Married' => 'E17', 'Widowed' => 'D18', 'Separated' => 'E19', 'Others' => 'D20'];
    public const CITIZEN_FILIPINO = 'J13';
    public const CITIZEN_DUAL = 'K13';
    public const CITIZEN_BY_BIRTH = 'L14';
    public const CITIZEN_BY_NATURALIZATION = 'M14';
    public const CITIZEN_COUNTRY = 'J16';

    // ---- Repeating tables ([first,last] data rows) ----
    public const CHILD_ROWS = [37, 49];   // names I, DOB M
    public const EDU_ROWS = [55, 59];     // fixed levels, in order: Elementary, Secondary, Vocational, College, Graduate
    public const ELIG_ROWS = [5, 11];     // C2
    public const WORK_ROWS = [18, 41];    // C2
    public const LD_ROWS = [5, 21];       // C3
    public const VOL_ROWS = [27, 35];     // C3
    public const OTHER_ROWS = [39, 45];   // C3
    public const REF_ROWS = [52, 54];     // C4

    public const EDU_LEVELS = [
        'Elementary' => 55, 'Secondary' => 56, 'Vocational/Trade Course' => 57, 'College' => 58, 'Graduate Studies' => 59,
    ];
    public const EDU_COLS = ['school_name' => 'D', 'degree' => 'G', 'from' => 'J', 'to' => 'K', 'highest_level' => 'L', 'year_graduated' => 'M', 'honors' => 'N'];
    public const CHILD_COLS = ['name' => 'I', 'dob' => 'M'];
    public const ELIG_COLS = ['eligibility' => 'A', 'rating' => 'F', 'exam_date' => 'G', 'place_taken' => 'I', 'license_number' => 'L', 'license_validity' => 'M'];
    public const WORK_COLS = ['from' => 'A', 'to' => 'C', 'position' => 'D', 'agency' => 'G', 'salary' => 'J', 'grade' => 'K', 'status' => 'L', 'gov' => 'M'];
    public const LD_COLS = ['title' => 'A', 'from' => 'E', 'to' => 'F', 'hours' => 'G', 'type' => 'H', 'conducted_by' => 'I'];
    public const VOL_COLS = ['organization' => 'A', 'from' => 'E', 'to' => 'F', 'hours' => 'G', 'nature' => 'H'];
    public const OTHER_COLS = ['skill' => 'A', 'recognition' => 'C', 'membership' => 'I'];
    public const REF_COLS = ['name' => 'A', 'address' => 'G', 'contact' => 'H'];

    /** Continuation sheets: sheet => [first data row, last data row, columns]. */
    public const CONT = [
        'training' => ['C5_L&D cont.', 6, 49, self::LD_COLS],
        'work' => ['C6_Work Exp cont.', 7, 39, self::WORK_COLS],
        'family' => ['C7_Family Background cont. ', 4, 23, ['spouse_surname' => 'A', 'spouse_middle_name' => 'B', 'spouse_first_name' => 'C', 'spouse_name_ext' => 'D', 'spouse_occupation' => 'E', 'spouse_employer' => 'F', 'spouse_business_address' => 'G', 'spouse_telephone_no' => 'H', 'child_name' => 'I', 'child_dob' => 'L']],
        'education' => ['C8_Educ. Background cont.', 6, 42, ['level' => 'A', 'school_name' => 'D', 'degree' => 'G', 'from' => 'J', 'to' => 'K', 'highest_level' => 'L', 'year_graduated' => 'M', 'honors' => 'N']],
        'eligibility' => ['C9_Elig cont.', 5, 28, ['eligibility' => 'A', 'rating' => 'F', 'exam_date' => 'G', 'place_taken' => 'I', 'license_number' => 'J', 'license_validity' => 'K']],
        'voluntary' => ['C10_Vol. Work cont.', 6, 34, self::VOL_COLS],
        'other' => ['C11_Other Info cont.', 4, 34, self::OTHER_COLS],
    ];

    // ---- C4 questions: link cells of the YES / NO checkboxes, and where the details go ----
    // 'inline' = the cell holds the printed label ("If YES, give details: ____"), so the exporter rewrites label + value.
    public const QUESTIONS = [
        'q34a_third_degree'          => ['yes' => 'H3',  'no' => 'J3',  'details' => ['cell' => 'H5']],
        'q34b_fourth_degree'         => ['yes' => 'H8',  'no' => 'J8',  'details' => ['cell' => 'H10', 'inline' => 'If YES, give details: ']],
        'q35a_admin_offense'         => ['yes' => 'H13', 'no' => 'J13', 'details' => ['cell' => 'H14', 'inline' => 'If YES, give details: ']],
        'q35b_criminal_charge'       => ['yes' => 'H18', 'no' => 'J18', 'details' => ['cell' => 'H19', 'inline' => 'If YES, give details: '], 'date' => 'L20', 'status' => 'L21'],
        'q36_convicted'              => ['yes' => 'H23', 'no' => 'J23', 'details' => ['cell' => 'H24', 'inline' => 'If YES, give details: ']],
        'q37_separated_service'      => ['yes' => 'H27', 'no' => 'J27', 'details' => ['cell' => 'H28', 'inline' => 'If YES, give details: ']],
        'q38a_candidate'             => ['yes' => 'H31', 'no' => 'J31', 'details' => ['cell' => 'L32']],
        'q38b_resigned_for_campaign' => ['yes' => 'H34', 'no' => 'J34', 'details' => ['cell' => 'L35']],
        'q39_immigrant'              => ['yes' => 'H37', 'no' => 'J37', 'details' => ['cell' => 'I39']],
        'q40a_indigenous'            => ['yes' => 'H43', 'no' => 'J43', 'details' => ['cell' => 'L44']],
        'q40b_pwd'                   => ['yes' => 'H45', 'no' => 'J45', 'details' => ['cell' => 'L46']],
        'q40c_solo_parent'           => ['yes' => 'H47', 'no' => 'J47', 'details' => ['cell' => 'L48']],
    ];
    public const Q_DETAIL_FIELDS = [
        'q34a_third_degree' => 'q34a_details', 'q34b_fourth_degree' => 'q34b_details', 'q35a_admin_offense' => 'q35a_details',
        'q35b_criminal_charge' => 'q35b_details', 'q36_convicted' => 'q36_details', 'q37_separated_service' => 'q37_details',
        'q38a_candidate' => 'q38a_details', 'q38b_resigned_for_campaign' => 'q38b_details', 'q39_immigrant' => 'q39_country',
        'q40a_indigenous' => 'q40a_group', 'q40b_pwd' => 'q40b_pwd_id', 'q40c_solo_parent' => 'q40c_solo_parent_id',
    ];

    // ---- C4 declaration block ----
    public const ID_CELLS = ['government_id' => 'D61', 'id_no' => 'D62', 'date_place_issuance' => 'D64'];
    public const DATE_ACCOMPLISHED_CELL = 'G64';
    public const PHOTO_CELL = 'K50';
    public const PHOTO_BOX = [4, 6];      // columns K..N, rows 50..55
    public const THUMB_CELL = 'L58';

    /** Signature box anchor (the empty box between the SIGNATURE and DATE labels) and date value cell, per page. */
    public const SIGN = [
        'C1' => ['sig' => 'D61', 'date' => 'L61'],
        'C2' => ['sig' => 'D43', 'date' => 'J43'],
        'C3' => ['sig' => 'C47', 'date' => 'I47'],
        'C4' => ['sig' => 'G60', 'date' => 'G64'],
        // continuation / annex sheets: the empty merged boxes right after the SIGNATURE and DATE labels
        'C5_L&D cont.' => ['sig' => 'C50', 'date' => 'H50'],
        'C6_Work Exp cont.' => ['sig' => 'D40', 'date' => 'I40'],
        'C7_Family Background cont. ' => ['sig' => 'C24', 'date' => 'I24'],
        'C8_Educ. Background cont.' => ['sig' => 'D43', 'date' => 'L43'],
        'C9_Elig cont.' => ['sig' => 'D29', 'date' => 'I29'],
        'C10_Vol. Work cont.' => ['sig' => 'C35', 'date' => 'I35'],
        'C11_Other Info cont.' => ['sig' => 'C35', 'date' => 'H35'],
    ];

    /** Label text pinned by PdsTemplateIntegrityTest (sheet => [cell => leading text]). */
    public const LABEL_CHECKS = [
        'C1' => ['A3' => 'Revised 2026', 'D3' => 'PERSONAL DATA SHEET', 'B10' => 'SURNAME', 'B13' => 'DATE OF BIRTH', 'B16' => 'SEX AT BIRTH',
            'B32' => 'PhilSys Card Number', 'G13' => '16. CITIZENSHIP', 'A36' => '22.', 'I36' => '23. NAME of CHILDREN', 'B55' => 'ELEMENTARY',
            'B59' => 'GRADUATE STUDIES', 'A61' => 'SIGNATURE', 'J61' => 'DATE'],
        'C2' => ['A2' => 'IV.', 'A15' => '28.', 'M15' => "GOV'T SERVICE", 'A43' => 'SIGNATURE', 'I43' => 'DATE'],
        'C3' => ['A1' => 'VI.', 'A2' => '29.', 'A23' => 'VII.', 'A24' => '30.', 'A37' => 'VIII.', 'A38' => '31.', 'A47' => 'SIGNATURE', 'G47' => 'DATE'],
        'C4' => ['A2' => '34.', 'A13' => '35.', 'A50' => '41.', 'A55' => '42.', 'L56' => 'PHOTO', 'L65' => 'Right Thumbmark', 'A51' => 'NAME'],
        'C5_L&D cont.' => ['A2' => 'LEARNING AND DEVELOPMENT'],
        'C6_Work Exp cont.' => ['A2' => 'WORK EXPERIENCE (Continuation)'],
        'C7_Family Background cont. ' => ['A2' => 'FAMILY BACKGROUND (Continuation)'],
        'C8_Educ. Background cont.' => ['A2' => 'EDUCATIONAL BACKGROUND (Continuation)'],
        'C9_Elig cont.' => ['A2' => 'CIVIL SERVICE ELIGIBILITY (Continuation)'],
        'C10_Vol. Work cont.' => ['A2' => 'VOLUNTARY WORK'],
        'C11_Other Info cont.' => ['A2' => 'OTHER INFORMATION (Continuation)'],
    ];
}
