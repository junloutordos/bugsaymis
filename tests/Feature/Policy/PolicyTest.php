<?php

namespace Tests\Feature\Policy;

use App\Models\Policy\PolicyDocument;
use App\Models\Policy\PolicyVersion;
use App\Models\Student;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use App\Services\Policy\PolicyPublisher;
use App\Services\Policy\PolicyService;
use App\Services\Policy\PolicySubject;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\StudentSignature\Concerns\MakesStudentSignatureFixtures;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

class PolicyTest extends TestCase
{
    use CreatesMeetingUsers, MakesStudentSignatureFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['opentelemetry.user_context' => false]);
        Mail::fake();
        Carbon::setTestNow('2026-12-15 09:00:00');
    }

    private function admin(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    private function employee(): User
    {
        return User::factory()->create(['account_type' => 'employee']);
    }

    private function publish(string $key, ?string $requiredFrom = '2026-12-15', bool $again = true, ?string $body = null): PolicyVersion
    {
        $document = PolicyDocument::where('key', $key)->firstOrFail();
        $document->update(['draft_body' => $body ?? ($key === 'optional_consents'
            ? "Optional.\n\n- (publicity) Publicity.\n- (alumni|student) Alumni.\n"
            : "## {$key}\n\nText ".uniqid())]);

        return app(PolicyPublisher::class)->publish($document, $this->admin(), $again, $requiredFrom);
    }

    private function publishBoth(string $requiredFrom = '2026-12-15'): array
    {
        return [$this->publish('privacy_notice', $requiredFrom)->id, $this->publish('terms_of_use', $requiredFrom)->id];
    }

    private function student(string $birthday): Student
    {
        $student = $this->makeSigStudent();
        \DB::table('students')->where('id', $student->id)->update(['birthday' => $birthday, 'status' => 'Enrolled']);

        return $student->fresh();
    }

    private function asStudent(Student $student, array $extra = [])
    {
        return $this->withSession(['student_pisaysystemID' => $student->pisaysystemID] + $extra);
    }

    public function test_the_drafts_are_loaded_but_nothing_is_asked_until_published(): void
    {
        $this->assertSame(4, PolicyDocument::count());
        $this->assertSame(0, PolicyVersion::count());

        $this->actingAs($this->employee())->get(route('privacy.index'))->assertOk();
        $this->actingAs($this->employee())->get('/profile')->assertOk();
        $this->get(route('policies.terms'))->assertNotFound();
    }

    public function test_publishing_is_refused_while_blanks_remain(): void
    {
        $document = PolicyDocument::where('key', 'privacy_notice')->first();

        try {
            app(PolicyPublisher::class)->publish($document, $this->admin(), true, '2026-12-20');
            $this->fail('Published a draft with blanks.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('blank', $e->errors()['publish'][0]);
        }
        $this->assertSame(0, PolicyVersion::count());
    }

    public function test_a_required_policy_blocks_pages_and_posts_until_accepted(): void
    {
        $ids = $this->publishBoth();
        $user = $this->employee();

        $this->actingAs($user)->get('/profile')->assertRedirect(route('policies.review'));
        $this->actingAs($user)->patch('/profile', ['name' => 'X'])->assertRedirect(route('policies.review'));
        $this->actingAs($user)->getJson('/profile')->assertStatus(403)->assertJson(['policy_required' => true]);

        $page = $this->actingAs($user)->get(route('policies.review'))->assertOk()->viewData('page');
        $this->assertSame('Policies/Review', $page['component']);
        $this->assertTrue($page['props']['mandatory']);
        $this->assertSame(['privacy_notice', 'terms_of_use'], array_column($page['props']['documents'], 'key'));

        $this->actingAs($user)->post(route('policies.accept'), ['version_ids' => $ids, 'read' => true, 'agree' => false])
            ->assertSessionHasErrors('agree');
        $this->assertDatabaseCount('policy_acceptances', 0);

        $this->actingAs($user)->post(route('policies.accept'), ['version_ids' => $ids, 'read' => true, 'agree' => true])
            ->assertRedirect(url('/profile'));
        $this->assertDatabaseCount('policy_acceptances', 2);
        $this->actingAs($user)->get('/profile')->assertOk();
    }

    public function test_emergency_sign_out_and_reading_stay_open_while_blocked(): void
    {
        $this->publishBoth();
        $user = $this->employee();

        $this->actingAs($user)->getJson(route('sos.emergency-status'))->assertOk();
        $this->actingAs($user)->get(route('privacy.public'))->assertOk();
        $this->actingAs($user)->get(route('policies.terms'))->assertOk();
        $this->actingAs($user)->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_public_pages_and_background_refreshes_are_left_alone(): void
    {
        $this->publishBoth('2026-12-30');
        $user = $this->employee();

        // Without the matching version Inertia reloads the page itself, before the gate is reached.
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request())];

        $this->actingAs($user)->get('/profile', $inertia + ['X-Inertia-Partial-Data' => 'auth', 'X-Inertia-Partial-Component' => 'Profile/Edit'])->assertOk();
        $full = $this->actingAs($user)->get('/profile', $inertia)->assertStatus(409);
        $this->assertSame(route('policies.review'), $full->headers->get('X-Inertia-Location'));
        $this->actingAs($user)->get('/profile', ['Sec-Fetch-Dest' => 'empty'])->assertOk();

        Carbon::setTestNow('2026-12-30 08:00:00');
        $this->actingAs($user)->get(route('developer'))->assertOk();
        $this->actingAs($user)->get(route('account-deletion.public'))->assertOk();
    }

    public function test_before_the_required_date_it_can_be_postponed_and_never_stops_a_save(): void
    {
        $this->publishBoth('2026-12-30');
        $user = $this->employee();

        $this->actingAs($user)->patch('/profile', ['name' => 'Saved Name', 'email' => $user->email])
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->get('/profile')->assertRedirect(route('policies.review'));
        $this->actingAs($user)->post(route('policies.later'))->assertRedirect(url('/profile'));
        $this->actingAs($user)->get('/profile')->assertOk();

        Carbon::setTestNow('2026-12-30 08:00:00');
        $this->actingAs($user)->get('/profile')->assertRedirect(route('policies.review'));
        $this->actingAs($user)->post(route('policies.later'))->assertForbidden();
    }

    public function test_a_minor_edit_does_not_ask_again_but_a_significant_one_does(): void
    {
        $user = $this->employee();
        $service = app(PolicyService::class);
        $subject = PolicySubject::employee($user->id);
        $service->accept($subject, $this->publishBoth(), null, null);

        $this->publish('terms_of_use', null, false);
        $this->assertSame([], $service->pending($subject));

        $v3 = $this->publish('terms_of_use', '2026-12-31', true);
        $this->assertSame(['terms_of_use'], array_keys($service->pending($subject)));
        $this->assertSame($v3->id, $service->pending($subject)['terms_of_use']['version_id']);
        $this->assertFalse($service->isMandatory($service->pending($subject)));

        // Someone who never agreed gets no new grace period.
        $this->assertTrue($service->isMandatory($service->pending(PolicySubject::employee($this->employee()->id))));
    }

    public function test_accepting_a_superseded_version_is_refused(): void
    {
        $ids = $this->publishBoth();
        $this->publish('terms_of_use');

        $this->actingAs($this->employee())->post(route('policies.accept'), ['version_ids' => $ids, 'read' => true, 'agree' => true])
            ->assertSessionHasErrors('version_ids');
        $this->assertDatabaseCount('policy_acceptances', 0);
    }

    public function test_optional_choices_default_to_no_and_can_be_changed_with_history(): void
    {
        $ids = $this->publishBoth();
        $this->publish('optional_consents', null);
        $user = $this->employee();

        $page = $this->actingAs($user)->get(route('policies.review'))->viewData('page');
        // The student-only choice is not offered to an employee, and nothing is pre-ticked.
        $this->assertSame(['publicity'], array_column($page['props']['choices']['items'], 'purpose'));
        $this->assertFalse($page['props']['choices']['items'][0]['granted']);

        $this->actingAs($user)->post(route('policies.accept'), ['version_ids' => $ids, 'read' => true, 'agree' => true]);
        $this->assertDatabaseHas('policy_consents', ['purpose' => 'publicity', 'granted' => 0]);

        $this->actingAs($user)->post(route('policies.choices.save'), ['choices' => ['publicity' => true, 'alumni' => true]]);
        $this->assertSame(['publicity' => true], app(PolicyService::class)->currentConsents(PolicySubject::employee($user->id)));
        $this->assertDatabaseCount('policy_consents', 2);
    }

    public function test_a_minor_gets_the_student_notice_and_no_optional_choices(): void
    {
        $this->publishBoth();
        $this->publish('student_notice');
        $this->publish('optional_consents', null);
        $minor = $this->student('2012-03-01');

        $this->asStudent($minor)->get(route('student-portal.dashboard'))->assertRedirect(route('student-portal.policies.review'));
        $page = $this->asStudent($minor)->get(route('student-portal.policies.review'))->assertOk()->viewData('page');

        $this->assertSame(['student_notice', 'terms_of_use'], array_column($page['props']['documents'], 'key'));
        $this->assertSame([], $page['props']['choices']['items']);

        $this->asStudent($minor)->post(route('student-portal.policies.accept'), [
            'version_ids' => array_column($page['props']['documents'], 'version_id'),
            'read' => true, 'agree' => true, 'choices' => ['publicity' => true],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('policy_acceptances', ['subject_type' => 'student', 'subject_key' => $minor->pisaysystemID]);
        $this->assertDatabaseCount('policy_consents', 0);
    }

    public function test_an_adult_student_gets_the_full_notice_and_unknown_age_counts_as_minor(): void
    {
        $this->publishBoth();
        $this->publish('student_notice');
        $service = app(PolicyService::class);

        $adult = $this->student('2007-04-08');
        $this->assertSame(['privacy_notice', 'terms_of_use'], $service->documentsFor(PolicySubject::student($adult->pisaysystemID)));
        $this->assertTrue(PolicySubject::minorFromBirthday(null));
        $this->assertTrue(PolicySubject::minorFromBirthday('04/08/2007'));
        $this->assertTrue(PolicySubject::minorFromBirthday('0000-00-00'));
    }

    public function test_someone_viewing_as_a_person_is_neither_blocked_nor_able_to_agree_for_them(): void
    {
        $ids = $this->publishBoth();
        $student = $this->student('2007-04-08');
        $session = [ImpersonationService::KEY_STUDENT_IMPERSONATOR => $this->admin()->id];

        $this->asStudent($student, $session)->post(route('student-portal.policies.accept'), [
            'version_ids' => $ids, 'read' => true, 'agree' => true,
        ])->assertForbidden();
        $this->assertDatabaseCount('policy_acceptances', 0);
    }

    public function test_admin_pages_need_the_permission(): void
    {
        $this->actingAs($this->employee())->get(route('admin.policies.index'))->assertForbidden();

        $admin = $this->userWithPermissions(['policies.manage'], ['account_type' => 'employee']);
        $this->actingAs($admin)->get(route('admin.policies.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.policies.edit', 'privacy_notice'))->assertOk();
        $this->actingAs($admin)->put(route('admin.policies.update', 'privacy_notice'), ['title' => 'T', 'draft_body' => '<script>x</script> [[todo]]'])
            ->assertSessionHasNoErrors();
        $preview = $this->actingAs($admin)->postJson(route('admin.policies.preview'), ['draft_body' => '<script>x</script> [[todo]]'])->json();
        $this->assertStringNotContainsString('<script>', $preview['html']);
        $this->assertSame(['todo'], $preview['blanks']);

        $this->actingAs($admin)->post(route('admin.policies.publish', 'terms_of_use'), ['requires_reacceptance' => true, 'required_from' => '2026-12-01'])
            ->assertSessionHasErrors('required_from');
    }

    public function test_the_agreement_list_and_export_show_who_has_not_answered(): void
    {
        $admin = $this->userWithPermissions(['policies.manage'], ['account_type' => 'employee']);
        $ids = $this->publishBoth('2026-12-30');
        $done = User::factory()->create(['account_type' => 'employee', 'name' => '=Formula Person']);
        app(PolicyService::class)->accept(PolicySubject::employee($done->id), $ids, null, null);

        $page = $this->actingAs($admin)->withSession(['policies.ok' => 'employee:'.$admin->id.'@'.app(PolicyService::class)->stamp()])
            ->get(route('admin.policies.compliance', ['status' => 'done']))->assertOk()->viewData('page');
        $this->assertSame(1, $page['props']['totals']['done']);
        $this->assertSame('=Formula Person', $page['props']['people']['data'][0]['name']);

        $csv = $this->actingAs($admin)->withSession(['policies.ok' => 'employee:'.$admin->id.'@'.app(PolicyService::class)->stamp()])
            ->get(route('admin.policies.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=Formula Person", $csv);
    }

    private function officer(): User
    {
        return $this->userWithPermissions(['policies.manage'], ['account_type' => 'employee']);
    }

    /** Skips the agreement screen for the officer, who has accepted nothing in these tests. */
    private function asOfficer(User $officer)
    {
        return $this->actingAs($officer)->withSession(['policies.ok' => 'employee:'.$officer->id.'@'.app(PolicyService::class)->stamp()]);
    }

    public function test_the_required_date_can_be_moved_for_everyone_still_to_answer(): void
    {
        $service = app(PolicyService::class);
        $returning = PolicySubject::employee($this->employee()->id);
        $service->accept($returning, [$this->publish('terms_of_use')->id], null, null);
        $this->publish('terms_of_use', '2026-12-15');
        $never = $this->employee();
        $this->actingAs($never)->get('/profile')->assertRedirect(route('policies.review'));
        $text = PolicyVersion::orderBy('id')->pluck('body')->all();

        $officer = $this->officer();
        $this->asOfficer($officer)->post(route('admin.policies.reschedule', 'terms_of_use'), ['required_from' => '2027-01-10'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($service->isMandatory($service->pending($returning)));
        $this->assertFalse($service->isMandatory($service->pending(PolicySubject::employee($never->id))));
        $this->actingAs($never)->patch('/profile', ['name' => 'Saved', 'email' => $never->email])->assertSessionHasNoErrors();
        $this->assertSame($text, PolicyVersion::orderBy('id')->pluck('body')->all());
        $this->assertDatabaseCount('policy_acceptances', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'policy.rescheduled', 'user_id' => $officer->id]);
    }

    public function test_a_new_date_is_refused_in_the_past_or_when_there_is_nothing_to_date(): void
    {
        $officer = $this->officer();
        $this->asOfficer($officer)->post(route('admin.policies.reschedule', 'terms_of_use'), ['required_from' => '2027-01-10'])
            ->assertSessionHasErrors('required_from');

        $this->publish('terms_of_use');
        $this->publish('optional_consents', null);

        $this->asOfficer($officer)->post(route('admin.policies.reschedule', 'terms_of_use'), ['required_from' => '2026-12-01'])
            ->assertSessionHasErrors('required_from');
        $this->asOfficer($officer)->post(route('admin.policies.reschedule', 'optional_consents'), ['required_from' => '2027-01-10'])
            ->assertSessionHasErrors('required_from');
    }

    public function test_a_withdrawn_document_is_no_longer_asked_or_shown_and_records_stay(): void
    {
        $ids = $this->publishBoth();
        app(PolicyService::class)->accept(PolicySubject::employee($this->employee()->id), $ids, null, null);
        $blocked = $this->employee();
        $officer = $this->officer();

        $this->asOfficer($officer)->post(route('admin.policies.withdraw', 'terms_of_use'))->assertSessionHasNoErrors();
        $this->get(route('policies.terms'))->assertNotFound();
        $this->assertSame(['privacy_notice'], array_keys(app(PolicyService::class)->pending(PolicySubject::employee($blocked->id))));

        $this->asOfficer($officer)->post(route('admin.policies.withdraw', 'privacy_notice'))->assertSessionHasNoErrors();
        $this->actingAs($blocked)->get('/profile')->assertOk();

        $this->assertSame(2, PolicyVersion::count());
        $this->assertSame(2, PolicyVersion::whereNotNull('withdrawn_at')->where('withdrawn_by', $officer->id)->count());
        $this->assertDatabaseCount('policy_acceptances', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'policy.withdrawn', 'user_id' => $officer->id]);

        $page = $this->asOfficer($officer)->get(route('admin.policies.edit', 'terms_of_use'))->assertOk()->viewData('page');
        $this->assertNull($page['props']['effective']);
        $this->assertNotNull($page['props']['versions'][0]['withdrawn_at']);

        $this->asOfficer($officer)->post(route('admin.policies.withdraw', 'terms_of_use'))->assertSessionHasErrors('withdraw');
    }

    public function test_publishing_after_a_withdrawal_starts_again_with_the_new_date(): void
    {
        $body = "## Terms\n\nSame text.";
        $first = $this->publish('terms_of_use', '2026-12-15', true, $body);
        $accepted = PolicySubject::employee($this->employee()->id);
        $service = app(PolicyService::class);
        $service->accept($accepted, [$first->id], null, null);
        $this->asOfficer($this->officer())->post(route('admin.policies.withdraw', 'terms_of_use'));

        // The same text may be published again; "no need to accept again" cannot apply with nothing in effect.
        $second = $this->publish('terms_of_use', '2027-01-05', false, $body);

        $this->assertSame(2, $second->version);
        $this->assertTrue($second->requires_reacceptance);
        $never = PolicySubject::employee($this->employee()->id);
        $this->assertSame('2027-01-05', $service->pending($never)['terms_of_use']['required_from']);
        $this->assertSame('2027-01-05', $service->pending($accepted)['terms_of_use']['required_from']);
    }

    public function test_changing_what_is_published_needs_the_permission(): void
    {
        $this->publish('terms_of_use', '2026-12-30');
        $user = $this->employee();

        $this->actingAs($user)->post(route('admin.policies.reschedule', 'terms_of_use'), ['required_from' => '2027-01-10'])->assertForbidden();
        $this->actingAs($user)->post(route('admin.policies.withdraw', 'terms_of_use'))->assertForbidden();
        $this->assertNull(PolicyVersion::first()->withdrawn_at);
    }
}
