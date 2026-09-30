<?php

namespace Tests\Feature;

use App\Services\VersionComputationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VersionComputationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The real seed migrations (1.0.0/2.0.0/2.1.0/3.0.0) run as part of
        // RefreshDatabase — clear them so these tests control their own
        // fixture rows instead of asserting against production seed data.
        DB::table('app_versions')->truncate();
    }

    private function seedRow(string $version, array $changes): void
    {
        DB::table('app_versions')->insert([
            'version' => $version,
            'date' => '2026-01-01',
            'remarks' => 'seed',
            'changes' => json_encode($changes),
            'is_current' => false,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_next_version_sums_cumulative_counts_within_the_same_major(): void
    {
        $this->seedRow('2.10.005', [
            'features' => array_fill(0, 10, 'f'),
            'fixes' => array_fill(0, 3, 'x'),
            'improvements' => array_fill(0, 2, 'i'),
        ]);

        $result = (new VersionComputationService())->nextVersion(2, [
            'features' => ['a', 'b'],
            'fixes' => ['c'],
            'improvements' => [],
        ]);

        $this->assertSame('2.12.006', $result['version']);
        $this->assertSame(12, $result['cumulative_features']);
        $this->assertSame(6, $result['cumulative_fixes']);
    }

    public function test_next_version_ignores_rows_from_a_different_major(): void
    {
        $this->seedRow('1.99.999', [
            'features' => ['a', 'b', 'c'],
            'fixes' => [],
            'improvements' => [],
        ]);

        $result = (new VersionComputationService())->nextVersion(2, [
            'features' => ['x'],
            'fixes' => [],
            'improvements' => [],
        ]);

        $this->assertSame('2.01.000', $result['version']);
    }

    public function test_next_version_with_no_prior_rows_starts_from_zero(): void
    {
        $result = (new VersionComputationService())->nextVersion(2, [
            'features' => ['a'],
            'fixes' => ['b', 'c'],
            'improvements' => ['d'],
        ]);

        $this->assertSame('2.01.003', $result['version']);
    }

    public function test_the_preview_block_never_affects_the_version_numbers(): void
    {
        $this->seedRow('2.10.005', [
            'features' => array_fill(0, 10, 'f'),
            'fixes' => array_fill(0, 5, 'x'),
            'improvements' => [],
            'preview' => ['label' => 'Preview', 'title' => 'T', 'note' => 'N', 'details' => ['a', 'b', 'c', 'd']],
        ]);

        $result = (new VersionComputationService())->nextVersion(2, [
            'features' => ['one'],
            'fixes' => [],
            'improvements' => [],
            'preview' => ['label' => 'Preview', 'title' => 'T2', 'note' => 'N2', 'details' => ['x', 'y']],
        ]);

        $this->assertSame('2.11.005', $result['version']);
    }
}
