<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** SWR-2026-0039 permissions and the catalogue from the Citizen's Charter. Both are editable afterwards. */
return new class extends Migration
{
    private const EMPLOYEE_ROLES = ['Administrator', 'Faculty', 'Staff', 'DivisionChief', 'OCD', 'HR', 'MIS', 'Payroll Officer', 'HRMPSB', 'Recruitment Officer', 'PMT', 'Registrar', 'Records', 'Librarian', 'Nurse', 'Guidance', 'GSU Head', 'InformationOfficer', 'Dorm Manager', 'CID Chief', 'FAD Chief', 'Budget Officer', 'Planning Officer', 'Accountant', 'Cashier'];

    public function up(): void
    {
        $permissions = [
            'request-center.file'    => ['File internal document requests', self::EMPLOYEE_ROLES],
            'request-center.process' => ['Process document requests in the Request Center queue', ['Registrar', 'Guidance', 'Records', 'Accountant', 'Cashier', 'Administrator']],
            'request-center.manage'  => ['Edit requestable documents, fees, processing days and workflow', ['Registrar', 'Administrator']],
        ];
        foreach ($permissions as $name => [$description, $roles]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $name, 'module' => 'Request Center', 'description' => $description, 'created_at' => now(), 'updated_at' => now()]);
            foreach (DB::table('roles')->whereIn('name', $roles)->pluck('id') as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }

        // code, name, fee, fee_unit, class, audiences, needs clearance, reviewer and preparer
        $documents = [
            ['TOR', 'Transcript of Records (Form 137)', 150, 'flat', 'complex', ['alumni', 'student'], true, 'Registrar'],
            ['F138', 'Report card (Form 138)', 50, 'flat', 'complex', ['alumni', 'student'], false, 'Registrar'],
            ['DIPLOMA2', 'Second copy of diploma', 100, 'flat', 'highly_technical', ['alumni'], true, 'Registrar'],
            ['ENGDIP', 'English translation of diploma', 100, 'flat', 'complex', ['alumni', 'student'], false, 'Registrar'],
            ['AUTH', 'Authentication of school records', 20, 'per_page', 'simple', ['alumni', 'student'], false, 'Registrar'],
            ['GMC', 'Certificate of Good Moral Character', 0, 'flat', 'simple', ['alumni', 'student'], false, 'Guidance'],
            ['CBS', 'Certification of Bonafide Student', 0, 'flat', 'simple', ['student'], false, 'Registrar'],
            ['CGRADES', 'Certification of Grades', 0, 'flat', 'simple', ['alumni', 'student'], false, 'Registrar'],
            ['CGRAD', 'Certification of Graduation', 0, 'flat', 'simple', ['alumni', 'student'], false, 'Registrar'],
            ['CENROL', 'Certification of Enrollment', 0, 'flat', 'simple', ['student'], false, 'Registrar'],
            ['CCAND', 'Certification of Candidacy for Graduation', 0, 'flat', 'simple', ['student'], false, 'Registrar'],
            ['TRAVEL', 'Travel Clearance', 0, 'flat', 'simple', ['student'], false, 'Registrar'],
        ];

        foreach ($documents as [$code, $name, $fee, $unit, $class, $audiences, $clearance, $office]) {
            if (DB::table('rc_document_types')->where('code', $code)->exists()) {
                continue;
            }
            $requirements = [['key' => 'valid_id', 'label' => 'Valid ID of the scholar or alumnus', 'required' => true]];
            if ($clearance) {
                $requirements[] = ['key' => 'clearance', 'label' => 'Clearance', 'required' => true];
            }
            $typeId = DB::table('rc_document_types')->insertGetId([
                'code' => $code, 'name' => $name, 'audiences' => json_encode($audiences),
                'fee' => $fee, 'fee_unit' => $unit, 'arta_class' => $class, 'processing_days' => 4,
                'release_mode' => 'manual', 'requirements' => json_encode($requirements), 'is_active' => true,
                'defaults' => json_encode(['fee' => $fee, 'processing_days' => 4]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $steps = [
                ['Review and approve', 'review', $office, 5],
                ['Order of payment', 'order_of_payment', 'Accountant', 5],
                ['Payment', 'payment', 'Cashier', 5],
                ['Prepare the document', 'prepare', $office, 20],
                ['Release', 'release', 'Records', 5],
            ];
            foreach ($steps as $i => [$stepName, $kind, $role, $minutes]) {
                DB::table('rc_workflow_steps')->insert([
                    'document_type_id' => $typeId, 'position' => $i + 1, 'name' => $stepName, 'kind' => $kind,
                    'role_name' => $role, 'target_minutes' => $minutes, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach (['A', 'S', 'I'] as $series) {
            DB::table('rc_sequences')->insertOrIgnore(['series' => $series, 'next_seq' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['public_enabled' => '0', 'privacy_notice' => '', 'claim_location' => 'Records Office, Monday to Friday, 8:00 AM to 5:00 PM'] as $key => $value) {
            DB::table('rc_settings')->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->where('module', 'Request Center')->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
