<?php

namespace Tests\Feature\ClassRecord;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class ClassRecordSignoffTest extends TestCase
{
    use BuildsClassRecordWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_auh_check_columns_exist_and_default_to_null(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('class_records', ['auh_checked_at', 'auh_checked_by_id']));
        $record = $this->makeRecord(User::factory()->create());

        $this->assertNull($record->fresh()->auh_checked_at);
        $this->assertNull($record->fresh()->auh_checked_by_id);
    }
}
