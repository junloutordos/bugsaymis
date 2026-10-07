<?php

namespace Tests\Feature\SCM;

use App\Models\SCM\ScmPacket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScmSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_scm_tables_exist(): void
    {
        foreach (['scm_subject_groups', 'scm_subject_group_items', 'scm_standing_rules', 'scm_signatories',
            'scm_packets', 'scm_character_ratings', 'scm_narratives'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_packet_frozen_only_when_not_draft(): void
    {
        $this->assertFalse((new ScmPacket(['status' => 'draft']))->isFrozen());
        foreach (['submitted', 'checked', 'locked'] as $s) {
            $this->assertTrue((new ScmPacket(['status' => $s]))->isFrozen(), $s);
        }
    }

    public function test_override_tables_exist_with_unique_cell_key(): void
    {
        $this->assertTrue(Schema::hasColumns('scm_attendance_overrides', [
            'section_id', 'school_year_id', 'student_id', 'month', 'category', 'value', 'reason', 'updated_by',
        ]));
        $this->assertTrue(Schema::hasColumns('scm_manual_cases', [
            'section_id', 'school_year_id', 'student_id', 'incident_date', 'offense', 'status', 'action_taken', 'reason', 'created_by', 'updated_by',
        ]));

        $row = ['section_id' => 1, 'school_year_id' => 1, 'student_id' => 1, 'month' => '2026-07', 'category' => 'UT', 'value' => 1, 'reason' => 'x', 'created_at' => now(), 'updated_at' => now()];
        \DB::table('scm_attendance_overrides')->insert($row);
        $this->expectException(\Illuminate\Database\QueryException::class);
        \DB::table('scm_attendance_overrides')->insert($row);
    }
}
