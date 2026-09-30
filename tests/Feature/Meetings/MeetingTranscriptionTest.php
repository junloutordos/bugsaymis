<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\MeetingTranscriptionService;
use App\Services\Meetings\TranscribeClientFactory;
use Aws\Result;
use Aws\TranscribeService\TranscribeServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MeetingTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/meetings/transcribe-multi-diarized.json')), true);
    }

    private function service(?TranscribeServiceClient $client = null): MeetingTranscriptionService
    {
        $factory = Mockery::mock(TranscribeClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client ?? Mockery::mock(TranscribeServiceClient::class));

        return new MeetingTranscriptionService($factory);
    }

    public function test_parse_groups_words_by_speaker_with_timings(): void
    {
        $segments = $this->service()->parse($this->fixture());

        $this->assertCount(2, $segments);
        $this->assertSame('spk_0', $segments[0]['speaker_label']);
        $this->assertSame(0, $segments[0]['idx']);
        $this->assertStringStartsWith('Good morning everyone.', $segments[0]['text']);
        $this->assertStringContainsString('science laboratory.', $segments[0]['text']);
        $this->assertSame('spk_1', $segments[1]['speaker_label']);
        $this->assertStringContainsString('motion is carried.', $segments[1]['text']);
        $this->assertSame('en-US', $segments[0]['language_code']);
        $this->assertLessThan($segments[1]['start_ms'], $segments[0]['end_ms'] + 1);
        $this->assertGreaterThan(0.9, $segments[0]['confidence']);
    }

    public function test_parse_returns_no_segments_for_silence(): void
    {
        $empty = ['results' => ['transcripts' => [['transcript' => '']], 'items' => []]];
        $this->assertSame([], $this->service()->parse($empty));
    }

    public function test_parse_splits_a_long_pause_within_one_speaker(): void
    {
        $item = fn ($t, $s, $e, $c) => ['type' => 'pronunciation', 'start_time' => (string) $s, 'end_time' => (string) $e,
            'alternatives' => [['content' => $c, 'confidence' => '0.99']], 'speaker_label' => 'spk_0'];
        $json = ['results' => ['items' => [$item(0, 0.0, 0.5, 'Hello'), $item(0, 10.0, 10.5, 'again')]]];

        $segments = $this->service()->parse($json);

        $this->assertCount(2, $segments);
        $this->assertSame(10000, $segments[1]['start_ms']);
    }

    public function test_start_builds_multi_language_diarized_job(): void
    {
        config(['filesystems.disks.s3.bucket' => 'test-bucket']);
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('startTranscriptionJob')->once()->with(Mockery::on(function ($p) {
            return $p['Media']['MediaFileUri'] === 's3://test-bucket/meetings/9/audio.webm'
                && $p['MediaFormat'] === 'webm'
                && $p['IdentifyMultipleLanguages'] === true
                && $p['LanguageOptions'] === ['en-US', 'tl-PH']
                && $p['Settings']['ShowSpeakerLabels'] === true
                && ! isset($p['LanguageCode']);
        }))->andReturn(new Result([]));
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'started_at' => now(), 'audio_s3_key' => 'meetings/9/audio.webm', 'language_mode' => 'multi']);

        $name = $this->service($client)->start($m);

        $this->assertStringStartsWith("meeting-{$m->id}-", $name);
    }

    public function test_start_uses_the_fixed_language_when_not_multi(): void
    {
        config(['filesystems.disks.s3.bucket' => 'b']);
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('startTranscriptionJob')->once()->with(Mockery::on(fn ($p) => $p['LanguageCode'] === 'tl-PH' && ! isset($p['IdentifyMultipleLanguages'])))->andReturn(new Result([]));
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'started_at' => now(), 'audio_s3_key' => 'k.webm', 'language_mode' => 'tl-PH']);

        $this->service($client)->start($m);
    }

    public function test_poll_maps_job_status(): void
    {
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('getTranscriptionJob')->andReturn(new Result(['TranscriptionJob' => [
            'TranscriptionJobStatus' => 'COMPLETED', 'Transcript' => ['TranscriptFileUri' => 'https://x/t.json'],
        ]]));

        $this->assertSame(['status' => 'COMPLETED', 'uri' => 'https://x/t.json', 'failure' => null], $this->service($client)->poll('job'));
    }

    public function test_media_format_follows_the_stored_audio_format(): void
    {
        $seen = [];
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('startTranscriptionJob')->twice()->andReturnUsing(function ($p) use (&$seen) {
            $seen[] = $p['MediaFormat'];

            return new Result([]);
        });
        $svc = $this->service($client);
        $u = User::factory()->create();

        foreach (['m4a', null] as $format) {
            $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'started_at' => now(),
                'audio_s3_key' => 'meetings/1/audio', 'audio_format' => $format]);
            $svc->start($m);
        }

        $this->assertSame(['mp4', 'webm'], $seen);
    }
}
