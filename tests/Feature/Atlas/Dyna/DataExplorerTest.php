<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Division;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\DynaDataCatalog;
use App\Services\Atlas\Dyna\Tools\DescribeDataTool;
use App\Services\Atlas\Dyna\Tools\QueryDataTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DataExplorerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Schema::dropIfExists('probe_demo');
        parent::tearDown();
    }

    private function demo(): void
    {
        Schema::dropIfExists('probe_demo');
        Schema::create('probe_demo', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->integer('amount')->default(0);
            $t->string('api_token')->nullable();
            $t->string('password_hint')->nullable();
            $t->timestamps();
        });
        foreach ([[1, 'Alpha', 'open', 10], [1, 'Beta', 'done', 20], [2, 'Gamma', 'open', 30]] as [$u, $title, $st, $amt]) {
            DB::table('probe_demo')->insert(['user_id' => $u, 'title' => $title, 'status' => $st, 'amount' => $amt, 'api_token' => 'SECRET-TOKEN', 'password_hint' => 'pw', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    public function test_secret_columns_and_forbidden_tables_are_never_offered_or_readable(): void
    {
        $this->demo();
        $catalog = app(DynaDataCatalog::class);

        $this->assertNotContains('api_token', $catalog->columns('probe_demo'));
        $this->assertNotContains('password_hint', $catalog->columns('probe_demo'));
        $this->assertContains('title', $catalog->columns('probe_demo'));
        $this->assertNotContains('password', $catalog->columns('users'));
        $this->assertFalse($catalog->tableAllowed('personal_access_tokens'));
        $this->assertFalse($catalog->tableAllowed('sessions'));
        $this->assertFalse($catalog->tableAllowed('dyna_messages'));
        $this->assertFalse($catalog->tableAllowed('password_reset_tokens'));
        $this->assertTrue($catalog->tableAllowed('probe_demo'));
    }

    public function test_describe_finds_tables_by_topic_without_secret_columns(): void
    {
        $this->demo();
        $out = app(DescribeDataTool::class)->execute($this->admin(), ['topic' => 'probe_demo']);

        $table = collect($out['tables'])->firstWhere('table', 'probe_demo');
        $this->assertNotNull($table);
        $this->assertContains('amount', $table['columns']);
        $this->assertNotContains('api_token', $table['columns']);
        $this->assertStringNotContainsString('SECRET-TOKEN', json_encode($out));
    }

    public function test_query_filters_orders_and_limits_rows(): void
    {
        $this->demo();
        $tool = app(QueryDataTool::class);
        $rows = fn ($out) => collect($out['ui'])->firstWhere('type', 'table')['rows'];

        $open = $tool->execute($this->admin(), ['table' => 'probe_demo', 'select' => ['title', 'amount'], 'filters' => [['column' => 'status', 'op' => '=', 'value' => 'open']], 'order_by' => 'amount', 'direction' => 'desc']);
        $this->assertSame(['Gamma', 'Alpha'], array_column($rows($open), 'title'));

        $limited = $tool->execute($this->admin(), ['table' => 'probe_demo', 'limit' => 1]);
        $this->assertCount(1, $rows($limited));
        $this->assertSame(3, $limited['total_matching']);
    }

    public function test_query_aggregates_and_groups(): void
    {
        $this->demo();

        $out = app(QueryDataTool::class)->execute($this->admin(), ['table' => 'probe_demo', 'group_by' => ['status'], 'aggregate' => ['fn' => 'sum', 'column' => 'amount']]);
        $by = collect(collect($out['ui'])->firstWhere('type', 'table')['rows'])->pluck('value', 'status')->all();

        $this->assertEquals(['open' => 40, 'done' => 20], $by);
        $this->assertEquals(60, app(QueryDataTool::class)->execute($this->admin(), ['table' => 'probe_demo', 'aggregate' => ['fn' => 'sum', 'column' => 'amount']])['result']);
        $this->assertEquals(3, app(QueryDataTool::class)->execute($this->admin(), ['table' => 'probe_demo', 'aggregate' => ['fn' => 'count']])['result']);
    }

    public function test_unknown_columns_secret_columns_bad_operators_and_forbidden_tables_are_refused(): void
    {
        $this->demo();
        $tool = app(QueryDataTool::class);
        $admin = $this->admin();

        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'probe_demo', 'select' => ['api_token']]));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'probe_demo', 'select' => ['nope']]));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'probe_demo', 'filters' => [['column' => 'api_token', 'op' => '=', 'value' => 'x']]]));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'probe_demo', 'filters' => [['column' => 'title', 'op' => 'OR 1=1 --', 'value' => 'x']]]));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'probe_demo', 'order_by' => 'title; drop table users']));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'personal_access_tokens']));
        $this->assertArrayHasKey('error', $tool->execute($admin, ['table' => 'users; drop table x']));
        $this->assertSame(3, DB::table('probe_demo')->count());
    }

    public function test_only_the_administrator_and_ocd_can_query_arbitrary_tables(): void
    {
        $this->demo();
        $cid = Division::create(['division_name' => 'CID', 'status' => 'active']);
        foreach (['DivisionChief', 'CID Chief', 'Staff'] as $role) {
            $u = User::factory()->create(['division_id' => $cid->id]);
            $u->roles()->attach(Role::firstOrCreate(['name' => $role]));
            $this->assertArrayHasKey('error', app(QueryDataTool::class)->execute($u->fresh(), ['table' => 'probe_demo']));
        }
        $ocd = User::factory()->create();
        $ocd->roles()->attach(Role::firstOrCreate(['name' => 'OCD']));
        $this->assertSame(3, app(QueryDataTool::class)->execute($ocd->fresh(), ['table' => 'probe_demo'])['total_matching']);
    }

    public function test_student_columns_are_marked_private_on_the_card(): void
    {
        $out = app(QueryDataTool::class)->execute($this->admin(), ['table' => 'students', 'select' => ['lastname', 'firstname', 'sex'], 'limit' => 3]);
        $columns = collect(collect($out['ui'] ?? [])->firstWhere('type', 'table')['columns'] ?? [])->keyBy('key');

        $this->assertTrue($columns['lastname']['private'] ?? false);
        $this->assertTrue($columns['firstname']['private'] ?? false);
        $this->assertFalse($columns['sex']['private'] ?? false);
    }

    public function test_a_query_result_is_always_capped(): void
    {
        $this->demo();
        $out = app(QueryDataTool::class)->execute($this->admin(), ['table' => 'probe_demo', 'limit' => 100000]);

        $this->assertLessThanOrEqual(50, count(collect($out['ui'])->firstWhere('type', 'table')['rows']));
    }
}
