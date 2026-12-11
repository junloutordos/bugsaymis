<?php

namespace Database\Seeders;

use App\Models\Digest\DigestType;
use Illuminate\Database\Seeder;

class DigestSeeder extends Seeder
{
    public function run(): void
    {
        $roundup = ['approvals', 'my_work', 'announcements', 'calendar', 'hr_snapshot', 'whats_new'];
        $types = [
            ['daily', 'Morning briefing', ['approvals', 'calendar', 'announcements'], false],
            ['weekly', 'Weekly roundup', $roundup, true],
            ['monthly', 'Monthly report', [...$roundup, 'campus_snapshot'], true],
            ['quarterly', 'Quarterly review', [...$roundup, 'campus_snapshot'], true],
            ['annual', 'Annual report', [...$roundup, 'campus_snapshot'], true],
        ];

        foreach ($types as [$key, $name, $blocks, $defaultOn]) {
            // Seeding never changes a type an admin has already adjusted.
            DigestType::firstOrCreate(['key' => $key], [
                'name' => $name,
                'cadence' => $key,
                'blocks' => $blocks,
                'rollout_mode' => 'owner_only',
                'enabled' => true,
                'default_on' => $defaultOn,
            ]);
        }
    }
}
