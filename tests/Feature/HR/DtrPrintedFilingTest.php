<?php

namespace Tests\Feature\HR;

use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\DocumentRouting;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\HR\DtrSubmission;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\GoogleDriveService;
use App\Services\HR\DtrPrintedSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\DocumentTracking\BuildsApprovalChain;
use Tests\TestCase;

class DtrPrintedFilingTest extends TestCase
{
    use BuildsApprovalChain;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->holder('HR');
    }

    private function pdf(string $name = 'dtr.pdf'): array
    {
        return ['name' => $name, 'data_uri' => 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n% signed dtr")];
    }

    private function drive(bool $scanFails = false, bool $extraFails = false): void
    {
        $this->mock(GoogleDriveService::class, function ($m) use ($scanFails, $extraFails) {
            $m->shouldReceive('ensureDatedFolder')->andReturn('folder-1');
            $calls = 0;
            $m->shouldReceive('uploadRaw')->andReturnUsing(function () use (&$calls, $scanFails, $extraFails) {
                $calls++;
                if (($calls === 1 && $scanFails) || ($calls > 1 && $extraFails)) {
                    throw new \RuntimeException('drive down');
                }

                return ['file_id' => 'f' . $calls, 'link' => 'https://drive/f' . $calls];
            });
        });
    }

    /** A COS Teaching employee whose Academic Unit Head and Division Chief both exist. */
    private function teacher(): array
    {
        [$filer, $chief] = $this->filerWithChief();
        $head = $this->user();
        $sy = SchoolYear::create(['name' => '2026-2027', 'start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);
        $unit = AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI', 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
        DB::table('users')->where('id', $filer->id)->update(['academic_unit_id' => $unit->id, 'emp_category' => 'COS Teaching']);

        return [$filer->fresh(), $head, $chief];
    }

    private function sub(User $u, string $status = 'submitted'): DtrSubmission
    {
        return DtrSubmission::create([
            'user_id' => $u->id, 'group' => 'non_plantilla', 'date_from' => '2026-11-01', 'date_to' => '2026-11-15', 'status' => $status,
        ]);
    }

    private function file(User $u, DtrSubmission $s, array $extras = []): Document
    {
        return app(DtrPrintedSubmissionService::class)->file($u, $s, $this->pdf(), $extras);
    }

    private function refuses(callable $fn): ValidationException
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e;
        }
        $this->fail('Expected a ValidationException');
    }

    public function test_cos_teaching_files_under_the_teaching_type_with_three_steps(): void
    {
        $this->drive();
        [$filer, $head, $chief] = $this->teacher();
        $s = $this->sub($filer);

        $doc = $this->file($filer, $s, [$this->pdf('leave-form.pdf')]);

        $this->assertSame('DTR-T', $doc->documentType->code);
        $this->assertSame('internal', $doc->origin_type);
        $this->assertSame($filer->id, (int) $doc->created_by);
        $this->assertStringStartsWith('DOC-', $doc->fresh()->tracking_no);
        $routings = $doc->routings()->orderBy('sequence')->get();
        $this->assertCount(3, $routings);
        $this->assertSame([$head->id, $chief->id], $routings->take(2)->pluck('receiver_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(['Pending', 'Queued', 'Queued'], $routings->pluck('status')->all());
        $this->assertSame($doc->id, (int) $s->fresh()->document_id);
        $this->assertNotNull($s->fresh()->printed_filed_at);
        $this->assertSame(['scan', 'document'], DocumentAttachment::where('document_id', $doc->id)->orderBy('id')->pluck('kind')->all());
    }

    public function test_non_teaching_files_under_the_non_teaching_type_with_two_steps(): void
    {
        $this->drive();
        [$filer, $chief] = $this->filerWithChief();
        DB::table('users')->where('id', $filer->id)->update(['emp_category' => 'Plantilla Non-Teaching']);
        $s = $this->sub($filer->fresh());

        $doc = $this->file($filer->fresh(), $s);

        $this->assertSame('DTR-NT', $doc->documentType->code);
        $this->assertSame([$chief->id], $doc->routings()->where('status', 'Pending')->pluck('receiver_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(2, $doc->routings()->count());
    }

    public function test_a_division_chief_filing_their_own_dtr_goes_to_ocd(): void
    {
        $this->drive();
        [, $chief] = $this->filerWithChief();
        DB::table('users')->where('id', $chief->id)->update(['emp_category' => 'Plantilla Non-Teaching']);
        $ocd = $this->holder('OCD');
        $s = $this->sub($chief->fresh());

        $doc = $this->file($chief->fresh(), $s);

        $this->assertSame([$ocd->id], $doc->routings()->where('status', 'Pending')->pluck('receiver_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_penned_submission_must_be_in_first_and_must_be_the_employees_own(): void
    {
        $this->drive();
        [$filer] = $this->teacher();
        $open = $this->sub($filer, 'open');
        $this->refuses(fn () => $this->file($filer, $open));
        $this->assertSame(0, Document::count());

        $other = $this->user(['emp_category' => 'COS Non Teaching']);
        $theirs = $this->sub($other);
        $this->refuses(fn () => $this->file($filer, $theirs));
        $this->assertSame(0, Document::count());
    }

    public function test_second_filing_is_refused_until_the_first_document_was_rejected(): void
    {
        $this->drive();
        [$filer] = $this->teacher();
        $s = $this->sub($filer);
        $first = $this->file($filer, $s);

        $this->refuses(fn () => $this->file($filer, $s->fresh()));

        $first->update(['overall_status' => 'Rejected']);
        $second = $this->file($filer, $s->fresh());

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($second->id, (int) $s->fresh()->document_id);
    }

    public function test_failed_scan_upload_leaves_no_document_and_no_link(): void
    {
        $this->drive(scanFails: true);
        [$filer] = $this->teacher();
        $s = $this->sub($filer);

        $e = $this->refuses(fn () => $this->file($filer, $s));

        $this->assertArrayHasKey('scan', $e->errors());
        $this->assertSame(0, Document::count());
        $this->assertSame(0, DocumentRouting::count());
        $this->assertNull($s->fresh()->document_id);
        $this->assertNull($s->fresh()->printed_filed_at);
    }

    public function test_failed_extra_upload_does_not_block_filing(): void
    {
        $this->drive(extraFails: true);
        [$filer] = $this->teacher();
        $s = $this->sub($filer);

        $doc = $this->file($filer, $s, [$this->pdf('extra.pdf')]);

        $this->assertSame(1, DocumentAttachment::where('document_id', $doc->id)->count());
    }

    public function test_teacher_with_no_unit_head_is_blocked_with_a_clear_message_and_nothing_is_created(): void
    {
        $this->drive();
        [$filer] = $this->filerWithChief();
        DB::table('users')->where('id', $filer->id)->update(['emp_category' => 'COS Teaching']);
        $s = $this->sub($filer->fresh());

        $e = $this->refuses(fn () => $this->file($filer->fresh(), $s));

        $this->assertStringContainsString('Academic Unit Head', collect($e->errors())->flatten()->implode(' '));
        $this->assertSame(0, Document::count());
    }

    public function test_bad_files_are_refused(): void
    {
        $this->drive();
        [$filer] = $this->teacher();
        $s = $this->sub($filer);
        $svc = app(DtrPrintedSubmissionService::class);

        $this->refuses(fn () => $svc->file($filer, $s, ['name' => 'x.exe', 'data_uri' => 'data:application/octet-stream;base64,' . base64_encode('MZ not a pdf')]));
        $this->refuses(fn () => $svc->file($filer, $s, $this->pdf(), array_fill(0, 6, $this->pdf())));
        $this->assertSame(0, Document::count());
    }

    public function test_endpoint_files_for_the_signed_in_employee(): void
    {
        $this->drive();
        [$filer] = $this->teacher();
        $p = Permission::firstOrCreate(['name' => 'dtr.view_own'], ['module' => 'DTR', 'description' => 'own']);
        $role = Role::create(['name' => 'Emp_' . uniqid()]);
        $role->permissions()->attach($p->id);
        $filer->roles()->attach($role->id);
        $s = $this->sub($filer);

        $this->actingAs($filer->fresh())->post(route('hr.my-dtr.file-printed'), ['submission_id' => $s->id, 'scan' => $this->pdf()])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($s->fresh()->document_id);

        $other = $this->sub($this->user(['emp_category' => 'COS Non Teaching']));
        $this->actingAs($filer->fresh())->post(route('hr.my-dtr.file-printed'), ['submission_id' => $other->id, 'scan' => $this->pdf()])
            ->assertSessionHas('error');
        $this->assertNull($other->fresh()->document_id);
    }
}
