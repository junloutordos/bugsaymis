<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Models\User;
use App\Services\SystemSettings;

/** IPCR records and rows for row-rater tests; use together with RatingChainFixtures. */
trait RowRatingFixtures
{
    protected function period(): IPCRRatingPeriod
    {
        return IPCRRatingPeriod::firstOrCreate(['label' => 'x', 'year' => 2026, 'semester' => 1], ['status' => 'open', 'is_current' => true]);
    }

    protected function record(User $user, string $status = 'Submitted for Rating', int $version = 2): IpcrV2Record
    {
        return IpcrV2Record::create(['user_id' => $user->id, 'rating_period_id' => $this->period()->id, 'status' => $status, 'rating_rules_version' => $version]);
    }

    protected function core(IpcrV2Record $record, array $attributes = []): IpcrV2CoreItem
    {
        return $record->coreItems()->create($attributes + ['label' => 'Core', 'weight_percent' => 100, 'success_indicator' => 'Do it']);
    }

    protected function support(IpcrV2Record $record, array $attributes = []): IpcrV2SupportItem
    {
        return $record->supportItems()->create($attributes + ['label' => 'Support', 'success_indicator' => 'Help']);
    }

    protected function enableRowRaters(array $settings = []): void
    {
        $by = $this->person('Settings admin ' . uniqid());
        foreach (array_merge(['ipcr.row_raters_enabled' => true], $settings) as $key => $value) {
            app(SystemSettings::class)->set($key, $value, $by);
        }
    }
}
