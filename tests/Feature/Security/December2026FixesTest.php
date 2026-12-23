<?php

namespace Tests\Feature\Security;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityParticipant;
use App\Models\ICTEquipment;
use App\Models\ITJobRequest;
use App\Models\User;
use App\Models\WorkRequest;
use App\Services\DigitalSignatureService;
use App\Support\EvaluationLink;
use App\Support\IssuanceHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Regression tests for the December 2026 security assessment. */
class December2026FixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('s3');
    }

    // ── Public verification pages ────────────────────────────────────────────

    public function test_public_verify_pages_show_no_signature_image_or_badge_number(): void
    {
        $key = 'signatures/user_x.png';
        Storage::disk('s3')->put($key, 'SIGNATURE-IMAGE-BYTES');
        $signer = User::factory()->create(['name' => 'Ana Signer', 'badge_id' => '987654', 'electronic_signature' => $key]);
        $work = WorkRequest::create(['issue' => 'Leak', 'description' => 'x', 'priority' => 'Low', 'status' => 'Pending', 'requester_id' => $signer->id]);
        request()->attributes->set('signature.verified.'.$signer->id, true);
        $sig = app(DigitalSignatureService::class)->sign($signer, WorkRequest::class, $work->id, 'Work Request', 'content', ['stage' => 'submission']);
        $image = base64_encode('SIGNATURE-IMAGE-BYTES');

        $page = $this->get(route('document.verify.doc', ['type' => 'work-request', 'id' => $work->id]))->assertOk();
        $page->assertSee('Ana Signer')->assertDontSee($image, false)->assertDontSee('987654');

        $token = $this->get(route('document.verify', $sig->verification_token))->assertOk();
        $token->assertInertia(fn ($p) => $p->where('valid', true)->where('record.signer.name', 'Ana Signer')->where('signerSignatureUri', null)->where('signatures.0.image', null));
        $token->assertDontSee($image, false)->assertDontSee('987654');
    }

    public function test_every_public_verify_page_is_rate_limited(): void
    {
        foreach (['document.verify', 'document.verify.doc', 'itjr.verify', 'issuances.verify', 'issuances.verify.document', 'coa.verify'] as $name) {
            $this->assertContains('throttle:30,1', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    // ── Pages open to every employee ─────────────────────────────────────────

    public function test_the_equipment_page_sends_only_the_owners_name(): void
    {
        $owner = User::factory()->create(['email' => 'owner.private@crc.pshs.edu.ph']);
        $equipment = ICTEquipment::create(['category' => 'Laptop', 'description' => 'x', 'owner_id' => $owner->id, 'status' => 'Serviceable']);

        $this->actingAs(User::factory()->create())->get("/equipment/{$equipment->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('equipment.owner', ['id' => $owner->id, 'name' => $owner->name]));
    }

    // ── Approval links ───────────────────────────────────────────────────────

    public function test_every_emailed_approval_link_that_acts_is_limited_to_its_approver(): void
    {
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('signed', $middleware, true) || ! array_intersect(['chief', 'gsu', 'fad', 'ocd'], $route->parameterNames())
                || str_contains($route->getActionName(), 'EmailApprovalLinkController')) {
                continue;
            }
            $this->assertContains('link-recipient', $middleware, $route->uri());
            $this->assertContains('auth', $middleware, $route->uri());
            $checked++;
        }
        $this->assertGreaterThanOrEqual(39, $checked);
    }

    public function test_a_forwarded_decline_link_is_refused_and_changes_nothing(): void
    {
        [$chief, $stranger, $requester] = User::factory()->count(3)->create();
        $work = WorkRequest::create(['issue' => 'Leak', 'description' => 'x', 'priority' => 'Low', 'status' => 'Pending', 'requester_id' => $requester->id]);
        $params = ['workRequest' => $work->id, 'chief' => $chief->id];

        $this->actingAs($stranger)->get(URL::signedRoute('work-requests.decline', $params))->assertForbidden();
        $this->actingAs($stranger)->post(URL::signedRoute('work-requests.decline.submit', $params), ['reason' => 'No'])->assertForbidden();
        $this->assertSame('Pending', $work->fresh()->status);
    }

    // ── IT job request decline link ──────────────────────────────────────────

    /** @dataProvider itDeclineStages */
    public function test_an_approver_can_decline_an_it_request_from_the_email(string $stage, string $param, string $pending, string $rejected): void
    {
        [$approver, $stranger, $requester] = User::factory()->count(3)->create();
        $request = ITJobRequest::create([
            'itjr_no' => '2026-12-0001', 'user_id' => $requester->id, 'category' => 'Repair', 'title' => 'x', 'description' => 'x',
            'status' => $pending, 'divisionchief_id' => $approver->id,
        ]);
        $link = URL::signedRoute("it-job-requests.{$stage}.decline", ['jobRequest' => $request->id, $param => $approver->id]);

        $this->get($link)->assertRedirect(); // signed out: sign in first
        $this->actingAs($stranger)->get($link)->assertForbidden();

        $html = $this->actingAs($approver)->get($link)->assertOk()->getContent();
        preg_match('/<form method="POST" action="([^"]+)"/', $html, $m);
        $action = html_entity_decode($m[1]);
        $this->actingAs($stranger)->post($action, ['reason' => 'No budget'])->assertForbidden();

        $this->actingAs($approver)->post($action, ['reason' => 'No budget'])->assertOk();
        $this->assertSame($rejected, $request->fresh()->status);
        $this->assertDatabaseHas('itjr_tracking_logs', ['it_job_request_id' => $request->id, 'remarks' => 'No budget', 'updated_by' => $approver->id]);

        // The same link must not reject the request again once it has moved on.
        $request->update(['status' => 'Request Completed']);
        $this->actingAs($approver)->post($action, ['reason' => 'Too late'])->assertOk();
        $this->assertSame('Request Completed', $request->fresh()->status);
    }

    public static function itDeclineStages(): array
    {
        return [
            'division chief' => ['dc', 'chief', 'Pending Division Chief Approval', 'Rejected by Division Chief'],
            'campus director' => ['ocd', 'ocd', 'Pending OCD Approval', 'Rejected by OCD'],
        ];
    }

    // ── Evaluation links ─────────────────────────────────────────────────────

    public function test_an_evaluation_link_cannot_be_worked_out_from_ids(): void
    {
        [$owner, $attendee] = User::factory()->count(2)->create();
        $activity = Activity::create(['title' => 'A', 'user_id' => $owner->id, 'start_date' => now(), 'end_date' => now(), 'activity_type' => Activity::TYPE_IN_HOUSE]);
        ActivityParticipant::create(['activity_id' => $activity->id, 'participant_id' => $attendee->id, 'participant_type' => 'employee', 'attended' => 'yes']);

        $this->get(route('ams.activities.evaluate.show', [$activity, md5($attendee->id.'-'.$activity->id)]))->assertDontSee($attendee->name);
        $this->get(EvaluationLink::url($activity->id, 'student', $attendee->id))->assertDontSee($attendee->name);
        $this->get(EvaluationLink::url($activity->id, 'employee', $attendee->id))->assertOk()->assertSee($attendee->name);
    }

    // ── Issuance text and old pages ──────────────────────────────────────────

    public function test_issuance_text_keeps_formatting_but_nothing_that_loads_a_url(): void
    {
        $html = IssuanceHtml::clean('<h2 style="text-align: center">T</h2><p><strong>b</strong> <mark style="background-color: #ff0">m</mark></p>'
            .'<table><tbody><tr><td colspan="2"><p>c</p></td></tr></tbody></table>'
            .'<img src="http://10.0.0.1/a"><link rel="stylesheet" href="http://10.0.0.1/b"><style>p{background:url(http://10.0.0.1/c)}</style>'
            .'<p style="background-image:url(http://10.0.0.1/d)">x</p><script>1</script>');

        $this->assertStringNotContainsString('10.0.0.1', $html);
        $this->assertStringNotContainsString('<script', $html);
        foreach (['text-align:center', '<strong>b</strong>', 'background-color:#ff0', 'colspan="2"'] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
    }

    public function test_the_retired_pages_are_gone(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['/activities', '/human-resource/attendance', '/job-requests/create'] as $uri) {
            $this->assertContains($this->get($uri)->status(), [404, 405], $uri); // 405: only the DELETE route shares the path
        }
    }
}
