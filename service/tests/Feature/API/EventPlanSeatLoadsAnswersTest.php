<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The seating actions' own loads. For a user who is not a system user the controller's
 * successResponse (LinkedRecords::hideUnreadable()) loads every answered table's guests and their people
 * anyway, so only a system user, whom it skips, gets exactly what the actions load: a walk-in
 * with its person key (null) after a seat-position change, a reset, the preset, and in a shown
 * seat plan. The seat plan list reads the tables and guests of all its plans at once, and a
 * deleted seat plan's tables are locked (Seating::lockTablesOf, no LIMIT) before the cascade
 * reads them a page at a time (eachById, LIMIT 1000) and before the first write.
 */
class EventPlanSeatLoadsAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $root;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-sla', 'name' => 'Loads', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-sla', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-sla-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-sla-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epslaowner',
            'email' => 'epslaowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);
        $this->root = IdentityUser::create([
            'record_id' => 'user-ep-sla-root',
            'partition_id' => $this->partition->record_id,
            'username' => 'epslaroot',
            'email' => 'epslaroot@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->root->setSystemUser(true);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-sla', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function asRoot(): static
    {
        return $this->authenticateAs($this->root, $this->partition->record_id);
    }

    private function seatPlanUrl(?string $seatPlan = null): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/".($seatPlan ?? $this->seatPlan->record_id);
    }

    /** A table with a walk-in at seat 1; its record id. */
    private function tableWithWalkIn(string $name, ?string $seatPlan = null): string
    {
        $table = $this->asOwner()->postJson($this->seatPlanUrl($seatPlan).'/tables', ['name' => $name, 'table_type' => 'round'])->assertStatus(201)->json('result.table.record_id');
        $this->asOwner()->postJson($this->seatPlanUrl($seatPlan).'/assignments', ['seat_table_id' => $table, 'seat_number' => 1, 'guest_name' => "Walk-in {$name}"])->assertStatus(201);

        return $table;
    }

    /** @param array<string, mixed> $guest */
    private function assertHasNoPerson(array $guest, string $where): void
    {
        $this->assertArrayHasKey('person', $guest, "{$where}: a walk-in is answered without its person key");
        $this->assertNull($guest['person'], $where);
    }

    #[Test]
    public function test_a_system_user_gets_a_tables_walk_in_with_its_person_key_after_a_seat_position_change_a_reset_and_the_preset(): void
    {
        $url = $this->seatPlanUrl().'/tables/'.$this->tableWithWalkIn('T');

        $positioned = $this->asRoot()->putJson("{$url}/seat-position", ['seat_number' => 2, 'x' => 1, 'y' => 2])->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($positioned[0], 'seat position');
        $reset = $this->asRoot()->postJson("{$url}/reset-seat-positions")->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($reset[0], 'reset');
        $preset = $this->asRoot()->postJson("{$url}/apply-preset")->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($preset[0], 'preset');
    }

    #[Test]
    public function test_a_system_user_gets_a_shown_seat_plans_walk_in_with_its_person_key(): void
    {
        $this->tableWithWalkIn('T');

        $guests = $this->asRoot()->getJson($this->seatPlanUrl())->assertOk()->json('result.seat_plan.tables.0.assignments');
        $this->assertHasNoPerson($guests[0], 'shown');
    }

    #[Test]
    public function test_the_seat_plan_list_reads_the_tables_and_guests_of_two_plans_in_one_query_each(): void
    {
        $second = SeatPlan::create(['record_id' => 'sp-ep-sla-2', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Second', 'layout_type' => 'banquet']);
        $this->tableWithWalkIn('T');
        $this->tableWithWalkIn('U', $second->record_id);
        $reads = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($reads): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            foreach (['seat_tables', 'seat_assignments'] as $table) {
                if (str_starts_with($sql, "select * from {$table} ")) {
                    $reads->append($table);
                }
            }
        });

        foreach (['owner' => $this->asOwner(), 'system user' => $this->asRoot()] as $who => $client) {
            $reads->exchangeArray([]);
            $plans = $client->getJson("/api/event-plans/{$this->plan->record_id}/seat-plans")->assertOk()->json('result.seat_plans');

            $this->assertCount(2, $plans, $who);
            $this->assertCount(1, $plans[0]['tables'], $who);
            $this->assertCount(1, $plans[1]['tables'], $who);
            $counts = array_count_values($reads->getArrayCopy()) + ['seat_assignments' => 0, 'seat_tables' => 0];
            ksort($counts);
            $this->assertSame(['seat_assignments' => 1, 'seat_tables' => 1], $counts, "{$who}: one read for all the plans' tables, one for all their guests");
        }
    }

    #[Test]
    public function test_a_system_user_gets_auto_arranged_tables_at_their_new_places(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->tableWithWalkIn($name);
        }

        $tables = $this->asRoot()->postJson($this->seatPlanUrl().'/auto-arrange')->assertOk()->json('result.seat_plan.tables');

        $answered = array_map(fn (array $t): string => ((int) $t['x']).','.((int) $t['y']), $tables);
        sort($answered);
        $this->assertSame(['100,100', '200,300', '300,100'], $answered);
    }

    #[Test]
    public function test_a_deleted_seat_plans_tables_are_locked_before_the_cascade_reads_them(): void
    {
        $this->tableWithWalkIn('T');
        $statements = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($statements): void {
            $statements->append(['sql' => strtolower(str_replace(['"', '`'], '', $query->sql)), 'bindings' => array_values($query->bindings)]);
        });

        $this->asOwner()->deleteJson($this->seatPlanUrl())->assertOk();

        $lock = $cascadeRead = $firstWrite = null;
        foreach ($statements as $i => $s) {
            $tableRead = str_starts_with($s['sql'], 'select * from seat_tables ') && in_array($this->seatPlan->record_id, $s['bindings'], true);
            if ($lock === null && $tableRead && str_contains($s['sql'], 'order by record_id') && ! str_contains($s['sql'], ' limit ')
                && (DB::connection()->getDriverName() !== 'mysql' || str_contains($s['sql'], 'for update'))) {
                $lock = $i;
            }
            if ($cascadeRead === null && $tableRead && str_contains($s['sql'], ' limit ')) {
                $cascadeRead = $i;
            }
            // not the write lock SQLite's WriteLock::transaction takes first (a no-op UPDATE ... where 0 = 1; R8)
            if ($firstWrite === null && preg_match('/^(update|delete|insert) /', $s['sql']) && ! str_contains($s['sql'], 'where 0 = 1')) {
                $firstWrite = $i;
            }
        }
        $this->assertNotNull($cascadeRead, 'the cascade never read the tables');
        $this->assertNotNull($firstWrite);
        $this->assertNotNull($lock, 'the tables were never locked');
        $this->assertLessThan($cascadeRead, $lock, 'the cascade read the tables before they were locked');
        $this->assertLessThan($firstWrite, $lock, 'the tables are locked after the delete began');
        $this->assertSame(0, SeatTable::where('seat_plan_id', $this->seatPlan->record_id)->count());
    }
}
