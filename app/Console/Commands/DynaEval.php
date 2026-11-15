<?php

namespace App\Console\Commands;

use App\Models\Atlas\DynaConversation;
use App\Models\Atlas\DynaUserSetting;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaOrchestratorService;
use Illuminate\Console\Command;

/**
 * Runs a fixed set of realistic questions through Dyna's real orchestrator and checks the SHAPE of what comes back (which tools
 * ran, which cards were drawn, what the answer says). Needs Bedrock credentials; use it to compare models or prompts before
 * a change, and to catch a regression. It writes chats and usage rows as the chosen users, so run it on dev, not prod.
 *
 *   php artisan dyna:eval [--model=us.openai.gpt-6-sol] [--only=leave] [--json=/tmp/eval.json]
 */
class DynaEval extends Command
{
    protected $signature = 'dyna:eval {--model= : Bedrock model or inference profile id (default: the configured Dyna model)} {--only= : Only questions containing this text} {--json= : Write the full results to this file}';

    protected $description = "Run Dyna's golden questions through the real model and score the answers' shape";

    public function handle(DynaOrchestratorService $orchestrator): int
    {
        if ($model = $this->option('model')) {
            config(['services.bedrock.dyna_model_id' => $model]);
        }
        $this->info('Model: '.(config('services.bedrock.dyna_model_id') ?: config('services.bedrock.inference_profile_id')));

        $admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))->first();
        $staff = User::employees()->where('status', '<>', 'inactive')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['Faculty', 'Staff']))
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Administrator', 'OCD', 'DivisionChief', 'CID Chief', 'HR']))->first();
        if (! $admin || ! $staff) {
            $this->error('Needs an Administrator and an ordinary Faculty/Staff employee in the database.');

            return self::FAILURE;
        }
        foreach ([$admin, $staff] as $u) {
            DynaUserSetting::updateOrCreate(['user_id' => $u->id], ['daily_cap' => 100000]);
        }

        $rows = [];
        $results = [];
        foreach (require database_path('dyna-eval/questions.php') as $case) {
            if ($this->option('only') && ! str_contains(mb_strtolower($case['q']), mb_strtolower($this->option('only')))) {
                continue;
            }
            $user = ($case['as'] ?? 'admin') === 'staff' ? $staff : $admin;
            $conversation = DynaConversation::create(['user_id' => $user->id, 'title' => 'dyna:eval']);

            $tools = [];
            $cards = [];
            $t0 = microtime(true);
            $answer = '';
            $error = null;
            try {
                $message = $orchestrator->replyStreaming($user, $conversation, $case['q'], null, function ($type, $data) use (&$tools, &$cards) {
                    if ($type === 'tool_start') {
                        $tools[] = $data['name'];
                    } elseif ($type === 'block') {
                        $cards[] = $data['type'];
                    }
                });
                $answer = $message->content;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            $secs = round(microtime(true) - $t0, 1);
            $conversation->delete();

            $problems = $this->score($case, $tools, $cards, $answer, $error);
            $rows[] = [$problems ? 'FAIL' : 'ok', mb_strimwidth($case['q'], 0, 48, '…'), implode(',', array_unique($tools)) ?: '-', implode(',', array_unique($cards)) ?: '-', $secs.'s', implode('; ', $problems)];
            $results[] = ['q' => $case['q'], 'tools' => $tools, 'cards' => $cards, 'secs' => $secs, 'answer' => $answer, 'problems' => $problems];
        }

        $this->table(['', 'Question', 'Tools', 'Cards', 'Time', 'Problems'], $rows);
        $failed = count(array_filter($results, fn ($r) => $r['problems']));
        $this->line(sprintf('%d of %d passed', count($results) - $failed, count($results)));

        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return string[] what is wrong with this answer (empty = passes) */
    private function score(array $case, array $tools, array $cards, string $answer, ?string $error): array
    {
        if ($error) {
            return ["error: {$error}"];
        }

        $problems = [];
        if (! empty($case['tools']) && ! array_intersect($case['tools'], $tools)) {
            $problems[] = 'expected one of: '.implode(', ', $case['tools']);
        }
        foreach ($case['cards'] ?? [] as $card) {
            if (! in_array($card, $cards, true)) {
                $problems[] = "no {$card} card";
            }
        }
        foreach ($case['text'] ?? [] as $re) {
            if (! preg_match($re, $answer)) {
                $problems[] = "answer lacks {$re}";
            }
        }
        foreach ($case['forbid'] ?? [] as $re) {
            if (preg_match($re, $answer)) {
                $problems[] = "answer contains {$re}";
            }
        }
        if (mb_strlen(trim($answer)) < 15) {
            $problems[] = 'answer is empty or too short';
        }

        return $problems;
    }
}
