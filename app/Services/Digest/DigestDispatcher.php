<?php

namespace App\Services\Digest;

use App\Jobs\SendDigestEmail;
use App\Mail\DigestFailureAlertMail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use App\Services\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

/** Turns "this digest is due" into one edition and one queued send per person. Safe to run repeatedly. */
class DigestDispatcher
{
    public function __construct(private PeriodResolver $periods, private DigestAudience $audience) {}

    /** @return array<int,DigestEdition> editions dispatched by this call */
    public function dispatchDue(?CarbonImmutable $now = null): array
    {
        if (app(SystemSettings::class)->get('digests.paused')) {
            return [];
        }

        $now ??= CarbonImmutable::now(PeriodResolver::TZ);
        $dispatched = [];

        foreach (DigestType::where('enabled', true)->get() as $type) {
            $period = $this->periods->isDue($type->key, $now) ? $this->periods->closedPeriod($type->key, $now) : null;
            if (! $period) {
                continue;
            }

            // The unique (type, period_start) key makes the edition — and so the send — happen once per period.
            $edition = DigestEdition::firstOrCreate(
                ['digest_type_id' => $type->id, 'period_start' => $period->start->toDateString()],
                ['period_end' => $period->end->toDateString(), 'label' => $period->label, 'status' => 'scheduled'],
            );
            if ($edition->dispatched_at) {
                continue;
            }

            $this->dispatchEdition($edition);
            $dispatched[] = $edition->fresh();
        }

        return $dispatched;
    }

    /**
     * Creates a delivery per candidate (queued, or skipped with the reason) and queues the sends.
     * $force re-queues failed deliveries of an edition that already went out; sent and skipped rows are left alone.
     */
    public function dispatchEdition(DigestEdition $edition, bool $force = false): void
    {
        if ($edition->dispatched_at && ! $force) {
            return;
        }

        $type = $edition->type;
        $stagger = max(0, (int) config('digests.stagger_seconds'));
        $slot = 0;

        foreach ($this->audience->candidates($type) as $user) {
            $delivery = DigestDelivery::firstOrNew(['edition_id' => $edition->id, 'user_id' => $user->id]);

            if (! $delivery->exists) {
                $reason = $this->audience->classify($type, $user);
                $delivery->fill(['status' => $reason ? 'skipped' : 'queued', 'skip_reason' => $reason])->save();
            } elseif ($force && in_array($delivery->status, ['failed', 'queued'], true)) {
                $delivery->fill(['status' => 'queued', 'error' => null])->save();
            } else {
                continue;
            }

            if ($delivery->status === 'queued') {
                SendDigestEmail::dispatch($delivery->id)->delay(now()->addSeconds($slot++ * $stagger));
            }
        }

        $edition->forceFill(['status' => 'sending', 'dispatched_at' => $edition->dispatched_at ?? now()])->save();
        $this->refreshCounts($edition);
    }

    /** "Re-send failed": queues the failed deliveries of an edition again, and only those. */
    public function requeueFailed(DigestEdition $edition): int
    {
        $stagger = max(0, (int) config('digests.stagger_seconds'));
        $slot = 0;

        foreach ($edition->deliveries()->where('status', 'failed')->get() as $delivery) {
            $delivery->forceFill(['status' => 'queued', 'error' => null])->save();
            SendDigestEmail::dispatch($delivery->id)->delay(now()->addSeconds($slot++ * $stagger));
        }

        if ($slot > 0) {
            $edition->forceFill(['status' => 'sending'])->save();
            $this->refreshCounts($edition);
        }

        return $slot;
    }

    /** Recounts the edition's deliveries; closes the edition once nothing is queued, and alerts the owner on a bad failure rate. */
    public function refreshCounts(DigestEdition $edition): void
    {
        $edition = $edition->fresh();
        $counts = DigestDelivery::where('edition_id', $edition->id)->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $sent = (int) ($counts['sent'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $skipped = (int) ($counts['skipped'] ?? 0);
        $queued = (int) ($counts['queued'] ?? 0);

        $edition->fill(['sent_count' => $sent, 'failed_count' => $failed, 'skipped_count' => $skipped]);

        $finishing = $edition->status === 'sending' && $queued === 0;
        if ($finishing) {
            $edition->status = ($sent + $failed) > 0 ? 'sent' : 'skipped';
        }
        $edition->save();

        // A deliberate pause also fails the unsent rows; that is not an outage worth alerting about.
        $paused = (bool) app(SystemSettings::class)->get('digests.paused');
        if ($finishing && ! $paused && $failed > 0 && $failed / ($sent + $failed) > config('digests.fail_alert_ratio')) {
            $this->alertOwner($edition);
        }
    }

    private function alertOwner(DigestEdition $edition): void
    {
        $owner = (string) config('digests.owner_email');
        if ($owner !== '') {
            Mail::to($owner)->send(new DigestFailureAlertMail($edition));
        }
    }
}
