<?php

namespace Tests\Feature\SCM;

use App\Models\AuditLog;
use App\Models\DigitalSignature;
use App\Models\SCM\ScmPacket;
use App\Models\SCM\ScmSignatory;
use App\Models\User;
use App\Services\SCM\ScmPacketService;
use App\Services\SCM\ScmPdfService;
use App\Services\SCM\ScmSignatoryResolver;
use App\Services\SCM\ScmSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmSigningTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private User $adviser;

    private User $coordinator;

    private User $registrar;

    private User $director;

    private ScmPacket $packet;

    private array $pin = ['pin' => '123456'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($sid);
        $this->makeScmClassRecord('Math 1', [$sid => 90]);

        $this->adviser = $this->grant(User::factory()->create(), ['scm.packet.view', 'scm.packet.edit', 'scm.packet.submit']);
        $this->assignAdviser($this->adviser, $this->section);
        $this->coordinator = $this->grant(User::factory()->create(), ['scm.packet.view-all', 'scm.packet.check', 'scm.packet.lock']);
        $this->registrar = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $this->director = $this->grant(User::factory()->create(), ['scm.packet.view-all']);

        ScmSignatory::create(['role_key' => 'registrar', 'display_name' => 'MARIFE D. MALLONGA', 'title' => 'Registrar', 'sort' => 1, 'user_id' => $this->registrar->id]);
        ScmSignatory::create(['role_key' => 'campus_director', 'display_name' => 'MELBA C. PATACSIL', 'title' => 'Campus Director', 'sort' => 2, 'user_id' => $this->director->id]);
        ScmSignatory::create(['role_key' => 'sco_chair', 'display_name' => 'JESSEVIM R. GALEON', 'title' => 'SCO Chairperson', 'sort' => 3, 'mode' => 'manual']);

        foreach ([$this->adviser, $this->coordinator, $this->registrar, $this->director] as $u) {
            $this->readyToSign($u);
        }
        $this->packet = $this->makeScmPacket();
    }

    private function submit(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
    }

    private function check(): void
    {
        // Check waits for the subject teachers of the Summary of Grading Sheet: they sign first.
        foreach (app(ScmSigningService::class)->teacherRoster($this->packet->fresh()) as $t) {
            $teacher = User::find($t['user_id']);
            $this->readyToSign($teacher);
            $this->actingAs($teacher)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
        }
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.check', $this->packet), $this->pin)->assertOk();
    }

    private function signs(): \Illuminate\Support\Collection
    {
        return DigitalSignature::where('signable_type', ScmPacket::class)->where('signable_id', $this->packet->id)->get();
    }

    public function test_submit_without_a_pin_on_file_is_refused_and_leaves_the_packet_a_draft(): void
    {
        $this->adviser->forceFill(['signature_pin' => null])->save();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame('draft', $this->packet->fresh()->status);
        $this->assertCount(0, $this->signs());
    }

    public function test_submit_without_a_signature_image_is_refused(): void
    {
        $this->adviser->forceFill(['electronic_signature' => null])->save();

        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true] + $this->pin)
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame('draft', $this->packet->fresh()->status);
    }

    public function test_a_wrong_or_missing_pin_does_not_submit(): void
    {
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true, 'pin' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $this->packet), ['acknowledge_incomplete' => true])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame('draft', $this->packet->fresh()->status);
        $this->assertCount(0, $this->signs());
    }

    public function test_submit_check_and_lock_each_leave_a_signature_for_the_acting_person(): void
    {
        $this->submit();
        $this->check();
        $this->actingAs($this->coordinator)->postJson(route('scm.packets.lock', $this->packet), ['override_reason' => 'Test'] + $this->pin)->assertOk();

        $by = $this->signs()->keyBy(fn ($s) => $s->metadata['role_key']);
        $this->assertSame($this->adviser->id, $by['adviser']->signer_id);
        $this->assertSame('submit', $by['adviser']->metadata['stage']);
        $this->assertSame($this->coordinator->id, $by['homeroom_coordinator']->signer_id);
        $this->assertSame($this->coordinator->id, $by['ssd_chief']->signer_id);
        $this->assertSame(1, $by['adviser']->metadata['cycle']);
    }

    public function test_the_packet_waits_for_every_signoff_and_each_holder_signs_with_their_pin(): void
    {
        $this->submit();
        $this->check();
        $svc = app(ScmSigningService::class);

        $this->assertSame(['registrar'], $svc->rolesFor($this->registrar, $this->packet->fresh()));
        $this->assertSame([], $svc->rolesFor($this->adviser, $this->packet->fresh()));
        $this->assertCount(3, $svc->roster($this->packet->fresh()));                      // registrar, campus director, SCO chair (nobody linked)

        $this->actingAs($this->registrar)->postJson(route('scm.packets.sign', $this->packet), ['pin' => '999999'])->assertStatus(422);
        $this->actingAs($this->registrar)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
        $this->actingAs($this->registrar)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertForbidden();   // nothing left for them
        $this->actingAs($this->adviser)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertForbidden();

        $roster = collect($svc->roster($this->packet->fresh()))->keyBy('role_key');
        $this->assertTrue($roster['registrar']['signed']);
        $this->assertFalse($roster['campus_director']['signed']);
        $this->assertNull($roster['sco_chair']['user_id']);                               // typed name only: cannot sign yet
    }

    public function test_lock_needs_every_signoff_or_a_recorded_reason(): void
    {
        $this->submit();
        $this->check();

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.lock', $this->packet), $this->pin)
            ->assertStatus(422)->assertJsonStructure(['message', 'pending']);
        $this->assertSame('checked', $this->packet->fresh()->status);

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.lock', $this->packet), ['override_reason' => 'Director is away'] + $this->pin)->assertOk();
        $this->assertSame('locked', $this->packet->fresh()->status);
        $log = AuditLog::where('action', 'scm.packet.lock_override')->first();
        $this->assertSame('Director is away', $log->new_values['reason']);
        $this->assertNotEmpty($log->new_values['missing']);
    }

    public function test_lock_without_override_succeeds_once_everyone_who_can_sign_has_signed(): void
    {
        ScmSignatory::where('role_key', 'sco_chair')->delete();                           // nobody left who cannot sign
        $this->submit();
        $this->check();
        $this->actingAs($this->registrar)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
        $this->actingAs($this->director)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.lock', $this->packet), $this->pin)->assertOk();
        $this->assertSame('locked', $this->packet->fresh()->status);
    }

    public function test_returning_a_packet_starts_a_new_round_and_keeps_the_old_signatures_as_history(): void
    {
        $this->submit();
        $this->check();
        $svc = app(ScmSigningService::class);
        $this->assertCount(3, $svc->current($this->packet->fresh()));                  // adviser, the subject teacher, coordinator

        $this->actingAs($this->coordinator)->postJson(route('scm.packets.return', $this->packet), ['reason' => 'Fix the narrative'])->assertOk();

        $fresh = $this->packet->fresh();
        $this->assertSame(2, $fresh->sign_cycle);
        $this->assertCount(0, $svc->current($fresh));
        $this->assertCount(3, $this->signs());                                            // history is kept
        $this->actingAs($this->adviser)->postJson(route('scm.packets.submit', $fresh), ['acknowledge_incomplete' => true] + $this->pin)->assertOk();
        $this->assertSame(2, $this->signs()->filter(fn ($s) => $s->metadata['cycle'] === 2)->count() + 1);
    }

    public function test_the_student_conduct_officer_follows_the_grade_level(): void
    {
        $junior = User::factory()->create();
        $senior = User::factory()->create();
        ScmSignatory::create(['role_key' => 'student_conduct_officer', 'display_name' => 'LILY DALE M. SUBLA', 'title' => 'Student Conduct Officer', 'sort' => 4, 'user_id' => $junior->id, 'grade_min' => 7, 'grade_max' => 9]);
        ScmSignatory::create(['role_key' => 'student_conduct_officer_sh', 'base_role' => 'student_conduct_officer', 'display_name' => 'KEITH R. SALANG', 'title' => 'Student Conduct Officer', 'sort' => 5, 'user_id' => $senior->id, 'grade_min' => 10, 'grade_max' => 12]);
        $g10 = $this->makeScmSection(10);

        $resolver = app(ScmSignatoryResolver::class);
        $this->assertSame($junior->id, $resolver->userIdFor('student_conduct_officer', $this->section->id, $this->sy->id));
        $this->assertSame($senior->id, $resolver->userIdFor('student_conduct_officer', $g10->id, $this->sy->id));
        $this->assertCount(1, array_filter($resolver->resolve($g10->id, $this->sy->id), fn ($r) => $r['role_key'] === 'student_conduct_officer'));
    }

    public function test_an_unlinked_role_with_no_office_holder_prints_its_typed_name_but_cannot_sign(): void
    {
        $row = collect(app(ScmSignatoryResolver::class)->resolve($this->section->id, $this->sy->id))->firstWhere('role_key', 'sco_chair');

        $this->assertSame('JESSEVIM R. GALEON', $row['name']);
        $this->assertNull($row['user_id']);
    }

    public function test_the_pdf_shows_the_signers_name_and_digital_signature_stamp(): void
    {
        $this->submit();
        $this->check();
        $this->actingAs($this->registrar)->postJson(route('scm.packets.sign', $this->packet), $this->pin)->assertOk();
        $packet = $this->packet->fresh();
        $svc = app(ScmSigningService::class);

        $signed = $svc->printData($packet);
        $this->assertArrayHasKey('adviser', $signed);
        $this->assertArrayHasKey('registrar', $signed);
        $this->assertStringStartsWith('data:image/png;base64,', $signed['registrar']['image']);

        $vm = app(ScmPacketService::class)->viewModel($packet);
        $html = view('scm._signatures', [
            'blocks' => (new \ReflectionMethod(ScmPdfService::class, 'signatureBlocks'))->invoke(app(ScmPdfService::class), $vm, 'class_profile', $signed),
            'sigFooter' => $svc->footer($packet),
        ])->render();
        $this->assertStringContainsString('Digitally signed', $html);
        $this->assertStringContainsString('Digitally signed document', $html);            // the QR verification caption

        $bytes = app(ScmPdfService::class)->render($vm, null, $signed, $svc->footer($packet));
        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_an_unsigned_packet_prints_blank_signature_lines_without_a_footer(): void
    {
        $packet = $this->packet;
        $vm = app(ScmPacketService::class)->viewModel($packet);
        $bytes = app(ScmPdfService::class)->render($vm);

        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertNull(app(ScmSigningService::class)->footer($packet));
    }

    public function test_signers_see_the_packet_in_their_inbox_and_can_sign_it_there(): void
    {
        $this->submit();
        $this->check();

        $this->actingAs($this->registrar)->get(route('approvals.inbox'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('tabs', fn ($tabs) => $tabs->where('0.type', 'scm_packet_signatures')->where('0.count', 1)->etc()));
        $this->actingAs($this->adviser)->get(route('approvals.inbox'))->assertForbidden();   // not an approver and holds no sign-off role

        $this->actingAs($this->registrar)->postJson(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), ['pin' => '000000'])->assertStatus(422);
        $this->actingAs($this->registrar)->post(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), $this->pin)->assertRedirect();
        $this->assertTrue(collect(app(ScmSigningService::class)->roster($this->packet->fresh()))->firstWhere('role_key', 'registrar')['signed']);
        $this->actingAs($this->director)->post(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), $this->pin)->assertRedirect();
    }

    public function test_someone_the_packet_is_not_waiting_on_cannot_sign_through_the_inbox(): void
    {
        $this->submit();
        $this->check();
        $other = $this->grant(User::factory()->create(), ['scm.packet.view-all']);
        $this->readyToSign($other);
        ScmSignatory::create(['role_key' => 'cid_chief', 'display_name' => 'X', 'title' => 'CID Chief', 'sort' => 9, 'user_id' => $this->coordinator->id]);   // links someone else

        $this->actingAs($other)->post(route('approvals.approve', ['type' => 'scm_packet_signatures', 'id' => $this->packet->id]), $this->pin)->assertForbidden();
    }

    public function test_the_show_page_exposes_the_signing_panel(): void
    {
        $this->submit();
        $this->check();

        $this->actingAs($this->registrar)->get(route('scm.packets.show', $this->packet))->assertOk()
            ->assertInertia(fn ($page) => $page->where('abilities.signoff', true)->where('signing.my_roles', ['registrar'])->where('signing.has_pin', true)->has('signing.roster', 3));
    }

    public function test_revert_command_dry_runs_then_returns_submitted_and_checked_packets_but_never_locked_ones(): void
    {
        \Illuminate\Support\Facades\Storage::fake('s3');
        $admin = User::factory()->create();
        $submitted = $this->packet;
        $submitted->update(['status' => 'submitted', 'submitted_at' => now(), 'snapshot' => ['x' => 1]]);
        $checked = $this->makeScmPacket(2);
        $checked->update(['status' => 'checked']);
        $locked = $this->makeScmPacket(3);
        $locked->update(['status' => 'locked']);

        $this->artisan('scm:revert-for-signing')->assertSuccessful();
        $this->assertSame('submitted', $submitted->fresh()->status);                      // dry run changes nothing

        $this->artisan('scm:revert-for-signing', ['--apply' => true, '--user' => $admin->id])->assertSuccessful();

        $this->assertSame('draft', $submitted->fresh()->status);
        $this->assertSame('draft', $checked->fresh()->status);
        $this->assertSame('locked', $locked->fresh()->status);
        $this->assertSame(2, $submitted->fresh()->sign_cycle);
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('s3')->allFiles('backups'));
    }

    public function test_revert_command_can_skip_packets_that_were_already_signed(): void
    {
        \Illuminate\Support\Facades\Storage::fake('s3');
        $admin = User::factory()->create();
        $signed = $this->packet;
        $signed->update(['status' => 'submitted', 'submitted_at' => now(), 'snapshot' => ['x' => 1]]);
        $unsigned = $this->makeScmPacket(2);
        $unsigned->update(['status' => 'submitted', 'submitted_at' => now(), 'snapshot' => ['x' => 1]]);

        $this->artisan('scm:revert-for-signing', ['--apply' => true, '--user' => $admin->id, '--except' => [$signed->id]])->assertSuccessful();

        $this->assertSame('submitted', $signed->fresh()->status, 'the skipped packet is untouched');
        $this->assertSame(1, $signed->fresh()->sign_cycle);
        $this->assertSame('draft', $unsigned->fresh()->status);
        $backup = json_decode(\Illuminate\Support\Facades\Storage::disk('s3')->get(\Illuminate\Support\Facades\Storage::disk('s3')->allFiles('backups')[0]), true);
        $this->assertSame([$unsigned->id], array_column($backup, 'id'), 'the backup holds only the packets being reverted');
    }

    public function test_all_advisers_of_a_section_are_named_on_the_packet(): void
    {
        $second = User::factory()->create();
        $this->assignAdviser($second, $this->section);

        $names = app(\App\Services\PersonNameFormatter::class);
        $expected = $names->formal($this->adviser).' / '.$names->formal($second);
        $this->assertSame($expected, app(ScmPacketService::class)->viewModel($this->packet)['meta']['adviser']);
    }
}
