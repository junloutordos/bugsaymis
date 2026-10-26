<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClassRecordNotificationUrlMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function insert(array $data): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => 'App\\Notifications\\RequestStatusNotification',
            'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => 1,
            'data' => json_encode($data), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_rewrites_only_the_api_class_record_urls(): void
    {
        $index = $this->insert(['request_type' => 'Class Attendance Reminder', 'url' => 'https://mis.example/api/v1/class-records']);
        $show = $this->insert(['request_type' => 'Assessment Deletion Request', 'url' => 'https://mis.example/api/v1/class-records/42']);
        $other = $this->insert(['request_type' => 'Leave', 'url' => 'https://mis.example/leave/7']);
        $page = $this->insert(['request_type' => 'X', 'url' => 'https://mis.example/class-records/9']);

        (require database_path('migrations/2026_10_26_130000_fix_class_record_notification_urls.php'))->up();

        $url = fn ($id) => json_decode(DB::table('notifications')->where('id', $id)->value('data'), true)['url'];
        $this->assertSame('https://mis.example/class-records', $url($index));
        $this->assertSame('https://mis.example/class-records/42', $url($show));
        $this->assertSame('https://mis.example/leave/7', $url($other));
        $this->assertSame('https://mis.example/class-records/9', $url($page));
    }
}
