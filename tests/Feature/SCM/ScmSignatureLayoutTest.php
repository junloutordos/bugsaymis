<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmDocuments;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Consolidated Character Rating Report carries the SCO and SCO Chair; every verification QR sits below the signatories. */
class ScmSignatureLayoutTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private ScmPacket $packet;

    private array $pin = ['pin' => '123456'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $scores = [];
        foreach (range(1, 30) as $i) {
            $sid = $this->makeScmStudent('STUDENT'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Stu', $i % 2 ? 'M' : 'F');
            $this->enrollScm($sid);
            $scores[$sid] = 60 + $i;
        }
        $record = $this->makeScmClassRecord('Math 1', $scores);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $junior = User::factory()->create();
        $senior = User::factory()->create();
        ScmSignatory::create(['role_key' => 'student_conduct_officer', 'display_name' => 'LILY DALE M. SUBLA', 'title' => 'Student Conduct Officer', 'sort' => 4, 'user_id' => $junior->id, 'grade_min' => 7, 'grade_max' => 9]);
        ScmSignatory::create(['role_key' => 'student_conduct_officer_sh', 'base_role' => 'student_conduct_officer', 'display_name' => 'KEITH R. SALANG', 'title' => 'Student Conduct Officer', 'sort' => 5, 'user_id' => $senior->id, 'grade_min' => 10, 'grade_max' => 12]);
        ScmSignatory::create(['role_key' => 'sco_chair', 'display_name' => 'JESSEVIM R. GALEON', 'title' => 'SCO Chairperson', 'sort' => 6, 'mode' => 'manual']);
        foreach ([$this->adviser, $record->teacher] as $u) {
            $this->readyToSign($u);
        }
        $this->packet = $this->makeScmPacket();
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
        $this->actingAs($record->teacher)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
    }

    private function blocks(string $key): array
    {
        $svc = app(ScmSigningService::class);
        $packet = $this->packet->fresh();
        $m = new \ReflectionMethod(ScmPdfService::class, 'signatureBlocks');
        $m->setAccessible(true);

        return $m->invoke(app(ScmPdfService::class), $packet->snapshot, $key, $svc->printData($packet), []);
    }

    private function pages(string $bytes): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-z])#', $bytes);
    }

    public function test_the_page_is_titled_consolidated_character_rating_report(): void
    {
        $this->assertSame('Consolidated Character Rating Report', ScmDocuments::TITLES['character_rating']);
    }

    public function test_the_character_rating_prints_the_sco_of_the_grade_and_the_chair(): void
    {
        $by = collect(app(\App\Services\SCM\ScmSignatoryResolver::class)->resolve($this->packet->section_id, $this->packet->school_year_id))->keyBy('role_key');
        $people = collect($this->blocks('character_rating')['checked'])->flatten(1);

        $sco = $people->where('title', 'Student Conduct Officer');
        $this->assertCount(1, $sco);                                                      // Grade 7: one SCO (the Grade 7-9 one), never both
        $this->assertSame($by['student_conduct_officer']['name'], $sco->first()['name']);
        $this->assertSame($by['sco_chair']['name'], $people->firstWhere('title', 'SCO Chairperson')['name']);
    }

    public function test_the_qr_comes_after_the_last_signatory_row(): void
    {
        $svc = app(ScmSigningService::class);
        $packet = $this->packet->fresh();
        $html = view('scm._signatures', ['blocks' => $this->blocks('character_rating'), 'sigFooter' => $svc->footer($packet)])->render();

        $this->assertStringContainsString('Verification QR', $html);
        $this->assertGreaterThan(strrpos($html, 'sigs-role'), strpos($html, 'Verification QR'));
    }

    public function test_adding_the_qr_never_adds_a_page_to_any_document(): void
    {
        $svc = app(ScmSigningService::class);
        $packet = $this->packet->fresh();
        $vm = app(ScmPacketService::class)->viewModel($packet);
        $pdf = app(ScmPdfService::class);
        $signed = $svc->printData($packet);
        $teachers = $svc->teacherRoster($packet);

        foreach (array_filter(ScmDocuments::ORDER, fn ($k) => isset($vm['documents'][$k])) as $key) {
            $without = $this->pages($pdf->render($vm, $key, $signed, null, $teachers));
            $with = $this->pages($pdf->render($vm, $key, $signed, $svc->footer($packet), $teachers));
            $this->assertGreaterThanOrEqual(1, $without, "{$key} rendered no pages");
            $this->assertSame($without, $with, "{$key}: the QR pushed the signatures onto another page");
        }
    }

    /** A fully signed packet repeats every drawn signature on every document; that HTML passes mPDF's 1 MB pcre.backtrack_limit (ERR-2026-0212). */
    public function test_a_heavily_signed_packet_renders_past_the_default_pcre_backtrack_limit(): void
    {
        $im = imagecreatetruecolor(140, 140);
        for ($x = 0; $x < 140; $x++) {
            for ($y = 0; $y < 140; $y++) {
                imagesetpixel($im, $x, $y, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagepng($im, null, 0);
        $uri = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        $packet = $this->packet->fresh();
        $signed = array_map(fn ($s) => ['image' => $uri] + $s, app(ScmSigningService::class)->printData($packet));
        foreach (['registrar', 'cid_chief', 'adviser', 'student_conduct_officer', 'sco_chair', 'guidance_counselor'] as $role) {
            $signed[$role] ??= ['image' => $uri, 'signed_at' => now()->toISOString(), 'name' => strtoupper($role)];
        }

        $before = ini_get('pcre.backtrack_limit');
        $bytes = app(ScmPdfService::class)->render($packet->snapshot, null, $signed, null, []);

        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertSame($before, ini_get('pcre.backtrack_limit'), 'the raised limit is restored');
    }
}
