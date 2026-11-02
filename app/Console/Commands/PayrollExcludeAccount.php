<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PayrollExcludeAccount extends Command
{
    protected $signature = 'payroll:exclude-account {user_id : The role/office account} {--reason= : Why it is not paid (required to exclude)} {--restore : Put the account back on payroll} {--apply : Write the change (dry-run otherwise)}';

    protected $description = 'Keep a role/office account (the same person is paid through a personal account) off the Payroll Workbench';

    public function handle(): int
    {
        $user = User::find($this->argument('user_id'));
        if (! $user) {
            $this->error('No such user.');

            return self::FAILURE;
        }

        $restore = (bool) $this->option('restore');
        $reason = trim((string) $this->option('reason'));
        if (! $restore && $reason === '') {
            $this->error('A --reason is required to exclude an account.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $this->info(($apply ? 'APPLIED' : 'DRY RUN').' — '.($restore ? 'restore to payroll' : 'exclude from payroll').": #{$user->id} {$user->name} ({$user->email}, {$user->emp_category}, {$user->status})");

        if ($apply) {
            DB::table('users')->where('id', $user->id)->update(['payroll_excluded' => ! $restore]);
            AuditLogger::log([
                'action'     => $restore ? 'payroll_account_restored' : 'payroll_account_excluded',
                'new_values' => ['user_id' => $user->id, 'name' => $user->name, 'reason' => $reason ?: null],
            ]);
        } else {
            $this->comment('Re-run with --apply to write.');
        }

        return self::SUCCESS;
    }
}
