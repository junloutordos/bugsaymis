<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\Setting;

/** The code in the joining QR. It changes every few minutes so a photo of it cannot be used from home later. */
class JoinCode
{
    private const SECONDS = 300;

    public function current(): string
    {
        return $this->at($this->step());
    }

    /** The one on screen and the one before it, so a scan just before a change still works. */
    public function valid(string $code): bool
    {
        return hash_equals($this->at($this->step()), $code) || hash_equals($this->at($this->step() - 1), $code);
    }

    public function url(): string
    {
        return route('request-center.public.queue.join', $this->current());
    }

    private function step(): int
    {
        return intdiv(now()->getTimestamp(), self::SECONDS);
    }

    private function at(int $step): string
    {
        return substr(hash_hmac('sha256', "rc-join|{$step}", (string) Setting::get('display_key')), 0, 16);
    }
}
