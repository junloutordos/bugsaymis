<?php

namespace App\Services\Backup;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BackupAlert
{
    /** Email the people responsible; never throws, deduped so a daily failure is not 4 emails a day. */
    public static function send(string $subject, string $body): void
    {
        try {
            $key = 'backup-alert:' . md5($subject);
            if (! Cache::add($key, 1, now()->addHours((int) config('backup.alert_dedupe_hours', 5)))) {
                return;
            }

            $to = config('backup.alert_emails') ?: User::query()
                ->whereHas('roles', fn ($q) => $q->where('name', 'Administrator'))
                ->where('status', '<>', 'inactive')
                ->whereNotNull('email')
                ->pluck('email')
                ->all();

            if (empty($to)) {
                Log::error('Backup alert has no recipients', ['subject' => $subject]);

                return;
            }

            Mail::raw($body . "\n\n— CRCMIS backup monitor (" . now()->timezone('Asia/Manila')->format('Y-m-d H:i') . ' PHT)', function ($m) use ($to, $subject) {
                $m->to($to)->subject('[CRCMIS] ' . $subject);
            });
        } catch (\Throwable $e) {
            Log::error('Backup alert could not be sent', ['error' => $e->getMessage()]);
        }
    }
}
