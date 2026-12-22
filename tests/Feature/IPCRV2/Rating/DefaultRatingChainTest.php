<?php

namespace Tests\Feature\IPCRV2\Rating;

use App\Models\IPCRV2\IpcrRaterRule;
use App\Services\IPCRV2\Rating\DefaultRatingChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultRatingChainTest extends TestCase
{
    use RatingChainFixtures;
    use RefreshDatabase;

    private const CATEGORIES = [
        'ALA Advisory' => ['ALP-DEBATE'],
        'Coordinatorship' => ['COORD-ALP', 'COORD-SCALE', 'COORD-LeAP', 'COORD-GPTA', 'COORD-ALUMNI', 'COORD-HRG7&8', 'COORD-HRG9&10', 'COORD-G11&12', 'COORD-LMS', 'COORD-SIPAYP', 'COORD-SIPSYP', 'COORD-TLO', 'COORD-DRRM', 'COORD-EXTERNAL'],
        'Student Organization' => ['SG'],
        'Student Conduct Officer' => ['SCO-789'],
        'Academic Unit Head' => ['AUH-RES'],
        'Supervisory' => ['ACIDAA', 'ACIDSA', 'CID-Chief', 'SSD-Chief'],
        'HR Advisory' => ['HRA-G7-A', 'HRA-G8-B', 'HRA-G9-A', 'HRA-G10-C'],
        'HR/Academic Advisory' => ['HAC-G11-A', 'HAC-G12-B'],
        'SCALE Advisory' => ['SCALE-G12-ZARA'],
        'LeAP Advisory' => ['LeAP-G11-MARS'],
        'Research Advisory' => ['RES-G10'],
        'Special Assignment' => ['ASSD', 'ASST-FAD', 'PDC-CHAIR'],
    ];

    private function designations(): void
    {
        foreach (self::CATEGORIES as $category => $codes) {
            foreach ($codes as $code) {
                $this->designation($code, $category);
            }
        }
    }

    /** "rater_type ref" for a rule, with designation ids turned back into codes. */
    private function rule(string $matchType, ?string $key = null): ?string
    {
        $matchId = match ($matchType) {
            'designation' => \App\Models\FacultyLoading\Designation::where('code', $key)->value('id'),
            'designation_category' => \App\Models\FacultyLoading\DesignationCategory::where('name', $key)->value('id'),
            default => 0,
        };
        $rule = IpcrRaterRule::where('match_type', $matchType)->where('match_id', $matchId)->first();
        if (! $rule) {
            return null;
        }
        $ref = $rule->rater_type === 'designation'
            ? \App\Models\FacultyLoading\Designation::find($rule->rater_ref)?->code
            : $rule->rater_ref;

        return trim("{$rule->rater_type} {$ref}") . ($rule->covers_teaching ? ' +teaching' : '');
    }

    public function test_default_rules_follow_the_approved_chain(): void
    {
        $this->designations();
        app(DefaultRatingChain::class)->apply();

        $this->assertSame('designation COORD-ALP', $this->rule('designation_category', 'ALA Advisory'));
        foreach (['COORD-ALP', 'COORD-SCALE', 'COORD-LeAP', 'COORD-GPTA', 'COORD-ALUMNI', 'COORD-HRG7&8', 'SG'] as $code) {
            $this->assertSame('designation ACIDSA', $this->rule('designation', $code), $code);
        }
        foreach (['COORD-LMS', 'COORD-SIPAYP', 'COORD-SIPSYP', 'COORD-TLO'] as $code) {
            $this->assertSame('designation ACIDAA', $this->rule('designation', $code), $code);
        }
        foreach (['COORD-DRRM', 'COORD-EXTERNAL'] as $code) {
            $this->assertSame('campus_director', $this->rule('designation', $code), $code);
        }
        $this->assertSame('campus_director', $this->rule('designation_category', 'Student Conduct Officer'));
        $this->assertSame('designation ACIDAA +teaching', $this->rule('designation_category', 'Academic Unit Head'));
        $this->assertSame('role CID Chief +teaching', $this->rule('designation', 'ACIDAA'));
        $this->assertSame('role CID Chief +teaching', $this->rule('designation', 'ACIDSA'));
        $this->assertSame('campus_director +teaching', $this->rule('designation', 'CID-Chief'));
        $this->assertSame('campus_director +teaching', $this->rule('designation', 'SSD-Chief'));
        foreach (['HRA-G7-A' => 'COORD-HRG7&8', 'HRA-G8-B' => 'COORD-HRG7&8', 'HRA-G9-A' => 'COORD-HRG9&10', 'HRA-G10-C' => 'COORD-HRG9&10', 'HAC-G11-A' => 'COORD-G11&12', 'HAC-G12-B' => 'COORD-G11&12'] as $code => $coordinator) {
            $this->assertSame("designation {$coordinator}", $this->rule('designation', $code), $code);
        }
        $this->assertSame('designation COORD-SCALE', $this->rule('designation_category', 'SCALE Advisory'));
        $this->assertSame('designation COORD-LeAP', $this->rule('designation_category', 'LeAP Advisory'));
        $this->assertSame('designation AUH-RES', $this->rule('designation_category', 'Research Advisory'));
        $this->assertSame('campus_director', $this->rule('designation_category', 'Special Assignment'));
        $this->assertSame('designation SSD-Chief', $this->rule('designation', 'ASSD'));
        $this->assertSame('role FAD Chief', $this->rule('designation', 'ASST-FAD'));
        $this->assertSame('academic_unit_head', $this->rule('teaching'));
        $this->assertSame('designation AUH-RES', $this->rule('research'));
        $this->assertSame('campus_director', $this->rule('committee_chair'));
        $this->assertSame('committee_chair', $this->rule('committee_member'));
    }

    public function test_applying_twice_creates_nothing_new_and_keeps_an_edited_rule(): void
    {
        $this->designations();
        $this->assertGreaterThan(0, app(DefaultRatingChain::class)->apply());

        $categoryId = \App\Models\FacultyLoading\DesignationCategory::where('name', 'ALA Advisory')->value('id');
        IpcrRaterRule::where('match_type', 'designation_category')->where('match_id', $categoryId)
            ->update(['rater_type' => 'campus_director', 'rater_ref' => null]);

        $this->assertSame(0, app(DefaultRatingChain::class)->apply());
        $this->assertSame('campus_director', $this->rule('designation_category', 'ALA Advisory'));
    }

    public function test_a_missing_designation_is_skipped(): void
    {
        $this->designation('ALP-DEBATE', 'ALA Advisory');

        app(DefaultRatingChain::class)->apply();

        $this->assertNull($this->rule('designation_category', 'ALA Advisory'));
        $this->assertSame('academic_unit_head', $this->rule('teaching'));
    }
}
