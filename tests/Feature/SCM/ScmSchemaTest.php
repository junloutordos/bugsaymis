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
}
