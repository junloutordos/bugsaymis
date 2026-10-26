<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Class Attendance Reminder and Assessment Deletion Request notifications were
 * stored with the JSON API URL (/api/v1/class-records…) instead of the page URL,
 * so clicking the bell showed raw JSON. Rewrite the stored url field.
 * Only the `url` key is touched. Not reversible: the old URL was the bug.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        DB::table('notifications')
            ->where('data', 'like', '%class-records%')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $data = json_decode($row->data, true);
                    $url = is_array($data) ? ($data['url'] ?? null) : null;
                    if (! is_string($url) || ! str_contains($url, '/api/v1/class-records')) {
                        continue;
                    }
                    $data['url'] = str_replace('/api/v1/class-records', '/class-records', $url);
                    DB::table('notifications')->where('id', $row->id)->update(['data' => json_encode($data)]);
                }
            }, 'id');
    }

    public function down(): void
    {
        // Intentionally empty — the rewritten URLs are the correct ones.
    }
};
