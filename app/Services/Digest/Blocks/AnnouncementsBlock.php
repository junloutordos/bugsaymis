<?php

namespace App\Services\Digest\Blocks;

use App\Models\Administration\Announcement;
use App\Models\User;
use App\Services\Digest\DigestPeriod;

class AnnouncementsBlock implements DigestBlock
{
    public function key(): string { return 'announcements'; }

    public function label(): string { return 'Announcements'; }

    public function view(): string { return 'emails.digest.blocks.announcements'; }

    public function build(User $user, DigestPeriod $period, string $typeKey): ?array
    {
        $query = Announcement::visibleTo($user)
            ->whereBetween('published_at', [$period->start->startOfDay()->toDateTimeString(), $period->end->endOfDay()->toDateTimeString()]);

        $count = (clone $query)->count();
        if ($count === 0) {
            return null;
        }

        $items = $query->orderByDesc('published_at')->limit(5)->get(['id', 'title', 'published_at'])
            ->map(fn ($a) => [
                'title' => $a->title,
                'meta' => $a->published_at?->format('j M'),
                'url' => route('announcements.show', $a->id),
            ])->all();

        return ['count' => $count, 'items' => $items, 'cta_url' => route('announcements.index')];
    }
}
