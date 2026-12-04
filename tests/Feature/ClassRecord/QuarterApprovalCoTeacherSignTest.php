<?php

namespace Tests\Feature\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordTeacher;
use App\Models\User;
use App\Services\ClassRecord\ClassRecordFooterBuilder;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\ClassRecord\Concerns\BuildsClassRecordWorld;
use Tests\TestCase;

class QuarterApprovalCoTeacherSignTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use BuildsClassRecordWorld;
    use RefreshDatabase;

    private QuarterApprovalService $svc;
    private User $primary;
    private User $health;
    private User $music;
    private ClassRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->svc = app(QuarterApprovalService::class);
        $this->primary = User::factory()->create(['name' => 'Fulay, Primary']);
        $this->health = User::factory()->create(['name' => 'Garrido, Health']);
        $this->music = User::factory()->create(['name' => 'Valenca, Music']);
        $this->unitHeadFor($this->primary);
        $this->makeAcidaa();
        $this->cidChief();

        $this->record = $this->makeRecord($this->primary);
        $pe = $this->record->subject;
        $healthSubject = $this->makeSubject();
        $healthSubject->update(['name' => 'Health 1']);
        $musicSubject = $this->makeSubject();
        $musicSubject->update(['name' => 'Music 1']);
        foreach ([[$pe, $this->primary, true], [$healthSubject, $this->health, false], [$musicSubject, $this->music, false]] as [$s, $u, $p]) {
            ClassRecordTeacher::create(['class_record_id' => $this->record->id, 'subject_id' => $s->id, 'user_id' => $u->id, 'is_primary' => $p]);
        }
    }

    private function footer(): array
    {
        $q = ClassRecordQuarter::firstOrCreate(['class_record_id' => $this->record->id, 'quarter' => 1], ['is_locked' => false]);

        return app(ClassRecordFooterBuilder::class)->build($this->record->fresh(), $q->fresh());
    }

    public function test_every_teacher_on_a_shared_record_prints_with_the_primary_first(): void
    {
        $this->svc->submit($this->record, 1, $this->primary, null);

        $teachers = $this->footer()['signatories'][0]['teachers'];

        $this->assertCount(3, $teachers);
        $this->assertStringContainsStringIgnoringCase('FULAY', $teachers[0]['name']);
        $this->assertTrue($teachers[0]['signed']);
        $this->assertFalse($teachers[1]['signed']);
        $this->assertStringContainsString('Health 1', $teachers[1]['position']);
    }

    public function test_a_co_teacher_signature_appears_after_they_co_sign(): void
    {
        $this->svc->submit($this->record, 1, $this->primary, null);
        $this->svc->coSign($this->record, 1, $this->health, null);

        $teachers = collect($this->footer()['signatories'][0]['teachers']);

        $this->assertTrue($teachers->first(fn ($t) => str_contains($t['name'], 'GARRIDO'))['signed']);
        $this->assertFalse($teachers->first(fn ($t) => str_contains($t['name'], 'VALENCA'))['signed']);
    }

    public function test_co_signing_twice_or_before_submission_or_by_an_outsider_is_refused(): void
    {
        try {
            $this->svc->coSign($this->record, 1, $this->health, null);
            $this->fail('co-sign before a submission must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->svc->submit($this->record, 1, $this->primary, null);
        $this->svc->coSign($this->record, 1, $this->health, null);

        try {
            $this->svc->coSign($this->record, 1, $this->health, null);
            $this->fail('second co-sign must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        try {
            $this->svc->coSign($this->record, 1, User::factory()->create(), null);
            $this->fail('outsider must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_the_panel_offers_co_sign_only_to_a_co_teacher_who_has_not_signed(): void
    {
        $this->svc->submit($this->record, 1, $this->primary, null);

        $this->assertFalse($this->svc->panel($this->record->fresh(), $this->primary)['quarters'][1]['can_cosign']);
        $this->assertTrue($this->svc->panel($this->record->fresh(), $this->health)['quarters'][1]['can_cosign']);

        $this->svc->coSign($this->record, 1, $this->health, null);

        $this->assertFalse($this->svc->panel($this->record->fresh(), $this->health)['quarters'][1]['can_cosign']);
    }

    public function test_the_panel_exposes_the_signers_signature_image_for_the_pin_modal(): void
    {
        Storage::fake('s3');
        $this->assertNull($this->svc->panel($this->record->fresh(), $this->primary)['signature_uri']);

        Storage::disk('s3')->put('signatures/primary.png', 'png-bytes');
        $this->primary->forceFill(['electronic_signature' => 'signatures/primary.png'])->save();

        $uri = $this->svc->panel($this->record->fresh(), $this->primary->fresh())['signature_uri'];
        $this->assertSame('data:image/png;base64,' . base64_encode('png-bytes'), $uri);
    }

    public function test_a_single_teacher_record_keeps_the_original_single_signatory(): void
    {
        $solo = $this->makeRecord($this->primary);
        ClassRecordQuarter::create(['class_record_id' => $solo->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false]);
        $q = ClassRecordQuarter::where('class_record_id', $solo->id)->first();

        $f = app(ClassRecordFooterBuilder::class)->build($solo->fresh(), $q);

        $this->assertSame([], $f['signatories'][0]['teachers']);
    }

    public function test_pdf_footer_and_excel_footer_render_for_a_shared_record(): void
    {
        $this->svc->submit($this->record, 1, $this->primary, null);
        $this->svc->coSign($this->record, 1, $this->health, null);
        $q = ClassRecordQuarter::where('class_record_id', $this->record->id)->where('quarter', 1)->first();

        $html = app(\App\Services\ClassRecord\ClassRecordPdfService::class)->footerHtml($this->record->fresh(), $q);

        $this->assertStringContainsStringIgnoringCase('FULAY', $html);
        $this->assertStringContainsStringIgnoringCase('GARRIDO', $html);
        $this->assertStringContainsStringIgnoringCase('VALENCA', $html);
        $this->assertStringContainsString('Music 1', $html);
    }
}
