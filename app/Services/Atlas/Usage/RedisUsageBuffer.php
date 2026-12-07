<?php

namespace App\Services\Atlas\Usage;

use Illuminate\Support\Facades\Redis;

class RedisUsageBuffer implements UsageBuffer
{
    private const PREFIX = 'atlas:usage:';

    private const HOURS_SET = 'atlas:usage:hours';

    private const TTL = 259200; // 3 days

    public function increment(string $hourKey, string $field, int $by = 1): void
    {
        $key = self::PREFIX.$hourKey;
        Redis::pipeline(function ($pipe) use ($key, $hourKey, $field, $by) {
            $pipe->hincrby($key, $field, $by);
            $pipe->expire($key, self::TTL);
            $pipe->sadd(self::HOURS_SET, $hourKey);
        });
    }

    public function incrementMany(string $hourKey, array $fields): void
    {
        $key = self::PREFIX.$hourKey;
        Redis::pipeline(function ($pipe) use ($key, $hourKey, $fields) {
            foreach ($fields as $field => $by) {
                $pipe->hincrby($key, (string) $field, $by);
            }
            $pipe->expire($key, self::TTL);
            $pipe->sadd(self::HOURS_SET, $hourKey);
        });
    }

    public function drain(string $hourKey): array
    {
        $key = self::PREFIX.$hourKey;
        $fields = Redis::hgetall($key) ?: [];
        Redis::del($key);
        Redis::srem(self::HOURS_SET, $hourKey);

        return array_map('intval', $fields);
    }

    public function hourKeys(): array
    {
        return array_values(Redis::smembers(self::HOURS_SET) ?: []);
    }
}
