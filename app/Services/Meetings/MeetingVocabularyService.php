<?php

namespace App\Services\Meetings;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Amazon Transcribe custom vocabularies (one per language) holding the campus glossary and the employees' names,
 * so acronyms like IPCR/SALN and Filipino surnames are heard correctly. The vocabularies are shared by every
 * meeting and refreshed by `meetings:sync-vocabulary`; meetings use them only while they are READY.
 */
class MeetingVocabularyService
{
    public const LANGUAGES = ['en-US', 'tl-PH'];

    private const CACHE_KEY = 'meetings.vocabulary.ready';

    public function __construct(private TranscribeClientFactory $factory) {}

    public function vocabularyName(string $language): string
    {
        return config('meetings.vocabulary_prefix').'-'.$language;
    }

    /** @return string[] Transcribe phrase list: letters with hyphens only, acronyms spelled "I-P-C-R". */
    public function terms(): array
    {
        $terms = [];
        $glossary = (string) config('meetings.glossary');

        preg_match_all('/\b[A-Z]{2,6}\b/', $glossary, $acronyms);
        foreach ($acronyms[0] as $a) {
            $terms[] = implode('-', str_split($a));
        }
        foreach (preg_split('/[,()]/', $glossary) as $chunk) {
            $chunk = trim($chunk);
            if ($chunk !== '' && ! preg_match('/^[A-Z]{2,6}$/', $chunk) && preg_match('/\s/', $chunk)) {
                $terms[] = $this->phrase($chunk);
            }
        }

        foreach (User::employees()->where('status', '<>', 'inactive')->pluck('name') as $name) {
            foreach (preg_split('/[\s,]+/', Str::ascii((string) $name)) as $word) {
                $word = trim($word, ".'-");
                if (strlen($word) >= 3 && preg_match("/^[A-Za-z][A-Za-z'-]*$/", $word)) {
                    $terms[] = $word;
                }
            }
        }

        $terms = array_values(array_unique(array_filter(array_map(fn ($t) => $t !== '' && strlen($t) <= 100 ? $t : null, $terms))));

        return array_slice($terms, 0, 5000);
    }

    private function phrase(string $text): string
    {
        $words = preg_split('/\s+/', Str::ascii($text));
        $words = array_map(fn ($w) => preg_replace("/[^A-Za-z'-]/", '', $w), $words);

        return implode('-', array_filter($words));
    }

    /** Create or update both vocabularies. @return array<string,string> language => created|updated */
    public function sync(): array
    {
        $terms = $this->terms();
        $client = $this->factory->make();
        $out = [];

        foreach (self::LANGUAGES as $lang) {
            $args = ['VocabularyName' => $this->vocabularyName($lang), 'LanguageCode' => $lang, 'Phrases' => $terms];
            try {
                $client->getVocabulary(['VocabularyName' => $args['VocabularyName']]);
                $client->updateVocabulary($args);
                $out[$lang] = 'updated';
            } catch (\Aws\Exception\AwsException $e) {
                if ($e->getAwsErrorCode() !== 'NotFoundException') {
                    throw $e;
                }
                $client->createVocabulary($args);
                $out[$lang] = 'created';
            }
        }
        Cache::forget(self::CACHE_KEY);

        return $out;
    }

    /**
     * Vocabulary names that are READY right now, by language. Never throws: a missing vocabulary, a missing IAM
     * permission or an outage just means this meeting is transcribed without one.
     *
     * @return array<string,string>
     */
    public function ready(): array
    {
        if (! config('meetings.vocabulary_enabled')) {
            return [];
        }

        return Cache::remember(self::CACHE_KEY, 600, function () {
            $ready = [];
            try {
                $client = $this->factory->make();
                foreach (self::LANGUAGES as $lang) {
                    $name = $this->vocabularyName($lang);
                    if (($client->getVocabulary(['VocabularyName' => $name])['VocabularyState'] ?? null) === 'READY') {
                        $ready[$lang] = $name;
                    }
                }
            } catch (\Throwable $e) {
                Log::info('Meeting vocabulary unavailable: '.$e->getMessage());
            }

            return $ready;
        });
    }
}
