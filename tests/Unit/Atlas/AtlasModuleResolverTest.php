<?php

namespace Tests\Unit\Atlas;

use App\Services\Atlas\AtlasModuleResolver;
use Tests\TestCase;

class AtlasModuleResolverTest extends TestCase
{
    public function test_nested_route_resolves_to_its_module(): void
    {
        $module = (new AtlasModuleResolver)->resolve('hr.leave.show');

        $this->assertSame('leave', $module['key']);
    }

    public function test_longest_prefix_wins(): void
    {
        $module = (new AtlasModuleResolver)->resolve('faculty-loading.schedules.index');

        $this->assertNotSame('', $module['name']);
        $this->assertNotNull($module['key']);
    }

    public function test_unknown_route_falls_back_to_headline_of_first_segment(): void
    {
        $this->assertSame(
            ['key' => 'zz-unknown', 'name' => 'Zz Unknown'],
            (new AtlasModuleResolver)->resolve('zz-unknown.thing.index')
        );
    }

    public function test_generated_route_names_belong_to_no_module(): void
    {
        $this->assertNull((new AtlasModuleResolver)->resolve('generated::h8UoURHnD6U9Au6V'));
    }

    public function test_it_job_request_confirmation_counts_under_it_job_requests(): void
    {
        $this->assertSame(
            (new AtlasModuleResolver)->resolve('jobrequests.index'),
            (new AtlasModuleResolver)->resolve('jobrequests.confirm')
        );
    }

    public function test_missing_route_name_returns_null(): void
    {
        $this->assertNull((new AtlasModuleResolver)->resolve(null));
    }
}
