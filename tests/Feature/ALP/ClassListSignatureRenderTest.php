<?php

namespace Tests\Feature\ALP;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;
use App\Services\ALP\AlpComplianceService;
use App\Services\ALP\AlpPdfService;
use App\Services\StudentSignature\ClassListSigningService;
use App\Services\StudentSignature\StudentSignatureCredentialService;
use App\Services\StudentSignature\StudentSignatureImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StudentSignature\Concerns\MakesAlpFixtures;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\TestCase;

class ClassListSignatureRenderTest extends TestCase
{
    use MakesAlpFixtures, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Storage::fake('s3');
    }

    private function member(AlpProgramCycle $cycle, string $last, bool $sign = false, string $status = 'active'): Student
    {
        $student = $this->makeSigStudent(['lastname' => $last, 'firstname' => 'Test', 'student_email' => strtolower($last).'@crc.pshs.edu.ph']);
        $membership = $this->alpMember($cycle, $student, $status);
        if ($sign) {
            app(StudentSignatureImageService::class)->store($student, $this->strokePng(), 'drawn');
            app(StudentSignatureCredentialService::class)->setPin($student, '123456');
            RateLimiter::clear('student-signature-pin:'.$student->id);
            app(ClassListSigningService::class)->sign($student, $membership, '123456');
        }

        return $student;
    }

    private function classListHtml(AlpProgramCycle $cycle): string
    {
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'class_list')->firstOrFail();

        return app(AlpPdfService::class)->documentHtml($document);
    }

    private function rowFor(string $html, string $needle): string
    {
        preg_match_all('#<tr>.*?</tr>#s', $html, $rows);
        foreach ($rows[0] as $row) {
            if (str_contains($row, $needle)) {
                return $row;
            }
        }
        $this->fail("No table row contains {$needle}");
    }

    public function test_a_signed_member_row_shows_the_signature_and_an_unsigned_row_stays_blank(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);
        $this->member($cycle, 'Bravo');

        $html = $this->classListHtml($cycle);

        $this->assertStringContainsString('data:image/png;base64', $this->rowFor($html, 'ALPHA'));
        $this->assertStringContainsString('e-signed', $this->rowFor($html, 'ALPHA'));
        $this->assertStringNotContainsString('data:image/png', $this->rowFor($html, 'BRAVO'));
    }

    public function test_a_member_who_left_active_has_no_row(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);
        $this->member($cycle, 'Zulu', false, 'withdrawn');

        $this->assertStringNotContainsString('ZULU', $this->classListHtml($cycle));
    }

    private function countSignatureQueries(AlpDocument $document): array
    {
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'from `digital_signatures`')) {
                $queries++;
            }
        });
        $html = app(AlpPdfService::class)->documentHtml($document);

        return [$queries, $html];
    }

    public function test_signature_queries_do_not_grow_with_the_size_of_the_class(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Signed', true);
        $this->member($cycle, 'Plain');
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'class_list')->firstOrFail();
        [$small] = $this->countSignatureQueries($document);

        for ($i = 0; $i < 43; $i++) {
            $this->member($cycle, 'Member'.chr(65 + intdiv($i, 26)).chr(65 + $i % 26));
        }
        [$large, $html] = $this->countSignatureQueries($document->fresh());

        $this->assertSame($small, $large, 'never one signature query per member');
        $this->assertStringContainsString('MEMBERAA', $html);
        $this->assertStringContainsString('1 of 45 members e-signed', $html);
    }

    public function test_footer_and_progress_appear_only_when_someone_has_signed(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha');
        $this->assertStringNotContainsString('members e-signed', $this->classListHtml($cycle));

        $this->member($cycle, 'Bravo', true);
        $html = $this->classListHtml($cycle);

        $this->assertStringContainsString('1 of 2 members e-signed', $html);
        $this->assertStringContainsString('alp-class-list', $html);
        $this->assertStringContainsString('signature=', $html); // the QR link is signed
    }

    public function test_the_qms_package_shows_the_students_signatures_like_the_single_form(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);
        $this->member($cycle, 'Bravo');
        app(AlpComplianceService::class)->seedDocuments($cycle);

        $html = app(AlpPdfService::class)->packageHtml($cycle->fresh());

        $this->assertStringContainsString('ALPHA', $html);
        $this->assertStringContainsString('e-signed', $this->rowFor($html, 'ALPHA'));
        $this->assertStringContainsString('data:image/png;base64', $this->rowFor($html, 'ALPHA'));
        $this->assertStringNotContainsString('data:image/png', $this->rowFor($html, 'BRAVO'));
        $this->assertStringContainsString('1 of 2 members e-signed', $html);
    }

    public function test_the_class_list_still_renders_as_a_pdf(): void
    {
        $cycle = $this->alpCycle();
        $this->member($cycle, 'Alpha', true);
        app(AlpComplianceService::class)->seedDocuments($cycle);
        $document = AlpDocument::where('alp_program_cycle_id', $cycle->id)->where('document_type', 'class_list')->firstOrFail();

        $pdf = app(AlpPdfService::class)->document($document);

        $this->assertStringStartsWith('%PDF', $pdf);
    }
}
