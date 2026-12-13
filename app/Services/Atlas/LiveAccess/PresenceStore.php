<?php

namespace App\Services\Atlas\LiveAccess;

/** Who is on Atlas right now: one entry per session, gone 30 minutes after its last activity. */
interface PresenceStore
{
    public const TTL = 1800;

    public function put(string $member, array $entry): void;

    public function forget(string $member): void;

    /** @return array<string,array> member => entry, last active at or after $timestamp. Store errors are thrown. */
    public function since(int $timestamp): array;
}
