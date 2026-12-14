<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\RecordRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SignedInFilingTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Mail::fake();
    }

    private function student(string $id): array
    {
        DB::table('students')->insert(['pisaysystemID' => $id, 'firstname' => 'Ana', 'lastname' => 'Reyes', 'status' => 'Enrolled']);

        return ['student_pisaysystemID' => $id, 'student_name' => 'Ana Reyes'];
    }

    public function test_portal_student_files_an_S_request_and_others_cannot_touch_it(): void
    {
        $session = $this->student('PS-1');
        $this->withSession($session)->post(route('student-portal.requests.store'), [
            'purpose' => 'Transfer', 'documents' => [$this->typeId('GMC')], 'attachments' => [$this->pdf('valid_id')],
        ])->assertSessionHasNoErrors();

        $request = RecordRequest::firstOrFail();
        $this->assertSame(['S', 'PS-1'], [$request->series, $request->pisaysystem_id]);
        $this->withSession($session)->get(route('student-portal.requests.index'))->assertOk();
        $this->withSession($this->student('PS-2'))->post(route('student-portal.requests.cancel', $request))->assertNotFound();
    }

    public function test_employee_files_an_I_request_for_personnel_documents(): void
    {
        DocumentType::where('code', 'CENROL')->first()->update(['audiences' => ['personnel']]);
        $employee = $this->staff('Faculty');
        $this->actingAs($employee)->post(route('request-center.my.store'), ['purpose' => 'Records', 'documents' => [$this->typeId('CENROL')]])
            ->assertSessionHasNoErrors();

        $request = RecordRequest::firstOrFail();
        $this->assertSame(['I', $employee->id], [$request->series, $request->user_id]);
        $this->actingAs($this->staff('Staff'))->post(route('request-center.my.cancel', $request))->assertNotFound();
    }
}
