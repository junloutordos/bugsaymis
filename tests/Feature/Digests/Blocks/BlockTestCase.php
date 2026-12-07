<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\Role;
use App\Models\User;
use App\Services\Digest\DigestPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class BlockTestCase extends TestCase
{
    use RefreshDatabase;

    protected function period(string $start = '2026-11-30', string $end = '2026-12-06'): DigestPeriod
    {
        return new DigestPeriod(
            CarbonImmutable::parse($start, 'Asia/Manila'),
            CarbonImmutable::parse($end, 'Asia/Manila'),
            'Test period',
        );
    }

    protected function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role]));

        return $user->load('roles');
    }
}
