<?php

namespace Tests\Feature\Pds;

use App\Models\Pds;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdsPrintTest extends TestCase
{
    use RefreshDatabase;

    private function pds(bool $filled = true): Pds
    {
        $pds = Pds::create(['user_id' => User::factory()->create()->id]);
        if ($filled) {
            $pds->personalInfo()->create(['surname' => 'Dela Cruz', 'first_name' => 'Juan', 'date_of_birth' => '1990-02-01', 'sex_at_birth' => 'Male', 'civil_status' => 'Single']);
            $pds->workExperience()->create(['position' => 'Teacher III', 'agency' => 'PSHS-CRC', 'from_date' => '2020-06-01', 'to_present' => true,
                'monthly_salary' => 45000, 'salary_grade' => '17', 'salary_step' => '2']);
        }

        return $pds;
    }

    public function test_print_html_is_the_2026_form_with_sections_in_the_new_order(): void
    {
        $pds = $this->pds();
        $html = $this->actingAs(User::find($pds->user_id))->get(route('pds.print.html', $pds))->assertOk()->getContent();

        $this->assertStringContainsString('Revised 2026', $html);
        $this->assertStringContainsString('Dela Cruz', $html);
        $this->assertLessThan(strpos($html, 'VII. VOLUNTARY WORK'), strpos($html, 'VI. LEARNING AND DEVELOPMENT'));
        $this->assertStringContainsString('PRESENT', $html);
        $this->assertStringContainsString('17-2', $html);
        $this->assertStringContainsString('45,000.00', $html);
    }

    public function test_every_sheet_fills_the_a4_print_width_so_left_and_right_margins_match(): void
    {
        $pds = $this->pds();
        $html = $this->actingAs(User::find($pds->user_id))->get(route('pds.print.html', $pds))->assertOk()->getContent();

        $this->assertSame(4, preg_match_all('#<table class="pds" style="width:([\d.]+)mm#', $html, $m));
        foreach ($m[1] as $w) {
            $this->assertEqualsWithDelta(194.0, (float) $w, 0.1);
        }
        $this->assertStringContainsString('align="center"', $html);
    }

    public function test_print_has_no_stray_country_number_for_a_non_dual_citizen(): void
    {
        $pds = $this->pds();
        $pds->personalInfo()->update(['citizenship_filipino' => 'Yes', 'citizenship_dual' => 'No']);
        $html = $this->actingAs(User::find($pds->user_id))->get(route('pds.print.html', $pds))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('#>\s*4\s*</td>#', $html);
    }

    public function test_re_encoded_signature_png_keeps_its_transparency(): void
    {
        $im = imagecreatetruecolor(20, 10);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); // fully transparent
        ob_start();
        imagepng($im);
        $src = ob_get_clean();

        $m = new \ReflectionMethod(\App\Services\Pds\PdsSheetHtml::class, 'png');
        $out = $m->invoke(new \App\Services\Pds\PdsSheetHtml, $src);

        $back = imagecreatefromstring($out);
        $this->assertSame(127, (imagecolorat($back, 5, 5) >> 24) & 0x7F, 'the transparent pixel must not become opaque black');
    }

    public function test_signature_and_qr_print_on_the_continuation_sheet_too(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 30; $i++) {
            $pds->workExperience()->create(['position' => "Old job $i", 'agency' => 'X', 'from_date' => '1999-01-01', 'to_date' => '2000-01-01']);
        }
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $sig = ['token' => 't', 'signer' => 'Juan', 'position' => 'Teacher', 'signed_at' => 'x', 'signed_date' => '24/11/2026',
            'image_data_uri' => 'data:image/png;base64,'.$png, 'url' => 'https://example.test/verify/doc/pds/1', 'qr_svg_base64' => ''];
        $form = app(\App\Services\Pds\PdsFormMapper::class)->map($pds, $sig);
        $html = app(\App\Services\Pds\PdsPdfService::class)->html($form);

        $this->assertSame(5, substr_count($html, 'class="page"'));
        $this->assertSame(10, substr_count($html, '<img src="data:image/png'), 'a signature image and a QR on each of the five sheets');
    }

    public function test_a_pds_with_no_rows_still_prints_four_pages(): void
    {
        $pds = $this->pds(false);
        $html = $this->actingAs(User::find($pds->user_id))->get(route('pds.print.html', $pds))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'class="page"'));
    }

    public function test_pdf_download_is_a_real_pdf(): void
    {
        $pds = $this->pds();
        $res = $this->actingAs(User::find($pds->user_id))->get(route('pds.export.pdf', $pds))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('PDS_CSForm212_2026_'.$pds->id.'.pdf', $res->headers->get('content-disposition'));
    }

    public function test_pdf_is_exactly_four_pages_for_a_minimal_and_for_an_empty_pds(): void
    {
        foreach ([true, false] as $filled) {
            $pds = $this->pds($filled);
            $pdf = $this->actingAs(User::find($pds->user_id))->get(route('pds.export.pdf', $pds))->assertOk()->getContent();
            $this->assertSame(4, preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf), $filled ? 'minimal' : 'empty');
        }
    }

    public function test_overflowing_work_experience_adds_a_continuation_page_and_loses_nothing(): void
    {
        $pds = $this->pds();
        for ($i = 1; $i <= 30; $i++) {
            $pds->workExperience()->create(['position' => "Past job $i", 'agency' => 'X', 'from_date' => '1999-01-01', 'to_date' => '2000-01-01']);
        }
        $user = User::find($pds->user_id);
        $html = $this->actingAs($user)->get(route('pds.print.html', $pds))->getContent();
        $this->assertSame(5, substr_count($html, 'class="page"'));
        $this->assertStringContainsString('WORK EXPERIENCE (Continuation)', $html);
        $this->assertStringContainsString('Past job 30', $html);

        $pdf = $this->actingAs($user)->get(route('pds.export.pdf', $pds))->getContent();
        $this->assertSame(5, preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf));
    }

    public function test_print_page_renders_the_inertia_preview_for_the_owner(): void
    {
        $pds = $this->pds();
        $this->actingAs(User::find($pds->user_id))->get(route('pds.print', $pds))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('PDS/Print')->where('pdsId', $pds->id)->has('htmlUrl')->has('pdfUrl'));
    }

    public function test_a_stranger_gets_403_on_every_output(): void
    {
        $pds = $this->pds();
        $stranger = User::factory()->create();
        foreach (['pds.print', 'pds.print.html', 'pds.export.pdf', 'pds.export'] as $route) {
            $this->actingAs($stranger)->get(route($route, $pds))->assertForbidden();
        }
    }
}
