<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\MeetingTranscriptionService;
use App\Services\Meetings\MeetingVocabularyService;
use App\Services\Meetings\TranscribeClientFactory;
use Aws\Result;
use Aws\TranscribeService\TranscribeServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class MeetingVocabularyTest extends TestCase
{
    use RefreshDatabase;

    private function factory(TranscribeServiceClient $client): TranscribeClientFactory
    {
        $f = Mockery::mock(TranscribeClientFactory::class);
        $f->shouldReceive('make')->andReturn($client);

        return $f;
    }

    public function test_terms_spell_acronyms_hyphenate_phrases_and_clean_names(): void
    {
        User::factory()->create(['name' => 'Ma. Cristina Peñaflor', 'account_type' => 'employee', 'status' => 'active']);
        User::factory()->create(['name' => 'Gone Person', 'account_type' => 'employee', 'status' => 'inactive']);

        $terms = app(MeetingVocabularyService::class)->terms();

        $this->assertContains('I-P-C-R', $terms);
        $this->assertContains('S-A-L-N', $terms);
        $this->assertContains('Curriculum-and-Instruction-Division', $terms);
        $this->assertContains('Cristina', $terms);
        $this->assertContains('Penaflor', $terms);          // ñ folded to ASCII
        $this->assertNotContains('Gone', $terms);           // inactive employees are left out
        foreach ($terms as $t) {
            $this->assertMatchesRegularExpression("/^[A-Za-z][A-Za-z'-]*$/", $t);
        }
    }

    public function test_sync_creates_missing_vocabularies_and_updates_existing_ones(): void
    {
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('getVocabulary')->with(['VocabularyName' => 'pshs-crc-meetings-en-US'])->andReturn(new Result([]));
        $client->shouldReceive('updateVocabulary')->once()->with(Mockery::on(fn ($a) => $a['LanguageCode'] === 'en-US' && in_array('I-P-C-R', $a['Phrases'])));
        $client->shouldReceive('getVocabulary')->with(['VocabularyName' => 'pshs-crc-meetings-tl-PH'])->andThrow(
            new \Aws\Exception\AwsException('nf', Mockery::mock(\Aws\CommandInterface::class), ['code' => 'NotFoundException'])
        );
        $client->shouldReceive('createVocabulary')->once()->with(Mockery::on(fn ($a) => $a['LanguageCode'] === 'tl-PH'));

        $out = (new MeetingVocabularyService($this->factory($client)))->sync();

        $this->assertSame(['en-US' => 'updated', 'tl-PH' => 'created'], $out);
    }

    public function test_ready_is_empty_when_disabled_and_never_throws_when_aws_fails(): void
    {
        Cache::flush();
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldNotReceive('getVocabulary');
        config(['meetings.vocabulary_enabled' => false]);
        $this->assertSame([], (new MeetingVocabularyService($this->factory($client)))->ready());

        config(['meetings.vocabulary_enabled' => true]);
        $broken = Mockery::mock(TranscribeServiceClient::class);
        $broken->shouldReceive('getVocabulary')->andThrow(new \RuntimeException('AccessDenied'));
        $this->assertSame([], (new MeetingVocabularyService($this->factory($broken)))->ready());
    }

    public function test_start_applies_ready_vocabularies_to_multi_and_fixed_language_jobs(): void
    {
        Cache::flush();
        config(['meetings.vocabulary_enabled' => true, 'filesystems.disks.s3.bucket' => 'b']);
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('getVocabulary')->andReturn(new Result(['VocabularyState' => 'READY']));
        $seen = [];
        $client->shouldReceive('startTranscriptionJob')->twice()->andReturnUsing(function ($p) use (&$seen) {
            $seen[] = $p;

            return new Result([]);
        });
        $factory = $this->factory($client);
        $svc = new MeetingTranscriptionService($factory, new MeetingVocabularyService($factory));
        $mk = fn ($mode) => Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'started_at' => now(), 'audio_s3_key' => 'k.webm', 'language_mode' => $mode]);

        $svc->start($mk('multi3'));
        $svc->start($mk('tl-PH'));

        $this->assertTrue($seen[0]['IdentifyMultipleLanguages']);
        $this->assertSame(['en-US' => ['VocabularyName' => 'pshs-crc-meetings-en-US'], 'tl-PH' => ['VocabularyName' => 'pshs-crc-meetings-tl-PH']], $seen[0]['LanguageIdSettings']);
        $this->assertSame('tl-PH', $seen[1]['LanguageCode']);
        $this->assertSame('pshs-crc-meetings-tl-PH', $seen[1]['Settings']['VocabularyName']);
    }

    public function test_bisaya_mix_is_transcribed_as_multi_language(): void
    {
        config(['filesystems.disks.s3.bucket' => 'b']);
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('startTranscriptionJob')->once()->with(Mockery::on(fn ($p) => $p['IdentifyMultipleLanguages'] === true && $p['LanguageOptions'] === ['en-US', 'tl-PH'] && ! isset($p['LanguageIdSettings'])))->andReturn(new Result([]));
        $factory = $this->factory($client);
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'processing',
            'started_at' => now(), 'audio_s3_key' => 'k.webm', 'language_mode' => Meeting::LANG_MULTI3]);

        (new MeetingTranscriptionService($factory, new MeetingVocabularyService($factory)))->start($m);
    }
}
