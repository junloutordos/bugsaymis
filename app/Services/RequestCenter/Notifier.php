<?php

namespace App\Services\RequestCenter;

use App\Models\RequestCenter\RecordRequest;

/** Tells requesters and staff about changes. Mail and in-app delivery are added with the mail classes. */
class Notifier
{
    public function requester(RecordRequest $request, string $event, ?string $token = null): void {}

    public function staff(RecordRequest $request): void {}
}
