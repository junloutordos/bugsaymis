<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

    /** Request-local copy lifetime in seconds (singleton persists under Octane / queue workers). */
    private const MEMO_SECONDS = 5.0;

    /** @var array<string, array{at: float, data: array}> */
    private array $memo = [];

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

        if (isset($def['item_cast']) && is_array($value)) {
            $value = array_map(fn ($v) => match ($def['item_cast']) {
                'int' => is_numeric($v) ? (int) $v : $v,
                'trim' => is_string($v) ? trim($v) : $v,
                default => $v,
            }, $value);
        }

        $rules = ['value' => $def['rules']];
        if (isset($def['item_rules'])) {
            $rules['value.*'] = array_map(
                fn ($r) => $r === 'ip_or_cidr' ? self::ipOrCidrRule() : $r,
                (array) $def['item_rules'],
            );
        }
        $validator = Validator::make(['value' => $value], $rules, [], ['value' => $def['label']]);
        $value = $this->normalise($def['type'], $validator->validate()['value'] ?? null);

        $old = $this->get($key);

        SystemSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'group' => $def['group'], 'updated_by' => $by->id],
        );
        $this->memo = [];
        $this->forgetGroup($def['group']);

        AuditLogger::log([
            'user_id' => $by->id,
            'action' => 'system_setting.updated',
            'auditable_type' => SystemSetting::class,
            // Keyed by setting key so the audit feed shows which setting changed.
            'old_values' => [$key => $old],
            'new_values' => [$key => $value],
        ]);
    }

    /**
     * Save several settings of one group atomically: if any key is unknown or invalid nothing is persisted
     * (writes and audit rows roll back) and a ValidationException keyed by setting key is thrown.
     * Keys omitted from $values are left unchanged.
     *
     * @param  array<string, mixed>  $values  setting key => new value
     */
    public function setMany(array $values, User $by, string $group): void
    {
        foreach (array_keys($values) as $key) {
            $def = $this->definition((string) $key);
            if ($def === null || $def['group'] !== $group) {
                throw ValidationException::withMessages([(string) $key => ["Unknown setting [{$key}] for group [{$group}]."]]);
            }
        }

        try {
            DB::transaction(function () use ($values, $by) {
                $errors = [];
                foreach ($values as $key => $value) {
                    try {
                        $this->set($key, $value, $by);
                    } catch (ValidationException $e) {
                        // set() validates under the generic "value" attribute; re-key the messages by setting key.
                        $errors[$key] = collect($e->errors())->flatten()->all();
                    }
                }
                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            });
        } finally {
            // set() flushes before commit; flush again so neither a rollback nor a reader that cached
            // pre-commit data leaves a stale group behind.
            $this->memo = [];
            $this->forgetGroup($group);
        }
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
        $hit = $this->memo[$group] ?? null;
        if ($hit !== null && (microtime(true) - $hit['at']) < self::MEMO_SECONDS) {
            return $hit['data'];
        }

        $data = $this->fetchGroup($group);
        $this->memo[$group] = ['at' => microtime(true), 'data' => $data];

        return $data;
    }

    private function fetchGroup(string $group): array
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
        unset($this->memo[$group]);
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

    /** Plain IPv4/IPv6 address or CIDR block (e.g. 10.0.0.0/24, 2001:db8::/32). */
    public static function isIpOrCidr(mixed $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }
        if (! str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }
        [$ip, $mask] = explode('/', $value, 2);
        if (! ctype_digit($mask)) {
            return false;
        }
        $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

        return ($isV4 && (int) $mask <= 32) || ($isV6 && (int) $mask <= 128);
    }

    /** Implicit so blank ('' / whitespace) items are evaluated and rejected, not skipped by the validator. */
    private static function ipOrCidrRule(): \Illuminate\Contracts\Validation\ValidationRule
    {
        return new class implements \Illuminate\Contracts\Validation\ValidationRule
        {
            public bool $implicit = true;

            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                if (! SystemSettings::isIpOrCidr($value)) {
                    $fail('Each entry must be an IP address or CIDR range.');
                }
            }
        };
    }
}
