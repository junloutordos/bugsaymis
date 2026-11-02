<?php

namespace Tests\Feature;

use App\Models\ErrorOccurrence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ErrorOccurrenceRecordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/__test/boom', fn () => throw new \RuntimeException('kaboom'))->name('test.boom');
        Route::middleware('web')->get('/__test/ok', fn () => response('ok'))->name('test.ok');
    }

    public function test_500_is_persisted_with_the_reference_shown_to_the_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/__test/boom');

        $response->assertStatus(500);
        $reference = $response->json('reference');
        $this->assertNotEmpty($reference);

        $row = ErrorOccurrence::where('reference', $reference)->first();
        $this->assertNotNull($row);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(500, $row->status);
        $this->assertSame(\RuntimeException::class, $row->exception_class);
        $this->assertSame('test.boom', $row->route_name);
        $this->assertSame('__test/boom', $row->url_path);
        foreach ($row->frames as $frame) {
            $this->assertStringStartsWith('app/', $frame['file']);
        }
    }

    public function test_every_web_response_carries_a_request_id_and_it_is_stored(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/__test/ok')->assertHeader('X-Request-Id');

        $response = $this->getJson('/__test/boom');
        $row = ErrorOccurrence::where('reference', $response->json('reference'))->first();
        $this->assertSame($response->headers->get('X-Request-Id'), $row->request_id);
    }

    public function test_a_valid_incoming_request_id_is_reused(): void
    {
        $this->actingAs(User::factory()->create());
        $id = '3f0c3a4e-8f0e-4b5a-9d0e-0a1b2c3d4e5f';

        $this->withHeaders(['X-Request-Id' => $id])->get('/__test/ok')->assertHeader('X-Request-Id', $id);
    }

    public function test_a_recorder_failure_never_breaks_the_error_response(): void
    {
        $this->actingAs(User::factory()->create());
        Schema::drop('error_occurrences');

        $this->getJson('/__test/boom')->assertStatus(500)->assertJsonStructure(['reference', 'title']);
    }

    public function test_prune_command_removes_rows_older_than_90_days(): void
    {
        $base = ['request_id' => null, 'user_id' => null, 'status' => 500, 'exception_class' => 'X', 'message' => 'm',
            'frames' => [], 'route_name' => null, 'url_path' => 'a', 'fingerprint' => sha1('x')];
        ErrorOccurrence::create($base + ['reference' => 'ERR-OLD', 'created_at' => now()->subDays(91)]);
        ErrorOccurrence::create($base + ['reference' => 'ERR-NEW', 'created_at' => now()->subDays(10)]);

        $this->artisan('error-reports:prune-occurrences')->assertSuccessful();

        $this->assertSame(['ERR-NEW'], ErrorOccurrence::pluck('reference')->all());
    }
}
