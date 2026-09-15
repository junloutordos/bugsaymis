<?php

namespace App\Services\HR;

use App\Events\BiometricPunchRecorded;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Shared "ingest → resolve names → broadcast → dedup DTR generate" sequence
 * for any live biometric punch transport. Used by the Atlas-Sentinel-bridge
 * endpoint (BiometricPunchIngestController) and the direct-ADMS endpoint
 * (AdmsPushController) so both share one implementation instead of
 * duplicating this logic per transport.
 */
class BiometricPunchProcessor
{
    public function __construct(
        private readonly BiometricImportService $importService,
        private readonly DTRService $dtrService,
    ) {
    }

    /** @return array{inserted:int, resolved:int, unresolved:int, duplicates:int, skipped:int} */
    public function process(string $rawBody, string $deviceKey, string $deviceLabel): array
    {
        $stats = $this->importService->ingestApiPunches($rawBody, $deviceKey);

        $userNames = User::whereIn(
            'id',
            array_values(array_filter(array_column($stats['new_rows'], 'user_id')))
        )->pluck('name', 'id');

        foreach ($stats['new_rows'] as $row) {
            rescue(fn () => event(new BiometricPunchRecorded([
                'user_id'            => $row['user_id'],
                'user_name'          => $row['user_id'] ? ($userNames[$row['user_id']] ?? null) : null,
                'device_employee_id' => $row['device_employee_id'],
                'device_label'       => $deviceLabel,
                'log_type'           => $row['log_type'],
                'log_datetime'       => $row['log_datetime'],
                'is_resolved'        => $row['is_resolved'],
            ])));
        }

        // Dedupe to one DTR::generate() call per (user_id, date) pair, no
        // matter how many punches that user had in this batch — a backlog
        // replay can otherwise trigger the same multi-table computation
        // dozens of times for a single employee/day.
        $affectedDates = [];

        foreach ($stats['new_rows'] as $row) {
            if (! $row['user_id']) {
                continue;
            }

            $date = Carbon::parse($row['log_datetime'])->toDateString();
            $affectedDates[$row['user_id'] . '|' . $date] = [
                'user_id' => (int) $row['user_id'],
                'date'    => $date,
            ];
        }

        foreach ($affectedDates as $pair) {
            $this->dtrService->generate($pair['user_id'], $pair['date'], $pair['date']);
        }

        return collect($stats)->except('new_rows')->all();
    }
}
