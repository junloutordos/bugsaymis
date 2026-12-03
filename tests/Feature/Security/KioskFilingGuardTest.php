<?php

namespace Tests\Feature\Security;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The kiosks stay public (users are minors); these only stop blank and repeated filings. */
class KioskFilingGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addColumnsMissingFromMigrations();
        Mail::fake();
        DB::table('students')->insert(['lastname' => 'Cruz', 'firstname' => 'Ana', 'pisaysystemid' => '13-2026-001']);
    }

    /** The live consultations table has these; no migration in this schema creates them. */
    private function addColumnsMissingFromMigrations(): void
    {
        $columns = ['requestor_id' => 'unsignedBigInteger', 'requestor_type' => 'string', 'student_id' => 'integer',
            'consultation_type' => 'string', 'schedule_id' => 'unsignedBigInteger', 'scheduled_at' => 'timestamp'];
        $missing = array_filter($columns, fn ($name) => ! Schema::hasColumn('consultations', $name), ARRAY_FILTER_USE_KEY);
        if ($missing === []) {
            return;
        }
        DB::commit();
        Schema::table('consultations', function (Blueprint $table) use ($missing) {
            foreach ($missing as $name => $type) {
                $table->{$type}($name)->nullable();
            }
        });
        DB::beginTransaction();
    }

    private function clinic(array $over = [])
    {
        return $this->post('/clinic/kiosk', $over + ['pisay' => '13-2026-001', 'consultation_type' => 'walk-in', 'concern' => 'Headache']);
    }

    private function guidance()
    {
        return $this->post('/guidance/kiosk', ['pisay' => '13-2026-001', 'concerns' => ['Academic'], 'date_time_preferred' => now()->addDay()->toDateTimeString()]);
    }

    public function test_the_clinic_kiosk_needs_a_student_id(): void
    {
        $this->clinic(['pisay' => ''])->assertSessionHasErrors('pisay');
        $this->assertSame(0, DB::table('consultations')->count());
    }

    public function test_a_second_clinic_filing_within_five_minutes_is_refused(): void
    {
        $this->clinic()->assertSessionHasNoErrors();
        $this->clinic()->assertSessionHasErrors('pisay');
        $this->assertSame(1, DB::table('consultations')->count());
    }

    public function test_the_same_student_can_file_at_the_clinic_again_later(): void
    {
        $this->clinic()->assertSessionHasNoErrors();
        $this->travel(6)->minutes();
        $this->clinic()->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('consultations')->count());
    }

    public function test_a_second_guidance_filing_within_five_minutes_is_refused(): void
    {
        $this->guidance()->assertSessionHasNoErrors();
        $this->guidance()->assertSessionHasErrors('pisay');
        $this->assertSame(1, DB::table('guidance_consultations')->count());
        $this->travel(6)->minutes();
        $this->guidance()->assertSessionHasNoErrors();
    }
}
