<?php

namespace App\Jobs;

use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Services\Digest\DigestAudience;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestDispatcher;
use App\Services\Digest\DigestUnsubscribeLinks;
use App\Services\SystemSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** One digest email for ONE delivery row: a slow or failed send only affects that person. */
class SendDigestEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;
    public int $tries = 3;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue('bulk');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(DigestComposer $composer, DigestAudience $audience, DigestUnsubscribeLinks $links, DigestDispatcher $dispatcher): void
    {
        $delivery = DigestDelivery::with(['edition.type', 'user'])->find($this->deliveryId);
        // A retry (or double dispatch) must never email someone who already got it.
        if (! $delivery || $delivery->status === 'sent' || ! $delivery->edition?->type || ! $delivery->user) {
            return;
        }
        $edition = $delivery->edition;
        $user = $delivery->user;

        // The Studio pause switch must also stop what is already queued. These stay re-sendable ("Re-send failed") after resuming.
        if (app(SystemSettings::class)->get('digests.paused')) {
            $delivery->forceFill(['status' => 'failed', 'error' => 'Digests were paused before this email was sent.'])->save();
            $dispatcher->refreshCounts($edition);

            return;
        }

        // The person may have unsubscribed, or been suspended, since this job was queued.
        if ($reason = $audience->classify($edition->type, $user)) {
            $this->skip($delivery, $reason, $dispatcher);

            return;
        }

        $content = $composer->compose($edition, $user);
        if ($content === null) {
            $this->skip($delivery, 'empty', $dispatcher);

            return;
        }

        Mail::to($user->email)->send(new DigestMail($user, $delivery, $content, $links->unsubscribeUrl($user, $edition->type), $links->browserUrl($delivery)));

        $delivery->forceFill([
            'status' => 'sent', 'sent_at' => now(), 'error' => null, 'skip_reason' => null,
            'blocks_rendered' => array_column($content['blocks'], 'key'),
        ])->save();
        $dispatcher->refreshCounts($edition);
    }

    /** Called by the queue after the last retry. */
    public function failed(Throwable $e): void
    {
        $delivery = DigestDelivery::with('edition')->find($this->deliveryId);
        if (! $delivery || $delivery->status === 'sent') {
            return;
        }

        $delivery->forceFill(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 500)])->save();
        logger()->warning('SendDigestEmail: gave up', ['delivery_id' => $this->deliveryId, 'error' => $e->getMessage()]);
        if ($delivery->edition) {
            app(DigestDispatcher::class)->refreshCounts($delivery->edition);
        }
    }

    private function skip(DigestDelivery $delivery, string $reason, DigestDispatcher $dispatcher): void
    {
        $delivery->forceFill(['status' => 'skipped', 'skip_reason' => $reason])->save();
        $dispatcher->refreshCounts($delivery->edition);
    }
}
