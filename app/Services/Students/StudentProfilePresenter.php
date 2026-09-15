<?php

namespace App\Services\Students;

use App\Models\Student;

/**
 * The `students` table is a wide legacy MyISAM table (90+ columns, see
 * database/migrations/2026_06_03_000000_create_students_table.php). This
 * surfaces every column with real informational value to a viewer, grouped
 * for a read-only detail view — deliberately omitting pure internal/encoding
 * bookkeeping (encodedby, date_encoded, date_updated*, pkey, entrytype,
 * schocat, socioeconomic, schoolType1/2, pisaysystemID2) and signature image
 * paths, none of which mean anything to a viewer.
 *
 * Shared by any module that already has its own permission-gated,
 * student-scoped page and wants to add this same profile detail — e.g.
 * Homeroom Advisory's "My Advisory" (own advisory section), Health Services'
 * Student Medical Records, and Guidance's Cumulative Record. This presenter
 * carries no authorization of its own; each caller's existing permission
 * check (and its own scoping — section, campus-wide, etc.) still applies
 * before a Student model ever reaches here.
 */
class StudentProfilePresenter
{
    public static function present(Student $student): array
    {
        $address = implode(', ', array_filter([
            $student->houseno,
            filled($student->barangay ?? '') ? 'Brgy. '.$student->barangay : null,
            $student->municipal,
            $student->province,
        ], fn ($v) => filled($v)));

        return [
            'student_id' => $student->id,
            'name' => trim("{$student->lastname}, {$student->firstname} {$student->middlename}"),
            'nickname' => $student->nickname,
            'sex' => $student->sex,
            'birthday' => $student->birthday,
            'birthplace' => $student->birthplace,
            'lrn' => $student->lrn,
            'pshs_system_id' => $student->pisaysystemID ?: null,
            'batch' => $student->batch,
            'status' => $student->status,
            'nationality' => $student->nationality,
            'citizenship' => $student->studentcitizenship,
            'religion' => $student->religion,
            'ethnic_group' => $student->ethnic ?: null,
            'blood_type' => $student->bloodtype,
            'photo_url' => $student->img ? route('students.photo', $student->id) : null,
            'address' => $address ?: null,
            'contact' => [
                'student_contact_no' => $student->studentcontact,
                'student_email' => $student->student_email,
                'house_no' => $student->houseno,
                'barangay' => $student->barangay,
                'municipal' => $student->municipal,
                'province' => $student->province,
                'district' => $student->district,
                'region' => $student->region,
                'zipcode' => $student->zipcode ?: null,
                'home_address_type' => $student->homeaddresstype,
            ],
            'mother' => [
                'name' => $student->mother_name,
                'birthday' => $student->mbirthday ?: null,
                'citizenship' => $student->mcitizenship,
                'education' => $student->meduc ?: null,
                'school' => $student->mschool ?: null,
                'occupation' => $student->moccupation ?: null,
                'company' => $student->mcompany,
                'company_address' => $student->mofcaddress,
                'company_tel_no' => $student->mofctelno,
                'contact_no' => $student->mcpno,
                'email' => $student->memailaddress,
                'address' => $student->motheraddress,
            ],
            'father' => [
                'name' => $student->father_name,
                'birthday' => $student->fbirthday ?: null,
                'citizenship' => $student->fcitizenship,
                'education' => $student->feduc ?: null,
                'school' => $student->fschool ?: null,
                'occupation' => $student->foccupation,
                'company' => $student->fcompany ?: null,
                'company_address' => $student->fofcaddress,
                'company_tel_no' => $student->fofctelno,
                'contact_no' => $student->fcpno,
                'email' => $student->femailaddress,
                'address' => $student->fatheraddress,
            ],
            'parents_status' => $student->parentsstatus ?: null,
            'dormer' => $student->dormer,
            'guardians' => [
                [
                    'name' => $student->contactperson,
                    'relation' => $student->relation1 ?: null,
                    'contact_no' => $student->contactno1,
                    'address' => $student->contact_address1 ?: null,
                    'office_address' => $student->contact_ofc_address1 ?: null,
                    'office_tel_no' => $student->contact_ofc_telno1 ?: null,
                ],
                [
                    'name' => $student->contactperson2 ?: null,
                    'relation' => $student->relation2 ?: null,
                    'contact_no' => $student->contactno2 ?: null,
                    'address' => $student->contact_address2 ?: null,
                    'office_address' => $student->contact_ofc_address2 ?: null,
                    'office_tel_no' => $student->contact_ofc_telno2 ?: null,
                ],
            ],
            'academic_background' => [
                'elementary_school' => $student->elemschool,
                'school_type' => $student->schooltype,
                'school_address' => $student->schooladdress ?: null,
                'entrance_exam' => [
                    'math' => $student->math,
                    'verbal' => $student->verbal,
                    'science' => $student->science,
                    'abstract' => $student->abtract,
                ],
                'date_of_graduation' => $student->dateofgraduation,
                'average' => $student->average,
                'honors' => $student->honors,
            ],
            'remarks' => $student->remarks,
        ];
    }
}
