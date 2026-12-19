<?php

namespace Tests\Feature\IHeat;

use App\Models\Committee;
use App\Models\DigitalSignature;
use App\Models\HR\HazardSetting;
use App\Models\IHeat\Assessment;
use App\Models\IHeat\Cycle;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\IHeat\IHeatSigningService;
use App\Services\IHeat\IHeatWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AssumesSignatureImage;
use Tests\TestCase;

/** The PIN gate and the e-signatures on iHEAT: submission, each committee approval, and the cycle roster. */
class IHeatSigningTest extends TestCase
{
    use AssumesSignatureImage;
    use RefreshDatabase;

    private User $employee;
    private User $chair;
    private User $m1;
    private User $outsider;
    private Cycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->employee = $this->person('Emp Loyee');
        $this->chair    = $this->person('Chair Person');
        $this->m1       = $this->person('Member One');
        $this->outsider = $this->person('Out Sider');

        $committee = Committee::create(['name' => 'Hazard Allowance Committee', 'head_id' => $this->chair->id]);
        $committee->members()->attach($this->m1->id, ['role' => 'member']);
        HazardSetting::create(['committee_id' => $committee->id]);

        $this->cycle = $this->flow()->openCycle($this->chair, '2026 Assessment', '2026-12-01', '2026-12-31');
    }

    private function person(string $name): User
    {
        $u = User::factory()->create(['name' => $name, 'status' => 'active', 'emp_category' => 'Plantilla Non-Teaching', 'badge_id' => (string) random_int(1000, 999999)]);
        app(DigitalSignatureService::class)->setPin($u, '123456');

        return $u->fresh();
    }

    private function flow(): IHeatWorkflowService
    {
        return app(IHeatWorkflowService::class);
    }

    private function signing(): IHeatSigningService
    {
        return app(IHeatSigningService::class);
    }

    private function draft(): Assessment
    {
        $a = $this->flow()->startOrGet($this->employee, $this->cycle);

        return $this->flow()->saveDraft($a, $this->employee, [
            'a' => 4, 'b' => ['biological' => 2, 'chemical' => 5, 'physical' => 2, 'radiological' => 1, 'mechanical_electrical' => 1, 'environmental' => 1, 'disaster_emergency' => 1],
            'c' => 5, 'd' => 1, 'e' => [],
        ], 'Chemistry Laboratory');
    }

    private function submitted(): Assessment
    {
        return $this->flow()->submit($this->draft()->fresh(), $this->employee, true, null, '123456');
    }

    private function hash(): string
    {
        return $this->signing()->rosterBlock($this->cycle)['hash'];
    }

    private function refusedPin(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected the PIN to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pin', $e->errors());
        }
    }

    public function test_submit_needs_the_pin_and_nothing_changes_without_it(): void
    {
        $a = $this->draft();

        $this->refusedPin(fn () => $this->flow()->submit($a->fresh(), $this->employee, true, null, null));
        $this->refusedPin(fn () => $this->flow()->submit($a->fresh(), $this->employee, true, null, '000000'));

        $this->assertSame(Assessment::DRAFT, $a->fresh()->status);
        $this->assertSame(0, DigitalSignature::count());
    }

    public function test_a_signed_submission_is_sealed_and_reads_valid(): void
    {
        $a = $this->submitted();

        $this->assertDatabaseHas('digital_signatures', ['signable_type' => Assessment::class, 'signable_id' => $a->id, 'signer_id' => $this->employee->id]);
        $this->assertSame('signed', $this->signing()->assessmentBlock($a->fresh())['employee']['state']);
    }

    public function test_correcting_a_submission_needs_the_pin_and_is_signed_again(): void
    {
        $a = $this->submitted();
        $answers = array_merge($a->answers, ['a' => 3]);

        $this->refusedPin(fn () => $this->flow()->revise($a->fresh(), $this->employee, $answers, 'Chemistry Laboratory', null, null));
        $this->assertSame(1, $a->fresh()->revision);

        $this->flow()->revise($a->fresh(), $this->employee, $answers, 'Chemistry Laboratory', null, '123456');
        $this->assertSame(2, $a->fresh()->revision);
        $this->assertSame(2, DigitalSignature::where('signable_id', $a->id)->count());
        $this->assertSame('signed', $this->signing()->assessmentBlock($a->fresh())['employee']['state']);
    }

    public function test_a_submission_changed_after_signing_reads_changed(): void
    {
        $a = $this->submitted();
        $a->update(['workstation' => 'Somewhere else']);

        $this->assertSame('changed', $this->signing()->assessmentBlock($a->fresh())['employee']['state']);
    }

    public function test_approving_is_signed_but_returning_and_declining_are_not(): void
    {
        $a = $this->flow()->beginReview($this->submitted(), $this->chair);
        $rev = $a->fresh()->revision;

        $this->refusedPin(fn () => $this->flow()->decide($a->fresh(), $this->chair, $rev, 'approved', null, [], null));
        $this->assertSame('pending', $a->signoffs()->where('user_id', $this->chair->id)->value('decision'));

        $this->flow()->decide($a->fresh(), $this->chair, $rev, 'approved', 'Looks right', [], '123456');
        $this->flow()->decide($a->fresh(), $this->m1, $rev, 'returned', 'Please fix the workstation', [], null);

        $block = $this->signing()->assessmentBlock($a->fresh());
        $byName = collect($block['committee'])->keyBy('name');
        $this->assertSame('signed', $byName['Chair Person']['state']);
        $this->assertSame('pending', $byName['Member One']['state']);
        $this->assertSame(1, DigitalSignature::where('signable_id', $a->id)->where('signer_id', $this->chair->id)->count());
    }

    public function test_an_adjustment_resets_approvals_and_their_signatures_stop_counting(): void
    {
        $a = $this->flow()->beginReview($this->submitted(), $this->chair);
        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'approved', null, [], '123456');
        $this->flow()->adjust($a->fresh(), $this->m1, $a->fresh()->revision, 'd', 2, 'Controls are partial');

        $chair = collect($this->signing()->assessmentBlock($a->fresh())['committee'])->firstWhere('name', 'Chair Person');
        $this->assertSame('pending', $chair['state']);
        $this->assertNull($chair['signed_at']);
    }

    public function test_only_committee_members_sign_the_roster_and_it_needs_the_pin(): void
    {
        $this->submitted();

        $this->expectException(HttpException::class);
        $this->signing()->signRoster($this->cycle, $this->outsider, '123456', $this->hash());
    }

    public function test_roster_goes_from_draft_to_certified_as_each_member_signs(): void
    {
        $this->submitted();
        $this->assertSame('draft', $this->signing()->rosterBlock($this->cycle)['state']);

        $this->refusedPin(fn () => $this->signing()->signRoster($this->cycle, $this->chair, null, $this->hash()));
        $this->assertSame(0, DigitalSignature::where('signable_type', Cycle::class)->count());

        $this->signing()->signRoster($this->cycle, $this->chair, '123456', $this->hash());
        $block = $this->signing()->rosterBlock($this->cycle);
        $this->assertSame('partial', $block['state']);
        $this->assertSame([1, 2], [$block['signed'], $block['of']]);

        $this->signing()->signRoster($this->cycle, $this->m1, '123456', $this->hash());
        $this->assertSame('certified', $this->signing()->rosterBlock($this->cycle)['state']);
    }

    public function test_roster_signatures_go_stale_when_the_roster_changes(): void
    {
        $first = $this->submitted();
        $this->signing()->signRoster($this->cycle, $this->chair, '123456', $this->hash());

        $other = $this->person('Late Comer');
        $b = $this->flow()->startOrGet($other, $this->cycle);
        $this->flow()->saveDraft($b, $other, $first->answers, 'Library');
        $this->flow()->submit($b->fresh(), $other, true, null, '123456');

        $block = $this->signing()->rosterBlock($this->cycle);
        $this->assertSame('draft', $block['state']);
        $this->assertSame('changed', collect($block['slots'])->firstWhere('name', 'Chair Person')['state']);
    }

    public function test_the_submit_endpoint_refuses_without_the_pin_and_accepts_with_it(): void
    {
        $a = $this->draft();

        $this->actingAs($this->employee)->postJson('/iheat/submit', ['consent' => true])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->actingAs($this->employee)->postJson('/iheat/submit', ['consent' => true, 'pin' => '999999'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->assertSame(Assessment::DRAFT, $a->fresh()->status);

        $this->actingAs($this->employee)->postJson('/iheat/submit', ['consent' => true, 'pin' => '123456'])->assertOk();
        $this->assertSame(Assessment::SUBMITTED, $a->fresh()->status);
    }

    public function test_the_roster_sign_endpoint_is_for_committee_members_with_the_pin(): void
    {
        $this->submitted();
        $url = "/iheat/reports/roster/{$this->cycle->id}/sign";

        $this->actingAs($this->outsider)->postJson($url, ['pin' => '123456', 'roster_hash' => $this->hash()])->assertForbidden();
        $this->actingAs($this->chair)->postJson($url, ['roster_hash' => $this->hash()])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->actingAs($this->chair)->postJson($url, ['pin' => '123456', 'roster_hash' => $this->hash()])->assertOk()->assertJsonPath('sign.signed', 1);
    }

    public function test_the_printable_assessment_and_roster_render_in_every_signing_state(): void
    {
        $a = $this->submitted();

        $this->actingAs($this->employee)->get("/iheat/reports/assessment/{$a->id}")->assertOk();
        $this->actingAs($this->chair)->get("/iheat/reports/roster?format=pdf")->assertOk(); // unsigned draft
        $this->signing()->signRoster($this->cycle, $this->chair, '123456', $this->hash());
        $this->actingAs($this->chair)->get("/iheat/reports/roster?format=pdf")->assertOk(); // partly signed
    }

    public function test_signing_a_roster_that_changed_since_it_was_opened_is_refused(): void
    {
        $this->submitted();
        $opened = $this->hash();

        $other = $this->person('Late Comer');
        $b = $this->flow()->startOrGet($other, $this->cycle);
        $this->flow()->saveDraft($b, $other, Assessment::first()->answers, 'Library');
        $this->flow()->submit($b->fresh(), $other, true, null, '123456');

        try {
            $this->signing()->signRoster($this->cycle, $this->chair, '123456', $opened);
            $this->fail('Expected the stale roster to be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('roster', $e->errors());
        }
        $this->assertSame(0, DigitalSignature::where('signable_type', Cycle::class)->count());
    }

    public function test_an_attachment_added_after_submitting_is_not_covered_by_the_old_signature(): void
    {
        $a = $this->submitted();
        $a->update(['evidence_key' => 'iheat/evidence/'.$a->id.'/new.pdf']);

        $this->assertSame('changed', $this->signing()->assessmentBlock($a->fresh())['employee']['state']);
    }

    public function test_standing_tells_current_from_changed_and_superseded(): void
    {
        $a = $this->submitted();
        $first = DigitalSignature::where('signable_id', $a->id)->first();
        $this->assertSame('current', $this->signing()->standing($first));

        $answers = array_merge($a->answers, ['a' => 3]);
        $this->flow()->revise($a->fresh(), $this->employee, $answers, 'Chemistry Laboratory', null, '123456');
        $this->assertSame('superseded', $this->signing()->standing($first->fresh()));

        $latest = DigitalSignature::where('signable_id', $a->id)->orderByDesc('id')->first();
        $this->assertSame('current', $this->signing()->standing($latest));
        $a->fresh()->update(['workstation' => 'Moved']);
        $this->assertSame('changed', $this->signing()->standing($latest->fresh()));
        $this->assertNull($this->signing()->footer(Assessment::class, $a->id), 'a footer with no current signature is not printed');
    }

    public function test_the_verify_page_shows_only_the_scanned_signer_and_whether_it_still_matches(): void
    {
        $a = $this->flow()->beginReview($this->submitted(), $this->chair);
        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'approved', null, [], '123456');
        $token = DigitalSignature::where('signer_id', $this->employee->id)->value('verification_token');

        $this->get(route('document.verify', $token))->assertOk()->assertInertia(fn ($page) => $page
            ->has('signatures', 1)->where('signatures.0.name', 'Emp Loyee')->where('signatures.0.valid', true)->where('signatures.0.image', null));
    }

    public function test_the_owner_footer_points_at_their_own_signature_while_reviewers_are_still_deciding(): void
    {
        $a = $this->flow()->beginReview($this->submitted(), $this->chair);
        $this->flow()->decide($a->fresh(), $this->chair, $a->fresh()->revision, 'approved', null, [], '123456');
        $own = DigitalSignature::where('signer_id', $this->employee->id)->value('verification_token');
        $chairs = DigitalSignature::where('signer_id', $this->chair->id)->value('verification_token');

        $own_footer = $this->signing()->footer(Assessment::class, $a->id, $this->employee->id);
        $this->assertSame(1, $own_footer['count']);
        $this->assertStringContainsString($own, $own_footer['url']);
        $this->assertStringNotContainsString($chairs, $own_footer['url']);
        $this->assertSame(2, $this->signing()->footer(Assessment::class, $a->id)['count']);
    }
}
