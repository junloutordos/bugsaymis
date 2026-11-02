<?php

namespace Tests\Unit;

use App\Support\PerPage;
use Illuminate\Http\Request;
use Tests\TestCase;

class PerPageTest extends TestCase
{
    private function asRequest(string $uri, $session = null): void
    {
        $request = Request::create($uri);
        $request->setLaravelSession($session ?? app('session.store'));
        app()->instance('request', $request);
    }

    public function test_uses_the_default_without_a_param(): void
    {
        $this->asRequest('/things');
        $this->assertSame(20, PerPage::resolve(20));
    }

    public function test_honours_a_valid_param(): void
    {
        $this->asRequest('/things?per_page=50');
        $this->assertSame(50, PerPage::resolve(20));
    }

    public function test_ignores_out_of_range_values(): void
    {
        $this->asRequest('/things?per_page=100000');
        $this->assertSame(15, PerPage::resolve(15));
        $this->asRequest('/things?per_page=2');
        $this->assertSame(15, PerPage::resolve(15));
        $this->asRequest('/things?per_page=abc');
        $this->assertSame(15, PerPage::resolve(15));
    }

    public function test_remembers_the_choice_for_the_same_page(): void
    {
        $session = app('session.store');
        $this->asRequest('/things?per_page=25', $session);
        PerPage::resolve(15);

        $this->asRequest('/things?page=2', $session);
        $this->assertSame(25, PerPage::resolve(15));
    }

    public function test_respects_a_lower_max(): void
    {
        $this->asRequest('/things?per_page=80');
        $this->assertSame(15, PerPage::resolve(15, 50));
    }

    public function test_exposes_the_size_it_just_used(): void
    {
        $this->asRequest('/things?per_page=25');
        PerPage::resolve(15);
        $this->assertSame(25, PerPage::last());

        $this->asRequest('/other');
        PerPage::resolve(30);
        $this->assertSame(30, PerPage::last());
    }
}
