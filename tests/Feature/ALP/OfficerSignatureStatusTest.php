<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\ALP\AlpComplianceService;
use App\Services\StudentSignature\OfficerFormSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class OfficerSignatureStatusTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
        Mail::fake();
    }

    private function manager(): User
    {
        $permission = Permission::firstOrCreate(['name' => 'alp.manage'], ['module' => 'ALP', 'description' => 'alp.manage']);
        $role = Role::create(['name' => 'AlpManagerTester_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function officer(AlpProgramCycle $cycle, string $last, string $position, bool $president = false): Student
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
        app(StudentSignatureCredentialService::class)->setPin($student, '123456');
        RateLimiter::clear('student-signature-pin:'.$student->id);
        $m = $this->alpMember($cycle, $student);
        AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $position, 'is_president' => $president, 'sort_order' => $president ? 0 : 1]);

        return $student;
    }

    private function doc(AlpProgramCycle $cycle, string $type): AlpDocument
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);

        return AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', $type)->firstOrFail();
    }

    private function report(AlpProgramCycle $cycle): AlpReport
    {
        return AlpReport::create([
            'alp_program_cycle_id' => $cycle->id, 'report_type' => 'financial', 'period' => 'Q1',
            'form_code' => 'PSHS-00-F-DSA-34', 'version_no' => 2, 'revision_no' => 0, 'data' => ['total_income' => 500], 'status' => 'draft',
        ]);
    }

    private function officerStatus(AlpProgramCycle $cycle): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->manager())->get(route('alp.cycles.show', $cycle))->assertOk()->viewData('page')['props']['officerSignatureStatus'];
    }

    public function test_statuses_per_form_and_the_summary(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $this->officer($cycle, 'Money', 'Treasurer');
        $app = $this->doc($cycle, 'application');
        $constitution = $this->doc($cycle, 'constitution');
        $report = $this->report($cycle);
        app(OfficerFormSigningService::class)->sign($pres, $app, 'president', '123456');

        $status = $this->officerStatus($cycle);
        $forms = collect($status['forms'])->keyBy('key');

        $this->assertSame('signed', $forms['document:'.$app->id]['president']);
        $this->assertNull($forms['document:'.$app->id]['treasurer']);
        $this->assertSame('awaiting', $forms['document:'.$constitution->id]['president']);
        $this->assertSame('awaiting', $forms['report:'.$report->id]['president']);
        $this->assertSame('awaiting', $forms['report:'.$report->id]['treasurer']);
        $this->assertSame(['signed' => 1, 'total' => 6], $status['summary']); // 4 letters/calendar + DSA-34 x2
    }

    public function test_an_edited_form_is_stale_and_not_counted_as_signed(): void
    {
        $cycle = $this->alpCycle();
        $pres = $this->officer($cycle, 'Prez', 'President', true);
        $doc = $this->doc($cycle, 'constitution');
        app(OfficerFormSigningService::class)->sign($pres, $doc, 'president', '123456');
        $doc->content = ['a2_active_members' => 'Edited'];
        $doc->save();

        $status = $this->officerStatus($cycle);

        $this->assertSame('stale', collect($status['forms'])->firstWhere('key', 'document:'.$doc->id)['president']);
        $this->assertSame(0, $status['summary']['signed']);
    }

    public function test_a_cycle_without_officers_shows_no_slots(): void
    {
        $cycle = $this->alpCycle();
        $this->doc($cycle, 'application');

        $status = $this->officerStatus($cycle);

        $this->assertSame(['signed' => 0, 'total' => 0], $status['summary']);
        foreach ($status['forms'] as $form) {
            $this->assertNull($form['president']);
            $this->assertNull($form['treasurer']);
        }
    }
}
