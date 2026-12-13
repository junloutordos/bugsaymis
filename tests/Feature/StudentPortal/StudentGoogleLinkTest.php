<?php

namespace Tests\Feature\StudentPortal;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentGoogleLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_link_succeeds_when_pisay_id_matches_students_own_email(): void
    {
        $studentId = $this->student('13-2023-064', 'alirio2029@crc.pshs.edu.ph');

        $this->withSession(['student_portal_google_email' => 'alirio2029@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2023-064'])
            ->assertRedirect(route('student-portal.dashboard'));

        $this->assertDatabaseHas('student_google_links', [
            'google_email'  => 'alirio2029@crc.pshs.edu.ph',
            'pisaysystemID' => '13-2023-064',
        ]);
    }

    public function test_link_rejected_when_pisay_id_belongs_to_a_different_students_email(): void
    {
        $this->student('13-2023-064', 'alirio2029@crc.pshs.edu.ph');
        $this->student('13-2023-065', 'rmanugas2029@crc.pshs.edu.ph');

        $this->withSession(['student_portal_google_email' => 'alirio2029@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2023-065'])
            ->assertSessionHasErrors('pisaysystemID');

        $this->assertDatabaseMissing('student_google_links', [
            'google_email' => 'alirio2029@crc.pshs.edu.ph',
        ]);
    }

    public function test_link_backfills_blank_student_email_on_success(): void
    {
        $studentId = $this->student('13-2023-066', null, 'Montero', 'Luis');

        $this->withSession(['student_portal_google_email' => 'lmontero2029@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2023-066'])
            ->assertRedirect(route('student-portal.dashboard'));

        $this->assertDatabaseHas('students', [
            'id'            => $studentId,
            'student_email' => 'lmontero2029@crc.pshs.edu.ph',
        ]);
    }

    public function test_blank_email_record_cannot_be_claimed_by_an_unrelated_google_account(): void
    {
        $this->student('13-2026-116', null, 'Urquiza', 'Katyusha Alsace Lorraine');

        $this->withSession(['student_portal_google_email' => 'acastilla2032@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-116'])
            ->assertSessionHasErrors('pisaysystemID');

        $this->assertDatabaseMissing('student_google_links', ['google_email' => 'acastilla2032@crc.pshs.edu.ph']);
        $this->assertDatabaseHas('students', ['pisaysystemID' => '13-2026-116', 'student_email' => null]);
    }

    public function test_blank_email_record_accepts_matching_school_email_with_multiword_and_accented_names(): void
    {
        $this->student('13-2026-200', null, 'Dela Cruz', 'Juan');
        $this->student('13-2026-201', null, 'Cañedo', 'Jose');

        $this->withSession(['student_portal_google_email' => 'jdelacruz2032@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-200'])
            ->assertRedirect(route('student-portal.dashboard'));

        $this->withSession(['student_portal_google_email' => 'jcanedo2032@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-201'])
            ->assertRedirect(route('student-portal.dashboard'));
    }

    public function test_google_account_is_locked_out_after_five_wrong_pisay_ids(): void
    {
        $this->student('13-2026-300', 'someone2032@crc.pshs.edu.ph', 'Someone', 'Sam');
        $session = ['student_portal_google_email' => 'guesser2032@crc.pshs.edu.ph'];

        for ($i = 0; $i < 5; $i++) {
            $this->withSession($session)->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-3'.$i.'9'])
                ->assertSessionHasErrors('pisaysystemID');
        }

        // Even the guesser's own correct ID is refused while locked out.
        $this->student('13-2026-301', 'guesser2032@crc.pshs.edu.ph', 'Guesser', 'Gina');
        $this->withSession($session)->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-301'])
            ->assertSessionHasErrors('pisaysystemID');
        $this->assertDatabaseMissing('student_google_links', ['google_email' => 'guesser2032@crc.pshs.edu.ph']);
    }

    public function test_session_ends_when_its_google_link_no_longer_points_at_the_session_student(): void
    {
        $this->student('13-2026-116', null, 'Urquiza', 'Katyusha');
        DB::table('student_google_links')->insert(['google_email' => 'acastilla2032@crc.pshs.edu.ph', 'pisaysystemID' => '13-2026-031', 'linked_at' => now()]);

        $this->withSession(['student_pisaysystemID' => '13-2026-116', 'student_google_email' => 'acastilla2032@crc.pshs.edu.ph'])
            ->get(route('student-portal.dashboard'))
            ->assertRedirect(route('student-portal.login'));

        $this->assertNull(session('student_pisaysystemID'));
    }

    public function test_email_on_the_record_replaces_a_link_held_by_another_account(): void
    {
        $studentId = $this->student('13-2026-400', 'jcanedo2032@crc.pshs.edu.ph', 'Cañedo', 'Javi');
        DB::table('student_google_links')->insert(['google_email' => 'jcaedo2032@crc.pshs.edu.ph', 'pisaysystemID' => '13-2026-400', 'linked_at' => now()]);
        \App\Models\Student::find($studentId)->createToken('old phone');

        $this->withSession(['student_portal_google_email' => 'jcanedo2032@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-400'])
            ->assertRedirect(route('student-portal.dashboard'));

        $this->assertDatabaseHas('student_google_links', ['google_email' => 'jcanedo2032@crc.pshs.edu.ph', 'pisaysystemID' => '13-2026-400']);
        $this->assertDatabaseMissing('student_google_links', ['google_email' => 'jcaedo2032@crc.pshs.edu.ph']);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $studentId, 'name' => 'old phone']);
    }

    public function test_a_lookalike_account_cannot_take_over_a_link_when_no_email_is_on_record(): void
    {
        $this->student('13-2026-401', null, 'Montero', 'Luis');
        DB::table('student_google_links')->insert(['google_email' => 'lmontero2029@crc.pshs.edu.ph', 'pisaysystemID' => '13-2026-401', 'linked_at' => now()]);

        $this->withSession(['student_portal_google_email' => 'lmontero2030@crc.pshs.edu.ph'])
            ->post(route('student-portal.link.submit'), ['pisaysystemID' => '13-2026-401'])
            ->assertSessionHasErrors('pisaysystemID');

        $this->assertDatabaseHas('student_google_links', ['google_email' => 'lmontero2029@crc.pshs.edu.ph']);
    }

    private function student(string $pisaysystemID, ?string $studentEmail, string $lastname = 'Dela Cruz', string $firstname = 'Juan'): int
    {
        return DB::table('students')->insertGetId([
            'lastname'      => $lastname,
            'firstname'     => $firstname,
            'batch'         => '2029',
            'pisaysystemID' => $pisaysystemID,
            'student_email' => $studentEmail,
            'status'        => 'Enrolled',
        ]);
    }
}
