<?php

namespace Tests\Unit;

use App\Services\GoogleDriveService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class GoogleDriveDatedFolderTest extends TestCase
{
    public function test_creates_year_then_month_folder_and_caches_ids(): void
    {
        Cache::flush();
        $drive = \Mockery::mock(GoogleDriveService::class)->makePartial();
        $drive->shouldReceive('ensureFolder')->with('2026', 'root')->once()->andReturn('y26');
        $drive->shouldReceive('ensureFolder')->with('10', 'y26')->once()->andReturn('m10');

        $at = Carbon::parse('2026-10-28');
        $this->assertSame('m10', $drive->ensureDatedFolder('root', $at));
        $this->assertSame('m10', $drive->ensureDatedFolder('root', $at)); // cached: no second Drive call
    }

    public function test_falls_back_to_root_when_drive_refuses(): void
    {
        Cache::flush();
        $drive = \Mockery::mock(GoogleDriveService::class)->makePartial();
        $drive->shouldReceive('ensureFolder')->andThrow(new \RuntimeException('nope'));

        $this->assertSame('root', $drive->ensureDatedFolder('root', Carbon::parse('2026-10-28')));
        $this->assertNull($drive->ensureDatedFolder(null));
    }
}
