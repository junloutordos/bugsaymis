<?php

namespace Tests\Feature\IPCRV2;

use App\Mail\IpcrV2StatusMail;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpcrV2StatusMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_renders_with_status_and_remarks(): void
    {
        $employee = User::factory()->create(['name' => 'Jane Faculty']);
        $recipient = User::factory()->create(['name' => 'John Chief']);
        $period = IPCRRatingPeriod::create(['label' => 'SY 2026-2027', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create(['user_id' => $employee->id, 'rating_period_id' => $period->id]);
        $record->load('user', 'period');

        $mail = new IpcrV2StatusMail($record, $recipient, 'For Review', 'Please review promptly.');
        $rendered = $mail->render();

        $this->assertStringContainsString('John Chief', $rendered);
        $this->assertStringContainsString('For Review', $rendered);
        $this->assertStringContainsString('Please review promptly.', $rendered);
    }

    private function approvedByPmt(?User $owner = null): array
    {
        \Illuminate\Support\Facades\Mail::fake();
        $director = User::factory()->create(['name' => 'Campus Director']);
        $director->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'OCD'])->id);
        $employee = $owner ?? User::factory()->create();
        $period = IPCRRatingPeriod::create(['label' => 'x', 'year' => 2026, 'semester' => 1, 'status' => 'open']);
        $record = IpcrV2Record::create([
            'user_id' => $employee->id, 'rating_period_id' => $period->id,
            'status' => \App\Services\IPCRV2\IpcrV2WorkflowService::STATUS_SUBMITTED_PMT,
        ]);

        return [$director, $employee, $record];
    }

    private function approve(IpcrV2Record $record): void
    {
        app(\App\Services\IPCRV2\IpcrV2WorkflowService::class)
            ->transition($record, \App\Services\IPCRV2\IpcrV2WorkflowService::STATUS_PMT_APPROVED);
    }

    public function test_the_campus_director_is_told_when_pmt_approves(): void
    {
        [$director, $employee, $record] = $this->approvedByPmt();

        $this->approve($record);

        foreach ([$director, $employee] as $who) {
            \Illuminate\Support\Facades\Mail::assertQueued(IpcrV2StatusMail::class, fn ($m) => $m->hasTo($who->email));
        }
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $director->id]);
    }

    public function test_a_director_whose_own_ipcr_is_approved_is_mailed_once(): void
    {
        [$director, , $record] = $this->approvedByPmt();
        $record->update(['user_id' => $director->id]);

        $this->approve($record->fresh());

        \Illuminate\Support\Facades\Mail::assertQueued(IpcrV2StatusMail::class, 1);
    }

    public function test_the_directors_mail_asks_for_the_signature_and_the_employees_does_not(): void
    {
        [$director, $employee, $record] = $this->approvedByPmt();
        $record->load('user', 'period');

        $forDirector = (new IpcrV2StatusMail($record, $director, 'Approved by PMT'))->render();
        $forEmployee = (new IpcrV2StatusMail($record, $employee, 'Approved by PMT'))->render();

        $this->assertStringContainsString('waiting for your signature', $forDirector);
        $this->assertStringContainsString(route('pmt-ipcr-v2.show', $record->id), $forDirector);
        $this->assertStringNotContainsString('waiting for your signature', $forEmployee);
    }
}
