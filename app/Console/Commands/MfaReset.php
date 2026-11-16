<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Mfa\MfaResetService;
use Illuminate\Console\Command;

class MfaReset extends Command
{
    protected $signature = 'mfa:reset {email : The employee\'s email address} {--reason= : Why (recorded in the audit log)}';

    protected $description = 'Break-glass: reset an employee\'s two-step sign-in (use when every administrator is locked out)';

    public function handle(MfaResetService $resets): int
    {
        $user = User::where('email', strtolower(trim($this->argument('email'))))->first();

        if (! $user) {
            $this->error('No account with that email.');

            return self::FAILURE;
        }

        $resets->reset($user, $this->option('reason') ?: 'Break-glass reset from the server', null);
        $this->info("Two-step sign-in reset for {$user->email}. They will set it up again at next sign-in.");

        return self::SUCCESS;
    }
}
