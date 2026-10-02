<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ScmPacketServiceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ScmPacketService $svc;

    private int $studentA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->svc = app(ScmPacketService::class);

        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $this->studentA = $this->makeScmStudent('ALPHA', 'Al', 'M', ['schocat' => 'City']);
        $this->enrollScm($this->studentA);
        $this->makeScmClassRecord('Math 1', [$this->studentA => 90]);
        ScmSignatory::create(['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'sort' => 1]);
    }

    public function test_generate_is_idempotent(): void
    {
        $a = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $b = $this->svc->generate($this->section->id, $this->sy->id, 1);

        $this->assertSame($a->id, $b->id);
        $this->assertSame('draft', $a->status);
    }

    public function test_view_model_has_documents_roster_and_signatories(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $vm = $this->svc->viewModel($packet);

        $this->assertSame([$this->studentA], array_column($vm['roster'], 'id'));
        $this->assertArrayHasKey('class_profile', $vm['documents']);
        $this->assertSame('MARIFE D. MALLONGA', $vm['signatories'][0]['name']);
        $this->assertSame(1, $vm['documents']['class_profile']['total']);
    }

    public function test_submit_freezes_the_output_even_if_source_data_changes(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $this->svc->submit($packet, User::factory()->create()->id);
        $before = json_encode($this->svc->viewModel($packet->fresh()));

        \DB::table('class_record_scores')->update(['score' => 10]);                 // wreck the grades
        ScmSignatory::where('role_key', 'registrar')->update(['display_name' => 'SOMEONE ELSE']);

        $this->assertSame($before, json_encode($this->svc->viewModel($packet->fresh())));
        $this->assertStringContainsString('MARIFE D. MALLONGA', $before);
    }

    public function test_illegal_transitions_are_rejected(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);

        try {
            $this->svc->check($packet, User::factory()->create()->id);               // draft → checked is illegal
            $this->fail('Expected a 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_full_workflow_unlock_and_audit_trail(): void
    {
        [$u1, $u2, $u3, $u4] = User::factory()->count(4)->create()->pluck('id')->all();
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $this->svc->submit($packet, $u1);
        $this->svc->check($packet->fresh(), $u2);
        $this->svc->lock($packet->fresh(), $u3);
        $this->assertSame('locked', $packet->fresh()->status);

        $this->svc->unlock($packet->fresh(), $u4, 'Wrong section data');
        $fresh = $packet->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->snapshot);
        $this->assertNull($fresh->locked_at);

        $actions = AuditLog::where('auditable_type', \App\Models\SCM\ScmPacket::class)->where('action', 'like', 'scm.packet.%')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['scm.packet.submit', 'scm.packet.check', 'scm.packet.lock', 'scm.packet.unlock'], $actions);
    }

    public function test_narratives_of_withdrawn_students_are_kept_but_not_rendered(): void
    {
        $packet = $this->svc->generate($this->section->id, $this->sy->id, 1);
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        $this->enrollScm($gone, null, 'withdrawn');
        ScmNarrative::create(['packet_id' => $packet->id, 'student_id' => $gone, 'kind' => 'anecdotal', 'subject_key' => '', 'fields' => ['narrative' => 'x']]);

        $vm = $this->svc->viewModel($packet);

        $this->assertArrayNotHasKey("{$gone}|anecdotal|", $vm['narratives']);
        $this->assertSame(1, ScmNarrative::where('student_id', $gone)->count());
    }
}
