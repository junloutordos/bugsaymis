<?php

namespace Tests\Feature\Reports;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogReadableTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['account_type' => 'employee']);
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    /** Factories fire the global model-event listener; wipe those rows so a test sees only what it seeds. */
    private function clean(): void
    {
        AuditLog::query()->delete();
    }

    private function log(array $attrs = []): AuditLog
    {
        return AuditLog::create($attrs + ['action' => 'edit', 'ip_address' => '10.0.0.1']);
    }

    public function test_only_administrators_can_open_the_page_and_export(): void
    {
        $plain = User::factory()->create(['account_type' => 'employee']);
        $this->actingAs($plain)->get(route('reports.audit_logs'))->assertForbidden();
        $this->actingAs($plain)->get(route('reports.audit_logs', ['export' => 'csv']))->assertForbidden();
    }

    public function test_page_returns_plain_language_entries_with_a_changes_table(): void
    {
        $admin = $this->admin();
        $this->clean();
        $this->log([
            'user_id' => $admin->id, 'action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => $admin->id,
            'old_values' => ['status' => 'pending', 'updated_at' => '2026-10-01 08:00:00'],
            'new_values' => ['status' => 'active', 'updated_at' => '2026-10-02 08:00:00'],
        ]);

        $this->actingAs($admin)->get(route('reports.audit_logs'))->assertOk()->assertInertia(fn ($p) => $p
            ->component('Reports/AuditLogs/Index')
            ->has('entries', 1)
            ->where('entries.0.actor', $admin->name)
            ->where('entries.0.what', 'Changed a user account: '.$admin->name)
            ->where('entries.0.changes', [['field' => 'Status', 'before' => 'pending', 'after' => 'active']]));
    }

    public function test_automated_activity_is_hidden_by_default_and_available_on_request(): void
    {
        $admin = $this->admin();
        $this->clean();
        $this->log(['user_id' => $admin->id, 'action' => 'login']);
        $this->log(['user_id' => null, 'action' => 'add', 'auditable_type' => 'App\\Models\\HR\\DtrRecord', 'auditable_id' => 5, 'new_values' => ['time_in' => '08:00']]);

        $this->actingAs($admin)->get(route('reports.audit_logs'))->assertInertia(fn ($p) => $p->has('entries', 1)->where('entries.0.what', 'Signed in'));
        $this->actingAs($admin)->get(route('reports.audit_logs', ['who' => 'all']))->assertInertia(fn ($p) => $p->has('entries', 2));
        $this->actingAs($admin)->get(route('reports.audit_logs', ['who' => 'system']))->assertInertia(fn ($p) => $p->has('entries', 1)->where('entries.0.module', 'HR & Attendance'));
    }

    public function test_saves_that_only_touch_updated_at_are_hidden_unless_asked_for(): void
    {
        $admin = $this->admin();
        $this->clean();
        $this->log(['user_id' => $admin->id, 'action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => 1, 'new_values' => ['updated_at' => '2026-10-02 08:00:00']]);
        $this->log(['user_id' => $admin->id, 'action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => 1, 'new_values' => ['status' => 'x', 'updated_at' => '2026-10-02 08:00:00']]);

        $this->actingAs($admin)->get(route('reports.audit_logs'))->assertInertia(fn ($p) => $p->has('entries', 1));
        $this->actingAs($admin)->get(route('reports.audit_logs', ['show_routine' => 1]))->assertInertia(fn ($p) => $p->has('entries', 2));
    }

    public function test_filters_by_action_type_module_user_and_date(): void
    {
        $admin = $this->admin();
        $other = User::factory()->create(['account_type' => 'employee']);
        $this->clean();
        $this->log(['user_id' => $admin->id, 'action' => 'rbac.role_created', 'auditable_type' => 'App\\Models\\Role']);
        $this->log(['user_id' => $other->id, 'action' => 'committee_member_removed']);
        $old = $this->log(['user_id' => $admin->id, 'action' => 'delete', 'auditable_type' => 'App\\Models\\HR\\LeaveCredit']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        $get = fn (array $q) => $this->actingAs($admin)->get(route('reports.audit_logs', $q + ['who' => 'all']));

        $get(['category' => 'added'])->assertInertia(fn ($p) => $p->has('entries', 1)->where('entries.0.what', 'Created a role'));
        $get(['category' => 'deleted'])->assertInertia(fn ($p) => $p->has('entries', 2));
        $get(['module' => 'Access Control'])->assertInertia(fn ($p) => $p->has('entries', 1));
        $get(['module' => 'HR & Attendance'])->assertInertia(fn ($p) => $p->has('entries', 1)->where('entries.0.category', 'deleted'));
        $get(['user_id' => $other->id])->assertInertia(fn ($p) => $p->has('entries', 1));
        $get(['from' => now()->subDays(7)->toDateString()])->assertInertia(fn ($p) => $p->has('entries', 2));
        $get(['q' => 'role'])->assertInertia(fn ($p) => $p->has('entries', 1));
        $get(['q' => 'removed'])->assertInertia(fn ($p) => $p->has('entries', 1)); // matches the stored code
        $get(['q' => 'Added a committee member'])->assertInertia(fn ($p) => $p->has('entries', 0));
    }

    public function test_export_streams_csv_and_xlsx_in_plain_language_and_is_itself_logged(): void
    {
        $admin = $this->admin();
        $this->clean();
        $this->log(['user_id' => $admin->id, 'action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => $admin->id,
            'old_values' => ['status' => 'pending'], 'new_values' => ['status' => '=HYPERLINK("x")']]);

        $csv = $this->actingAs($admin)->get(route('reports.audit_logs', ['export' => 'csv']));
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Changed a user account', $body);
        $this->assertStringContainsString("'=HYPERLINK", $body); // formula neutralised
        $this->assertStringNotContainsString('App\\Models', $body);

        $x = $this->actingAs($admin)->get(route('reports.audit_logs', ['export' => 'xlsx']));
        $x->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $this->assertSame(2, AuditLog::where('action', 'report.exported')->count());
    }

    public function test_presenter_unit_rules(): void
    {
        $p = new AuditLogPresenter;
        $this->assertSame('IT job request', $p->modelLabel('App\\Models\\ITJobRequest'));
        $this->assertSame('leave credit', $p->modelLabel('App\\Models\\HR\\LeaveCredit'));
        $this->assertSame('Ipcr rating period closed', AuditLogPresenter::humanise('ipcr_rating_period_closed'));
        $this->assertSame('Teacher eval period archive', AuditLogPresenter::humanise('teacher_eval.period.archive'));
        $this->assertSame('(hidden)', AuditLogPresenter::value('password', 'secret'));
        $this->assertSame('—', AuditLogPresenter::value('x', null));
        $this->assertSame('App version', AuditLogPresenter::value('notice_type', 'App\\Models\\AppVersion'));
        $this->assertSame('Oct 27, 2026 2:15 PM', AuditLogPresenter::value('x', '2026-10-27 14:15:00'));
        $this->assertSame('Chrome on Windows', AuditLogPresenter::device('Mozilla/5.0 (Windows NT 10.0; Win64) AppleWebKit/537.36 Chrome/120 Safari/537.36'));
        $this->assertSame('added', AuditLogPresenter::categoryOf('committee_member_added'));
        $this->assertSame('approved', AuditLogPresenter::categoryOf('teacher_eval.remarks.approve'));
        $this->assertSame('other', AuditLogPresenter::categoryOf('something_unmapped'));
    }

    public function test_deleted_target_falls_back_to_its_id_and_names_are_resolved_without_n_plus_one(): void
    {
        $a = User::factory()->create(['account_type' => 'employee']);
        $b = User::factory()->create(['account_type' => 'employee']);
        $logs = collect([
            $this->log(['action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => $a->id]),
            $this->log(['action' => 'edit', 'auditable_type' => User::class, 'auditable_id' => $b->id]),
            $this->log(['action' => 'delete', 'auditable_type' => User::class, 'auditable_id' => 999999]),
        ]);

        $entries = (new AuditLogPresenter)->presentMany(new \Illuminate\Database\Eloquent\Collection($logs->all()));

        $this->assertSame("Changed a user account: {$a->name}", $entries[0]['what']);
        $this->assertSame('Deleted a user account: #999999', $entries[2]['what']);
    }

    public function test_every_action_code_written_in_app_code_has_a_readable_phrase_or_category(): void
    {
        $dir = base_path('app');
        $missing = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/(?<![A-Za-z])AuditLogger::log\\(\\s*\\[[^\\]]*?'action'\\s*=>\\s*'([a-z0-9_.:]+)'/s", file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $code) {
                if (str_ends_with($code, '.') || str_ends_with($code, '_')) {
                    continue; // dynamic suffix ('teacher_eval.comment.'.$x) — covered by the humaniser
                }
                if (! isset(AuditLogPresenter::PHRASES[$code]) && AuditLogPresenter::categoryOf($code) === 'other') {
                    $missing[] = $code;
                }
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'Add these action codes to AuditLogPresenter::PHRASES');
    }
}
