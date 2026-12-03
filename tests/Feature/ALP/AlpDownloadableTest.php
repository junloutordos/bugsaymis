<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDownloadable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ALP\Concerns\MakesAlpSigners;
use Tests\TestCase;

/** SWR-2026-0063 downloadables and 0070 report pages. */
class AlpDownloadableTest extends TestCase
{
    use MakesAlpSigners, RefreshDatabase;

    private $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->makeClub('accredited');
        $this->manager = $this->user(['alp.view', 'alp.coordinate']);
    }

    private function upload($user, string $name = 'Guide.pdf', string $bytes = '%PDF-1.4 x')
    {
        return $this->actingAs($user)->post(route('alp.downloadables.store'), ['title' => 'Adviser guide', 'file_name' => $name, 'file_base64' => 'data:application/octet-stream;base64,'.base64_encode($bytes)]);
    }

    public function test_the_coordinator_uploads_and_an_adviser_downloads(): void
    {
        $this->upload($this->adviser)->assertForbidden();
        $this->upload($this->manager)->assertSessionHasNoErrors();
        $file = AlpDownloadable::firstOrFail();

        $this->actingAs($this->adviser)->get(route('alp.downloadables.index'))->assertOk();
        $response = $this->actingAs($this->adviser)->get(route('alp.downloadables.download', $file))->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('content-disposition'));
        $this->assertStringContainsString('Guide.pdf', $response->headers->get('content-disposition'));
    }

    public function test_someone_who_advises_no_club_cannot_see_the_files(): void
    {
        $this->upload($this->manager);
        $other = $this->user(['alp.view']);

        $this->actingAs($other)->get(route('alp.downloadables.index'))->assertForbidden();
        $this->actingAs($other)->get(route('alp.downloadables.download', AlpDownloadable::first()))->assertForbidden();
    }

    public function test_only_documents_whose_content_matches_their_type_are_accepted(): void
    {
        $this->upload($this->manager, 'virus.exe', 'MZ')->assertSessionHasErrors('file_base64');
        $this->upload($this->manager, 'fake.pdf', 'MZ')->assertSessionHasErrors('file_base64');
        $this->upload($this->manager, 'Form.docx', "PK\x03\x04abc")->assertSessionHasNoErrors();
    }

    public function test_a_removed_file_is_hidden_but_the_record_is_kept(): void
    {
        $this->upload($this->manager);
        $file = AlpDownloadable::first();
        $this->actingAs($this->manager)->delete(route('alp.downloadables.destroy', $file))->assertRedirect();

        $this->actingAs($this->adviser)->get(route('alp.downloadables.download', $file))->assertNotFound();
        $this->assertNotNull($file->fresh()->removed_at);
    }

    public function test_report_pages_list_only_the_viewers_clubs(): void
    {
        $this->cycle->reports()->create(['report_type' => 'accomplishment', 'period' => 'Year-end', 'status' => 'draft', 'data' => []]);
        $rows = fn ($user) => $this->actingAs($user)->get(route('alp.reports.index', 'accomplishment'))->assertOk()->viewData('page')['props']['rows'];

        $this->assertCount(1, $rows($this->adviser));
        $this->assertCount(1, $rows($this->manager));
        $this->assertCount(0, $rows($this->user(['alp.view'])));
        $this->actingAs($this->adviser)->get(route('alp.reports.index', 'anecdotal'))->assertOk();
        $this->actingAs($this->adviser)->get('/cid/alp/reports/nonsense')->assertNotFound();
    }
}
