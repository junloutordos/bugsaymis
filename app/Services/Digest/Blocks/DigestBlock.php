<?php

namespace App\Services\Digest\Blocks;

use App\Models\User;
use App\Services\Digest\DigestPeriod;

/** One section of a digest. Written once, reused by every digest type that lists its key. */
interface DigestBlock
{
    public function key(): string;

    public function label(): string;

    /** Blade partial under resources/views/emails/digest/blocks, as a view name. */
    public function view(): string;

    /**
     * Data for this user and period, or null when there is nothing to show
     * (a digest whose blocks are all null is never sent). A block must apply its
     * own permission checks; it never returns data the user could not see in the app.
     *
     * @return array<string,mixed>|null
     */
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array;
}
