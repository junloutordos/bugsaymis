<?php

namespace App\Services\RequestCenter;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** A|S|I-YYYY-MM-XXX, as in the Registrar's spreadsheet (O prints as OP, an order of payment). The sequence never resets. */
class RequestNumber
{
    public function next(string $series, ?CarbonInterface $on = null): string
    {
        $on ??= now('Asia/Manila');

        return DB::transaction(function () use ($series, $on) {
            // Lock first: an unconditional INSERT IGNORE takes a shared lock that can deadlock two filers.
            $row = DB::table('rc_sequences')->where('series', $series)->lockForUpdate()->first();
            if (! $row) {
                DB::table('rc_sequences')->insertOrIgnore(['series' => $series, 'next_seq' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('rc_sequences')->where('series', $series)->lockForUpdate()->first();
            }
            DB::table('rc_sequences')->where('id', $row->id)->update(['next_seq' => $row->next_seq + 1, 'updated_at' => now()]);

            return sprintf('%s-%04d-%02d-%03d', $series === 'O' ? 'OP' : $series, $on->year, $on->month, $row->next_seq);
        });
    }
}
