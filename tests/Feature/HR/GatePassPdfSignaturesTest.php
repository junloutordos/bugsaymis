<?php

namespace Tests\Feature\HR;

use App\Models\Division;
use App\Models\GatePass;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\HR\GatePassPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The signed slip: drawn signatures from the employee, Unit Head and approver reach the PDF. */
class GatePassPdfSignaturesTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    private function signaturePath(string $name): string
    {
        $img = imagecreatetruecolor(240, 80);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        // Each signer draws something different (mPDF embeds identical images only once).
        $seed = crc32($name);
        imageline($img, 10, 60, 40 + $seed % 80, 10 + $seed % 30, imagecolorallocate($img, 10, 20, 120));
        imageline($img, 120, 10 + $seed % 20, 230 - $seed % 50, 55, imagecolorallocate($img, 10, 20, 120));
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        $path = "signatures/{$name}.png";
        Storage::disk('s3')->put($path, $png);

        return $path;
    }

    private function sign(User $user, GatePass $gp, string $stage): void
    {
        app(DigitalSignatureService::class)->sign($user, GatePass::class, $gp->id, "Gate Pass #{$gp->id}", 'GatePass'.$gp->id.$stage, ['stage' => $stage]);
    }

    /** @return array{0: GatePass, 1: User, 2: User, 3: User, 4: User} pass, employee, unit head, division chief, campus director */
    private function signedSetup(array $stages): array
    {
        Storage::fake('s3');
        $chief = User::factory()->create(['name' => 'DIVISION CHIEF', 'electronic_signature' => $this->signaturePath('chief')]);
        $division = Division::create(['division_name' => 'Div', 'acronym' => 'TD', 'division_chief_id' => $chief->id, 'status' => 'active']);
        $director = User::factory()->create(['name' => 'CAMPUS DIRECTOR', 'electronic_signature' => $this->signaturePath('director')]);
        Division::create(['division_name' => 'Office of the Campus Director', 'acronym' => 'OCD', 'division_chief_id' => $director->id, 'status' => 'active']);
        $unitHead = User::factory()->create(['name' => 'UNIT HEAD', 'electronic_signature' => $this->signaturePath('uh')]);
        $employee = User::factory()->create(['badge_id' => '63001', 'name' => 'EMPLOYEE', 'division_id' => $division->id, 'electronic_signature' => $this->signaturePath('emp')]);
        $gp = GatePass::create([
            'controlno' => 'GP-'.uniqid(), 'badgeNumber' => 63001, 'gatepass_type' => 'Official Business',
            'gatepass_timeout' => '08:00', 'gatepass_timein' => '12:00', 'gatepass_date' => now()->addDay()->toDateString(),
            'destination' => 'DepEd Caraga', 'purpose' => 'Submit report', 'date_time_approved' => '', 'actual_timeout' => '',
            'actual_timein' => '', 'time_consumed' => '', 'status' => 'Approved', 'unit_head_id' => $unitHead->id, 'form_rev' => 'rev2',
        ]);
        $map = ['submission' => $employee, 'uh_approval' => $unitHead, 'dc_approval' => $chief, 'ocd_approval' => $director];
        foreach ($stages as $stage) {
            $this->sign($map[$stage], $gp, $stage);
        }

        return [$gp, $employee, $unitHead, $chief, $director];
    }

    private function imageCount(string $pdf): int
    {
        return preg_match_all('/\/Subtype\s*\/Image/', $pdf);
    }

    private function pageCount(string $pdf): int
    {
        return preg_match_all('/\/Type\s*\/Page[^s]/', $pdf);
    }

    public function test_rev2_embeds_the_employee_unit_head_and_division_chief_signatures(): void
    {
        [$gp, $employee, $unitHead, $chief] = $this->signedSetup([]);
        $base = $this->imageCount(GatePassPdfService::render($gp->id));

        $this->sign($employee, $gp, 'submission');
        $this->sign($unitHead, $gp, 'uh_approval');
        $this->sign($chief, $gp, 'dc_approval');
        $pdf = GatePassPdfService::render($gp->id);

        $this->assertGreaterThanOrEqual($base + 3, $this->imageCount($pdf));
        $this->assertSame(1, $this->pageCount($pdf));
    }

    public function test_the_campus_director_signs_the_approved_block_when_they_approved_it(): void
    {
        [$gp, , , $chief, $director] = $this->signedSetup(['submission', 'dc_approval', 'ocd_approval']);

        $data = GatePassPdfService::viewData($gp->id);

        $this->assertSame($director->name, $data['approver']['name']);
        $this->assertNotNull($data['approver']['uri']);
        $this->assertSame(1, $this->pageCount(GatePassPdfService::render($gp->id)));
    }

    public function test_the_division_chief_signs_the_approved_block_otherwise(): void
    {
        [$gp, , , $chief] = $this->signedSetup(['submission', 'dc_approval']);

        $data = GatePassPdfService::viewData($gp->id);

        $this->assertSame($chief->name, $data['approver']['name']);
        $this->assertNotNull($data['approver']['uri']);
    }

    public function test_an_unsigned_pass_still_prints_the_expected_signatories_by_name(): void
    {
        [$gp, , $unitHead, $chief] = $this->signedSetup([]);

        $data = GatePassPdfService::viewData($gp->id);

        $this->assertSame($unitHead->name, $data['unit_head']['name']);
        $this->assertSame($chief->name, $data['approver']['name']);
        $this->assertNull($data['approver']['uri']);
    }
}
