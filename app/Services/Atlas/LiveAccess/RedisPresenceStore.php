<?php

namespace App\Services\Atlas\LiveAccess;

use Illuminate\Support\Facades\Redis;

class RedisPresenceStore implements PresenceStore
{
    private const INDEX = 'atlas:presence';

    private const PREFIX = 'atlas:presence:';

    public function put(string $member, array $entry): void
    {
        Redis::pipeline(function ($pipe) use ($member, $entry) {
            $pipe->setex(self::PREFIX.$member, self::TTL, json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE));
            $pipe->zadd(self::INDEX, (int) $entry['at'], $member);
        });
    }

    public function forget(string $member): void
    {
        Redis::del(self::PREFIX.$member);
        Redis::zrem(self::INDEX, $member);
    }

    public function since(int $timestamp): array
    {
        $floor = now()->timestamp - self::TTL;
        Redis::zremrangebyscore(self::INDEX, '-inf', $floor);

        $members = array_values(Redis::zrangebyscore(self::INDEX, max($timestamp, $floor), '+inf') ?: []);
        if ($members === []) {
            return [];
        }

        $values = array_values(Redis::mget(array_map(fn (string $m) => self::PREFIX.$m, $members)));

        $out = [];
        foreach ($members as $i => $member) {
            $entry = json_decode((string) ($values[$i] ?? ''), true);
            if (is_array($entry)) {
                $out[$member] = $entry;
            }
        }

        return $out;
    }
}
