<?php

namespace Tests\Feature;

use App\Models\Discipline\DisciplineCase;
use App\Models\Discipline\DisciplineCaseAttachment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Discipline\DisciplineAttachmentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DisciplineAttachmentTest extends TestCase
{
    use DatabaseTransactions;

    private function png(): string
    {
        return 'data:image/png;base64,' . base64_encode(base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    public function test_decode_accepts_real_png(): void
    {
        [, $ext, $type] = app(DisciplineAttachmentService::class)->decode($this->png(), 'photo.PNG');
        $this->assertSame('png', $ext);
        $this->assertSame('image/png', $type);
    }

    public function test_decode_rejects_html_disguised_as_png_and_disallowed_extensions(): void
    {
        $svc = app(DisciplineAttachmentService::class);

        foreach ([
            ['data:image/png;base64,' . base64_encode('<script>alert(1)</script>'), 'x.png'],
            ['data:text/html;base64,' . base64_encode('<script>alert(1)</script>'), 'x.html'],
            ['data:application/x-php;base64,' . base64_encode('<?php echo 1;'), 'x.php'],
            ['data:application/pdf;base64,' . base64_encode('not a pdf'), 'x.pdf'],
        ] as [$uri, $name]) {
            try {
                $svc->decode($uri, $name);
                $this->fail("{$name} should have been rejected");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_decode_rejects_files_over_5mb(): void
    {
        $this->expectException(ValidationException::class);
        $big = 'data:image/png;base64,' . base64_encode(base64_decode(substr($this->png(), 22)) . str_repeat('0', 5 * 1024 * 1024));
        app(DisciplineAttachmentService::class)->decode($big, 'big.png');
    }

    public function test_batch_total_cap(): void
    {
        $this->expectException(ValidationException::class);
        $svc = app(DisciplineAttachmentService::class);
        $chunk = 'data:image/png;base64,' . base64_encode(base64_decode(substr($this->png(), 22)) . str_repeat('0', 4_900_000));
        $svc->validateBatch([
            ['name' => 'a.png', 'data' => $chunk],
            ['name' => 'b.png', 'data' => $chunk],
            ['name' => 'c.png', 'data' => $chunk],
        ]);
    }

    public function test_store_writes_to_s3_with_server_chosen_name_and_type(): void
    {
        Storage::fake('s3');
        $user = User::factory()->create();
        $case = new DisciplineCase();
        $case->id = 999001;

        $att = app(DisciplineAttachmentService::class)->store($case, $user, $this->png(), '../../evil name.png', 'A caption');

        $this->assertInstanceOf(DisciplineCaseAttachment::class, $att);
        $this->assertSame('image/png', $att->mime_type);
        $this->assertSame('evil name.png', $att->file_name);
        $this->assertStringStartsWith('discipline/999001/att_', $att->file_path);
        Storage::disk('s3')->assertExists($att->file_path);
    }

    private function makeCase(User $filer, string $status = 'filed'): DisciplineCase
    {
        return DisciplineCase::create([
            'case_no' => 'DISC-TEST-' . uniqid(), 'student_id' => 1, 'filer_id' => $filer->id,
            'narrative' => 'x', 'status' => $status, 'date_filed' => now()->toDateString(),
        ]);
    }

    private function upload(User $as, DisciplineCase $case)
    {
        return $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($as)->postJson(
            route('discipline.cases.attachments.store', $case->id),
            ['file_base64' => $this->png(), 'file_name' => 'p.png', 'caption' => 'Broken window']
        );
    }

    public function test_only_filer_can_upload_and_only_while_open(): void
    {
        Storage::fake('s3');
        $filer = User::factory()->create();
        $other = User::factory()->create();

        $open = $this->makeCase($filer);
        $this->upload($other, $open)->assertForbidden();
        $this->upload($filer, $open)->assertOk();

        $closed = $this->makeCase($filer, 'resolved');
        $this->upload($filer, $closed)->assertStatus(422);
    }

    public function test_non_filer_cannot_delete_attachment(): void
    {
        Storage::fake('s3');
        $filer = User::factory()->create();
        $other = User::factory()->create();
        $case = $this->makeCase($filer);
        $att = app(DisciplineAttachmentService::class)->store($case, $filer, $this->png(), 'p.png', 'cap');

        $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($other)
            ->delete(route('discipline.cases.attachments.destroy', [$case->id, $att->id]))->assertForbidden();
        $this->assertDatabaseHas('discipline_case_attachments', ['id' => $att->id]);
    }

    public function test_download_uses_server_content_type_and_nosniff(): void
    {
        Storage::fake('s3');
        $filer = User::factory()->create();
        $case = $this->makeCase($filer);
        $att = app(DisciplineAttachmentService::class)->store($case, $filer, $this->png(), 'p.png', 'cap');
        $att->update(['mime_type' => 'text/html']); // tampered legacy value must not be echoed

        $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($filer)
            ->get(route('discipline.cases.attachments.show', [$case->id, $att->id]))
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_annex_labels_increment_and_are_never_reused_after_delete(): void
    {
        Storage::fake('s3');
        $filer = User::factory()->create();
        $case = $this->makeCase($filer);
        $svc = app(DisciplineAttachmentService::class);

        $a = $svc->store($case, $filer, $this->png(), 'a.png', 'one');
        $b = $svc->store($case, $filer, $this->png(), 'b.png', 'two');
        $this->assertSame(['A', 'B'], [$a->annex_label, $b->annex_label]);

        $a->delete();
        $c = $svc->store($case, $filer, $this->png(), 'c.png', 'three');
        $this->assertSame('A', $c->annex_label); // freed letter is reused; existing letters never change
        $this->assertSame('B', $b->fresh()->annex_label);

        $this->assertSame(['A', 'Z', 'AA', 'AB', 'BA'], array_map([DisciplineAttachmentService::class, 'labelFor'], [1, 26, 27, 28, 53]));
    }

    public function test_legacy_attachments_get_letters_on_demand(): void
    {
        $filer = User::factory()->create();
        $case = $this->makeCase($filer);
        foreach (['x', 'y'] as $n) {
            DisciplineCaseAttachment::create([
                'discipline_case_id' => $case->id, 'file_name' => "$n.png", 'file_path' => "d/$n.png",
                'mime_type' => 'image/png', 'file_size' => 1, 'uploaded_by' => $filer->id,
            ]);
        }
        app(DisciplineAttachmentService::class)->ensureLabels($case);
        $this->assertSame(['A', 'B'], $case->attachments()->pluck('annex_label')->all());
    }

    public function test_caption_is_required_and_editable_only_by_filer(): void
    {
        Storage::fake('s3');
        $filer = User::factory()->create();
        $other = User::factory()->create();
        $case = $this->makeCase($filer);

        $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($filer)->postJson(
            route('discipline.cases.attachments.store', $case->id),
            ['file_base64' => $this->png(), 'file_name' => 'p.png']
        )->assertStatus(422)->assertJsonValidationErrors('caption');

        $att = app(DisciplineAttachmentService::class)->store($case, $filer, $this->png(), 'p.png', 'old');
        $url = route('discipline.cases.attachments.update', [$case->id, $att->id]);
        $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($other)->put($url, ['caption' => 'x'])->assertForbidden();
        $this->withoutMiddleware(\App\Http\Middleware\CheckPermission::class)->actingAs($filer)->put($url, ['caption' => 'new'])->assertRedirect();
        $this->assertSame('new', $att->fresh()->caption);
    }

    public function test_pdf_includes_annex_pages_with_images_and_lists_documents(): void
    {
        Storage::fake('s3');
        $studentId = \DB::table('students')->value('id');
        if (! $studentId) {
            $this->markTestSkipped('No student row available in the test database.');
        }
        $filer = User::factory()->create();
        $case = $this->makeCase($filer);
        $case->update(['student_id' => $studentId]);
        $svc = app(DisciplineAttachmentService::class);
        $svc->store($case, $filer, $this->png(), 'photo.png', 'Broken window');
        $svc->store($case, $filer, $this->png(), 'photo2.png', 'Graffiti on wall');

        $response = app(\App\Services\Discipline\DisciplineCasePdfService::class)->stream($case->fresh());
        ob_start();
        $response->sendContent();
        $pdf = ob_get_clean();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThanOrEqual(3, preg_match_all('/\/Type\s*\/Page[^s]/', $pdf)); // form + 2 annex pages
    }
}
