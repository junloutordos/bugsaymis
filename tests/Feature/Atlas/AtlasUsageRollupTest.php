<?php

namespace Tests\Feature\Atlas;

use App\Models\Atlas\AtlasUsageHourly;
use App\Services\Atlas\Usage\UsageBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AtlasUsageRollupTest extends TestCase
{
    use RefreshDatabase;

    private UsageBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buffer = app(UsageBuffer::class);
    }

    private function bufferUsage(string $hour, string $prefix, int $req, int $err = 0, int $ms = 0, int $dbms = 0): void
    {
        $this->buffer->increment($hour, $prefix.'|req', $req);
        if ($err) {
            $this->buffer->increment($hour, $prefix.'|err', $err);
        }
        $this->buffer->increment($hour, $prefix.'|ms', $ms);
        $this->buffer->increment($hour, $prefix.'|dbms', $dbms);
    }

    private function hour(int $hoursAgo): string
    {
        return now()->subHours($hoursAgo)->format('Y-m-d-H');
    }

    public function test_rollup_writes_completed_hour_only(): void
    {
        $this->bufferUsage($this->hour(2), 'leave|5|Faculty', 3, 1, 300, 90);
        $this->bufferUsage($this->hour(0), 'leave|5|Faculty', 9);

        $this->artisan('atlas:usage-rollup')->assertExitCode(0);

        $row = AtlasUsageHourly::first();
        $this->assertSame(1, AtlasUsageHourly::count());
        $this->assertSame('leave', $row->module_key);
        $this->assertSame(5, (int) $row->user_id);
        $this->assertSame('Faculty', $row->role_name);
        $this->assertSame([3, 1, 300, 90], [(int) $row->requests, (int) $row->error_count, (int) $row->total_ms, (int) $row->db_ms]);
        $this->assertSame([$this->hour(0)], $this->buffer->hourKeys()); // current hour stays buffered
    }

    public function test_second_run_does_not_double_count(): void
    {
        $this->bufferUsage($this->hour(2), 'leave|5|Faculty', 3);

        $this->artisan('atlas:usage-rollup')->assertExitCode(0);
        $this->artisan('atlas:usage-rollup')->assertExitCode(0);

        $this->assertSame(3, (int) AtlasUsageHourly::first()->requests);
    }

    public function test_late_writes_to_same_hour_accumulate_into_the_same_row(): void
    {
        $this->bufferUsage($this->hour(2), 'leave|5|Faculty', 3);
        $this->artisan('atlas:usage-rollup');
        $this->bufferUsage($this->hour(2), 'leave|5|Faculty', 2);
        $this->artisan('atlas:usage-rollup');

        $this->assertSame(1, AtlasUsageHourly::count());
        $this->assertSame(5, (int) AtlasUsageHourly::first()->requests);
    }

    public function test_null_user_row_accumulates_not_duplicates(): void
    {
        $this->bufferUsage($this->hour(3), 'leave|0|Student', 4);
        $this->artisan('atlas:usage-rollup');
        $this->bufferUsage($this->hour(3), 'leave|0|Student', 6);
        $this->artisan('atlas:usage-rollup');

        $this->assertSame(1, AtlasUsageHourly::whereNull('user_id')->count());
        $this->assertSame(10, (int) AtlasUsageHourly::whereNull('user_id')->first()->requests);
    }

    public function test_trims_rows_older_than_13_months(): void
    {
        AtlasUsageHourly::create(['hour_bucket' => now()->subMonths(14), 'module_key' => 'old', 'user_id' => 1, 'role_name' => 'X', 'requests' => 1]);
        AtlasUsageHourly::create(['hour_bucket' => now()->subMonths(2), 'module_key' => 'recent', 'user_id' => 1, 'role_name' => 'X', 'requests' => 1]);

        $this->artisan('atlas:usage-rollup');

        $this->assertSame(['recent'], AtlasUsageHourly::pluck('module_key')->all());
    }
}
