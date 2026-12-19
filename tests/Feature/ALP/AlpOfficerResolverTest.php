<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpOfficer;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;
use App\Services\ALP\AlpOfficerResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class AlpOfficerResolverTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private AlpOfficerResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        $this->resolver = app(AlpOfficerResolver::class);
    }

    private function officer(AlpProgramCycle $cycle, string $last, string $position, bool $president = false, string $status = 'active', int $order = 0): array
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Off', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        $membership = $this->alpMember($cycle, $student, $status);
        $officer = AlpOfficer::create([
            'alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $membership->id,
            'position' => $position, 'is_president' => $president, 'sort_order' => $order,
        ]);

        return [$student, $officer];
    }

    public function test_the_is_president_flag_wins_over_position_text(): void
    {
        $cycle = $this->alpCycle();
        $this->officer($cycle, 'Texty', 'President', false, 'active', 0);
        [, $flagged] = $this->officer($cycle, 'Flagged', 'Chairperson', true, 'active', 1);

        $this->assertSame($flagged->id, $this->resolver->officerFor($cycle->fresh(), 'president')->id);
    }

    public function test_a_vice_president_is_never_the_president_and_position_text_alone_works(): void
    {
        $cycle = $this->alpCycle();
        $this->officer($cycle, 'Vice', 'Vice President', false, 'active', 0);
        [, $pres] = $this->officer($cycle, 'Prez', 'President', false, 'active', 1);

        $this->assertSame($pres->id, $this->resolver->officerFor($cycle->fresh(), 'president')->id);
    }

    public function test_the_treasurer_is_matched_and_a_vice_treasurer_is_not(): void
    {
        $cycle = $this->alpCycle();
        $this->officer($cycle, 'ViceT', 'Vice Treasurer', false, 'active', 0);
        $this->assertNull($this->resolver->officerFor($cycle->fresh(), 'treasurer'));

        [, $treas] = $this->officer($cycle, 'Money', 'Treasurer', false, 'active', 1);
        $this->assertSame($treas->id, $this->resolver->officerFor($cycle->fresh(), 'treasurer')->id);
    }

    public function test_a_misspelled_treasurer_position_still_resolves_and_the_slot_is_held(): void
    {
        $cycle = $this->alpCycle();
        [$student, $treas] = $this->officer($cycle, 'Typo', 'Tresurer', false, 'active', 0); // ERR-2026-0228

        $this->assertSame($treas->id, $this->resolver->officerFor($cycle->fresh(), 'treasurer')->id);
        $this->assertSame(['treasurer'], $this->resolver->slotsHeldBy($student, $cycle->fresh()));
    }

    public function test_case_spacing_and_a_prefix_do_not_stop_a_treasurer_or_president_match(): void
    {
        foreach (['TREASURER', '  Treasurer ', 'Club Treasurer', 'Treasurer/Auditor'] as $i => $position) {
            $cycle = $this->alpCycle();
            [, $officer] = $this->officer($cycle, 'Case'.$i, $position, false, 'active', 0);
            $this->assertSame($officer->id, $this->resolver->officerFor($cycle->fresh(), 'treasurer')->id, $position);
        }

        $cycle = $this->alpCycle();
        [, $pres] = $this->officer($cycle, 'Prez', 'Presidnet', false, 'active', 0);
        $this->assertSame($pres->id, $this->resolver->officerFor($cycle->fresh(), 'president')->id);
    }

    public function test_vice_and_unrelated_positions_never_match_even_with_a_typo(): void
    {
        $cycle = $this->alpCycle();
        $this->officer($cycle, 'ViceT', 'Vice-Tresurer', false, 'active', 0);
        $this->officer($cycle, 'ViceP', 'Vice-Presidnt', false, 'active', 1);
        $this->officer($cycle, 'Sec', 'Secretary', false, 'active', 2);
        $this->officer($cycle, 'Rep', 'Grade 7 Representative', false, 'active', 3);

        $this->assertNull($this->resolver->officerFor($cycle->fresh(), 'treasurer'));
        $this->assertNull($this->resolver->officerFor($cycle->fresh(), 'president'));
    }

    public function test_an_exact_match_beats_an_earlier_near_miss_and_real_words_are_not_near_misses(): void
    {
        $cycle = $this->alpCycle();
        $this->officer($cycle, 'Treasury', 'Treasury Auditor', false, 'active', 0);
        $this->officer($cycle, 'Presiding', 'Presiding Officer', false, 'active', 1);
        $this->assertNull($this->resolver->officerFor($cycle->fresh(), 'treasurer'));
        $this->assertNull($this->resolver->officerFor($cycle->fresh(), 'president'));

        [, $treas] = $this->officer($cycle, 'Real', 'Treasurer', false, 'active', 2);
        [, $pres] = $this->officer($cycle, 'Prez', 'President', false, 'active', 3);
        $this->assertSame($treas->id, $this->resolver->officerFor($cycle->fresh(), 'treasurer')->id);
        $this->assertSame($pres->id, $this->resolver->officerFor($cycle->fresh(), 'president')->id);
    }

    public function test_a_near_miss_is_used_only_when_no_exact_match_exists(): void
    {
        $cycle = $this->alpCycle();
        [, $typo] = $this->officer($cycle, 'Typo', 'Tresurer', false, 'active', 0);
        [, $exact] = $this->officer($cycle, 'Exact', 'Treasurer', false, 'active', 1);

        $this->assertSame($exact->id, $this->resolver->officerFor($cycle->fresh(), 'treasurer')->id);
        $this->assertNotSame($typo->id, $exact->id);
    }

    public function test_an_unknown_slot_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->resolver->officerFor($this->alpCycle(), 'secretary');
    }

    public function test_slots_held_by_a_student(): void
    {
        $cycle = $this->alpCycle();
        [$pres] = $this->officer($cycle, 'Prez', 'President', true, 'active', 0);
        [$treas] = $this->officer($cycle, 'Money', 'Treasurer', false, 'active', 1);
        $plain = $this->makeSigStudent(['lastname' => 'Plain', 'student_email' => 'plain@crc.pshs.edu.ph']);
        $this->alpMember($cycle, $plain);

        $this->assertSame(['president'], $this->resolver->slotsHeldBy($pres, $cycle->fresh()));
        $this->assertSame(['treasurer'], $this->resolver->slotsHeldBy($treas, $cycle->fresh()));
        $this->assertSame([], $this->resolver->slotsHeldBy($plain, $cycle->fresh()));
    }

    public function test_an_inactive_membership_holds_no_slot(): void
    {
        $cycle = $this->alpCycle('Math Club');
        [$gone] = $this->officer($cycle, 'Gone', 'President', true, 'withdrawn', 0);

        $this->assertSame([], $this->resolver->slotsHeldBy($gone, $cycle->fresh()));
        // (a member can hold only ONE officer row per cycle: alp_officer_member_unique, so never both slots)
    }
}
