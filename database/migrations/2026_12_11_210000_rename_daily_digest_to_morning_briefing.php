<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The daily email is a briefing: name it so, and put the calendar before announcements. Data only. */
return new class extends Migration
{
    private const OLD_ORDER = ['approvals', 'announcements', 'calendar'];

    private const NEW_ORDER = ['approvals', 'calendar', 'announcements'];

    public function up(): void
    {
        $this->change('Daily briefing', 'Morning briefing', self::OLD_ORDER, self::NEW_ORDER);
    }

    public function down(): void
    {
        $this->change('Morning briefing', 'Daily briefing', self::NEW_ORDER, self::OLD_ORDER);
    }

    /** Only values still as they were seeded are touched; an order chosen in the Studio is kept. */
    private function change(string $fromName, string $toName, array $fromBlocks, array $toBlocks): void
    {
        $daily = DB::table('digest_types')->where('key', 'daily')->first();
        if (! $daily) {
            return;
        }

        $changes = [];
        if ($daily->name === $fromName) {
            $changes['name'] = $toName;
        }
        if (json_decode($daily->blocks, true) === $fromBlocks) {
            $changes['blocks'] = json_encode($toBlocks);
        }
        if ($changes !== []) {
            DB::table('digest_types')->where('id', $daily->id)->update($changes);
        }
    }
};
