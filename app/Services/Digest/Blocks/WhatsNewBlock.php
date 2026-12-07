<?php

namespace App\Services\Digest\Blocks;

use App\Models\AppVersion;
use App\Models\User;
use App\Services\Digest\DigestPeriod;
use Illuminate\Support\Str;

class WhatsNewBlock implements DigestBlock
{
    public function key(): string { return 'whats_new'; }

    public function label(): string { return "What's new in Atlas"; }

    public function view(): string { return 'emails.digest.blocks.whats_new'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        $releases = AppVersion::where('is_visible', true)
            ->whereBetween('date', [$period->start->toDateString(), $period->end->toDateString()])
            ->orderByDesc('date')
            ->get();

        if ($releases->isEmpty()) {
            return null;
        }

        return [
            'count' => $releases->count(),
            'items' => $releases->take(5)->map(fn ($v) => [
                'title' => 'Atlas '.$v->version,
                'meta' => Str::limit((string) $v->remarks, 140),
                'url' => route('dashboard'),
            ])->all(),
            'cta_url' => route('dashboard'),
        ];
    }
}
