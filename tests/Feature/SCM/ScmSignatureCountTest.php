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

/** Each page's QR caption counts that page's own signatories (signed of total), one signature per person across the packet. */
class ScmSignatureCountTest extends TestCase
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

    private function tally(string $key): array
    {
        $svc = app(ScmSigningService::class);
        $packet = $this->packet->fresh();
        $pdf = app(ScmPdfService::class);
        $signed = $svc->printData($packet);
        $m = new \ReflectionMethod(ScmPdfService::class, 'signatureBlocks');
        $m->setAccessible(true);
        $blocks = $m->invoke($pdf, $packet->snapshot, $key, $signed, $key === 'grading_sheet' ? $svc->teacherRoster($packet) : []);
        $keys = $pdf->pageSignatories($packet->snapshot, $key, $blocks);

        return ['keys' => $keys, 'signed' => count(array_filter($keys, fn ($r) => isset($signed[$r]))), 'total' => count($keys)];
    }

    public function test_every_document_counts_its_own_printed_signatories_not_the_packet_total(): void
    {
        $packet = $this->packet->fresh();
        $packetWide = app(ScmSigningService::class)->footer($packet)['count'];
        $totals = [];
        foreach (ScmDocuments::ORDER as $key) {
            if (! isset($packet->snapshot['documents'][$key])) {
                continue;
            }
            $t = $this->tally($key);
            $this->assertSame(count(array_unique($t['keys'])), $t['total'], "$key lists a signatory twice");
            $this->assertGreaterThanOrEqual(1, $t['total'], "$key prints no signatory");
            $this->assertLessThanOrEqual($t['total'], $t['signed']);
            $totals[$key] = $t['total'];
        }
        // Pages differ: the grading sheet adds subject teachers; the standard pages don't.
        $this->assertGreaterThan($totals['class_profile'], $totals['grading_sheet']);
        $this->assertNotSame($totals['class_profile'], $totals['character_rating']);
        // The old caption said the same packet-wide number on every page.
        $this->assertSame($packetWide, app(ScmSigningService::class)->current($packet)->count());
    }

    public function test_a_signature_is_affixed_once_and_shows_on_every_page_that_prints_the_signer(): void
    {
        $packet = $this->packet->fresh();
        $adviserPages = 0;
        foreach (ScmDocuments::ORDER as $key) {
            if (! isset($packet->snapshot['documents'][$key])) {
                continue;
            }
            $t = $this->tally($key);
            if (in_array('adviser', $t['keys'], true)) {
                $adviserPages++;
                $this->assertGreaterThanOrEqual(1, $t['signed'], "the adviser signed once but $key does not show it");
            }
        }
        $this->assertGreaterThan(1, $adviserPages);
        $this->assertSame(1, app(ScmSigningService::class)->current($packet)->where('metadata.role_key', 'adviser')->count());
    }

    public function test_the_page_tally_counts_a_repeated_teacher_once(): void
    {
        $pdf = app(ScmPdfService::class);
        $vm = ['documents' => ['low_grade_report' => ['entries' => [
            ['student_id' => 1, 'sex' => 'F', 'dormer' => false, 'teachers' => [['id' => 5], ['id' => 6]]],
            ['student_id' => 2, 'sex' => 'F', 'dormer' => false, 'teachers' => [['id' => 5]]],
        ]]]];
        $blocks = ['prepared' => ['name' => 'A'], 'checked' => [[['role' => 'registrar']]], 'teachers' => []];

        $keys = $pdf->pageSignatories($vm, 'low_grade_report', $blocks);

        // The adviser and registrar once each, each teacher once, and the Life Coach (non-dormers add no Dorm Manager).
        $this->assertEqualsCanonicalizing(['adviser', 'registrar', 'life_coach', ScmSigningService::teacherKey(5), ScmSigningService::teacherKey(6)], $keys);
    }

    public function test_the_caption_reads_signed_of_total_until_complete(): void
    {
        $base = ['qr' => base64_encode('<svg/>'), 'url' => 'https://x.test/v'];
        $partial = view('scm._qr', ['sigFooter' => $base + ['count' => 3, 'total' => 8]])->render();
        $done = view('scm._qr', ['sigFooter' => $base + ['count' => 8, 'total' => 8]])->render();
        $one = view('scm._qr', ['sigFooter' => $base + ['count' => 1, 'total' => 1]])->render();

        $this->assertStringContainsString('3 of 8 signatures', $partial);
        $this->assertStringContainsString('8 signatures', $done);
        $this->assertStringNotContainsString(' of 8', $done);
        $this->assertStringContainsString('1 signature ·', $one);
    }

    public function test_the_whole_packet_and_the_academic_form_still_render(): void
    {
        $packet = $this->packet->fresh();
        $svc = app(ScmSigningService::class);
        $bytes = app(ScmPdfService::class)->render($packet->snapshot, null, $svc->printData($packet), $svc->footer($packet), $svc->teacherRoster($packet));

        $this->assertStringStartsWith('%PDF', $bytes);
    }
}
