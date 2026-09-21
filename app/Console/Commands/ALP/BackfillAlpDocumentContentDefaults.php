<?php

namespace App\Console\Commands\ALP;

use App\Models\ALP\AlpDocument;
use Illuminate\Console\Command;

/**
 * The Constitution (25) and Risk Assessment Plan (32) content schemas were
 * widened to match the official PSHS-00-F-DSA form fields exactly. Any
 * AlpDocument row created under the old, narrower default schema is missing
 * the new keys entirely (json_decode gives null for an absent key, which the
 * new Blade views render as blank — safe, but this backfill makes existing
 * drafts show the new fields explicitly instead of silently omitting them).
 *
 * The editor lists whatever keys a row holds, so drafts typed under the old
 * schema were invisible to the new views ("inputted but did not render").
 * Legacy values are therefore moved onto their new keys. A legacy blob that
 * the new schema splits across several fields (rights, officers, meetings)
 * lands in the first of them; the coordinator redistributes it by hand.
 * A legacy key is dropped only once its value is safely on the new key —
 * a differing non-empty value already on the new key is never overwritten,
 * and the legacy key is kept so nothing is lost.
 */
class BackfillAlpDocumentContentDefaults extends Command
{
    protected $signature = 'alp:backfill-document-defaults {--dry-run : Report what would change without saving}';

    protected $description = 'Merge the widened Constitution/Risk Assessment Plan default content keys into already-seeded ALP documents.';

    private const NEW_KEYS = [
        'constitution' => [
            'a1_name_and_logo' => '', 'a1_purpose_rationale' => '', 'a1_mission' => '', 'a1_objectives' => [],
            'a2_eligibility' => '', 'a2_active_members' => '', 'a2_termination' => '',
            'a3_equal_opportunity' => '', 'a3_right_to_petition' => '', 'a3_freedom_of_expression' => '', 'a3_right_to_public_information' => '',
            'a4_members_board' => '', 'a4_role_board' => '', 'a4_appointment_procedure' => '', 'a4_adviser_duties' => '',
            'a5_schedule' => '', 'a5_meeting_process' => '', 'a5_absenteeism' => '',
            'a6_amendments' => '',
        ],
        'risk_plan' => [
            'nature_and_purpose' => '', 'other_hazard' => '',
            'participants_with_medical_needs' => '',
            'school_clinic_nurse' => '', 'clinic_contact_information' => '',
            'incident_person_responsible' => '', 'incident_submit_to' => '',
        ],
    ];

    private const LEGACY_KEYS = [
        'constitution' => [
            'name_and_logo' => 'a1_name_and_logo',
            'purpose' => 'a1_purpose_rationale',
            'mission' => 'a1_mission',
            'objectives' => 'a1_objectives',
            'membership' => 'a2_eligibility',
            'rights' => 'a3_equal_opportunity',
            'officers' => 'a4_members_board',
            'adviser_duties' => 'a4_adviser_duties',
            'meetings' => 'a5_schedule',
            'absenteeism' => 'a5_absenteeism',
            'amendments' => 'a6_amendments',
        ],
        'risk_plan' => [
            'background' => 'nature_and_purpose',
            'incident_procedure' => 'incident_submit_to',
        ],
    ];

    /**
     * Moves legacy-key values onto their new keys. Returns the migrated
     * content plus a human-readable list of what moved / was kept.
     *
     * @return array{0: array, 1: array<int, string>}
     */
    public static function migrateLegacyKeys(string $documentType, array $content): array
    {
        $notes = [];

        foreach (self::LEGACY_KEYS[$documentType] ?? [] as $legacy => $new) {
            if (! array_key_exists($legacy, $content)) {
                continue;
            }
            $value = $content[$legacy];
            $existing = $content[$new] ?? null;
            $blank = fn ($v) => $v === null || $v === '' || $v === [];

            if ($blank($value) || $existing === $value) {
                unset($content[$legacy]);
            } elseif ($blank($existing)) {
                $content[$new] = $value;
                unset($content[$legacy]);
                $notes[] = "{$legacy} -> {$new}";
            } else {
                $notes[] = "{$legacy} kept (a different value is already on {$new})";
            }
        }

        return [$content, $notes];
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;

        foreach (self::NEW_KEYS as $documentType => $newKeys) {
            AlpDocument::where('document_type', $documentType)->each(function (AlpDocument $document) use ($newKeys, $dryRun, &$changed) {
                $content = $document->content ?? [];
                $missing = array_diff_key($newKeys, $content);
                // Add the new keys first, then fill them from any legacy values.
                [$migrated, $moves] = self::migrateLegacyKeys($document->document_type, $content + $missing);

                if (empty($missing) && empty($moves) && $migrated === $content) {
                    return;
                }

                $changed++;
                $this->line("Cycle #{$document->alp_program_cycle_id} / {$document->document_type}: adding ".(implode(', ', array_keys($missing)) ?: 'no new keys').($moves ? '; moved '.implode(', ', $moves) : ''));

                if (! $dryRun) {
                    $document->update(['content' => $migrated]);
                }
            });
        }

        $this->info($dryRun ? "Dry run: {$changed} document(s) would be updated." : "Backfilled {$changed} document(s).");

        return self::SUCCESS;
    }
}
