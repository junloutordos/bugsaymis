<?php

namespace Tests\Feature\Seaap;

use App\Models\ALP\AlpProgramCycle;
use App\Models\Seaap\Period;
use App\Models\Seaap\Release;
use App\Models\Seaap\Response;
use App\Models\Seaap\Task;
use App\Models\User;
use App\Services\Seaap\PeriodService;
use App\Services\Seaap\ResultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSeaapFixtures;
use Tests\TestCase;

class ResultTest extends TestCase
{
    use CreatesSeaapFixtures, RefreshDatabase;

    private AlpProgramCycle $cycle;

    private Period $period;

    private User $coordinator;

    private User $adviser;

    private function seedAnswers(int $respondents, array $scores = [], bool $close = true): void
    {
        $this->cycle = $this->club();
        $this->adviser = User::findOrFail($this->cycle->adviser_id);
        $this->coordinator = $this->staff(['alp.coordinate']);
        $members = collect(range(1, max(1, $respondents + 1)))->map(fn ($i) => $this->member($this->cycle, "Member{$i}"));
        $this->period = $this->opened();
        for ($i = 0; $i < $respondents; $i++) {
            $this->answer($this->period, $members[$i], $scores[$i] ?? 5, "Strong {$i}", "Suggest {$i}");
        }
        if ($close) {
            app(PeriodService::class)->close($this->period, $this->coordinator);
        }
    }

    private function unit(bool $forAdviser = false): array
    {
        return app(ResultService::class)->forUnit($this->period, $this->cycle->id, $this->adviser->id, $forAdviser);
    }

    private function url(string $name): string
    {
        return route("alp.seaap.{$name}", [$this->period->id, $this->cycle->id, $this->adviser->id]);
    }

    public function test_item_dimension_and_overall_means(): void
    {
        $this->seedAnswers(2, [5, 4]);
        // Pull one dimension down so overall differs from a mean of dimension means.
        Response::query()->get()->each(fn (Response $r) => $r->update(['answers' => [8 => 1, 9 => 1, 17 => 1] + $r->answers]));

        $result = $this->unit();

        $this->assertSame(2, $result['respondents']);
        $this->assertSame(3, $result['eligible']);
        $this->assertSame(1.0, $result['dimensions'][2]['mean']);
        $this->assertSame(4.5, $result['dimensions'][0]['mean']);
        $this->assertSame(3.98, $result['overall']); // (17 × 4.5 + 3 × 1) / 20 = 3.975
    }

    public function test_the_adviser_sees_no_comments_below_five_respondents(): void
    {
        $this->seedAnswers(4);

        $own = $this->unit(true);
        $this->assertTrue($own['comments_withheld']);
        $this->assertSame([], $own['comments']['strengths']);
        $this->assertCount(4, $this->unit()['comments']['strengths']);
    }

    public function test_a_hidden_comment_never_reaches_the_adviser(): void
    {
        $this->seedAnswers(5);
        $response = Response::where('strengths', 'Strong 0')->firstOrFail();

        $this->actingAs($this->coordinator)->put(route('alp.seaap.moderate', [$this->period->id, $response->id]), ['field' => 'strengths', 'hidden' => true])->assertRedirect();

        $this->assertNotContains('Strong 0', array_column($this->unit(true)['comments']['strengths'], 'text'));
        $this->assertCount(4, $this->unit(true)['comments']['strengths']);
        $this->assertCount(5, $this->unit(true)['comments']['suggestions']);
    }

    public function test_nothing_is_released_or_scored_while_open(): void
    {
        $this->seedAnswers(1, close: false);

        $this->actingAs($this->coordinator)->post($this->url('release'))->assertSessionHas('error');
        $this->assertSame(0, Release::count());
        $this->actingAs($this->coordinator)->get($this->url('result'))->assertForbidden();
        $props = $this->actingAs($this->coordinator)->get(route('alp.seaap.show', $this->period->id))->viewData('page')['props'];
        $this->assertNull($props['units'][0]['overall']);
        $this->assertSame(['Member2, Ana'], $props['units'][0]['pending_students']);
    }

    public function test_the_adviser_sees_the_result_only_once_released_and_drafts_are_dropped(): void
    {
        $this->seedAnswers(1, close: false);
        Task::where('status', 'pending')->update(['status' => 'in_progress', 'draft' => json_encode(['strengths' => 'unsent'])]);
        app(PeriodService::class)->close($this->period, $this->coordinator);

        $this->actingAs($this->adviser)->get($this->url('result'))->assertForbidden();
        $this->actingAs($this->coordinator)->post($this->url('release'))->assertSessionHas('success');
        $this->actingAs($this->adviser)->get($this->url('result'))->assertOk();
        $this->assertSame(0, Task::whereNotNull('draft')->count());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->adviser->id]);

        $this->actingAs($this->coordinator)->delete($this->url('unrelease'))->assertRedirect();
        $this->actingAs($this->adviser)->get($this->url('result'))->assertForbidden();
    }

    public function test_other_advisers_and_unrelated_staff_are_refused(): void
    {
        $this->seedAnswers(1);
        $this->actingAs($this->coordinator)->post($this->url('release'));
        $other = $this->club('Chess')->adviser;

        $this->actingAs($other)->get($this->url('result'))->assertForbidden();
        $this->actingAs($other)->get($this->url('result.pdf'))->assertForbidden();
        $this->actingAs($other)->get(route('alp.seaap.show', $this->period->id))->assertForbidden();
        $this->actingAs($this->staff())->get(route('alp.seaap.index'))->assertForbidden();
        $this->actingAs($this->adviser)->post($this->url('release'))->assertForbidden();
        $this->actingAs($this->adviser)->get(route('alp.seaap.summary.xlsx', $this->period->id))->assertForbidden();
    }

    public function test_the_index_lists_an_advisers_released_results(): void
    {
        $this->seedAnswers(1);
        $this->actingAs($this->coordinator)->post(route('alp.seaap.release-all', $this->period->id))->assertSessionHas('success');

        $props = $this->actingAs($this->adviser)->get(route('alp.seaap.index'))->assertOk()->viewData('page')['props'];

        $this->assertSame('Robotics', $props['mine'][0]['club']);
        $this->assertSame([], $props['periods']);
    }

    public function test_the_pdfs_and_the_spreadsheet_download(): void
    {
        $this->seedAnswers(5);

        foreach ([$this->url('result.pdf'), route('alp.seaap.summary.pdf', $this->period->id)] as $url) {
            $response = $this->actingAs($this->coordinator)->get($url)->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
        $this->actingAs($this->coordinator)->get(route('alp.seaap.summary.xlsx', $this->period->id))->assertOk()->assertDownload();
    }

    public function test_a_period_can_be_created_once_per_semester_and_only_by_managers(): void
    {
        $manager = $this->staff(['alp.coordinate']);
        $data = ['academic_term_id' => $this->term()->id, 'name' => 'SEAAP 1st Semester', 'campus_only' => true];

        $this->actingAs($this->staff(['alp.advise']))->post(route('alp.seaap.store'), $data)->assertForbidden();
        $this->actingAs($manager)->post(route('alp.seaap.store'), $data)->assertRedirect();
        $this->actingAs($manager)->post(route('alp.seaap.store'), $data)->assertSessionHas('error');
        $this->assertSame(1, Period::count());
    }
}
