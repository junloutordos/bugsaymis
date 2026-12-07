<?php

namespace Tests\Feature\Digests\Blocks;

use App\Models\User;
use App\Services\Digest\Blocks\MyWorkBlock;
use App\Services\Digest\RequestStats;
use App\Services\PersonalDashboardService;
use Mockery;

class MyWorkBlockTest extends BlockTestCase
{
    private function requests(array $rows): void
    {
        $mock = Mockery::mock(PersonalDashboardService::class);
        $mock->shouldReceive('myRequests')->andReturn($rows);
        $this->app->instance(PersonalDashboardService::class, $mock);
    }

    private function row(string $title, string $status, string $updated): array
    {
        return ['module' => 'IT Job Request', 'title' => $title, 'reference' => 'X-1', 'status' => $status, 'updated_at' => $updated, 'url' => 'https://x.test/r'];
    }

    public function test_returns_null_when_nothing_changed_in_the_period(): void
    {
        $this->requests([$this->row('Old one', 'Pending', '2026-10-01T09:00:00+08:00')]);

        $this->assertNull((new MyWorkBlock(new RequestStats()))->build(User::factory()->create(), $this->period(), 'weekly'));
    }

    public function test_lists_requests_updated_within_the_period(): void
    {
        $this->requests([
            $this->row('Projector repair', 'Request Completed', '2026-12-03T09:00:00+08:00'),
            $this->row('Old one', 'Pending', '2026-10-01T09:00:00+08:00'),
        ]);

        $data = (new MyWorkBlock(new RequestStats()))->build(User::factory()->create(), $this->period(), 'weekly');

        $this->assertSame(1, $data['count']);
        $this->assertSame('Projector repair', $data['items'][0]['title']);
        $this->assertSame('IT Job Request · Request Completed', $data['items'][0]['meta']);
    }

    public function test_no_student_names_in_output(): void
    {
        $this->requests([$this->row('Request for repair', 'Pending', '2026-12-03T09:00:00+08:00')]);

        $json = json_encode((new MyWorkBlock(new RequestStats()))->build(User::factory()->create(), $this->period(), 'weekly'));

        $this->assertStringNotContainsString('student', strtolower($json));
    }

    public function test_quarterly_adds_filed_totals_with_change_against_previous_period(): void
    {
        $user = User::factory()->create();
        $this->requests([]);
        // Two IT job requests filed in the period, one in the equal-length period before it.
        $dc = User::factory()->create()->id;
        foreach (['2026-12-02', '2026-12-04', '2026-11-25'] as $d) {
            \DB::table('it_job_requests')->insert(['user_id' => $user->id, 'itjr_no' => 'ITJR-'.uniqid(), 'category' => 'Repair', 'title' => 'T', 'description' => 'D', 'divisionchief_id' => $dc, 'status' => 'Pending', 'created_at' => $d.' 10:00:00', 'updated_at' => $d.' 10:00:00']);
        }

        $data = (new MyWorkBlock(new RequestStats()))->build($user, $this->period(), 'quarterly');

        $this->assertSame(2, $data['rollup']['filed']);
        $this->assertSame(1, $data['rollup']['previous']);
        $this->assertNotNull($data);
    }
}
