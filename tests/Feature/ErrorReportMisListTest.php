<?php

namespace Tests\Feature;

use App\Mail\ErrorReportSubmittedMail;
use App\Models\ErrorReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ErrorReportMisListTest extends TestCase
{
    use RefreshDatabase;

    private function grantErrorReportsManage(User $user): void
    {
        $permission = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'MIS']);
        $role = Role::firstOrCreate(['name' => 'MIS']);
        $role->permissions()->syncWithoutDetaching($permission);
        $user->roles()->attach($role);
    }

    public function test_screenshot_is_viewable_by_a_permission_holder_not_in_the_old_hardcoded_ids(): void
    {
        Storage::fake('s3');

        $newMisMember = User::factory()->create(['id' => 50]); // deliberately NOT id 1 or 2
        $this->grantErrorReportsManage($newMisMember);

        $reporter = User::factory()->create(['id' => 51]);
        Storage::disk('s3')->put('error-reports/2026/09/test.png', 'fake-image-bytes');
        $report = ErrorReport::create([
            'report_no'       => 'ERR-2026-0099',
            'user_id'         => $reporter->id,
            'title'           => 'Test',
            'description'     => 'Test',
            'screenshot_path' => 'error-reports/2026/09/test.png',
        ]);

        $response = $this->actingAs($newMisMember)->get(route('error-reports.screenshot', $report->id));

        $response->assertOk();
    }

    public function test_screenshot_is_forbidden_for_a_user_without_the_permission(): void
    {
        Storage::fake('s3');

        $reporter  = User::factory()->create(['id' => 52]);
        $bystander = User::factory()->create(['id' => 53]);
        Storage::disk('s3')->put('error-reports/2026/09/test.png', 'fake-image-bytes');
        $report = ErrorReport::create([
            'report_no'       => 'ERR-2026-0098',
            'user_id'         => $reporter->id,
            'title'           => 'Test',
            'description'     => 'Test',
            'screenshot_path' => 'error-reports/2026/09/test.png',
        ]);

        $response = $this->actingAs($bystander)->get(route('error-reports.screenshot', $report->id));

        $response->assertForbidden();
    }

    public function test_notify_mis_emails_every_permission_holder_not_just_hardcoded_ids(): void
    {
        Mail::fake();

        $newMisMember = User::factory()->create(['id' => 54]);
        $this->grantErrorReportsManage($newMisMember);
        $reporter = User::factory()->create(['id' => 55]);

        $report = ErrorReport::create([
            'report_no'   => 'ERR-2026-0097',
            'user_id'     => $reporter->id,
            'title'       => 'Test',
            'description' => 'Test',
        ]);
        $report->load('reporter:id,name');

        app(\App\Services\ErrorReportService::class)->notifyMis($report);

        Mail::assertQueued(ErrorReportSubmittedMail::class, fn ($mail) => $mail->hasTo($newMisMember->email));
    }

    public function test_departed_and_suspended_accounts_get_no_report_email_or_notice(): void
    {
        Mail::fake();

        $active = User::factory()->create(['status' => 'active']);
        $departed = User::factory()->create(['status' => 'inactive']);
        $suspended = User::factory()->create();
        $suspended->forceFill(['suspended_at' => now()->subDay()])->save();
        foreach ([$active, $departed, $suspended] as $user) {
            $this->grantErrorReportsManage($user);
        }
        $reporter = User::factory()->create();
        $report = ErrorReport::create(['report_no' => 'ERR-2026-0096', 'user_id' => $reporter->id, 'title' => 'Test', 'description' => 'Test']);

        app(\App\Services\ErrorReportService::class)->notifyMis($report->load('reporter:id,name'));

        Mail::assertQueued(ErrorReportSubmittedMail::class, 1);
        Mail::assertQueued(ErrorReportSubmittedMail::class, fn ($mail) => $mail->hasTo($active->email));
        $this->assertSame([$active->id], app(\App\Services\ErrorReportService::class)->misRecipients()->pluck('id')->all());
    }
}
