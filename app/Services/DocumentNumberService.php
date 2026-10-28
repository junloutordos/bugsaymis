<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tracking numbers for external documents, continuing the legacy DTRAK scheme: YYYY-MM-NNNN.
 * The month is the filing month; the sequence runs per year (resets every January).
 */
class DocumentNumberService
{
    public function nextExternal(?Carbon $on = null): string
    {
        $on ??= now('Asia/Manila');
        $year = (int) $on->year;

        return DB::transaction(function () use ($year, $on) {
            // First number of a year: start after the highest number already in documents (legacy import included).
            DB::table('document_number_counters')->insertOrIgnore([
                'scope'      => 'external',
                'year'       => $year,
                'last_seq'   => $this->highestUsed($year),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::table('document_number_counters')
                ->where('scope', 'external')->where('year', $year)
                ->lockForUpdate()->first();

            $seq = $row->last_seq + 1;
            DB::table('document_number_counters')->where('id', $row->id)->update(['last_seq' => $seq, 'updated_at' => now()]);

            return sprintf('%04d-%02d-%04d', $year, $on->month, $seq);
        });
    }

    private function highestUsed(int $year): int
    {
        return (int) DB::table('documents')
            ->where('tracking_no', 'like', $year . '-%')
            ->whereRaw("tracking_no REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{4,}$'")
            ->max(DB::raw('CAST(SUBSTRING(tracking_no, 9) AS UNSIGNED)'));
    }
}
