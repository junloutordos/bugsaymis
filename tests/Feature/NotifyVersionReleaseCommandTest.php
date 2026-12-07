<?php

namespace Tests\Feature;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotifyVersionReleaseCommandTest extends TestCase
{
    use RefreshDatabase;

    private function makeCurrentVersion(array $overrides = []): AppVersion
    {
        AppVersion::query()->update(['is_current' => false]);

        return AppVersion::create(array_merge([
            'version' => '9.9.999',
            'date' => now()->toDateString(),
            'remarks' => 'Test release',
            'changes' => ['features' => ['A new thing'], 'fixes' => [], 'improvements' => []],
            'is_current' => true,
            'is_visible' => true,
            'announced_at' => null,
        ], $overrides));
    }

    public function test_it_emails_every_active_employee_and_marks_the_version_announced(): void
    {
        Mail::fake();

        $version = $this->makeCurrentVersion();
        $active1 = User::factory()->create(['status' => 'active']);
        $active2 = User::factory()->create(['status' => 'active']);
        $inactive = User::factory()->create(['status' => 'inactive']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        // AppVersionReleaseMail implements ShouldQueue and is dispatched via
        // ->queue() — Mail::fake() tracks queued mail separately from sent
        // mail, so assertQueued (not assertSent) is the correct assertion.
        Mail::assertQueued(AppVersionReleaseMail::class, 2);
        Mail::assertQueued(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($active1));
        Mail::assertQueued(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($active2));
        Mail::assertNotQueued(AppVersionReleaseMail::class, fn ($mail) => $mail->employee->is($inactive));

        $this->assertNotNull($version->fresh()->announced_at);
    }

    public function test_it_sends_nothing_for_a_release_with_no_listed_changes_but_still_marks_it_announced(): void
    {
        Mail::fake();

        $version = $this->makeCurrentVersion([
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
        ]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertNotNull($version->fresh()->announced_at);
    }

    public function test_a_release_with_only_highlights_still_sends(): void
    {
        Mail::fake();

        $version = $this->makeCurrentVersion([
            'changes' => ['features' => [], 'fixes' => [], 'improvements' => []],
            'highlights' => [['type' => 'image', 'title' => 'Look', 'image' => 'whats-new/9.9.999/a.webp']],
        ]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertQueued(AppVersionReleaseMail::class, 1);
        $this->assertNotNull($version->fresh()->announced_at);
    }

    public function test_running_it_twice_never_double_sends(): void
    {
        Mail::fake();

        $this->makeCurrentVersion();
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();
        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertQueued(AppVersionReleaseMail::class, 1);
    }

    public function test_a_non_visible_current_version_is_not_announced(): void
    {
        Mail::fake();

        $this->makeCurrentVersion(['is_visible' => false]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_a_version_already_announced_is_skipped(): void
    {
        Mail::fake();

        $this->makeCurrentVersion(['announced_at' => now()->subDay()]);
        User::factory()->create(['status' => 'active']);

        $this->artisan('app:notify-version-release')->assertSuccessful();

        Mail::assertNothingQueued();
    }
}
