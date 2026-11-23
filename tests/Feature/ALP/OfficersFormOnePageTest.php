<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpOfficer;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

/** DSA-27 (landscape officers list): the four signatories must stay on the same sheet as the list. */
class OfficersFormOnePageTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    private function pages(int $officers): int
    {
        $cycle = $this->alpCycle('Club'.$officers);
        for ($i = 0; $i < $officers; $i++) {
            $student = $this->makeSigStudent(['lastname' => 'Officer'.$i, 'firstname' => 'Name', 'student_email' => "o{$officers}_{$i}@crc.pshs.edu.ph"]);
            $m = $this->alpMember($cycle, $student);
            AlpOfficer::create(['alp_program_cycle_id' => $cycle->id, 'alp_membership_id' => $m->id, 'position' => $i ? 'Officer '.$i : 'President', 'is_president' => ! $i, 'sort_order' => $i]);
        }
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $doc = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'officers')->firstOrFail();

        return preg_match_all('#/Type\s*/Page[^s]#', app(AlpPdfService::class)->document($doc));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
    }

    public function test_a_realistic_officers_list_with_its_signatories_fits_one_page(): void
    {
        foreach ([6, 9, 12, 14] as $n) {
            $this->assertSame(1, $this->pages($n), "{$n} officers should fit one page");
        }
    }
}
