<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmPdfTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $a = $this->makeScmStudent('PEÑA', 'Joaquín', 'M', ['schocat' => 'City']);   // non-ASCII on purpose
        $b = $this->makeScmStudent('BRAVO', 'Bea', 'F', ['schocat' => 'Regional']);
        $this->enrollScm($a);
        $this->enrollScm($b);
        $this->makeScmClassRecord('Math 1', [$a => 95, $b => 45]);                          // b has a low grade
        ScmSignatory::create(['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'sort' => 1]);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->readyToSign($this->adviser);
        $this->assignAdviser($this->adviser, $this->section);
        $this->packet = $this->makeScmPacket();
    }

    private function assertPdf($response, string $label = ''): void
    {
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('%PDF', substr($response->getContent(), 0, 4), $label);
    }

    public function test_every_document_renders_on_its_own(): void
    {
        foreach (ScmDocuments::ORDER as $key) {
            $this->assertPdf($this->actingAs($this->adviser)->get(route('scm.packets.pdf', [$this->packet, $key])), $key);
        }
    }

    public function test_combined_packet_mixes_portrait_and_landscape_pages(): void
    {
        $pdf = $this->actingAs($this->adviser)->get(route('scm.packets.pdf', $this->packet))->getContent();

        preg_match_all('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf, $m, PREG_SET_ORDER);
        $portrait = count(array_filter($m, fn ($x) => (float) $x[1] < (float) $x[2]));
        $landscape = count(array_filter($m, fn ($x) => (float) $x[1] > (float) $x[2]));

        $this->assertGreaterThan(0, $portrait);
        $this->assertGreaterThan(0, $landscape);
    }

    public function test_combined_packet_is_larger_than_any_single_document(): void
    {
        $single = strlen($this->actingAs($this->adviser)->get(route('scm.packets.pdf', [$this->packet, 'class_profile']))->getContent());
        $all = $this->actingAs($this->adviser)->get(route('scm.packets.pdf', $this->packet));

        $this->assertPdf($all, 'combined');
        $this->assertGreaterThan($single, strlen($all->getContent()));
    }

    public function test_unknown_document_key_is_404(): void
    {
        $this->actingAs($this->adviser)->get('/scm/packets/'.$this->packet->id.'/pdf/not_a_document')->assertNotFound();
    }

    public function test_other_sections_adviser_is_forbidden(): void
    {
        $other = $this->grant(User::factory()->create(), ['scm.packet.view']);
        $this->assignAdviser($other, $this->makeScmSection(7));

        $this->actingAs($other)->get(route('scm.packets.pdf', $this->packet))->assertForbidden();
    }

    public function test_a_frozen_packet_renders_without_touching_class_record_tables(): void
    {
        $this->actingAs($this->adviser)->post(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true, 'pin' => '123456'])->assertRedirect();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertPdf($this->actingAs($this->adviser)->get(route('scm.packets.pdf', $this->packet->fresh())));
        $touched = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'class_record') || str_contains($q, 'homeroom_attendance'));

        $this->assertCount(0, $touched, 'a frozen packet must render from its snapshot only');
    }

    public function test_pdf_service_rejects_a_document_that_is_not_in_the_view_model(): void
    {
        $vm = app(ScmPacketService::class)->viewModel($this->packet);
        unset($vm['documents']['directors_list']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\SCM\ScmPdfService::class)->render($vm, 'directors_list');
    }
}
