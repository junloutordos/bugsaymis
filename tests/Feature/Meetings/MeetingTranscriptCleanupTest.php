<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaBedrockClientFactory;
use App\Services\Meetings\MeetingTranscriptCleanupService;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MeetingTranscriptCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(): Meeting
    {
        $maria = User::factory()->create(['name' => 'Maria Santos']);
        $jun = User::factory()->create(['name' => 'Jun Dela Cruz']);
        $m = Meeting::create(['organizer_id' => $maria->id, 'title' => 'PMT', 'status' => 'processing', 'started_at' => now(),
            'language_mode' => 'multi3']);
        $m->participants()->create(['user_id' => $maria->id]);
        $m->participants()->create(['user_id' => $jun->id]);
        foreach ([
            ['spk_0', 'Good morning, ako si Maria Santos from CID.'],
            ['spk_1', 'Good morning Maam Maria. Unsa ang update sa ay pi si ar?'],
            ['spk_0', 'Ok Jun, please finish the report by Friday.'],
        ] as $i => [$spk, $text]) {
            $m->segments()->create(['idx' => $i, 'speaker_label' => $spk, 'start_ms' => $i * 10000, 'end_ms' => $i * 10000 + 5000, 'text' => $text, 'confidence' => 0.9]);
        }

        return $m;
    }

    /** Answers each tool call from $answers[toolName]; records the requests. */
    private function fakeBedrock(array $answers, ?array &$seen = null): void
    {
        $seen = [];
        $client = Mockery::mock(BedrockRuntimeClient::class);
        $client->shouldReceive('converse')->andReturnUsing(function ($req) use ($answers, &$seen) {
            $seen[] = $req;
            $tool = $req['toolConfig']['toolChoice']['tool']['name'];

            return new Result(['output' => ['message' => ['role' => 'assistant', 'content' => [
                ['toolUse' => ['toolUseId' => 't', 'name' => $tool, 'input' => $answers[$tool] ?? []]],
            ]]]]);
        });
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);
        $this->app->instance(DynaBedrockClientFactory::class, $factory);
    }

    public function test_corrections_are_applied_and_the_original_text_is_kept(): void
    {
        $m = $this->meeting();
        $this->fakeBedrock([MeetingTranscriptCleanupService::TOOL_FIX => ['corrections' => [['idx' => 1, 'text' => 'Good morning Maam Maria. Unsa ang update sa IPCR?']]]], $seen);

        $changed = app(MeetingTranscriptCleanupService::class)->clean($m);

        $this->assertSame(1, $changed);
        $seg = $m->segments()->where('idx', 1)->first();
        $this->assertSame('Good morning Maam Maria. Unsa ang update sa IPCR?', $seg->text);
        $this->assertSame('Good morning Maam Maria. Unsa ang update sa ay pi si ar?', $seg->original_text);
        $this->assertNull($m->segments()->where('idx', 0)->first()->original_text);
        $this->assertStringContainsString('Bisaya', $seen[0]['system'][0]['text']);
        $this->assertStringContainsString('Maria Santos', $seen[0]['messages'][0]['content'][0]['text']);
    }

    public function test_rewrites_unknown_lines_and_no_ops_are_rejected(): void
    {
        $m = $this->meeting();
        $this->fakeBedrock([MeetingTranscriptCleanupService::TOOL_FIX => ['corrections' => [
            ['idx' => 0, 'text' => str_repeat('A completely rewritten and much longer line. ', 6)], // not a word fix
            ['idx' => 99, 'text' => 'no such line'],
            ['idx' => 2, 'text' => 'Ok Jun, please finish the report by Friday.'],               // unchanged
            ['idx' => 1, 'text' => '   '],
        ]]]);

        $this->assertSame(0, app(MeetingTranscriptCleanupService::class)->clean($m));
        $this->assertSame(0, $m->segments()->whereNotNull('original_text')->count());
    }

    public function test_speaker_suggestions_only_keep_evidenced_attendees_for_unnamed_labels(): void
    {
        $m = $this->meeting();
        $m->update(['speaker_names' => ['spk_1' => 'Already Named']]);
        $maria = $m->organizer_id;
        $jun = User::where('name', 'Jun Dela Cruz')->value('id');
        $this->fakeBedrock([MeetingTranscriptCleanupService::TOOL_SPEAKERS => ['speakers' => [
            ['label' => 'spk_0', 'participant_id' => $maria, 'evidence' => 'ako si Maria Santos'],
            ['label' => 'spk_1', 'participant_id' => $jun, 'evidence' => 'answered Jun'],       // already named
            ['label' => 'spk_7', 'participant_id' => $jun, 'evidence' => 'no such label'],
            ['label' => 'spk_0', 'participant_id' => 99999, 'evidence' => 'not an attendee'],
        ]]]);

        $out = app(MeetingTranscriptCleanupService::class)->suggestSpeakers($m->fresh());

        $this->assertCount(1, $out);
        $this->assertEquals(['label' => 'spk_0', 'user_id' => $maria, 'name' => 'Maria Santos', 'evidence' => 'ako si Maria Santos'], $out[0]);
        $this->assertEquals($out, $m->fresh()->speaker_suggestions);
    }

    public function test_a_single_speaker_gets_no_llm_call(): void
    {
        $m = $this->meeting();
        $m->segments()->where('speaker_label', 'spk_1')->delete();
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldNotReceive('make');
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        $this->assertSame([], app(MeetingTranscriptCleanupService::class)->suggestSpeakers($m));
    }

    public function test_run_never_throws_and_leaves_the_meeting_uncleaned_on_failure(): void
    {
        $m = $this->meeting();
        $factory = Mockery::mock(DynaBedrockClientFactory::class);
        $factory->shouldReceive('make')->andThrow(new \RuntimeException('bedrock down'));
        $this->app->instance(DynaBedrockClientFactory::class, $factory);

        app(MeetingTranscriptCleanupService::class)->run($m);

        $this->assertNull($m->fresh()->transcript_cleaned_at);
    }

    public function test_successful_run_marks_the_meeting_cleaned(): void
    {
        $m = $this->meeting();
        $this->fakeBedrock([]);

        app(MeetingTranscriptCleanupService::class)->run($m);

        $this->assertNotNull($m->fresh()->transcript_cleaned_at);
    }
}
