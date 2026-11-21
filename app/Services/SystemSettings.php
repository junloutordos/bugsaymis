<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * Cached key/value store for admin-editable system settings.
 * Resolve via app(SystemSettings::class) (registered as a singleton); definitions live in config/system-settings.php.
 * Reads never throw: cache failure falls back to the DB, DB failure falls back to the config default.
 */
class SystemSettings
{
    private const TTL = 60;

    public function get(string $key): mixed
    {
        $def = $this->definition($key);
        if ($def === null) {
            return null;
        }

        $stored = $this->storedForGroup($def['group']);

        return array_key_exists($key, $stored) ? $stored[$key] : $this->defaultFor($key, $def);
    }

    public function set(string $key, mixed $value, User $by): void
    {
        $def = $this->definition($key);
        if ($def === null) {
            throw new InvalidArgumentException("Unknown system setting [{$key}].");
        }

        $rules = ['value' => $def['rules']];
        if (isset($def['item_rules'])) {
            $rules['value.*'] = $def['item_rules'];
        }
        $validator = Validator::make(['value' => $value], $rules, [], ['value' => $def['label']]);
        $value = $this->normalise($def['type'], $validator->validate()['value'] ?? null);

        $old = $this->get($key);

        SystemSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'group' => $def['group'], 'updated_by' => $by->id],
        );
        $this->forgetGroup($def['group']);

        AuditLogger::log([
            'user_id' => $by->id,
            'action' => 'system_setting.updated',
            'auditable_type' => SystemSetting::class,
            'old_values' => ['key' => $key, 'value' => $old],
            'new_values' => ['key' => $key, 'value' => $value],
        ]);
    }

    public function group(string $group): array
    {
        $stored = $this->storedForGroup($group);
        $out = [];
        foreach ($this->definitions() as $key => $def) {
            if ($def['group'] === $group) {
                $out[$key] = array_key_exists($key, $stored) ? $stored[$key] : $this->defaultFor($key, $def);
            }
        }

        return $out;
    }

    public function all(): array
    {
        $out = [];
        foreach (array_unique(array_column($this->definitions(), 'group')) as $group) {
            $out += $this->group($group);
        }

        return $out;
    }

    public function maintenanceActive(): bool
    {
        if ($this->get('maintenance.enabled') === true) {
            return true;
        }

        try {
            $starts = $this->get('maintenance.starts_at');
            if (! $starts) {
                return false;
            }
            $now = Carbon::now();
            if ($now->lt(Carbon::parse($starts))) {
                return false;
            }
            $ends = $this->get('maintenance.ends_at');

            return ! $ends || $now->lt(Carbon::parse($ends));
        } catch (Throwable) {
            return false;
        }
    }

    private function definitions(): array
    {
        return config('system-settings.settings', []);
    }

    private function definition(string $key): ?array
    {
        return $this->definitions()[$key] ?? null;
    }

    private function defaultFor(string $key, array $def): mixed
    {
        if (isset($def['default_config'])) {
            return $this->normalise($def['type'], config($def['default_config']));
        }

        return $def['default'] ?? null;
    }

    private function normalise(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => (int) $value,
            'array' => array_values((array) $value),
            default => $value,
        };
    }

    /** Stored (non-default) values for a group, cached; never throws. */
    private function storedForGroup(string $group): array
    {
        $load = fn () => SystemSetting::where('group', $group)->get()
            ->mapWithKeys(fn (SystemSetting $s) => [$s->key => $s->value])
            ->all();

        try {
            return Cache::remember($this->cacheKey($group), self::TTL, $load);
        } catch (Throwable) {
            try {
                return $load();
            } catch (Throwable) {
                return [];
            }
        }
    }

    private function forgetGroup(string $group): void
    {
        try {
            Cache::forget($this->cacheKey($group));
        } catch (Throwable) {
            // Cache is best-effort; the 60s TTL bounds staleness.
        }
    }

    private function cacheKey(string $group): string
    {
        return "system_settings.group.{$group}";
    }
}
