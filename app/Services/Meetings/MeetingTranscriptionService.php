<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use Illuminate\Support\Facades\Http;

class MeetingTranscriptionService
{
    /** A pause longer than this within one speaker starts a new segment. */
    private const SPLIT_GAP_S = 2.0;
    /** Cap segment size so a monologue still gets clickable timestamps. */
    private const MAX_WORDS = 60;

    public function __construct(private TranscribeClientFactory $factory, private ?MeetingVocabularyService $vocabulary = null) {}

    public function start(Meeting $meeting): string
    {
        $name = "meeting-{$meeting->id}-".now()->timestamp;

        $params = [
            'TranscriptionJobName' => $name,
            'Media' => ['MediaFileUri' => 's3://'.config('filesystems.disks.s3.bucket').'/'.$meeting->audio_s3_key],
            'MediaFormat' => $meeting->audio_format === 'm4a' ? 'mp4' : 'webm',
            'Settings' => ['ShowSpeakerLabels' => true, 'MaxSpeakerLabels' => 10],
        ];

        // Bisaya/Cebuano is not an Amazon Transcribe language: a Bisaya-mixed meeting (multi3) is transcribed like `multi`
        // and the cleanup pass repairs what the engine mis-heard.
        $vocab = ($this->vocabulary ??= app(MeetingVocabularyService::class))->ready();

        if (in_array($meeting->language_mode, ['multi', Meeting::LANG_MULTI3], true)) {
            $params['IdentifyMultipleLanguages'] = true;
            $params['LanguageOptions'] = ['en-US', 'tl-PH'];
            if ($vocab) {
                $params['LanguageIdSettings'] = array_map(fn ($name) => ['VocabularyName' => $name], $vocab);
            }
        } else {
            $params['LanguageCode'] = $meeting->language_mode;
            if (isset($vocab[$meeting->language_mode])) {
                $params['Settings']['VocabularyName'] = $vocab[$meeting->language_mode];
            }
        }

        $this->factory->make()->startTranscriptionJob($params);

        return $name;
    }

    /** @return array{status:string,uri:?string,failure:?string} */
    public function poll(string $jobName): array
    {
        $job = $this->factory->make()->getTranscriptionJob(['TranscriptionJobName' => $jobName])['TranscriptionJob'];

        return [
            'status' => $job['TranscriptionJobStatus'],
            'uri' => $job['Transcript']['TranscriptFileUri'] ?? null,
            'failure' => $job['FailureReason'] ?? null,
        ];
    }

    public function fetchTranscript(string $uri): array
    {
        return Http::timeout(60)->get($uri)->throw()->json();
    }

    public function delete(string $jobName): void
    {
        try {
            $this->factory->make()->deleteTranscriptionJob(['TranscriptionJobName' => $jobName]);
        } catch (\Throwable $e) {
            // Best effort: an undeleted job only lingers in Transcribe's own list for 90 days.
        }
    }

    /**
     * Transcribe JSON → speaker/time-grouped segments. Verbatim: no rewriting of the text.
     *
     * @return array<int, array{idx:int,speaker_label:string,start_ms:int,end_ms:int,text:string,confidence:float,language_code:?string}>
     */
    public function parse(array $json): array
    {
        $segments = [];
        $current = null;
        $words = 0;

        $flush = function () use (&$segments, &$current, &$words) {
            if ($current === null) {
                return;
            }
            $current['idx'] = count($segments);
            $current['confidence'] = $current['n'] ? round($current['conf_sum'] / $current['n'], 3) : 0.0;
            $langs = $current['langs'];
            arsort($langs);
            $current['language_code'] = $langs ? array_key_first($langs) : null;
            unset($current['n'], $current['conf_sum'], $current['langs']);
            $segments[] = $current;
            $current = null;
            $words = 0;
        };

        foreach ($json['results']['items'] ?? [] as $item) {
            $content = $item['alternatives'][0]['content'] ?? '';

            if (($item['type'] ?? '') === 'punctuation') {
                if ($current !== null) {
                    $current['text'] .= $content;
                }
                continue;
            }

            $start = (float) ($item['start_time'] ?? 0);
            $end = (float) ($item['end_time'] ?? $start);
            $speaker = $item['speaker_label'] ?? 'spk_0';
            $lang = $item['language_code'] ?? null;

            $newSegment = $current === null
                || $current['speaker_label'] !== $speaker
                || ($start - $current['end_ms'] / 1000) > self::SPLIT_GAP_S
                || $words >= self::MAX_WORDS;

            if ($newSegment) {
                $flush();
                $current = [
                    'speaker_label' => $speaker,
                    'start_ms' => (int) round($start * 1000),
                    'end_ms' => (int) round($end * 1000),
                    'text' => $content,
                    'n' => 1,
                    'conf_sum' => (float) ($item['alternatives'][0]['confidence'] ?? 0),
                    'langs' => $lang ? [$lang => 1] : [],
                ];
                $words = 1;
                continue;
            }

            $current['text'] .= ' '.$content;
            $current['end_ms'] = (int) round($end * 1000);
            $current['n']++;
            $current['conf_sum'] += (float) ($item['alternatives'][0]['confidence'] ?? 0);
            if ($lang) {
                $current['langs'][$lang] = ($current['langs'][$lang] ?? 0) + 1;
            }
            $words++;
        }
        $flush();

        return $segments;
    }
}
