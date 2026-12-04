<?php

namespace App\Services\Admin;

use App\Models\Student;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * One-off: moves drifted user ids to new ones. Signatures, document hashes and signed snapshots are never
 * rewritten. See docs/superpowers/specs/2026-12-04-user-id-renumber-design.md.
 */
class UserIdRenumberService
{
    /** Id columns with no foreign key: [table, column, type column, type values (null = a NULL type)]. */
    private const COLUMNS = [
        ['ams_activity_participants', 'participant_id', 'participant_type', ['employee']],
        ['announcement_recipients', 'user_id'],
        ['approval_email_notices', 'user_id'],
        ['audit_logs', 'user_id'],
        ['audit_logs', 'impersonator_id'],
        ['audit_logs', 'auditable_id', 'auditable_type', [User::class]],
        ['class_record_assessment_dates', 'plotted_by_id'],
        ['class_record_character_ratings', 'rater_id'],
        ['class_record_character_submissions', 'rater_id'],
        ['consultations', 'requestor_id', 'requestor_type', ['employee', null]],
        ['error_occurrences', 'user_id'],
        ['error_report_events', 'actor_id'],
        ['guidance_consultations', 'received_by'],
        ['guidance_session_reports', 'accomplished_by'],
        ['issuance_recipient_criteria', 'target_id', 'type', ['individual_staff']],
        ['notice_acknowledgments', 'recipient_id', 'recipient_type', [User::class]],
        ['notifications', 'notifiable_id', 'notifiable_type', [User::class]],
        ['personal_access_tokens', 'tokenable_id', 'tokenable_type', [User::class]],
        ['scm_character_cell_overrides', 'rater_id'],
        ['scm_character_cell_overrides', 'updated_by'],
        ['scm_signatories', 'user_id'],
        ['service_requests', 'requestor_id'],
        ['signature_events', 'user_id'],
        ['sos_alert_events', 'actor_id', 'actor_type', [User::class]],
        ['sos_alerts', 'triggerable_id', 'triggerable_type', [User::class]],
        ['wat_review_comments', 'author_id'],
        ['work_substitution_plan_periods', 'accomplished_by_id'],
        ['workspace_sync_proposals', 'subject_id', 'subject_type', ['employee']],
    ];

    /** Working JSON that screens use to find people. Signed snapshots are deliberately not listed. */
    private const JSON_COLUMNS = [
        ['scm_packets', 'teacher_roster'],
        ['class_admission_slips', 'signer_ids'],
        ['class_admission_slips', 'signers'],
        ['class_admission_slips', 'notified_user_ids'],
        ['digital_signatures', 'metadata'],
    ];

    public function __construct(private DigitalSignatureService $signatures) {}

    /**
     * @param  array<int, array{0: int, 1: string}>  $map  old id => [new id, expected name]
     * @param  int  $threshold  every account above this id must be in the map
     */
    public function run(array $map, bool $apply, int $threshold): array
    {
        $this->guard($map, $threshold);
        $report = ['changed' => [], 'signatures_verified' => 0, 'signatures_already_invalid' => 0, 'ids' => []];

        DB::beginTransaction();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $before = $this->verificationState(array_keys($map));

            // Before signer_id moves: remember what each employee signature was sealed with.
            foreach ($map as $old => [$new]) {
                $this->employeeSignatures()->where('signer_id', $old)->whereNull('signed_as_id')->update(['signed_as_id' => $old]);
            }

            foreach ($this->columns() as [$table, $column, $typeColumn, $types]) {
                foreach ($map as $old => [$new]) {
                    $query = DB::table($table)->where($column, $old);
                    if ($table === 'digital_signatures') {
                        $query->where(fn ($q) => $q->whereNull('signer_type')->orWhere('signer_type', '<>', Student::class));
                    }
                    if ($typeColumn) {
                        $query->where(fn ($q) => $q->whereIn($typeColumn, array_filter($types))
                            ->when(in_array(null, $types, true), fn ($q) => $q->orWhereNull($typeColumn)));
                    }
                    if ($apply && DB::getSchemaBuilder()->hasColumn($table, 'id') && $column !== 'id') {
                        $ids = (clone $query)->pluck('id')->all();
                        if ($ids) {
                            $report['ids']["$table.$column.$old"] = $ids;
                        }
                    }
                    if ($count = $query->update([$column => $new])) {
                        $report['changed']["$table.$column"] = ($report['changed']["$table.$column"] ?? 0) + $count;
                    }
                }
            }

            $this->rewriteJson($map, $report);

            foreach ($map as $old => [$new, $name]) {
                DB::table('users')->where('id', $old)->update(['id' => $new, 'remember_token' => null]);
                DB::table('user_id_renumberings')->insert(['old_id' => $old, 'new_id' => $new, 'name' => $name, 'applied_at' => now()]);
            }

            foreach ($before as $token => $wasValid) {
                if (($this->signatures->verify($token) !== null) !== $wasValid) {
                    throw new RuntimeException("Verification result changed for signature $token. Nothing was saved.");
                }
                $report[$wasValid ? 'signatures_verified' : 'signatures_already_invalid']++;
            }
            $this->assertNothingLeft(array_keys($map));

            if ($apply) {
                // Written before commit so there is never an applied change without its record.
                Storage::disk('s3')->put('backups/user-id-renumber/'.now()->format('Ymd-His').'.json', json_encode(['map' => $map] + $report));
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        unset($report['ids']);

        return $report;
    }

    /** DDL, so it runs on its own after a committed run. MySQL raises the value to max(id)+1. */
    public function resetCounter(): void
    {
        DB::statement('ALTER TABLE users AUTO_INCREMENT = 1');
    }

    private function guard(array $map, int $threshold): void
    {
        $names = DB::table('users')->where('id', '>', $threshold)->pluck('name', 'id')->all();
        $listed = array_keys($map);
        $found = array_keys($names);
        sort($listed);
        sort($found);
        if ($listed !== $found) {
            throw new RuntimeException('Accounts above '.$threshold.' differ from the list: '.implode(',', $found));
        }
        foreach ($map as $old => [$new, $name]) {
            // Match on surname + given name; middle names and initials vary.
            if (! str_starts_with($names[$old], $name)) {
                throw new RuntimeException("User $old is '{$names[$old]}', expected '$name'.");
            }
            if (DB::table('users')->where('id', $new)->exists()) {
                throw new RuntimeException("Target id $new is already used.");
            }
        }
        // A pending schedule approval compares a hash of the live schedule, which contains user ids.
        foreach (['class_schedule_approval_batches' => 'pending_ocd', 'computer_lab_schedule_approvals' => 'pending_approval'] as $table => $status) {
            foreach (DB::table($table)->where('status', $status)->get() as $row) {
                if (preg_match($this->pattern($listed), json_encode($row, JSON_UNESCAPED_SLASHES))) {
                    throw new RuntimeException("Pending approval $table #{$row->id} includes a user being renumbered. Finish or return it first.");
                }
            }
        }
    }

    /** Foreign keys to users (read from the schema) plus the listed columns that exist. */
    private function columns(): array
    {
        $columns = [];
        foreach (DB::select("select TABLE_NAME t, COLUMN_NAME c from information_schema.KEY_COLUMN_USAGE where TABLE_SCHEMA = database() and REFERENCED_TABLE_NAME = 'users' and REFERENCED_COLUMN_NAME = 'id'") as $fk) {
            $columns["$fk->t.$fk->c"] = [$fk->t, $fk->c, null, null];
        }
        $schema = DB::getSchemaBuilder();
        foreach (self::COLUMNS as $spec) {
            [$table, $column, $typeColumn, $types] = array_pad($spec, 4, null);
            if ($schema->hasColumn($table, $column)) {
                $columns["$table.$column"] = [$table, $column, $typeColumn, $types];
            }
        }
        if ($schema->hasColumn('digital_signatures', 'signer_id')) {
            $columns['digital_signatures.signer_id'] = ['digital_signatures', 'signer_id', null, null];
        }

        return array_values($columns);
    }

    private function employeeSignatures()
    {
        return DB::table('digital_signatures')
            ->where(fn ($q) => $q->whereNull('signer_type')->orWhere('signer_type', '<>', Student::class));
    }

    /** @return array<string, bool> token => verifies */
    private function verificationState(array $ids): array
    {
        return $this->employeeSignatures()->whereIn('signer_id', $ids)->pluck('verification_token')
            ->mapWithKeys(fn ($token) => [$token => $this->signatures->verify($token) !== null])->all();
    }

    private function rewriteJson(array $map, array &$report): void
    {
        $new = array_map(fn ($entry) => $entry[0], $map);
        $pattern = $this->pattern(array_keys($map));
        foreach (self::JSON_COLUMNS as [$table, $column]) {
            if (! DB::getSchemaBuilder()->hasColumn($table, $column)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull($column)->select('id', $column)->lazyById(500) as $row) {
                if (! preg_match($pattern, $row->$column)) {
                    continue;
                }
                $data = json_decode($row->$column, true);
                $changed = $this->translate($data, $new, $column);
                if ($changed !== $data) {
                    DB::table($table)->where('id', $row->id)->update([$column => json_encode($changed)]);
                    $report['changed']["$table.$column"] = ($report['changed']["$table.$column"] ?? 0) + 1;
                    $report['ids']["$table.$column"][] = $row->id;
                }
            }
        }
    }

    /** Replaces ids only where the key says it is a user id, so other numbers are left alone. */
    private function translate(mixed $value, array $new, string|int $key): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                // list items inherit the name of the list ("signer_ids" => [1, 2])
                $out[$k] = $this->translate($v, $new, is_int($k) ? $key : $k);
            }

            return $out;
        }
        if (is_string($value) && preg_match('/^teacher:(\d+)$/', $value, $m) && isset($new[(int) $m[1]])) {
            return 'teacher:'.$new[(int) $m[1]];
        }
        if (is_numeric($value) && isset($new[(int) $value]) && preg_match('/(user|teacher|rater|signer|behalf)\w*(id|ids)$|^on_behalf_of$/', (string) $key)) {
            return $new[(int) $value];
        }

        return $value;
    }

    /** Safety net for a column nobody listed: no integer *user-looking* column may still hold an old id. */
    private function assertNothingLeft(array $old): void
    {
        $columns = DB::select("select c.TABLE_NAME t, c.COLUMN_NAME c from information_schema.COLUMNS c join information_schema.TABLES x on x.TABLE_SCHEMA = c.TABLE_SCHEMA and x.TABLE_NAME = c.TABLE_NAME and x.TABLE_TYPE = 'BASE TABLE' where c.TABLE_SCHEMA = database() and c.DATA_TYPE in ('int', 'bigint', 'mediumint') and c.COLUMN_NAME regexp '(^|_)(user|teacher|employee|signer|rater|actor|author|requestor|requester|recipient)_id$|_by$|_by_id$'");
        $left = [];
        foreach ($columns as $column) {
            $query = DB::table($column->t)->whereIn($column->c, $old);
            if ($column->t === 'digital_signatures') {
                $query->where('signer_type', '<>', Student::class);
            }
            if ($column->t === 'user_id_renumberings') {
                continue;
            }
            // Shared columns are limited to their user rows above; other record types may legitimately match.
            $typed = collect(self::COLUMNS)->contains(fn ($s) => $s[0] === $column->t && $s[1] === $column->c && isset($s[2]));
            if (! $typed && $query->exists()) {
                $left[] = "$column->t.$column->c";
            }
        }
        if ($left) {
            throw new RuntimeException('Old ids remain in: '.implode(', ', $left).'. Nothing was saved.');
        }
    }

    private function pattern(array $ids): string
    {
        return '/(?<![0-9])('.implode('|', $ids).')(?![0-9])/';
    }
}
