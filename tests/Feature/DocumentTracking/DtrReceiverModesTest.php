<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Division;
use App\Models\DocumentTypeRoutingStep;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\User;
use App\Services\DocumentTracking\ApprovalRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DtrReceiverModesTest extends TestCase
{
    use BuildsApprovalChain;
    use RefreshDatabase;

    private function step(string $mode): DocumentTypeRoutingStep
    {
        return new DocumentTypeRoutingStep(['receiver_mode' => $mode, 'step_kind' => 'approval']);
    }

    private function resolve(string $mode, User $filer): array
    {
        return app(ApprovalRoutingService::class)->resolveStep($this->step($mode), $filer);
    }

    private function unitWithHead(User $head): AcademicUnit
    {
        $sy = SchoolYear::firstOrCreate(['name' => '2026-2027'], ['start_date' => '2026-06-01', 'end_date' => '2027-03-31', 'is_current' => true, 'status' => 'active']);

        return AcademicUnit::create(['school_year_id' => $sy->id, 'code' => 'SCI' . uniqid(), 'name' => 'Science', 'unit_type' => 'sst', 'head_user_id' => $head->id, 'is_active' => true]);
    }

    public function test_unit_head_is_resolved_for_a_teacher_in_the_unit(): void
    {
        $head = $this->user();
        $unit = $this->unitWithHead($head);
        $teacher = $this->user(['academic_unit_id' => $unit->id]);

        $r = $this->resolve('filer_academic_unit_head', $teacher);

        $this->assertFalse($r['skipped']);
        $this->assertNull($r['problem']);
        $this->assertSame([$head->id], $r['receivers']->pluck('id')->all());
    }

    public function test_unit_head_filing_their_own_dtr_skips_the_step(): void
    {
        $head = $this->user();
        $unit = $this->unitWithHead($head);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $head->id)->update(['academic_unit_id' => $unit->id]); // not mass-assignable

        $this->assertTrue($this->resolve('filer_academic_unit_head', $head->fresh())['skipped']);
    }

    public function test_division_chief_with_no_head_skips_but_a_plain_teacher_with_no_head_is_blocked(): void
    {
        [$filer, $chief] = $this->filerWithChief();

        $this->assertTrue($this->resolve('filer_academic_unit_head', $chief)['skipped']);

        $r = $this->resolve('filer_academic_unit_head', $filer);
        $this->assertFalse($r['skipped']);
        $this->assertStringContainsString('Academic Unit Head', $r['problem']);
    }

    public function test_chief_or_ocd_resolves_to_the_chief_for_an_ordinary_filer(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holder('OCD');

        $r = $this->resolve('filer_division_chief_or_ocd', $filer);

        $this->assertSame([$chief->id], $r['receivers']->pluck('id')->all());
    }

    public function test_a_division_chief_filing_their_own_dtr_goes_to_ocd_holders_never_themselves(): void
    {
        [, $chief] = $this->filerWithChief();
        $ocd1 = $this->holder('OCD');
        $ocd2 = $this->holder('OCD');

        $r = $this->resolve('filer_division_chief_or_ocd', $chief);

        $this->assertFalse($r['skipped']);
        $this->assertEqualsCanonicalizing([$ocd1->id, $ocd2->id], $r['receivers']->pluck('id')->all());
        $this->assertFalse($r['receivers']->contains('id', $chief->id));
    }

    public function test_chief_filer_with_nobody_in_ocd_is_blocked_with_a_clear_message(): void
    {
        [, $chief] = $this->filerWithChief();

        $r = $this->resolve('filer_division_chief_or_ocd', $chief);

        $this->assertStringContainsString('OCD', $r['problem']);
    }

    public function test_filer_without_a_division_is_blocked(): void
    {
        $r = $this->resolve('filer_division_chief_or_ocd', $this->user(['division_id' => null]));

        $this->assertStringContainsString('Division Chief', $r['problem']);
    }

    public function test_existing_filer_division_chief_mode_is_unchanged_for_a_chief_filer(): void
    {
        [, $chief] = $this->filerWithChief();

        $this->assertTrue($this->resolve('filer_division_chief', $chief)['skipped']);
    }

    public function test_document_type_step_validation_accepts_the_new_modes(): void
    {
        $admin = $this->holder('Administrator');
        $type = \App\Models\DocumentType::create(['name' => 'X', 'code' => 'XTYPE', 'lead_time_hours' => 24, 'routing_type' => 'sequential', 'applicable_to' => 'internal']);

        foreach (['filer_academic_unit_head', 'filer_division_chief_or_ocd'] as $mode) {
            $this->actingAs($admin)->post(route('document-tracking.types.steps.store', $type->id), [
                'action_required' => 'Do it', 'lead_time_hours' => 24, 'is_required' => true, 'receiver_mode' => $mode, 'step_kind' => 'approval', 'decision_label' => 'Approve',
            ])->assertSessionHasNoErrors();
        }
        $this->assertSame(2, $type->routingSteps()->count());
    }

    public function test_a_teacher_who_heads_a_unit_but_has_no_unit_on_their_own_record_skips_the_step(): void
    {
        $head = $this->user();
        $this->unitWithHead($head); // academic_unit_id on the head's own record is NOT set

        $r = $this->resolve('filer_academic_unit_head', $head);

        $this->assertTrue($r['skipped']);
        $this->assertNull($r['problem']);
    }
}
