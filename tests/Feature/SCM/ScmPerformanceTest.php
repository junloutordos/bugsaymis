<?php

namespace Tests\Feature\SCM;

use App\Services\SCM\ScmDataCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScmPerformanceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    public function test_low_grade_details_do_not_reload_the_class_record_per_student(): void
    {
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1', 1.0, true);
        $scores = [];
        foreach (range(1, 4) as $i) {
            $id = $this->makeScmStudent("S{$i}", "N{$i}", 'M');
            $this->enrollScm($id);
            $scores[$id] = 40;                                                              // every student has a low grade
        }
        $this->makeScmClassRecord('Math 1', $scores);

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ScmDataCollector::class)->collect($this->makeScmPacket());
        $quarterQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `class_record_quarters`'))->count();

        $this->assertLessThanOrEqual(3, $quarterQueries, "class_record_quarters was queried {$quarterQueries}× for 4 low grades");
    }
}
