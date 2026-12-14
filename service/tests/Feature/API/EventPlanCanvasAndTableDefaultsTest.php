<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a canvas node and a seat table get when the request leaves a field out, and that a value
 * sent is kept: storeNode(), bulkAddNodes() (a grid of four columns, 250 x 150 apart from
 * (100, 100), for nodes sent without a position) and storeSeatTable() (each table type's own
 * capacity and size, the next table number).
 */
class EventPlanCanvasAndTableDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-dflt', 'name' => 'Defaults', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-dflt', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-dflt-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-dflt-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epdfltowner',
            'email' => 'epdfltowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-dflt', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        for ($i = 1; $i <= 8; $i++) {
            DB::table('people')->insert([
                'record_id' => "person-ep-dflt-{$i}", 'first_name' => 'P', 'last_name' => (string) $i, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function node(string $personId): EventPlanNode
    {
        $node = EventPlanNode::where('event_plan_id', $this->plan->record_id)->where('entity_id', $personId)->first();
        $this->assertNotNull($node, $personId);

        return $node;
    }

    #[Test]
    public function test_a_node_sent_without_its_layout_gets_the_defaults(): void
    {
        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => 'person-ep-dflt-1'])
            ->assertStatus(201);

        $node = $this->node('person-ep-dflt-1');
        $this->assertEquals([100, 100, 200, 100, 0], [$node->x, $node->y, $node->width, $node->height, $node->z_index]);
        $this->assertFalse((bool) $node->is_pinned);
        $this->assertFalse((bool) $node->is_collapsed);
    }

    #[Test]
    public function test_a_node_keeps_the_layout_sent(): void
    {
        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/nodes", [
            'entity_type' => 'person', 'entity_id' => 'person-ep-dflt-1',
            'x' => 5, 'y' => 6, 'width' => 300, 'height' => 150, 'z_index' => 3, 'is_pinned' => true, 'is_collapsed' => true,
        ])->assertStatus(201);

        $node = $this->node('person-ep-dflt-1');
        $this->assertEquals([5, 6, 300, 150, 3], [$node->x, $node->y, $node->width, $node->height, $node->z_index]);
        $this->assertTrue((bool) $node->is_pinned);
        $this->assertTrue((bool) $node->is_collapsed);
    }

    /** six nodes without a position fill a four-column grid; the seventh keeps the position it was sent */
    #[Test]
    public function test_bulk_nodes_without_a_position_fill_a_grid_of_four_columns(): void
    {
        $nodes = [];
        for ($i = 1; $i <= 6; $i++) {
            $nodes[] = ['entity_type' => 'person', 'entity_id' => "person-ep-dflt-{$i}"];
        }
        $nodes[] = ['entity_type' => 'person', 'entity_id' => 'person-ep-dflt-7', 'x' => 5, 'y' => 7];

        $response = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/nodes/bulk", ['nodes' => $nodes]);

        $response->assertStatus(201);
        $this->assertSame(7, $response->json('result.created'));
        $expected = [1 => [100, 100], 2 => [350, 100], 3 => [600, 100], 4 => [850, 100], 5 => [100, 250], 6 => [350, 250], 7 => [5, 7]];
        foreach ($expected as $i => [$x, $y]) {
            $node = $this->node("person-ep-dflt-{$i}");
            $this->assertEquals([$x, $y, 200, 100], [$node->x, $node->y, $node->width, $node->height], "node {$i}");
        }
    }

    #[Test]
    public function test_bulk_nodes_are_at_most_100(): void
    {
        $nodes = array_fill(0, 101, ['entity_type' => 'person', 'entity_id' => 'person-ep-dflt-1']);

        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/nodes/bulk", ['nodes' => $nodes])
            ->assertStatus(422);
        $this->assertSame(0, EventPlanNode::count());
    }

    #[Test]
    public function test_a_table_sent_with_its_type_only_gets_that_types_defaults_and_the_next_number(): void
    {
        $url = "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/tables";
        $expected = [
            'rectangular' => [10, 200, 80],
            'square' => [4, 100, 100],
            'custom' => [8, 150, 150],
            'round' => [8, 120, 120],
        ];
        $number = 0;
        foreach ($expected as $type => [$capacity, $width, $height]) {
            $response = $this->asOwner()->postJson($url, ['name' => $type, 'table_type' => $type]);
            $response->assertStatus(201);
            $number++;
            $table = SeatTable::find($response->json('result.table.record_id'));
            $this->assertNotNull($table, $type);
            $this->assertSame($type, $table->table_type);
            $this->assertSame($number, $table->table_number, $type);
            $this->assertEquals([$capacity, 100, 100, 0, $width, $height, '#e5e7eb'], [$table->capacity, $table->x, $table->y, $table->rotation, $table->width, $table->height, $table->color], $type);
        }
    }

    /** a seat plan of another event plan is not this plan's: 404 naming the seat plan, nobody seated */
    #[Test]
    public function test_seating_a_guest_through_another_plans_seat_plan_is_seat_plan_not_found(): void
    {
        $otherPlan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'title' => 'Other',
            'status' => 'planning', 'is_public' => false, 'created_by' => $this->owner->record_id,
        ]);
        $otherSeatPlan = SeatPlan::create(['record_id' => 'sp-ep-dflt-other', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $otherPlan->record_id, 'name' => 'Other', 'layout_type' => 'banquet']);
        $otherTable = SeatTable::create(['record_id' => 'st-ep-dflt-other', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $otherSeatPlan->record_id, 'name' => 'O', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0]);

        $response = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$otherSeatPlan->record_id}/assignments", [
            'seat_table_id' => $otherTable->record_id, 'seat_number' => 1, 'guest_name' => 'Guest',
        ]);

        $this->assertSame(['value' => false, 'result' => 'Seat plan not found', 'code' => 404], $response->json());
        $response->assertStatus(404);
        $this->assertSame(0, \NewSolari\EventPlanning\Models\SeatAssignment::withoutGlobalScopes()->count());
    }

    #[Test]
    public function test_a_table_number_follows_the_highest_and_the_values_sent_are_kept(): void
    {
        SeatTable::create(['record_id' => 'st-ep-dflt-7', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'Seven', 'table_number' => 7, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0]);

        $response = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/tables", [
            'name' => 'Mine', 'capacity' => 12, 'x' => 5, 'y' => 6, 'rotation' => 45, 'width' => 300, 'height' => 90, 'color' => '#123456',
        ]);

        $response->assertStatus(201);
        $table = SeatTable::find($response->json('result.table.record_id'));
        $this->assertNotNull($table);
        $this->assertSame(8, $table->table_number);
        $this->assertSame('round', $table->table_type);
        $this->assertEquals([12, 5, 6, 45, 300, 90, '#123456'], [$table->capacity, $table->x, $table->y, $table->rotation, $table->width, $table->height, $table->color]);
    }
}
