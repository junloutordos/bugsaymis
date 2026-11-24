<?php

namespace Tests\Feature\Pds;

use App\Models\Pds;
use App\Models\User;
use App\Services\Pds\PdsSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdsSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function pds(): Pds
    {
        $pds = Pds::create(['user_id' => User::factory()->create()->id]);
        $pds->personalInfo()->create(['surname' => 'Cruz', 'first_name' => 'Ana', 'date_of_birth' => '1990-01-02']);
        $pds->workExperience()->create(['position' => 'Teacher', 'agency' => 'PSHS', 'from_date' => '2020-01-01', 'monthly_salary' => 40000]);

        return $pds;
    }

    public function test_hash_is_stable_across_loads(): void
    {
        $pds = $this->pds();
        $this->assertSame(PdsSnapshot::hash($pds), PdsSnapshot::hash(Pds::find($pds->id)));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', PdsSnapshot::hash($pds));
    }

    public function test_hash_changes_when_a_work_row_changes(): void
    {
        $pds = $this->pds();
        $before = PdsSnapshot::hash($pds);
        $pds->workExperience()->first()->update(['position' => 'Teacher II']);
        $this->assertNotSame($before, PdsSnapshot::hash($pds));
    }

    public function test_hash_ignores_timestamps(): void
    {
        $pds = $this->pds();
        $before = PdsSnapshot::hash($pds);
        $this->travel(2)->days();
        $pds->workExperience()->first()->touch();
        $pds->personalInfo()->first()->touch();
        $this->assertSame($before, PdsSnapshot::hash($pds));
    }

    public function test_hash_changes_when_present_flips(): void
    {
        $pds = $this->pds();
        $before = PdsSnapshot::hash($pds);
        $pds->workExperience()->first()->update(['to_present' => true]);
        $this->assertNotSame($before, PdsSnapshot::hash($pds));
    }

    public function test_snapshot_never_contains_ids_or_timestamps(): void
    {
        $json = json_encode(PdsSnapshot::toArray($this->pds()));
        foreach (['"id"', '"pds_id"', 'created_at', 'updated_at'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
    }
}
