<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Atlas\DynaUsage;
use App\Models\User;

/** Daily question cap and the token/cost ledger behind the admin usage view. */
class DynaUsageMeter
{
    public function __construct(private readonly DynaAccess $access) {}

    /** @throws DynaCapReachedException when today's questions have reached the user's cap (0 blocks). */
    public function assertCanAsk(User $user): void
    {
        $cap = $this->access->dailyCap($user);
        $used = (int) DynaUsage::where('user_id', $user->id)->whereDate('date', today())->value('questions');

        if ($used >= $cap) {
            throw new DynaCapReachedException($cap === 0
                ? 'Your Dyna limit is 0 questions a day. Ask an administrator if you need Dyna.'
                : "You've reached today's Dyna limit ({$cap} questions). It resets at midnight.");
        }
    }

    public function record(User $user, int $inputTokens, int $outputTokens, int $questions = 0): void
    {
        $row = DynaUsage::firstOrCreate(['user_id' => $user->id, 'date' => today()->toDateString()]);

        $row->questions += $questions;
        $row->input_tokens += $inputTokens;
        $row->output_tokens += $outputTokens;
        $row->est_cost_usd = $this->cost((int) $row->input_tokens, (int) $row->output_tokens);
        $row->save();
    }

    /** Estimated USD from config('dyna.pricing') — rates are assumptions until confirmed against the AWS pricing page. */
    private function cost(int $input, int $output): float
    {
        $p = config('dyna.pricing');

        return round($input / 1_000_000 * $p['input_per_million'] + $output / 1_000_000 * $p['output_per_million'], 4);
    }
}
