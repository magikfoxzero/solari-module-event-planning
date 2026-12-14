<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A guest answered by the seating actions always carries its person, null for a walk-in (the
 * guests' display_name loads a person only when there is one, so without the actions' own loads a
 * walk-in had no person key); the seat plan list reads all its tables' guests in one query.
 */
class EventPlanGuestShapeAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-gsa', 'name' => 'Guests', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-gsa', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-gsa-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-gsa-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epgsaowner',
            'email' => 'epgsaowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-gsa', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function seatPlanUrl(): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}";
    }

    private function table(string $name): string
    {
        return $this->asOwner()->postJson($this->seatPlanUrl().'/tables', ['name' => $name, 'table_type' => 'round'])->assertStatus(201)->json('result.table.record_id');
    }

    /** @param array<string, mixed> $guest */
    private function assertHasNoPerson(array $guest, string $where): void
    {
        $this->assertArrayHasKey('person', $guest, "{$where}: a walk-in is answered without its person (null)");
        $this->assertNull($guest['person'], $where);
    }

    #[Test]
    public function test_a_walk_in_is_answered_with_no_person_when_seated_and_moved(): void
    {
        $table = $this->table('T');

        $seated = $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table, 'seat_number' => 1, 'guest_name' => 'Walk-in'])
            ->assertStatus(201)->json('result.assignment');
        $this->assertHasNoPerson($seated, 'seated');

        $moved = $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$seated['record_id']}", ['seat_number' => 2])->assertOk()->json('result.assignment');
        $this->assertHasNoPerson($moved, 'moved');
        $this->assertSame(2, $moved['seat_number']);
    }

    #[Test]
    public function test_a_table_is_answered_with_its_guests_people_after_a_seat_position_change_a_reset_and_the_preset(): void
    {
        $table = $this->table('T');
        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table, 'seat_number' => 1, 'guest_name' => 'Walk-in'])->assertStatus(201);
        $url = $this->seatPlanUrl()."/tables/{$table}";

        $positioned = $this->asOwner()->putJson("{$url}/seat-position", ['seat_number' => 2, 'x' => 1, 'y' => 2])->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($positioned[0], 'seat position');
        $reset = $this->asOwner()->postJson("{$url}/reset-seat-positions")->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($reset[0], 'reset');
        $preset = $this->asOwner()->postJson("{$url}/apply-preset")->assertOk()->json('result.table.assignments');
        $this->assertHasNoPerson($preset[0], 'preset');
    }

    #[Test]
    public function test_a_seat_plan_is_shown_with_its_guests_people(): void
    {
        $table = $this->table('T');
        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table, 'seat_number' => 1, 'guest_name' => 'Walk-in'])->assertStatus(201);

        $guests = $this->asOwner()->getJson($this->seatPlanUrl())->assertOk()->json('result.seat_plan.tables.0.assignments');
        $this->assertHasNoPerson($guests[0], 'shown');
    }

    #[Test]
    public function test_the_seat_plan_list_reads_its_tables_and_their_guests_in_one_query_each(): void
    {
        foreach (['T', 'U'] as $i => $name) {
            $table = $this->table($name);
            $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table, 'seat_number' => 1, 'guest_name' => "Guest {$i}"])->assertStatus(201);
        }
        $reads = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($reads): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            foreach (['seat_tables', 'seat_assignments'] as $table) {
                if (str_starts_with($sql, "select * from {$table} ")) {
                    $reads->append($table);
                }
            }
        });

        $plans = $this->asOwner()->getJson("/api/event-plans/{$this->plan->record_id}/seat-plans")->assertOk()->json('result.seat_plans');

        $this->assertCount(2, $plans[0]['tables']);
        $counts = array_count_values($reads->getArrayCopy()) + ['seat_assignments' => 0, 'seat_tables' => 0];
        ksort($counts);
        $this->assertSame(['seat_assignments' => 1, 'seat_tables' => 1], $counts, 'one read per table or per guest list');
    }
}
