<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class SetPehmPrimaryTeachersTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    public function test_dry_run_changes_nothing_and_commit_promotes_or_replaces_the_primary(): void
    {
        $this->setUpWorld();
        $old = User::factory()->create(['name' => 'Oldprimary, Ola']);
        $coach = User::factory()->create(['name' => 'Fulay, Fe']);
        $others = [
            2 => User::factory()->create(['name' => 'Garrido, G']),
            3 => User::factory()->create(['name' => 'Valenca, V']),
            4 => User::factory()->create(['name' => 'Gumapac, G']),
        ];

        $subject = $this->makeSubject();
        $subject->update(['subject_group' => 'PEHM', 'grade_level' => 7]);
        $record = $this->makeRecord($old, null, $subject);
        ClassRecordTeacher::create(['class_record_id' => $record->id, 'subject_id' => $subject->id, 'user_id' => $old->id, 'is_primary' => true]);
        $health = $this->makeSubject();
        $health->update(['subject_group' => 'PEHM', 'grade_level' => 7]);
        ClassRecordTeacher::create(['class_record_id' => $record->id, 'subject_id' => $health->id, 'user_id' => $coach->id, 'is_primary' => false]);

        $this->artisan('class-record:set-pehm-primary-teachers')->assertSuccessful();
        $this->assertSame($old->id, (int) $record->fresh()->teacher_id);

        $this->artisan('class-record:set-pehm-primary-teachers', ['--commit' => true])->assertSuccessful();

        $this->assertSame($coach->id, (int) $record->fresh()->teacher_id);
        $this->assertTrue((bool) ClassRecordTeacher::where('class_record_id', $record->id)->where('user_id', $coach->id)->value('is_primary'));
        $this->assertFalse((bool) ClassRecordTeacher::where('class_record_id', $record->id)->where('user_id', $old->id)->value('is_primary'));
        $this->assertSame(2, ClassRecordTeacher::where('class_record_id', $record->id)->count());
        $this->assertCount(3, $others);
    }
}
