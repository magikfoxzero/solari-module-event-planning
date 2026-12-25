<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Http\Middleware\RequireEventPlanWriteAccess;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanDrawing;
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
 * Every event-plan action answers a record it cannot find with its own 404, naming what is
 * missing: the plan (every action that names one), its seat plan, table, seat assignment,
 * recurring pattern, node, connection or drawing. The write routes' middleware
 * (RequireEventPlanWriteAccess) answers an unknown plan first, so it is taken out here: the
 * action's own answer is what holds whatever middleware a route puts in front of it.
 */
class EventPlanActionNotFoundAnswersTest extends TestCase
{
    use RefreshDatabase;

    /** actions whose first lookup under an unknown seat plan is the table or the assignment */
    private const UNDER_UNKNOWN_SEAT_PLAN = [
        'applyPresetPositions' => 'Table not found', 'destroySeatTable' => 'Table not found',
        'getTableWithSeats' => 'Table not found', 'resetTableSeatPositions' => 'Table not found',
        'updateSeatTable' => 'Table not found', 'updateTableSeatPosition' => 'Table not found',
        'checkInGuest' => 'Assignment not found', 'undoCheckIn' => 'Assignment not found',
        'destroySeatAssignment' => 'Assignment not found', 'updateSeatAssignment' => 'Assignment not found',
        'updateSeatPosition' => 'Assignment not found', 'resetSeatPosition' => 'Assignment not found',
    ];

    /** a nested record that does not exist, under a plan (and seat plan, table) that do */
    private const NESTED_NOT_FOUND = [
        'updateNode' => 'Node not found', 'destroyNode' => 'Node not found',
        'updateConnection' => 'Connection not found', 'destroyConnection' => 'Connection not found',
        'destroyDrawing' => 'Drawing not found',
        'updateRecurringPattern' => 'Recurring pattern not found', 'destroyRecurringPattern' => 'Recurring pattern not found',
        'previewPattern' => 'Recurring pattern not found', 'generateFromPattern' => 'Recurring pattern not found',
        'checkInGuest' => 'Assignment not found', 'undoCheckIn' => 'Assignment not found',
        'destroySeatAssignment' => 'Assignment not found', 'updateSeatAssignment' => 'Assignment not found',
        'updateSeatPosition' => 'Assignment not found', 'resetSeatPosition' => 'Assignment not found',
    ];

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    /** @var list<string> */
    private array $nodes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-nf', 'name' => 'NF', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-nf', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-nf-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-nf-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epnfowner',
            'email' => 'epnfowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-nf', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->table = SeatTable::create(['record_id' => 'st-ep-nf', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
        foreach (['node-ep-nf-1', 'node-ep-nf-2'] as $i => $nodeId) {
            EventPlanNode::create(['record_id' => $nodeId, 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'entity_type' => 'person', 'entity_id' => "person-{$i}", 'x' => 0, 'y' => 0]);
            $this->nodes[] = $nodeId;
        }

        $this->withoutMiddleware(RequireEventPlanWriteAccess::class);
    }

    #[Test]
    public function test_every_action_naming_a_plan_answers_an_unknown_plan_as_not_found(): void
    {
        $answered = [];
        foreach ($this->routes(['id' => 'plan-unknown']) as $action => [$method, $uri, $names]) {
            if (! in_array('id', $names, true)) {
                continue;
            }
            $this->assertNotFound('Event plan not found', $method, $uri, $action);
            $answered[] = $action;
        }
        // every routed action but the list, search, statistics and create names a plan
        $this->assertSame(
            array_values(array_diff(array_keys($this->routes([])), ['index', 'search', 'statistics', 'store'])),
            $answered
        );
    }

    #[Test]
    public function test_every_seat_plan_action_answers_an_unknown_seat_plan_as_not_found(): void
    {
        $answered = 0;
        foreach ($this->routes(['planId' => 'sp-unknown']) as $action => [$method, $uri, $names]) {
            // the seat table a new assignment names is checked by its form request first (422)
            if (! in_array('planId', $names, true) || $action === 'storeSeatAssignment') {
                continue;
            }
            $this->assertNotFound(self::UNDER_UNKNOWN_SEAT_PLAN[$action] ?? 'Seat plan not found', $method, $uri, $action);
            $answered++;
        }
        $this->assertSame(21, $answered); // the 22 routes that name a seat plan, but the new assignment
    }

    #[Test]
    public function test_every_table_action_answers_an_unknown_table_as_not_found(): void
    {
        $answered = [];
        foreach ($this->routes(['tableId' => 'st-unknown']) as $action => [$method, $uri, $names]) {
            if (in_array('tableId', $names, true)) {
                $this->assertNotFound('Table not found', $method, $uri, $action);
                $answered[] = $action;
            }
        }
        $this->assertSame(['getTableWithSeats', 'updateSeatTable', 'destroySeatTable', 'applyPresetPositions', 'updateTableSeatPosition', 'resetTableSeatPositions'], $answered);
    }

    #[Test]
    public function test_every_action_on_a_missing_node_connection_drawing_pattern_or_assignment_answers_not_found(): void
    {
        $routes = $this->routes([]);
        foreach (self::NESTED_NOT_FOUND as $action => $answer) {
            [$method, $uri] = $routes[$action];
            $this->assertNotFound($answer, $method, $uri, $action);
        }
    }

    #[Test]
    public function test_a_drawing_is_stored_in_its_plans_partition_with_its_defaults(): void
    {
        $uri = "/api/event-plans/{$this->plan->record_id}/drawings";
        $this->asOwner()->postJson($uri, ['tool' => 'pencil', 'points' => [[1, 2], [3, 4]]])->assertStatus(201);
        $this->asOwner()->postJson($uri, [
            'tool' => 'arrow', 'points' => [[5, 6]], 'color' => '#ff0000', 'size' => 7, 'line_style' => 'dashed',
            'thickness' => 3, 'arrow_type' => 'double', 'text' => 'Exit', 'z_index' => 4,
        ])->assertStatus(201);

        $pencil = EventPlanDrawing::where('tool', 'pencil')->firstOrFail();
        $this->assertSame(
            [$this->partition->record_id, $this->plan->record_id, [[1, 2], [3, 4]], '#000000', 2, null, null, null, null, 0],
            [$pencil->partition_id, $pencil->event_plan_id, $pencil->points, $pencil->color, (int) $pencil->size, $pencil->line_style, $pencil->thickness, $pencil->arrow_type, $pencil->text, (int) $pencil->z_index]
        );
        $arrow = EventPlanDrawing::where('tool', 'arrow')->firstOrFail();
        $this->assertSame(
            [$this->partition->record_id, [[5, 6]], '#ff0000', 7, 'dashed', 3, 'double', 'Exit', 4],
            [$arrow->partition_id, $arrow->points, $arrow->color, (int) $arrow->size, $arrow->line_style, (int) $arrow->thickness, $arrow->arrow_type, $arrow->text, (int) $arrow->z_index]
        );
    }

    private function assertNotFound(string $answer, string $method, string $uri, string $action): void
    {
        $response = $this->asOwner()->json($method, $uri, $this->body($action));
        $this->assertSame(['value' => false, 'result' => $answer, 'code' => 404], $response->json(), "{$action} {$method} {$uri}");
        $response->assertStatus(404);
    }

    /**
     * @param  array<string, string>  $unknown  route parameters replaced by an id that names nothing
     * @return array<string, array{0: string, 1: string, 2: list<string>}> action => [method, uri, parameter names], in route order
     */
    private function routes(array $unknown): array
    {
        $params = $unknown + [
            'id' => $this->plan->record_id, 'planId' => $this->seatPlan->record_id, 'tableId' => $this->table->record_id,
            'assignmentId' => 'assignment-x', 'patternId' => 'pattern-x', 'nodeId' => 'node-x', 'connId' => 'connection-x',
            'drawingId' => 'drawing-x', 'date' => '2026-12-08', 'year' => '2026', 'month' => '12',
        ];
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getActionName(), EventPlanningController::class.'@')) {
                continue;
            }
            preg_match_all('/\{(\w+)\}/', $route->uri(), $names);
            $uri = '/'.preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $params[$m[1]], $route->uri());
            $routes[$route->getActionMethod()] = [array_values(array_diff($route->methods(), ['HEAD']))[0], $uri, $names[1]];
        }

        return $routes;
    }

    /** @return array<string, mixed> a body the action's form request accepts */
    private function body(string $action): array
    {
        return match ($action) {
            'storeRecurringPattern' => ['name' => 'Weekly', 'recurrence_type' => 'daily', 'start_date' => '2026-12-08'],
            'storeNode' => ['entity_type' => 'person', 'entity_id' => 'person-x'],
            'storeConnection' => ['from_node_id' => $this->nodes[0], 'to_node_id' => $this->nodes[1]],
            'storeSeatPlan' => ['name' => 'Seating 2'],
            'storeSeatTable' => ['name' => 'T2'],
            'storeSeatAssignment' => ['seat_table_id' => $this->table->record_id, 'guest_name' => 'Guest', 'seat_number' => 1],
            default => [],
        };
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
