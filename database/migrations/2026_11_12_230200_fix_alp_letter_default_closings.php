<?php

use App\Models\ALP\AlpDocument;
use App\Services\ALP\AlpComplianceService;
use Illuminate\Database\Migrations\Migration;

/**
 * DSA-24/DSA-26 closing statements were seeded with wording that did not match
 * the official forms (DSA-26's was in the adviser's voice). Content-only: rewrites
 * a closing only when it is still exactly the old seeded default and the document
 * is an untouched draft, so nothing an adviser typed is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $map = [
            'application' => [AlpComplianceService::LEGACY_APPLICATION_CLOSING, AlpComplianceService::DEFAULT_APPLICATION_CLOSING],
            'adviser_acceptance' => [AlpComplianceService::LEGACY_ACCEPTANCE_CLOSING, AlpComplianceService::DEFAULT_ACCEPTANCE_CLOSING],
        ];
        foreach ($map as $type => [$old, $new]) {
            AlpDocument::where('document_type', $type)->where('status', 'draft')->get()->each(function (AlpDocument $doc) use ($old, $new) {
                $content = $doc->content ?? [];
                if (($content['closing'] ?? null) === $old) {
                    $content['closing'] = $new;
                    $doc->update(['content' => $content]);
                }
            });
        }
    }

    public function down(): void
    {
        // Content-only change; intentionally not reverted.
    }
};
