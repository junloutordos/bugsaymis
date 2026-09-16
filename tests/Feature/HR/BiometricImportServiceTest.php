<?php

namespace Tests\Feature\HR;

use App\Models\HR\BiometricLog;
use App\Models\User;
use App\Services\HR\BiometricImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BiometricImportServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_parse_reads_a_file_resolves_known_badges_and_flags_unknown_ones(): void
    {
        $user = User::factory()->create(['badge_id' => '101']);

        $path = tempnam(sys_get_temp_dir(), 'attlog');
        file_put_contents($path, "101\t2026-07-23 07:58:03\t1\t0\n999\t2026-07-23 08:00:00\t1\t0\n");

        $stats = app(BiometricImportService::class)->parse($path, 'batch-1', 'guardhouse-gt200');

        $this->assertSame(2, $stats['inserted']);
        $this->assertSame(1, $stats['resolved']);
        $this->assertSame(1, $stats['unresolved']);
        $this->assertSame(0, $stats['duplicates']);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'import_batch' => 'batch-1',
            'is_resolved' => 1,
        ]);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '999',
            'user_id' => null,
            'is_resolved' => 0,
        ]);

        unlink($path);
    }

    public function test_parse_deduplicates_against_existing_rows(): void
    {
        $user = User::factory()->create(['badge_id' => '101']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $path = tempnam(sys_get_temp_dir(), 'attlog');
        file_put_contents($path, "101\t2026-07-23 07:58:03\t1\t0\n");

        $stats = app(BiometricImportService::class)->parse($path, 'batch-2', 'guardhouse-gt200');

        $this->assertSame(0, $stats['inserted']);
        $this->assertSame(1, $stats['duplicates']);
        $this->assertSame(1, BiometricLog::count());

        unlink($path);
    }

    public function test_ingest_api_punches_writes_rows_with_api_source_and_no_import_batch(): void
    {
        $user = User::factory()->create(['badge_id' => '101']);

        $stats = app(BiometricImportService::class)->ingestApiPunches(
            "101\t2026-07-23 07:58:03\t1\t0",
            'guardhouse-gt200'
        );

        $this->assertSame(1, $stats['inserted']);
        $this->assertCount(1, $stats['new_rows']);
        $this->assertSame($user->id, $stats['new_rows'][0]['user_id']);
        $this->assertSame('time_in', $stats['new_rows'][0]['log_type']);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'device_id' => 'guardhouse-gt200',
            'source' => 'api',
            'import_batch' => null,
        ]);
    }

    public function test_ingest_api_punches_deduplicates_against_a_prior_file_import_of_the_same_punch(): void
    {
        $user = User::factory()->create(['badge_id' => '101']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $stats = app(BiometricImportService::class)->ingestApiPunches(
            "101\t2026-07-23 07:58:03\t1\t0",
            'guardhouse-gt200'
        );

        $this->assertSame(0, $stats['inserted']);
        $this->assertSame(1, $stats['duplicates']);
        $this->assertSame(1, BiometricLog::count());
    }

    public function test_near_duplicate_punch_seconds_later_is_flagged_but_still_inserted(): void
    {
        // Real hardware behavior confirmed in production: a biometric reader
        // sometimes logs one physical scan twice, a few seconds apart, with
        // two different timestamps — the exact-match dedup above can't catch
        // this since the timestamps differ.
        $user = User::factory()->create(['badge_id' => '101']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $stats = app(BiometricImportService::class)->ingestApiPunches(
            "101\t2026-07-23 07:58:07\t1\t0",
            'guardhouse-gt200'
        );

        $this->assertSame(1, $stats['inserted']);
        $this->assertSame(1, $stats['duplicates']);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'log_datetime' => '2026-07-23 07:58:07',
            'is_duplicate' => 1,
        ]);
    }

    public function test_punch_more_than_ten_seconds_later_is_not_flagged_as_duplicate(): void
    {
        $user = User::factory()->create(['badge_id' => '101']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $stats = app(BiometricImportService::class)->ingestApiPunches(
            "101\t2026-07-23 07:58:20\t1\t0",
            'guardhouse-gt200'
        );

        $this->assertSame(1, $stats['inserted']);
        $this->assertSame(0, $stats['duplicates']);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'log_datetime' => '2026-07-23 07:58:20',
            'is_duplicate' => 0,
        ]);
    }

    public function test_near_duplicate_check_is_scoped_to_the_same_device_employee_id(): void
    {
        $userA = User::factory()->create(['badge_id' => '101']);
        User::factory()->create(['badge_id' => '202']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $userA->id,
            'device_id' => 'guardhouse-gt200',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_in',
            'source' => 'biometric',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $stats = app(BiometricImportService::class)->ingestApiPunches(
            "202\t2026-07-23 07:58:05\t1\t0",
            'guardhouse-gt200'
        );

        $this->assertSame(0, $stats['duplicates']);
        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '202',
            'is_duplicate' => 0,
        ]);
    }

    public function test_near_duplicate_is_detected_across_different_ingestion_sources_for_the_same_employee(): void
    {
        // Real production pattern: the same physical tap reaches
        // biometric_logs twice — once via a live API push (device_id = the
        // device serial) and again minutes later via a manual .dat
        // re-import (device_id = null, since the upload path doesn't
        // require one) — different device_id, same employee, same instant.
        // The scope must follow the resolved employee, not the device_id.
        $user = User::factory()->create(['badge_id' => '101']);

        BiometricLog::create([
            'device_employee_id' => '101',
            'user_id' => $user->id,
            'device_id' => '9310255200802',
            'log_datetime' => '2026-07-23 07:58:03',
            'log_type' => 'time_out',
            'source' => 'api',
            'is_resolved' => true,
            'is_duplicate' => false,
        ]);

        $path = tempnam(sys_get_temp_dir(), 'attlog');
        file_put_contents($path, "101\t2026-07-23 07:58:07\t1\t0\n");

        $stats = app(BiometricImportService::class)->parse($path, 'batch-3');

        $this->assertSame(1, $stats['inserted']);
        $this->assertSame(1, $stats['duplicates']);

        $this->assertDatabaseHas('biometric_logs', [
            'device_employee_id' => '101',
            'log_datetime' => '2026-07-23 07:58:07',
            'is_duplicate' => 1,
        ]);

        unlink($path);
    }
}
