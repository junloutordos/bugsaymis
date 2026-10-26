<?php

namespace Tests\Feature\Library;

use App\Models\Borrowing;
use App\Models\LibraryCollection;
use App\Models\SchoolCalendarEvent;
use App\Models\User;
use App\Services\Library\LibraryOverdueService;
use App\Services\Library\LibraryVisitorResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LibraryKioskAndOverdueTest extends TestCase
{
    use RefreshDatabase;

    public function test_residency_maps_both_current_and_legacy_dormer_values(): void
    {
        $this->assertSame('Regional Scholar', LibraryVisitorResolver::residency('Regional Scholar'));
        $this->assertSame('Regional Scholar', LibraryVisitorResolver::residency('Intern (Dormer)'));
        $this->assertSame('City Scholar', LibraryVisitorResolver::residency('City Scholar'));
        $this->assertSame('City Scholar', LibraryVisitorResolver::residency('Extern (Non-dormer)'));
        $this->assertNull(LibraryVisitorResolver::residency(''));
        $this->assertNull(LibraryVisitorResolver::residency(null));
    }

    public function test_teaching_is_faculty_and_non_teaching_is_staff(): void
    {
        $this->assertSame('faculty', LibraryVisitorResolver::employeeGroup('Plantilla Teaching'));
        $this->assertSame('faculty', LibraryVisitorResolver::employeeGroup('COS Teaching'));
        $this->assertSame('staff', LibraryVisitorResolver::employeeGroup('COS Non Teaching'));
        $this->assertSame('staff', LibraryVisitorResolver::employeeGroup(null));
    }

    public function test_offline_sync_is_idempotent_and_records_employee_scans(): void
    {
        $emp = User::factory()->create(['employee_idno_new' => 'E13-TEST-001', 'emp_category' => 'COS Teaching', 'sex' => 'Female']);
        $payload = ['scans' => [['uuid' => 'abc-123', 'value' => 'E13-TEST-001', 'scanned_at' => now()->subMinutes(5)->toIso8601String()]]];

        $this->postJson(route('library.kiosk.sync'), $payload)->assertOk()->assertJson(['synced' => ['abc-123']]);
        $this->postJson(route('library.kiosk.sync'), $payload)->assertOk(); // retried batch

        $this->assertSame(1, DB::table('library_attendances')->where('client_uuid', 'abc-123')->count());
        $row = DB::table('library_attendances')->where('client_uuid', 'abc-123')->first();
        $this->assertSame('employee', $row->borrower_type);
        $this->assertSame('faculty', $row->employee_group);
        $this->assertSame('Female', $row->sex);
        $this->assertSame($emp->id, (int) $row->user_id);
    }

    public function test_sync_refuses_form_posts_and_cross_origin_requests(): void
    {
        $body = ['scans' => [['uuid' => 'x-1', 'value' => 'NOPE', 'scanned_at' => now()->toIso8601String()]]];

        $this->post(route('library.kiosk.sync'), $body)->assertStatus(415);
        $this->postJson(route('library.kiosk.sync'), $body, ['Origin' => 'https://evil.example'])->assertForbidden();
        $this->assertSame(0, DB::table('library_attendances')->where('client_uuid', 'x-1')->count());
    }

    public function test_public_scan_masks_the_employee_name(): void
    {
        User::factory()->create(['employee_idno_new' => 'E13-MASK-001', 'name' => 'Juan Dela Cruz', 'emp_category' => 'COS Teaching']);

        $this->postJson(route('library.kiosk.scan'), ['pisay' => 'E13-MASK-001'])
            ->assertOk()
            ->assertJson(['student_name' => 'J*** D*** C***'])
            ->assertJsonMissing(['student_name' => 'JUAN DELA CRUZ']);
    }

    public function test_sync_caps_scans_per_hour_per_ip(): void
    {
        $scans = fn (int $n, string $p) => ['scans' => array_map(
            fn ($i) => ['uuid' => "$p-$i", 'value' => 'NOPE', 'scanned_at' => now()->toIso8601String()],
            range(1, $n),
        )];

        foreach (range(1, 6) as $batch) {
            $this->postJson(route('library.kiosk.sync'), $scans(100, "b$batch"))->assertOk();
        }
        $this->postJson(route('library.kiosk.sync'), $scans(1, 'over'))->assertStatus(429);
    }

    public function test_sync_budget_follows_cloudflare_ip_not_a_spoofed_forwarded_for(): void
    {
        $batch = fn (string $p) => ['scans' => array_map(
            fn ($i) => ['uuid' => "$p-$i", 'value' => 'NOPE', 'scanned_at' => now()->toIso8601String()],
            range(1, 100),
        )];

        foreach (range(1, 6) as $n) {
            $this->postJson(route('library.kiosk.sync'), $batch("a$n"), ['CF-Connecting-IP' => '203.0.113.7'])->assertOk();
        }
        // Rotating X-Forwarded-For doesn't reset the bucket...
        $this->postJson(route('library.kiosk.sync'), $batch('spoof'), ['CF-Connecting-IP' => '203.0.113.7', 'X-Forwarded-For' => '198.51.100.9'])->assertStatus(429);
        // ...and a different real client has its own budget.
        $this->postJson(route('library.kiosk.sync'), $batch('other'), ['CF-Connecting-IP' => '203.0.113.8'])->assertOk();
    }

    public function test_overdue_counts_only_school_days(): void
    {
        $admin = User::factory()->create();
        $col = LibraryCollection::create(['collection_type' => 'Book', 'title' => 'T', 'status' => 'Borrowed']);

        // Due Fri 2026-10-02; returned Fri 2026-10-09. Days after due: Sat, Sun, Mon-Fri(5) = 5 weekdays,
        // minus a suspension on Wed 2026-10-07 → 4 school days late.
        SchoolCalendarEvent::create(['date' => '2026-10-07', 'event_type' => 'suspension', 'title' => 'Typhoon', 'created_by' => $admin->id]);
        $b = Borrowing::create([
            'collection_id' => $col->id, 'borrower_type' => 'employee', 'borrower_id' => $admin->id,
            'borrow_date' => '2026-09-25', 'due_date' => '2026-10-02', 'return_date' => '2026-10-09', 'status' => 'Returned',
        ]);
        $onTime = Borrowing::create([
            'collection_id' => $col->id, 'borrower_type' => 'employee', 'borrower_id' => $admin->id,
            'borrow_date' => '2026-09-25', 'due_date' => '2026-10-02', 'return_date' => '2026-10-02', 'status' => 'Returned',
        ]);

        $list = collect([$b, $onTime]);
        app(LibraryOverdueService::class)->annotate($list);

        $this->assertSame(4, $b->overdue_days);
        $this->assertSame(0, $onTime->overdue_days);
    }
}
