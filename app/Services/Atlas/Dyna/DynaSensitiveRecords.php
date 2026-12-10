<?php

namespace App\Services\Atlas\Dyna;

/**
 * Health, guidance and discipline records are not given to the assistant's model,
 * which runs outside the Philippines. Totals are still allowed; the records are
 * read in their own modules. The setting stays off until the Data Protection
 * Officer has assessed the transfer.
 */
class DynaSensitiveRecords
{
    private const TABLES = '/(guidance|discipline|medical|clinic|consultation|allerg|immuni|vitamin|^egcu)/i';

    private const MODULES = ['guidance', 'student_health', 'rh_clinic_referral'];

    public function shared(): bool
    {
        return (bool) config('dyna.share_sensitive_student_records', false);
    }

    public function withholdsTable(string $table): bool
    {
        return ! $this->shared() && preg_match(self::TABLES, $table) === 1;
    }

    public function withholdsModule(string $module): bool
    {
        return ! $this->shared() && in_array($module, self::MODULES, true);
    }

    /** @param  list<string>  $modules  names of the pages the user should open instead */
    public function notice(array $modules): string
    {
        return ucfirst(implode(', ', $modules)).' records are not shared with the assistant, to protect student privacy. '
            .'Open the '.implode(' or ', $modules).' module to read them.';
    }
}
