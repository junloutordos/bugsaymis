<?php

namespace App\Services\HR;

use App\Models\SystemSetting;

/** HR's switches for gate pass returns. Everything that acts on its own ships off. */
class GatePassReturnSettings
{
    private const PREFIX = 'gatepass_returns.';

    public const DEFAULTS = [
        'block_enabled'     => false,
        'tracking_from'     => null,
        'grace_days'        => 3,
        'auto_reminders'    => false,
        'month_end_summary' => false,
    ];

    /** @return array{block_enabled: bool, tracking_from: ?string, grace_days: int, auto_reminders: bool, month_end_summary: bool} */
    public function all(): array
    {
        $stored = SystemSetting::where('key', 'like', self::PREFIX.'%')->get()
            ->mapWithKeys(fn (SystemSetting $s) => [substr($s->key, strlen(self::PREFIX)) => $s->value]);

        return array_merge(self::DEFAULTS, $stored->only(array_keys(self::DEFAULTS))->all());
    }

    public function save(array $values, int $userId): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            SystemSetting::updateOrCreate(
                ['key' => self::PREFIX.$key],
                ['value' => $value, 'group' => 'gatepass_returns', 'updated_by' => $userId],
            );
        }
    }
}
