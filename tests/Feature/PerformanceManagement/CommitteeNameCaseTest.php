<?php

namespace Tests\Feature\PerformanceManagement;

use App\Models\Committee;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\Role;
use App\Models\User;
use App\Support\NameCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommitteeNameCaseTest extends TestCase
{
    use RefreshDatabase;

    public static function names(): array
    {
        return [
            'plain caps' => ['HAZARD ALLOWANCE COMMITTEE', 'Hazard Allowance Committee'],
            'acronym kept' => ['ICT TECHNICAL ASSISTANCE AND SUPPORT COMMITTEE', 'ICT Technical Assistance and Support Committee'],
            'mixed spelling acronym' => ['DEPED ORDER TASK FORCE A', 'DepEd Order Task Force A'],
            'small words and brackets' => ['COMMITTEE ON THE REVIEW OF IPCR (SPMS)', 'Committee on the Review of IPCR (SPMS)'],
            'roman, periods, digits, hyphens' => ['SUB-COMMITTEE II ON T.R. AND K-12 RE-ACCREDITATION', 'Sub-Committee II on T.R. and K-12 Re-Accreditation'],
            'apostrophe and slash' => ["WOMEN'S WELFARE / GAD COMMITTEE", "Women's Welfare / GAD Committee"],
            'first word is never a small word' => ['THE AWARDS COMMITTEE', 'The Awards Committee'],
            'already careful, left alone' => ['Budget and Finance Committee', 'Budget and Finance Committee'],
            'careful with a typo in case, left alone' => ['ICT committee', 'ICT committee'],
            'spacing tidied' => ['  AWARDS   AND   RECOGNITION ', 'Awards and Recognition'],
        ];
    }

    /** @dataProvider names */
    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function test_title_case_rules(string $in, string $out): void
    {
        $this->assertSame($out, NameCase::committee($in));
    }

    public function test_null_stays_null(): void
    {
        $this->assertNull(NameCase::committee(null));
    }

    public function test_the_model_stores_title_case_on_create_and_update(): void
    {
        $c = Committee::create(['name' => 'HAZARD ALLOWANCE COMMITTEE']);
        $this->assertSame('Hazard Allowance Committee', $c->fresh()->name);

        $c->update(['name' => 'ICT SUPPORT COMMITTEE']);
        $this->assertSame('ICT Support Committee', $c->fresh()->name);
    }

    public function test_the_committee_form_saves_the_corrected_names_including_sub_committees(): void
    {
        $sy = SchoolYear::create(['name' => '2026-2027', 'is_current' => true, 'start_date' => '2026-06-01', 'end_date' => '2027-03-31']);
        AcademicTerm::create(['school_year_id' => $sy->id, 'name' => 'Full Term', 'term_type' => 'full_term', 'is_current' => true]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);

        $this->actingAs($admin)->postJson(route('pm-committees.catalog.store'), [
            'name' => 'GRIEVANCE AND APPEALS COMMITTEE',
            'has_subcommittees' => true,
            'sub_committees' => [['name' => 'HR SUB-COMMITTEE', 'member_ids' => []]],
        ])->assertRedirect();

        $main = Committee::where('name', 'Grievance and Appeals Committee')->firstOrFail();
        $this->assertTrue(Committee::where('parent_committee_id', $main->id)->where('name', 'HR Sub-Committee')->exists());
    }

    public function test_the_backfill_dry_run_changes_nothing_and_apply_fixes_only_what_needs_it(): void
    {
        Storage::fake('s3');
        DB::table('committees')->insert([
            ['name' => 'AWARDS AND RECOGNITION COMMITTEE', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Budget and Finance Committee', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('committees:fix-name-case')->assertSuccessful();
        $this->assertSame('AWARDS AND RECOGNITION COMMITTEE', DB::table('committees')->orderBy('id')->value('name'));

        $this->artisan('committees:fix-name-case', ['--apply' => true])->assertSuccessful();
        $this->assertSame(['Awards and Recognition Committee', 'Budget and Finance Committee'], DB::table('committees')->orderBy('id')->pluck('name')->all());

        $files = Storage::disk('s3')->allFiles('backups');
        $this->assertCount(2, $files);
        $apply = collect($files)->first(fn ($f) => str_contains($f, '-apply-'));
        $report = json_decode(Storage::disk('s3')->get($apply), true);
        $this->assertSame('AWARDS AND RECOGNITION COMMITTEE', $report['changes'][0]['before']);
        $this->assertArrayHasKey('RECOGNITION', $report['lowercased_words']);
    }
}
