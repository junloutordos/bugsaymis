<?php

namespace Tests\Feature\SCM;

use App\Models\User;
use App\Services\SCM\ScmDisciplineSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmDisciplineSourceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    public function test_returns_in_range_cases_and_context_counts(): void
    {
        $this->buildScmWorld(7);
        $sid = $this->makeScmStudent('ALPHA', 'Al');
        $filer = User::factory()->create();
        $offenseId = DB::table('discipline_offenses')->insertGetId([
            'title' => 'Tardiness', 'level' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $case = fn (string $no, string $date) => DB::table('discipline_cases')->insert([
            'case_no' => $no, 'student_id' => $sid, 'filer_id' => $filer->id, 'offense_id' => $offenseId,
            'incident_date' => $date, 'date_filed' => $date, 'status' => 'resolved', 'sanction' => 'Warning',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $case('DISC-2026-08-001', '2026-08-10');
        $case('DISC-2026-11-001', '2026-11-10');                          // outside the quarter
        DB::table('consultations')->insert([
            'student_id' => $sid, 'reason' => 'Headache', 'status' => 'Done', 'date_attended' => '2026-08-12',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $src = app(ScmDisciplineSource::class);
        $cases = $src->casesFor([$sid], '2026-07-01', '2026-09-30');

        $this->assertCount(1, $cases[$sid]);
        $this->assertSame('Tardiness', $cases[$sid][0]['offense']);
        $this->assertSame('2026-08-10', $cases[$sid][0]['date']);
        $this->assertSame('Warning', $cases[$sid][0]['sanction']);
        $this->assertSame([$sid => ['discipline' => 1, 'clinic' => 1]], $src->contextCounts([$sid], '2026-07-01', '2026-09-30'));
        $this->assertSame([], $src->casesFor([], '2026-07-01', '2026-09-30'));
    }
}
