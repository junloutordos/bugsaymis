<?php

namespace App\Console\Commands;

use App\Mail\AppVersionReleaseMail;
use App\Models\AppVersion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class NotifyVersionRelease extends Command
{
    protected $signature = 'app:notify-version-release';

    protected $description = 'Email every active employee about the current app version, once, if it has listed changes.';

    public function handle(): int
    {
        try {
            return $this->notify();
        } catch (\Throwable $e) {
            // A mail-layer failure must never fail the deploy pipeline that
            // invokes this command (see docker-entrypoint.sh).
            $this->error('app:notify-version-release failed: '.$e->getMessage());
            logger()->error('NotifyVersionRelease failed', ['error' => $e->getMessage()]);

            return self::SUCCESS;
        }
    }

    private function notify(): int
    {
        $version = AppVersion::where('is_current', true)
            ->where('is_visible', true)
            ->whereNull('announced_at')
            ->first();

        if (! $version) {
            $this->info('No new version to announce.');

            return self::SUCCESS;
        }

        // Atomic claim — safe even under a hypothetical double-invocation.
        $claimed = AppVersion::where('id', $version->id)
            ->whereNull('announced_at')
            ->update(['announced_at' => now()]);

        if ($claimed !== 1) {
            $this->info("v{$version->version} was already claimed by another run.");

            return self::SUCCESS;
        }

        $hasContent = collect($version->changes ?? [])->contains(fn ($items) => ! empty($items))
            || ! empty($version->highlights);

        if (! $hasContent) {
            $this->info("v{$version->version} has no listed changes — skipping email.");

            return self::SUCCESS;
        }

        $employees = User::employees()
            ->where('status', '<>', 'inactive')
            ->whereNotNull('email')
            ->get();

        foreach ($employees as $employee) {
            Mail::to($employee->email)->queue(new AppVersionReleaseMail($version, $employee));
        }

        $this->info("Queued release email for v{$version->version} to {$employees->count()} employees.");

        return self::SUCCESS;
    }
}
