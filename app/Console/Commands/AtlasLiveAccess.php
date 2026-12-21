<?php

namespace App\Console\Commands;

use App\Models\SystemSetting;
use App\Services\Atlas\WatchTowerAccess;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class AtlasLiveAccess extends Command
{
    protected $signature = 'atlas:live-access {feature : collect or tab} {state : on or off}';

    protected $description = 'Turn WatchTower Live Access collection or its tab on or off';

    public function handle(): int
    {
        $key = ['collect' => WatchTowerAccess::LIVE_COLLECT_KEY, 'tab' => WatchTowerAccess::LIVE_TAB_KEY][$this->argument('feature')] ?? null;
        $state = $this->argument('state');
        if (! $key || ! in_array($state, ['on', 'off'], true)) {
            $this->error('Usage: atlas:live-access {collect|tab} {on|off}');

            return self::FAILURE;
        }

        $before = SystemSetting::find($key)?->value;
        SystemSetting::updateOrCreate(['key' => $key], ['value' => $state === 'on', 'group' => 'atlas']);
        Cache::forget($key);

        // SystemSetting is keyed by a string, which does not fit audit_logs.auditable_id: the key goes in the values instead.
        AuditLogger::log([
            'action' => 'watchtower.live_access.switched',
            'auditable_type' => SystemSetting::class,
            'auditable_id' => null,
            'old_values' => ['key' => $key, 'on' => (bool) $before],
            'new_values' => ['key' => $key, 'on' => $state === 'on'],
        ]);
        $this->info("{$key} is now {$state}");

        return self::SUCCESS;
    }
}
