<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan list's paging, filter and sort; what store, update and the list answer a plan with;
 * a connection's defaults and that values sent are kept; and destroy(): its message, its seat
 * tables locked first, and one read of the plan for all its patterns.
 */
class EventPlanListStoreAndDeleteAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-lsd', 'name' => 'Lists', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-lsd', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-lsd-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-lsd-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'eplsdowner',
            'email' => 'eplsdowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $this->plan = $this->makePlan('Plan', null, null);
        for ($i = 1; $i <= 4; $i++) {
            DB::table('people')->insert([
                'record_id' => "person-ep-lsd-{$i}", 'first_name' => 'P', 'last_name' => (string) $i, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function makePlan(string $title, ?string $eventType, ?string $startDate): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => $title,
            'event_type' => $eventType,
            'start_date' => $startDate,
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function nodeOn(EventPlan $plan, string $personId): string
    {
        return $this->asOwner()->postJson("/api/event-plans/{$plan->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => $personId])
            ->assertStatus(201)->json('result.node.record_id');
    }

    /** @return list<string> */
    private function titles(string $query): array
    {
        return array_column($this->asOwner()->getJson("/api/event-plans?{$query}")->assertOk()->json('result.event_plans'), 'title');
    }

    #[Test]
    public function test_the_list_pages_twenty_plans_by_default(): void
    {
        $this->asOwner()->getJson('/api/event-plans')->assertOk()->assertJsonPath('result.pagination.per_page', 20);
    }

    #[Test]
    public function test_the_list_filters_by_event_type(): void
    {
        $this->makePlan('Wedding', 'wedding', null);
        $this->makePlan('Conference', 'conference', null);

        $this->assertSame(['Wedding'], $this->titles('event_type=wedding'));
    }

    #[Test]
    public function test_the_list_sorts_by_an_allowed_column_in_the_direction_asked_in_any_case(): void
    {
        // titles in one order, start dates in the other
        $this->makePlan('Alpha', 'sorted', '2027-03-01');
        $this->makePlan('Bravo', 'sorted', '2027-02-01');
        $this->makePlan('Charlie', 'sorted', '2027-01-01');

        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->titles('event_type=sorted&sort_by=title&sort_dir=ASC'));
        $this->assertSame(['Charlie', 'Bravo', 'Alpha'], $this->titles('event_type=sorted&sort_by=title&sort_dir=desc'));
        // a column outside the list sorts by start date, latest first
        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->titles('event_type=sorted&sort_by=password'));
    }

    #[Test]
    public function test_the_list_store_and_update_answer_a_plan_with_its_budget_and_creator(): void
    {
        $listed = $this->asOwner()->getJson('/api/event-plans')->assertOk()->json('result.event_plans.0');
        $this->assertArrayHasKey('budget', $listed);
        $this->assertSame($this->owner->record_id, $listed['creator']['record_id'] ?? null);

        $stored = $this->asOwner()->postJson('/api/event-plans', ['title' => 'Stored'])->assertStatus(201)->json('result.event_plan');
        $this->assertArrayHasKey('budget', $stored);
        $this->assertSame($this->owner->record_id, $stored['creator']['record_id'] ?? null);

        $updated = $this->asOwner()->putJson("/api/event-plans/{$this->plan->record_id}", ['title' => 'Renamed'])->assertOk()->json('result.event_plan');
        $this->assertArrayHasKey('budget', $updated);
        $this->assertSame($this->owner->record_id, $updated['creator']['record_id'] ?? null);
    }

    #[Test]
    public function test_a_plan_stored_without_expected_guests_expects_none_and_a_number_sent_is_kept(): void
    {
        $none = $this->asOwner()->postJson('/api/event-plans', ['title' => 'No guests'])->assertStatus(201)->json('result.event_plan');
        $this->assertSame(0, $none['expected_guests']);
        $this->assertSame(0, EventPlan::find($none['record_id'])->expected_guests);

        $fifty = $this->asOwner()->postJson('/api/event-plans', ['title' => 'Fifty', 'expected_guests' => 50])->assertStatus(201)->json('result.event_plan');
        $this->assertSame(50, $fifty['expected_guests']);
        $this->assertSame(50, EventPlan::find($fifty['record_id'])->expected_guests);
    }

    #[Test]
    public function test_a_plan_without_a_budget_can_be_saved_with_budget_id_null(): void
    {
        $this->asOwner()->putJson("/api/event-plans/{$this->plan->record_id}", ['title' => 'Still none', 'budget_id' => null])
            ->assertOk()->assertJsonPath('result.event_plan.budget_id', null);
        $this->assertSame('Still none', $this->plan->fresh()->title);
    }

    #[Test]
    public function test_a_connection_sent_with_its_nodes_only_gets_the_defaults(): void
    {
        $from = $this->nodeOn($this->plan, 'person-ep-lsd-1');
        $to = $this->nodeOn($this->plan, 'person-ep-lsd-2');

        $connection = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/connections", ['from_node_id' => $from, 'to_node_id' => $to])
            ->assertStatus(201)->json('result.connection');

        $this->assertSame(
            ['right', 'left', 'solid', 'curved', '#6b7280', 2.0, 'none'],
            [$connection['from_side'], $connection['to_side'], $connection['style'], $connection['path_type'], $connection['color'], (float) $connection['thickness'], $connection['arrow_type']]
        );
    }

    #[Test]
    public function test_a_connection_keeps_the_values_sent(): void
    {
        $from = $this->nodeOn($this->plan, 'person-ep-lsd-1');
        $to = $this->nodeOn($this->plan, 'person-ep-lsd-2');

        $connection = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/connections", [
            'from_node_id' => $from, 'to_node_id' => $to,
            'from_side' => 'top', 'to_side' => 'bottom', 'style' => 'dashed', 'path_type' => 'straight',
            'color' => '#123456', 'thickness' => 3.5, 'arrow_type' => 'both',
        ])->assertStatus(201)->json('result.connection');

        $this->assertSame(
            ['top', 'bottom', 'dashed', 'straight', '#123456', 3.5, 'both'],
            [$connection['from_side'], $connection['to_side'], $connection['style'], $connection['path_type'], $connection['color'], (float) $connection['thickness'], $connection['arrow_type']]
        );
    }

    #[Test]
    public function test_a_connection_to_another_plans_node_is_refused(): void
    {
        $other = $this->makePlan('Other', null, null);
        $from = $this->nodeOn($this->plan, 'person-ep-lsd-1');
        $elsewhere = $this->nodeOn($other, 'person-ep-lsd-2');

        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/connections", ['from_node_id' => $from, 'to_node_id' => $elsewhere])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'Both nodes must belong to this event plan', 'code' => 422]);
        $this->assertSame(0, DB::table('event_plan_connections')->count());
    }

    #[Test]
    public function test_deleting_a_plan_locks_its_seat_tables_first_and_reads_the_plan_once_for_all_its_patterns(): void
    {
        $seatPlan = SeatPlan::create(['record_id' => 'sp-ep-lsd', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$seatPlan->record_id}/tables", ['name' => 'T', 'table_type' => 'round'])->assertStatus(201);
        $this->assertSame(1, SeatTable::where('seat_plan_id', $seatPlan->record_id)->count());
        foreach (['Standup', 'Review'] as $name) {
            RecurringEventPattern::create([
                'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => $name,
                'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10',
                'event_template' => ['title' => $name, 'start_time' => '09:00'],
            ]);
        }
        $selects = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($selects): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if (str_starts_with($sql, 'select ')) {
                $selects->append(['sql' => $sql, 'bindings' => array_values($query->bindings)]);
            }
        });

        $this->asOwner()->deleteJson("/api/event-plans/{$this->plan->record_id}")
            ->assertOk()
            ->assertJsonPath('result.message', 'Event plan deleted successfully')
            ->assertJsonPath('result.deleted_events_count', 0);

        $selects = array_values($selects->getArrayCopy());
        $first = function (string $from, ?string $bound = null) use ($selects): ?int {
            foreach ($selects as $i => $select) {
                if (str_contains($select['sql'], "from {$from} ") && ($bound === null || in_array($bound, $select['bindings'], true))) {
                    return $i;
                }
            }

            return null;
        };
        $patterns = $first('recurring_event_patterns');
        $tableLock = $first('seat_tables', $seatPlan->record_id);
        $this->assertNotNull($patterns, 'the patterns were never read');
        $this->assertNotNull($tableLock, 'the seat tables were never read');
        // Seating::lockTablesOf(): a guest seated meanwhile is taken with the tables or refused
        $this->assertLessThan($patterns, $tableLock, 'the seat tables are not locked before the patterns and the cascade');
        $this->assertStringContainsString('order by record_id', $selects[$tableLock]['sql']);
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertStringContainsString('for update', $selects[$tableLock]['sql']);
        }

        // each pattern's generated events are looked up, with the plan already in hand: the plan
        // is read once, by the lookup, not again per pattern for its timezone
        $eventLookups = array_filter($selects, fn (array $s): bool => str_contains($s['sql'], 'from events where source_plugin'));
        $this->assertCount(2, $eventLookups);
        $planReads = array_filter($selects, fn (array $s): bool => str_contains($s['sql'], 'from event_plans '));
        $this->assertCount(1, $planReads, 'the plan is read again: '.implode(' / ', array_column($planReads, 'sql')));
        $this->assertTrue((bool) EventPlan::withoutGlobalScopes()->find($this->plan->record_id)->deleted);
    }
}
