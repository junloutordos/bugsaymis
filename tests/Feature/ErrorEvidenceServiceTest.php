<?php

namespace Tests\Feature;

use App\Models\ErrorOccurrence;
use App\Models\ErrorReport;
use App\Models\User;
use App\Services\ErrorReports\ErrorEvidenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErrorEvidenceServiceTest extends TestCase
{
    use RefreshDatabase;

    private function occurrence(User $user, array $over = []): ErrorOccurrence
    {
        return ErrorOccurrence::create($over + [
            'reference' => 'ERR-261102-'.strtoupper(substr(md5(uniqid()), 0, 5)), 'request_id' => 'req-1',
            'user_id' => $user->id, 'status' => 500, 'exception_class' => \RuntimeException::class,
            'message' => 'boom', 'frames' => [['file' => 'app/Foo.php', 'line' => 9, 'function' => 'x']],
            'route_name' => 'foo.bar', 'url_path' => 'foo/bar', 'fingerprint' => sha1('fp'), 'created_at' => now(),
        ]);
    }

    private function svc(): ErrorEvidenceService
    {
        return app(ErrorEvidenceService::class);
    }

    private function req(int $status, array $extra = []): array
    {
        return $extra + ['t' => 'request', 'method' => 'POST', 'path' => 'hr/leave', 'status' => $status, 'ms' => 120, 'requestId' => null, 'fields' => []];
    }

    public function test_reference_match_is_server_confirmed(): void
    {
        $user = User::factory()->create();
        $occ = $this->occurrence($user, ['created_at' => now()->subHours(3)]);

        $r = $this->svc()->evaluate($user, [], $occ->reference);

        $this->assertSame('server_confirmed', $r['level']);
        $this->assertSame('bug', $r['kind']);
        $this->assertSame($occ->id, $r['occurrence_id']);
        $this->assertSame($occ->fingerprint, $r['fingerprint']);
    }

    public function test_buffered_request_id_match_is_server_confirmed(): void
    {
        $user = User::factory()->create();
        $occ = $this->occurrence($user, ['request_id' => 'abc-123', 'created_at' => now()->subHours(2)]);

        $r = $this->svc()->evaluate($user, [$this->req(500, ['requestId' => 'abc-123'])], null);

        $this->assertSame('server_confirmed', $r['level']);
        $this->assertSame($occ->id, $r['occurrence_id']);
    }

    public function test_server_occurrence_for_user_within_15_minutes_is_server_confirmed(): void
    {
        $user = User::factory()->create();
        $this->occurrence($user, ['created_at' => now()->subMinutes(10)]);

        $this->assertSame('server_confirmed', $this->svc()->evaluate($user, [], null)['level']);
    }

    public function test_occurrence_older_than_15_minutes_or_of_another_user_is_ignored(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->occurrence($user, ['created_at' => now()->subMinutes(16)]);
        $this->occurrence($other, ['created_at' => now()->subMinutes(1)]);

        $r = $this->svc()->evaluate($user, [], null);

        $this->assertSame('user_described', $r['level']);
        $this->assertSame('none', $r['kind']);
    }

    public function test_client_5xx_or_js_error_is_client_captured(): void
    {
        $user = User::factory()->create();

        $this->assertSame('client_captured', $this->svc()->evaluate($user, [$this->req(503)], null)['level']);
        $this->assertSame('client_captured', $this->svc()->evaluate($user, [['t' => 'js_error', 'message' => 'x is undefined']], null)['level']);
        $this->assertSame('client_captured', $this->svc()->evaluate($user, [$this->req(0)], null)['level']);
    }

    public function test_422_with_fields_is_input_error_listing_fields_in_plain_words(): void
    {
        $user = User::factory()->create();

        $r = $this->svc()->evaluate($user, [$this->req(422, ['fields' => ['start_date', 'reason']])], null);

        $this->assertSame('input_error', $r['kind']);
        $this->assertSame('user_described', $r['level']);
        $this->assertStringContainsString('Start Date', json_encode($r['plain_answer']));
        $this->assertStringContainsString('Reason', json_encode($r['plain_answer']));
    }

    public function test_other_non_bug_situations_have_their_own_kind(): void
    {
        $user = User::factory()->create();

        $this->assertSame('permission', $this->svc()->evaluate($user, [$this->req(403)], null)['kind']);
        $this->assertSame('session', $this->svc()->evaluate($user, [$this->req(419)], null)['kind']);
        $this->assertSame('rate_limit', $this->svc()->evaluate($user, [$this->req(429)], null)['kind']);
        $this->assertSame('offline', $this->svc()->evaluate($user, [['t' => 'offline'], $this->req(0)], null)['kind']);
    }

    public function test_plain_answers_never_expose_paths_or_class_names(): void
    {
        $user = User::factory()->create();
        $r = $this->svc()->evaluate($user, [$this->req(403)], null);

        $json = json_encode($r['plain_answer']);
        $this->assertStringNotContainsString('app/', $json);
        $this->assertStringNotContainsString('Exception', $json);
    }

    public function test_open_match_is_returned_for_the_same_fingerprint(): void
    {
        $user = User::factory()->create();
        $this->occurrence($user, ['created_at' => now()->subMinutes(2)]);
        $existing = ErrorReport::create([
            'report_no' => 'ERR-2026-0042', 'user_id' => User::factory()->create()->id, 'title' => 't',
            'description' => 'Something broke on the leave page', 'status' => 'in_progress', 'priority' => 'medium',
            'fingerprint' => sha1('fp'), 'affected_count' => 3,
        ]);

        $r = $this->svc()->evaluate($user, [], null);

        $this->assertSame($existing->id, $r['open_match']['id']);
        $this->assertSame('ERR-2026-0042', $r['open_match']['report_no']);
        $this->assertSame(3, $r['open_match']['affected_count']);
    }

    public function test_evaluate_endpoint_returns_json_for_a_logged_in_user(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('error-reports.evaluate'), ['activity' => [$this->req(422, ['fields' => ['title']])]])
            ->assertOk()
            ->assertJsonPath('kind', 'input_error')
            ->assertJsonPath('level', 'user_described');

        $this->postJson(route('error-reports.evaluate'), ['activity' => array_fill(0, 21, ['t' => 'click'])])->assertStatus(422);
    }
}
