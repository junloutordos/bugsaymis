<?php

namespace App\Console\Commands;

use App\Services\Meetings\MeetingVocabularyService;
use Illuminate\Console\Command;

class SyncMeetingVocabulary extends Command
{
    protected $signature = 'meetings:sync-vocabulary {--dry-run : Print the terms without calling AWS}';

    protected $description = 'Create or refresh the Amazon Transcribe custom vocabularies (campus glossary + employee names) used by meeting transcription';

    public function handle(MeetingVocabularyService $vocab): int
    {
        if ($this->option('dry-run')) {
            $terms = $vocab->terms();
            $this->info(count($terms).' terms; first 25: '.implode(', ', array_slice($terms, 0, 25)));

            return self::SUCCESS;
        }

        foreach ($vocab->sync() as $lang => $result) {
            $this->info("{$lang}: {$result}");
        }

        return self::SUCCESS;
    }
}
