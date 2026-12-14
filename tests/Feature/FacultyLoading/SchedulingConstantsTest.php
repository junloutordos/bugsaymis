<?php

namespace Tests\Feature\FacultyLoading;

use App\Services\FacultyLoading\SchedulingConstants as SC;
use Tests\TestCase;

/**
 * Unit tests for SchedulingConstants.
 *
 * These tests verify the canonical timetable data that the entire
 * scheduling engine depends on. If any constant is wrong, every
 * downstream phase will produce incorrect schedules.
 */
class SchedulingConstantsTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    protected function setUp(): void
    {
        parent::setUp();
        // Bell schedule overrides are cached statically; another test's values must not leak into these.
        SC::flushOverrideCache();
    }

    // ── Grade Group mapping ───────────────────────────────────────────────────

    public function test_grade_group_mapping(): void
    {
        $this->assertSame('G7G8',   SC::getGradeGroup(7));
        $this->assertSame('G7G8',   SC::getGradeGroup(8));
        $this->assertSame('G9G10',  SC::getGradeGroup(9));
        $this->assertSame('G9G10',  SC::getGradeGroup(10));
        $this->assertSame('G11G12', SC::getGradeGroup(11));
        $this->assertSame('G11G12', SC::getGradeGroup(12));
    }

    // ── Grade Sections ────────────────────────────────────────────────────────

    public function test_grade_sections_counts(): void
    {
        $this->assertCount(4, SC::GRADE_SECTIONS[7]);
        $this->assertCount(4, SC::GRADE_SECTIONS[8]);
        $this->assertCount(4, SC::GRADE_SECTIONS[9]);
        $this->assertCount(4, SC::GRADE_SECTIONS[10]);
        $this->assertCount(3, SC::GRADE_SECTIONS[11]);
        $this->assertCount(3, SC::GRADE_SECTIONS[12]);
    }

    public function test_grade_7_section_names(): void
    {
        $this->assertSame(
            ['Aquamarine', 'Opal', 'Turquoise', 'Sapphire'],
            SC::GRADE_SECTIONS[7]
        );
    }

    public function test_grade_11_section_names(): void
    {
        $this->assertSame(['Venus', 'Mars', 'Mercury'], SC::GRADE_SECTIONS[11]);
    }

    // ── Lunch Windows ─────────────────────────────────────────────────────────

    /** @dataProvider lunchProvider */
    public function test_lunch_windows(int $grade, string $day, string $expectedStart, string $expectedEnd): void
    {
        $lunch = SC::getLunch($grade, $day);
        $this->assertSame($expectedStart, $lunch['start'], "Lunch start mismatch for G{$grade} {$day}");
        $this->assertSame($expectedEnd,   $lunch['end'],   "Lunch end mismatch for G{$grade} {$day}");
    }

    public static function lunchProvider(): array
    {
        return [
            // Monday windows
            'G7 Monday'  => [7,  'Monday',    '11:40', '12:40'],
            'G8 Monday'  => [8,  'Monday',    '11:40', '12:40'],
            'G9 Monday'  => [9,  'Monday',    '10:50', '11:50'],
            'G10 Monday' => [10, 'Monday',    '10:50', '11:50'],
            'G11 Monday' => [11, 'Monday',    '12:30', '13:30'],
            'G12 Monday' => [12, 'Monday',    '12:30', '13:30'],
            // Tue-Fri windows
            'G7 Tuesday'   => [7,  'Tuesday',  '10:20', '11:20'],
            'G8 Thursday'  => [8,  'Thursday', '10:20', '11:20'],
            'G9 Wednesday' => [9,  'Wednesday','11:10', '12:10'],
            'G10 Friday'   => [10, 'Friday',   '11:10', '12:10'],
            'G11 Tuesday'  => [11, 'Tuesday',  '12:00', '13:00'],
            'G12 Thursday' => [12, 'Thursday', '12:00', '13:00'],
        ];
    }

    public function test_lunch_windows_are_staggered_across_grade_groups(): void
    {
        // The staggered lunch system means G7/G8, G9/G10, G11/G12
        // each have different lunch times — so a teacher CAN span grades.
        $g7Lunch  = SC::getLunch(7, 'Tuesday');
        $g9Lunch  = SC::getLunch(9, 'Tuesday');
        $g11Lunch = SC::getLunch(11, 'Tuesday');

        // All three should be different start times
        $starts = [$g7Lunch['start'], $g9Lunch['start'], $g11Lunch['start']];
        $this->assertCount(3, array_unique($starts), 'Lunch windows must be staggered across grade groups');
    }

    // ── Recess Windows ────────────────────────────────────────────────────────

    /** @dataProvider recessProvider */
    public function test_recess_windows(int $grade, string $day, int $expectedCount, string $firstStart): void
    {
        $recesses = SC::getRecess($grade, $day);
        $this->assertCount($expectedCount, $recesses, "Recess count mismatch for G{$grade} {$day}");
        if ($expectedCount > 0) {
            $this->assertSame($firstStart, $recesses[0]['start']);
        }
    }

    public static function recessProvider(): array
    {
        return [
            'G7 Monday'   => [7,  'Monday',    1, '09:40'],
            'G8 Monday'   => [8,  'Monday',    1, '09:40'],
            'G9 Monday'   => [9,  'Monday',    1, '09:40'],
            'G10 Monday'  => [10, 'Monday',    1, '09:40'],
            'G11 Monday'  => [11, 'Monday',    1, '10:30'],
            'G12 Monday'  => [12, 'Monday',    1, '10:30'],
            'G7 Tuesday'  => [7,  'Tuesday',   1, '08:20'],
            'G8 Thursday' => [8,  'Thursday',  1, '08:20'],
            'G9 Tuesday'  => [9,  'Tuesday',   1, '09:10'],
            'G10 Friday'  => [10, 'Friday',    1, '09:10'],
            'G11 Tuesday' => [11, 'Tuesday',   1, '10:00'],
            'G12 Thursday'=> [12, 'Thursday',  1, '10:00'],
        ];
    }

    // ── Monday Timetables ─────────────────────────────────────────────────────

    public function test_monday_g7g8_starts_with_flag(): void
    {
        $slots = SC::MONDAY_G7G8;
        $this->assertSame('FLAG',  $slots[0]['type']);
        $this->assertSame('07:30', $slots[0]['start']);
        $this->assertSame('08:00', $slots[0]['end']);
    }

    public function test_monday_g7_has_dead_zone_after_homeroom(): void
    {
        // H9: Grade 7 Monday 08:50-09:40 must be DEAD (no classes).
        $slots = SC::MONDAY_G7G8;
        $dead  = array_filter($slots, fn ($s) => $s['type'] === 'DEAD');
        $this->assertNotEmpty($dead, 'G7 Monday must have a DEAD zone');

        $deadSlot = array_values($dead)[0];
        $this->assertSame('08:50', $deadSlot['start']);
        $this->assertSame('09:40', $deadSlot['end']);
    }

    public function test_monday_g7_has_no_class_before_10am(): void
    {
        $classSlots = SC::getClassSlots(7, 'Monday');
        foreach ($classSlots as $slot) {
            $this->assertGreaterThanOrEqual('10:00', $slot['start'],
                'G7 Monday classes must not start before 10:00'
            );
        }
    }

    public function test_monday_g10_has_class_at_08_50(): void
    {
        // G10 starts Period 1 at 08:50 on Monday (unlike G7/G9).
        $classSlots = SC::getClassSlots(10, 'Monday');
        $starts     = array_column($classSlots, 'start');
        $this->assertContains('08:50', $starts, 'G10 Monday Period 1 should start at 08:50');
    }

    public function test_monday_g8_reclaims_08_50_period(): void
    {
        $starts = array_column(SC::getClassSlots(8, 'Monday'), 'start');
        $this->assertContains('08:50', $starts);
    }

    public function test_monday_g9_keeps_extended_homeroom(): void
    {
        $classSlots = SC::getClassSlots(9, 'Monday');
        foreach ($classSlots as $slot) {
            $this->assertGreaterThanOrEqual('10:00', $slot['start']);
        }

        $homeroom = array_values(array_filter(
            SC::getMondayTimetable(9),
            fn ($slot) => $slot['type'] === 'HOMEROOM',
        ));
        $this->assertSame('08:00', $homeroom[0]['start']);
        $this->assertSame('09:40', $homeroom[0]['end']);
    }

    public function test_monday_g8_homeroom_ends_before_reclaimed_period(): void
    {
        $homeroom = array_values(array_filter(
            SC::getMondayTimetable(8),
            fn ($slot) => $slot['type'] === 'HOMEROOM',
        ));
        $this->assertSame('08:00', $homeroom[0]['start']);
        $this->assertSame('08:50', $homeroom[0]['end']);
    }

    public function test_monday_g8_has_no_dead_zone(): void
    {
        // Grade 8 uses this window for teaching rather than a DEAD slot.
        $slots = SC::MONDAY_G8;
        $dead  = array_filter($slots, fn ($s) => $s['type'] === 'DEAD');
        $this->assertEmpty($dead, 'G8 Monday must not have a DEAD zone (absorbed into Homeroom)');
    }

    public function test_monday_g11g12_uses_advising_not_homeroom(): void
    {
        $slots    = SC::MONDAY_G11G12;
        $advisory = array_filter($slots, fn ($s) => $s['type'] === 'ADVISING');
        $homeroom = array_filter($slots, fn ($s) => $s['type'] === 'HOMEROOM');

        $this->assertNotEmpty($advisory, 'G11/G12 Monday must have ADVISING slot');
        $this->assertEmpty($homeroom,    'G11/G12 Monday must NOT have HOMEROOM slot');
    }

    public function test_flag_ceremony_present_on_all_monday_timetables(): void
    {
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            $timetable = SC::getMondayTimetable($grade);
            $flags     = array_filter($timetable, fn ($s) => $s['type'] === 'FLAG');
            $this->assertNotEmpty($flags, "Grade {$grade} Monday must have FLAG slot");
            $flag = array_values($flags)[0];
            $this->assertSame('07:30', $flag['start']);
            $this->assertSame('08:00', $flag['end']);
        }
    }

    // ── Tue–Fri Timetables ────────────────────────────────────────────────────

    public function test_tuefri_g7g8_has_only_morning_recess(): void
    {
        $timetable = SC::TUEFRI_730_G7G8;
        $recesses  = array_filter($timetable, fn ($s) => $s['type'] === 'RECESS');
        $this->assertCount(1, $recesses, 'G7/G8 Tue-Fri should have only the morning recess');
    }

    public function test_tuefri_g11g12_has_consultation_at_end(): void
    {
        $timetable = SC::TUEFRI_730_G11G12;
        $last      = end($timetable);
        $this->assertSame('CONSULT', $last['type']);
        $this->assertSame('15:30', $last['start']);
    }

    public function test_no_class_slots_overlap_lunch_in_any_timetable(): void
    {
        $combos = [
            [7, 'Monday'], [7, 'Tuesday'], [8, 'Thursday'],
            [9, 'Monday'], [9, 'Tuesday'], [10, 'Friday'],
            [11, 'Monday'], [11, 'Tuesday'], [12, 'Thursday'],
        ];

        foreach ($combos as [$grade, $day]) {
            $lunch      = SC::getLunch($grade, $day);
            $classSlots = SC::getClassSlots($grade, $day);

            foreach ($classSlots as $slot) {
                $overlap = SC::timesOverlap(
                    $slot['start'], $slot['end'],
                    $lunch['start'], $lunch['end']
                );
                $this->assertFalse($overlap,
                    "G{$grade} {$day}: Class slot {$slot['start']}–{$slot['end']} overlaps lunch {$lunch['start']}–{$lunch['end']}"
                );
            }
        }
    }

    // ── getClassSlots helper ──────────────────────────────────────────────────

    public function test_get_class_slots_returns_only_class_type(): void
    {
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            foreach (['Monday', 'Tuesday', 'Thursday'] as $day) {
                $slots = SC::getClassSlots($grade, $day);
                foreach ($slots as $slot) {
                    $this->assertSame('CLASS', $slot['type'],
                        "getClassSlots for G{$grade} {$day} returned non-CLASS slot"
                    );
                }
            }
        }
    }

    public function test_class_slots_have_required_keys(): void
    {
        $slots = SC::getClassSlots(7, 'Tuesday');
        $this->assertNotEmpty($slots);
        foreach ($slots as $slot) {
            $this->assertArrayHasKey('start', $slot);
            $this->assertArrayHasKey('end',   $slot);
            $this->assertArrayHasKey('type',  $slot);
            $this->assertArrayHasKey('label', $slot);
        }
    }

    // ── Wednesday / Friday special rules ────────────────────────────────────

    public function test_wednesday_activity_start_defined_for_all_grade_groups(): void
    {
        $this->assertArrayHasKey('G7G8',   SC::WEDNESDAY_ACTIVITY_START);
        $this->assertArrayHasKey('G9G10',  SC::WEDNESDAY_ACTIVITY_START);
        $this->assertArrayHasKey('G11G12', SC::WEDNESDAY_ACTIVITY_START);
    }

    public function test_wednesday_wellness_block_defined(): void
    {
        // Preserved as the campus-wide Wednesday default under the new
        // Wellness mechanism (see SectionWellnessOverrideTest) — the standalone
        // WEDNESDAY_WELLNESS constant/setting was retired.
        $this->assertSame('09:50', SC::WELLNESS_CAMPUS['Wednesday']['start']);
        $this->assertSame('10:20', SC::WELLNESS_CAMPUS['Wednesday']['end']);
    }

    public function test_friday_ila_grades_is_empty(): void
    {
        // Every grade now has in-person Friday classes — no ILA exceptions.
        $this->assertEmpty(SC::FRIDAY_ILA_GRADES);
    }

    public function test_every_grade_has_friday_class_slots(): void
    {
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            $this->assertNotEmpty(SC::getClassSlots($grade, 'Friday'),
                "Grade {$grade} must have Friday class slots"
            );
        }
    }

    public function test_wednesday_alp_block_defined(): void
    {
        $this->assertSame('15:10', SC::WEDNESDAY_ALP['start']);
        $this->assertSame('17:00', SC::WEDNESDAY_ALP['end']);
    }

    public function test_grade_8_wednesday_alp_starts_at_3pm(): void
    {
        $alp = SC::getWednesdayAlp(8);
        $this->assertSame('15:00', $alp['start']);
        $this->assertSame('17:00', $alp['end']);
    }

    public function test_non_grade_8_wednesday_alp_uses_default_window(): void
    {
        foreach ([7, 9, 10, 11, 12] as $grade) {
            $this->assertSame(SC::WEDNESDAY_ALP, SC::getWednesdayAlp($grade));
        }
    }

    public function test_get_blocked_slots_includes_alp_and_wellness_on_wednesday(): void
    {
        foreach ([7, 9, 11] as $grade) {
            $blocked = SC::getBlockedSlots($grade, 'Wednesday');
            $types   = array_column($blocked, 'type');
            $this->assertContains('ACTIVITY', $types, "G{$grade} Wednesday must include an ACTIVITY (ALP) block");
            $this->assertContains('WELLNESS', $types, "G{$grade} Wednesday must include a WELLNESS block");
        }
    }

    public function test_get_blocked_slots_full_wednesday_grade_has_no_wellness_but_has_alp(): void
    {
        // G8 is a full-Wednesday grade, so it ignores the campus Wellness
        // default unless an explicit grade/section override exists.
        $blocked = SC::getBlockedSlots(8, 'Wednesday');
        $types   = array_column($blocked, 'type');
        $this->assertNotContains('WELLNESS', $types);
        $this->assertContains('ACTIVITY', $types);
        $activity = collect($blocked)->firstWhere('type', 'ACTIVITY');
        $this->assertSame('15:00', $activity['start']);
    }

    public function test_effective_wednesday_class_window_never_overlaps_alp(): void
    {
        // getEffectiveClassWindow applies the same Wednesday cutoff/wellness/ALP
        // exclusions the generator uses (unlike raw getClassSlots), so this is
        // the accurate view of what's actually placeable.
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            $window = SC::getEffectiveClassWindow($grade, 'Wednesday');
            $this->assertNotNull($window, "G{$grade} must have an effective Wednesday class window");
            $this->assertLessThanOrEqual(
                SC::getWednesdayAlp($grade)['start'], $window['end'],
                "G{$grade} Wednesday effective class end must not reach into the ALP block"
            );
        }
    }

    public function test_grade_8_has_40_regular_weekly_periods_and_ilp_overflow(): void
    {
        $slots = collect(SC::DAYS)
            ->flatMap(fn ($day) => collect(SC::getSchedulableClassSlots(8, $day))
                ->map(fn ($slot) => ['day' => $day, ...$slot]));

        $this->assertCount(40, $slots);
        $this->assertTrue($slots->contains(
            fn ($slot) => $slot['day'] === 'Monday'
                && $slot['start'] === '08:50'
                && $slot['end'] === '09:40'
        ));
        $this->assertFalse($slots->contains(
            fn ($slot) => $slot['day'] === 'Wednesday' && $slot['start'] === '14:40'
        ));

        $teachingSlots = collect(SC::DAYS)
            ->flatMap(fn ($day) => collect(SC::getSchedulableTeachingSlots(8, $day))
                ->map(fn ($slot) => ['day' => $day, ...$slot]));
        $this->assertCount(42, $teachingSlots);
        $this->assertTrue($teachingSlots->contains(
            fn ($slot) => $slot['day'] === 'Monday'
                && $slot['type'] === 'ILP_ONLY'
                && $slot['start'] === '16:00'
                && $slot['end'] === '16:30'
        ));
        $this->assertTrue($teachingSlots->contains(
            fn ($slot) => $slot['day'] === 'Tuesday'
                && $slot['type'] === 'ILP_ONLY'
                && $slot['start'] === '16:20'
                && $slot['end'] === '16:50'
        ));
    }

    public function test_friday_flag_retreat_block_defined(): void
    {
        $this->assertSame('16:00', SC::FRIDAY_FLAG_RETREAT['start']);
        $this->assertSame('17:00', SC::FRIDAY_FLAG_RETREAT['end']);
    }

    public function test_get_blocked_slots_includes_flag_retreat_on_friday(): void
    {
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            $blocked = SC::getBlockedSlots($grade, 'Friday');
            $types   = array_column($blocked, 'type');
            $this->assertContains('FLAG_RETREAT', $types, "G{$grade} Friday must include a FLAG_RETREAT block");
        }
    }

    public function test_no_class_slots_overlap_friday_flag_retreat(): void
    {
        foreach ([7, 8, 9, 10, 11, 12] as $grade) {
            $window = SC::getEffectiveClassWindow($grade, 'Friday');
            $this->assertNotNull($window, "G{$grade} must have an effective Friday class window");
            $this->assertLessThanOrEqual(
                SC::FRIDAY_FLAG_RETREAT['start'], $window['end'],
                "G{$grade} Friday effective class end must not reach into the Flag Retreat block"
            );
        }
    }

    // ── Science Core ─────────────────────────────────────────────────────────

    public function test_science_core_g11_covers_all_sections(): void
    {
        $sections = SC::GRADE_SECTIONS[11];
        foreach ($sections as $section) {
            $this->assertArrayHasKey($section, SC::SCIENCE_CORE_G11,
                "Section {$section} missing from SCIENCE_CORE_G11"
            );
        }
    }

    public function test_science_core_g12_covers_all_sections(): void
    {
        $sections = SC::GRADE_SECTIONS[12];
        foreach ($sections as $section) {
            $this->assertArrayHasKey($section, SC::SCIENCE_CORE_G12,
                "Section {$section} missing from SCIENCE_CORE_G12"
            );
        }
    }

    public function test_science_core_g11_subjects_are_distinct(): void
    {
        $subjects = array_values(SC::SCIENCE_CORE_G11);
        $this->assertCount(count(array_unique($subjects)), $subjects,
            'Each G11 section must have a different science core subject'
        );
    }

    // ── timesOverlap utility ─────────────────────────────────────────────────

    public function test_times_overlap_detects_overlap(): void
    {
        $this->assertTrue(SC::timesOverlap('08:00', '09:00', '08:30', '09:30'));
        $this->assertTrue(SC::timesOverlap('08:00', '09:00', '07:30', '08:30'));
    }

    public function test_times_overlap_detects_no_overlap(): void
    {
        $this->assertFalse(SC::timesOverlap('08:00', '09:00', '09:00', '10:00'));
        $this->assertFalse(SC::timesOverlap('10:00', '11:00', '08:00', '10:00'));
    }

    // ── toMinutes / fromMinutes ───────────────────────────────────────────────

    public function test_to_and_from_minutes_roundtrip(): void
    {
        $times = ['07:30', '08:00', '10:20', '12:00', '13:00', '16:30', '17:00'];
        foreach ($times as $t) {
            $this->assertSame($t, SC::fromMinutes(SC::toMinutes($t)));
        }
    }
}
