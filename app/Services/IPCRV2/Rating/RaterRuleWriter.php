<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Services\AuditLogger;

/** The one way a single rating rule is saved or removed, so every screen leaves the same audit trail. */
class RaterRuleWriter
{
    private const FIELDS = ['match_type', 'match_id', 'rater_type', 'rater_ref', 'covers_teaching', 'is_active'];

    public function save(array $match, array $values): IpcrRaterRule
    {
        $rule = IpcrRaterRule::firstOrNew($match)->fill($values);
        if ($rule->exists && ! $rule->isDirty()) {
            return $rule;
        }
        $old = $rule->exists ? array_intersect_key($rule->getRawOriginal(), array_flip(self::FIELDS)) : null;
        $rule->save();
        $this->audit('ipcr.rater_rule.saved', $rule, $old, $rule->only(self::FIELDS));

        return $rule;
    }

    public function remove(IpcrRaterRule $rule): void
    {
        $this->audit('ipcr.rater_rule.removed', $rule, $rule->only(self::FIELDS), null);
        $rule->delete();
    }

    private function audit(string $action, IpcrRaterRule $rule, ?array $old, ?array $new): void
    {
        AuditLogger::log([
            'action' => $action,
            'auditable_type' => IpcrRaterRule::class,
            'auditable_id' => $rule->id,
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }
}
