<?php

namespace Tests\Feature\Security;

use App\Jobs\UploadApplicantDocumentsToDrive;
use App\Models\ApplicantDocument;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** Security assessment 2026-12-02: applicant documents were shared "anyone with the link", and the public apply form was unthrottled. */
class ApplicantDocumentPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function applicantId(): int
    {
        return DB::table('applicants')->insertGetId(['first_name' => 'A', 'last_name' => 'B', 'email' => uniqid().'@x.test']);
    }

    private function vacancyId(): int
    {
        $type = DB::table('recruitment_types')->value('id')
            ?? DB::table('recruitment_types')->insertGetId(['name' => 'T']);
        $item = DB::table('job_items')->insertGetId(['recruitment_type_id' => $type, 'position_title' => 'Teacher', 'status' => 'published', 'created_by' => User::factory()->create()->id]);

        return DB::table('job_vacancies')->insertGetId(['job_item_id' => $item, 'posting_date' => now()->toDateString(), 'closing_date' => now()->addMonth()->toDateString(), 'status' => 'open']);
    }

    private function form(string $bytes): array
    {
        return ['first_name' => 'A', 'last_name' => 'B', 'birthdate' => '1990-01-01', 'email' => uniqid().'@x.test',
            'contact_number' => '0917', 'address' => 'Butuan', 'civil_status' => 'single',
            'documents_filename' => 'docs.pdf', 'documents_mime' => 'text/html',
            'documents_base64' => 'data:text/html;base64,'.base64_encode($bytes)];
    }

    private function recruiter(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'recruitment.view'], ['module' => 'Recruitment', 'description' => 'View']);
        $role = Role::create(['name' => 'Rec_'.uniqid()]);
        $role->permissions()->attach($perm->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    private function document(array $attributes = []): ApplicantDocument
    {
        return ApplicantDocument::create($attributes + ['applicant_id' => $this->applicantId(), 'document_type' => 'application_documents',
            'file_path' => 'x', 'drive_file_id' => 'DRIVE1', 'drive_url' => 'https://drive.google.com/file/d/DRIVE1/view',
            'original_name' => 'docs.pdf', 'status' => 'pending']);
    }

    public function test_the_upload_job_does_not_share_the_file_publicly(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('recruitment/pending-uploads/a.pdf', '%PDF-1.4');
        $doc = $this->document(['file_path' => ApplicantDocument::pendingPath('recruitment/pending-uploads/a.pdf'), 'drive_file_id' => null]);

        $drive = Mockery::mock(GoogleDriveService::class);
        $drive->shouldReceive('uploadRaw')->once()
            ->withArgs(fn (...$args) => ($args[4] ?? null) === false)
            ->andReturn(['file_id' => 'F', 'link' => 'L']);

        (new UploadApplicantDocumentsToDrive($doc->id, 'recruitment/pending-uploads/a.pdf', 'n.pdf', 'application/pdf'))->handle($drive);
    }

    public function test_drive_uploads_are_private_unless_asked_otherwise(): void
    {
        $public = (new \ReflectionMethod(GoogleDriveService::class, 'uploadRaw'))->getParameters()[4];

        $this->assertFalse($public->getDefaultValue());
    }

    public function test_recruiters_open_documents_through_the_app_and_others_cannot(): void
    {
        $doc = $this->document();
        $drive = Mockery::mock(GoogleDriveService::class);
        $drive->shouldReceive('download')->with('DRIVE1')->andReturn(['content' => '%PDF-1.4 test', 'mimeType' => 'application/pdf']);
        $this->app->instance(GoogleDriveService::class, $drive);
        $url = "/recruitment/applicants/{$doc->applicant_id}/documents/{$doc->id}/file";

        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->actingAs($this->recruiter())->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->recruiter())->get("/recruitment/applicants/{$this->applicantId()}/documents/{$doc->id}/file")->assertNotFound();
    }

    public function test_the_public_tracker_does_not_expose_document_links(): void
    {
        $doc = $this->document();
        $vacancy = $this->vacancyId();
        $application = DB::table('applications')->insertGetId(['applicant_id' => $doc->applicant_id, 'job_vacancy_id' => $vacancy,
            'recruitment_type_id' => DB::table('recruitment_types')->value('id'), 'application_date' => now()->toDateString()]);
        $email = DB::table('applicants')->where('id', $doc->applicant_id)->value('email');

        $body = $this->post('/jobs/track', ['email' => $email, 'application_id' => $application], ['X-Inertia' => 'true'])->getContent();

        $this->assertStringContainsString('docs.pdf', $body);
        $this->assertStringNotContainsString('DRIVE1', $body);
    }

    public function test_apply_refuses_a_file_whose_content_is_not_a_document(): void
    {
        Storage::fake('s3');
        Queue::fake();

        $this->postJson('/jobs/'.$this->vacancyId().'/apply', $this->form('<html><script>alert(1)</script></html>'))
            ->assertStatus(422)->assertJsonValidationErrors('documents_base64');

        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_apply_stores_the_sniffed_type_not_the_claimed_one(): void
    {
        Storage::fake('s3');
        Queue::fake();

        $this->post('/jobs/'.$this->vacancyId().'/apply', $this->form("%PDF-1.4\n%test\n"));

        $this->assertSame('application/pdf', ApplicantDocument::latest('id')->value('mime_type'));
    }

    public function test_apply_is_rate_limited(): void
    {
        $vacancy = $this->vacancyId();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson("/jobs/{$vacancy}/apply", [])->assertStatus(422);
        }

        $this->postJson("/jobs/{$vacancy}/apply", [])->assertStatus(429);
    }
}
