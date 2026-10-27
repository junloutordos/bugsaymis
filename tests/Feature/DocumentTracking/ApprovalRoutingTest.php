<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Division;
use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\DocumentTypeRoutingStep;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentTracking\ApprovalRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalRoutingTest extends TestCase
{
    use RefreshDatabase;

    private int $roleSeq = 0;

    private function user(array $over = []): User
    {
        return User::factory()->create(array_merge(['status' => 'active', 'account_type' => 'employee'], $over));
    }

    /** A user holding $roleName. */
    private function holder(string $roleName, array $over = []): User
    {
        $u = $this->user($over);
        $u->roles()->attach(Role::firstOrCreate(['name' => $roleName])->id);

        return $u;
    }

    /** A division with a chief, and a filer who belongs to it. */
    private function filerWithChief(): array
    {
        $chief = $this->user();
        $division = Division::create(['division_name' => 'CID Division', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $chief->update(['division_id' => $division->id]); // a chief belongs to their own division
        $filer = $this->user(['division_id' => $division->id]);

        return [$filer, $chief, $division];
    }

    /** The Activity Proposal chain: DC of filer → Accountant → Budget Officer → FAD Chief → Campus Director. */
    private function chainType(): DocumentType
    {
        $t = DocumentType::create(['name' => 'Activity Proposal', 'code' => 'APR', 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'internal']);
        $steps = [
            ['filer_division_chief', null, 'Approve', 'Approve the proposal'],
            ['role', 'Accountant', 'Certify availability of funds', 'Certify the availability of funds'],
            ['role', 'Budget Officer', 'Certify availability of funds', 'Certify the budget'],
            ['role', 'FAD Chief', 'Approve', 'Approve the proposal'],
            ['role', 'OCD', 'Final approval', 'Final approval of the proposal'],
        ];
        foreach ($steps as $i => [$mode, $role, $label, $action]) {
            DocumentTypeRoutingStep::create([
                'document_type_id' => $t->id, 'step_order' => $i + 1, 'action_required' => $action, 'lead_time_hours' => 24,
                'receiver_mode' => $mode, 'role_name' => $role, 'step_kind' => 'approval', 'decision_label' => $label,
            ]);
        }

        return $t->fresh('routingSteps');
    }

    private function holdersForAllRoles(): array
    {
        return [
            'acct' => $this->holder('Accountant'), 'bo' => $this->holder('Budget Officer'),
            'fad' => $this->holder('FAD Chief'), 'ocd' => $this->holder('OCD'),
        ];
    }

    public function test_preview_resolves_every_step_by_name(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $inactive = $this->holder('Accountant', ['status' => 'inactive']);

        $preview = app(ApprovalRoutingService::class)->preview($this->chainType(), $filer);

        $this->assertCount(5, $preview);
        $this->assertSame([$chief->id], array_column($preview[0]['receivers'], 'id'));
        $this->assertSame('Approve', $preview[0]['label']);
        $this->assertSame([$h['acct']->id], array_column($preview[1]['receivers'], 'id')); // inactive holder ignored
        $this->assertSame('Certify availability of funds', $preview[2]['label']);
        $this->assertSame([$h['ocd']->id], array_column($preview[4]['receivers'], 'id'));
        $this->assertNull(collect($preview)->pluck('problem')->filter()->first());
    }

    public function test_preview_reports_why_a_step_cannot_resolve(): void
    {
        $svc = app(ApprovalRoutingService::class);
        $type = $this->chainType();

        $noDivision = $this->user();
        $this->assertStringContainsString('division', strtolower($svc->preview($type, $noDivision)[0]['problem']));

        $chiefless = Division::create(['division_name' => 'No Chief Div', 'division_chief_id' => null, 'status' => 'active']);
        $f = $this->user(['division_id' => $chiefless->id]);
        $this->assertStringContainsString('chief', strtolower($svc->preview($type, $f)[0]['problem']));

        [$filer] = $this->filerWithChief(); // nobody holds Accountant / Budget Officer / FAD Chief / OCD
        $preview = $svc->preview($type, $filer);
        $this->assertStringContainsString('Accountant', $preview[1]['problem']);
        $this->assertNotNull($preview[4]['problem']);
    }

    public function test_a_filer_who_is_the_division_chief_skips_that_step(): void
    {
        [, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();

        $preview = app(ApprovalRoutingService::class)->preview($this->chainType(), $chief);

        $this->assertTrue($preview[0]['skipped']);
        $this->assertNull($preview[0]['problem']);
        $this->assertFalse($preview[1]['skipped']);
    }

    public function test_filing_is_blocked_with_the_reason_when_a_step_cannot_resolve(): void
    {
        [$filer] = $this->filerWithChief(); // no Accountant etc.
        $type = $this->chainType();

        $this->actingAs($filer)->postJson(route('document-tracking.store'), [
            'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'Proposal', 'priority' => 'Normal', 'urgency' => 'Normal',
        ])->assertUnprocessable()->assertJsonValidationErrors('document_type_id');

        $this->assertSame(0, Document::count());
    }

    public function test_filing_builds_the_chain_with_the_chief_first_and_the_rest_queued(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $type = $this->chainType();

        $this->actingAs($filer)->postJson(route('document-tracking.store'), [
            'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'Proposal', 'priority' => 'Normal', 'urgency' => 'Normal',
        ])->assertRedirect();

        $doc = Document::firstOrFail();
        $rows = $doc->routings()->orderBy('sequence')->get();
        $this->assertCount(5, $rows);
        $this->assertSame([$chief->id, $h['acct']->id, $h['bo']->id, $h['fad']->id, $h['ocd']->id], $rows->pluck('receiver_id')->all());
        $this->assertSame(['Pending', 'Queued', 'Queued', 'Queued', 'Queued'], $rows->pluck('status')->all());
        $this->assertSame(['approval'], $rows->pluck('step_kind')->unique()->values()->all());
        $this->assertSame('Approve', $rows[0]->step_label);
        $this->assertSame('Final approval', $rows[4]->step_label);
        $this->assertTrue((bool) $rows[4]->is_terminal);
        $this->assertSame($chief->id, (int) $doc->current_holder_id);
    }

    public function test_a_skipped_first_step_is_recorded_and_the_next_step_starts(): void
    {
        [, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $type = $this->chainType();

        $this->actingAs($chief)->postJson(route('document-tracking.store'), [
            'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'Chief proposal', 'priority' => 'Normal', 'urgency' => 'Normal',
        ])->assertRedirect();

        $rows = Document::firstOrFail()->routings()->orderBy('sequence')->get();
        $this->assertSame('Skipped', $rows[0]->status);
        $this->assertSame('skipped', $rows[0]->decision);
        $this->assertSame('Pending', $rows[1]->status);
        $this->assertSame($h['acct']->id, (int) Document::firstOrFail()->current_holder_id);
    }

    public function test_the_chain_preview_endpoint_returns_the_resolved_chain(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $type = $this->chainType();

        $res = $this->actingAs($filer)->getJson(route('document-tracking.chain-preview', ['document_type_id' => $type->id]))->assertOk()->json();

        $this->assertCount(5, $res['chain']);
        $this->assertSame($chief->name, $res['chain'][0]['receivers'][0]['name']);
        $this->assertTrue($res['fileable']);
        $this->assertSame([], $this->actingAs($filer)->getJson(route('document-tracking.chain-preview', ['document_type_id' => DocumentType::create(['name' => 'Plain', 'code' => 'PL', 'lead_time_hours' => 24, 'routing_type' => 'manual'])->id]))->json('chain'));
    }

    public function test_types_without_approval_steps_are_untouched(): void
    {
        $filer = $this->user();
        $recipient = $this->user();
        $type = DocumentType::create(['name' => 'Memo', 'code' => 'M', 'lead_time_hours' => 24, 'routing_type' => 'manual', 'applicable_to' => 'internal']);

        $this->actingAs($filer)->postJson(route('document-tracking.store'), [
            'origin_type' => 'internal', 'document_type_id' => $type->id, 'subject' => 'Memo', 'priority' => 'Normal', 'urgency' => 'Normal', 'receiver_id' => $recipient->id,
        ])->assertRedirect();

        $row = DocumentRouting::firstOrFail();
        $this->assertSame('action', $row->step_kind);
        $this->assertSame('Pending', $row->status);
    }
}
