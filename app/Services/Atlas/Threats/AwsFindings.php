<?php

namespace App\Services\Atlas\Threats;

use Aws\GuardDuty\GuardDutyClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** GuardDuty's open findings of medium severity or worse from the last week. */
class AwsFindings
{
    /** @return array<int, array>|null  null when AWS could not be asked */
    public function raw(): ?array
    {
        // Findings arrive minutes apart; no need to ask more often.
        $cached = Cache::get('atlas.watchtower.guardduty');
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $client = new GuardDutyClient(['version' => 'latest', 'region' => 'ap-southeast-1', 'http' => ['timeout' => 5, 'connect_timeout' => 3]]);
            $findings = [];
            foreach ($client->listDetectors()['DetectorIds'] ?? [] as $detector) {
                $ids = $client->listFindings([
                    'DetectorId' => $detector,
                    'MaxResults' => 25,
                    'FindingCriteria' => ['Criterion' => [
                        'severity' => ['Gte' => 4],
                        'service.archived' => ['Eq' => ['false']],
                        'updatedAt' => ['Gte' => now()->subDays(7)->getTimestampMs()],
                    ]],
                ])['FindingIds'] ?? [];
                if ($ids !== []) {
                    array_push($findings, ...$client->getFindings(['DetectorId' => $detector, 'FindingIds' => $ids])['Findings']);
                }
            }
            Cache::put('atlas.watchtower.guardduty', $findings, 300);

            return $findings;
        } catch (\Throwable $e) {
            Log::warning('WatchTower GuardDuty read failed: '.$e->getMessage());

            return null;
        }
    }
}
