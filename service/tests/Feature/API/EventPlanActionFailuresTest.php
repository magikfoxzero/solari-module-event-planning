<?php

namespace Tests\Feature\API;

use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * What every event-plan action does when something fails while it runs (the database, a
 * service): an error it did not expect answers the action's own message (500; the reads of one
 * plan or seat plan answer "not found", 404) and is logged with the ids the action was working
 * on; an HTTP error keeps its status; a validation error is a 422. The failure is raised by the
 * first query the action itself makes (after the route's middleware and form request), so the
 * action's own handling is what answers. Every routed action is in the table: an action added
 * later without an entry fails here.
 */
class EventPlanActionFailuresTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR = 'injected failure';

    /**
     * action => [status, response message, log message, log context keys]
     *
     * @var array<string, array{0: int, 1: string, 2: string, 3: list<string>}>
     */
    private const FAILURES = [
        'index' => [500, 'Failed to list event plans', 'Failed to list event plans', ['error', 'user_id']],
        'store' => [500, 'Failed to create event plan', 'Failed to create event plan', ['error', 'user_id']],
        'show' => [404, 'Event plan not found', 'Failed to get event plan', ['event_plan_id', 'error']],
        'update' => [500, 'Failed to update event plan', 'Failed to update event plan', ['event_plan_id', 'error', 'user_id']],
        'destroy' => [500, 'Failed to delete event plan', 'Failed to delete event plan', ['event_plan_id', 'error', 'user_id']],
        'search' => [500, 'Failed to search event plans', 'Failed to search event plans', ['error']],
        'statistics' => [500, 'Failed to get statistics', 'Failed to get event plan statistics', ['error']],
        'calendar' => [500, 'Failed to get calendar events', 'Failed to get calendar events', ['event_plan_id', 'error']],
        'calendarDay' => [500, 'Failed to get calendar day', 'Failed to get calendar day', ['event_plan_id', 'date', 'error']],
        'calendarWeek' => [500, 'Failed to get calendar week', 'Failed to get calendar week', ['event_plan_id', 'date', 'error']],
        'calendarMonth' => [500, 'Failed to get calendar month', 'Failed to get calendar month', ['event_plan_id', 'year', 'month', 'error']],
        'listRecurringPatterns' => [500, 'Failed to list recurring patterns', 'Failed to list recurring patterns', ['event_plan_id', 'error']],
        'storeRecurringPattern' => [500, 'Failed to create recurring pattern', 'Failed to create recurring pattern', ['event_plan_id', 'error']],
        'updateRecurringPattern' => [500, 'Failed to update recurring pattern', 'Failed to update recurring pattern', ['event_plan_id', 'pattern_id', 'error']],
        'destroyRecurringPattern' => [500, 'Failed to delete recurring pattern', 'Failed to delete recurring pattern', ['event_plan_id', 'pattern_id', 'error']],
        'previewPattern' => [500, 'Failed to preview pattern instances', 'Failed to preview pattern instances', ['event_plan_id', 'pattern_id', 'error']],
        'generateFromPattern' => [500, 'Failed to generate events from pattern', 'Failed to generate events from pattern', ['event_plan_id', 'pattern_id', 'error']],
        'getGraph' => [500, 'Failed to get graph data', 'Failed to get graph data', ['event_plan_id', 'error']],
        'storeNode' => [500, 'Failed to add node', 'Failed to add node', ['event_plan_id', 'error']],
        'updateNode' => [500, 'Failed to update node', 'Failed to update node', ['event_plan_id', 'node_id', 'error']],
        'destroyNode' => [500, 'Failed to delete node', 'Failed to delete node', ['event_plan_id', 'node_id', 'error']],
        'bulkAddNodes' => [500, 'Failed to bulk add nodes', 'Failed to bulk add nodes', ['event_plan_id', 'error']],
        'batchUpdatePositions' => [500, 'Failed to update positions', 'Failed to batch update positions', ['event_plan_id', 'error']],
        'storeConnection' => [500, 'Failed to create connection', 'Failed to create connection', ['event_plan_id', 'error']],
        'updateConnection' => [500, 'Failed to update connection', 'Failed to update connection', ['event_plan_id', 'connection_id', 'error']],
        'destroyConnection' => [500, 'Failed to delete connection', 'Failed to delete connection', ['event_plan_id', 'connection_id', 'error']],
        'storeDrawing' => [500, 'Failed to create drawing', 'Failed to create drawing', ['event_plan_id', 'error']],
        'destroyDrawing' => [500, 'Failed to delete drawing', 'Failed to delete drawing', ['event_plan_id', 'drawing_id', 'error']],
        'listSeatPlans' => [500, 'Failed to list seat plans', 'Failed to list seat plans', ['event_plan_id', 'error']],
        'storeSeatPlan' => [500, 'Failed to create seat plan', 'Failed to create seat plan', ['event_plan_id', 'error']],
        'showSeatPlan' => [404, 'Seat plan not found', 'Failed to get seat plan', ['event_plan_id', 'seat_plan_id', 'error']],
        'updateSeatPlan' => [500, 'Failed to update seat plan', 'Failed to update seat plan', ['event_plan_id', 'seat_plan_id', 'error']],
        'destroySeatPlan' => [500, 'Failed to delete seat plan', 'Failed to delete seat plan', ['event_plan_id', 'seat_plan_id', 'error']],
        'storeSeatTable' => [500, 'Failed to add table', 'Failed to add table', ['event_plan_id', 'seat_plan_id', 'error']],
        'updateSeatTable' => [500, 'Failed to update table', 'Failed to update table', ['event_plan_id', 'seat_plan_id', 'table_id', 'error']],
        'destroySeatTable' => [500, 'Failed to delete table', 'Failed to delete table', ['event_plan_id', 'seat_plan_id', 'table_id', 'error']],
        'batchUpdateTablePositions' => [500, 'Failed to update table positions', 'Failed to batch update table positions', ['event_plan_id', 'seat_plan_id', 'error']],
        'storeSeatAssignment' => [500, 'Failed to assign guest', 'Failed to assign guest', ['event_plan_id', 'seat_plan_id', 'error']],
        'updateSeatAssignment' => [500, 'Failed to update assignment', 'Failed to update assignment', ['event_plan_id', 'seat_plan_id', 'assignment_id', 'error']],
        'destroySeatAssignment' => [500, 'Failed to remove assignment', 'Failed to remove assignment', ['event_plan_id', 'seat_plan_id', 'assignment_id', 'error']],
        'updateSeatPosition' => [500, 'Failed to update seat position', 'Failed to update seat position', ['event_plan_id', 'assignment_id', 'error']],
        'resetSeatPosition' => [500, 'Failed to reset seat position', 'Failed to reset seat position', ['event_plan_id', 'assignment_id', 'error']],
        'updateTableSeatPosition' => [500, 'Failed to update seat position', 'Failed to update table seat position', ['event_plan_id', 'table_id', 'error']],
        'resetTableSeatPositions' => [500, 'Failed to reset seat positions', 'Failed to reset table seat positions', ['event_plan_id', 'table_id', 'error']],
        'getTableWithSeats' => [500, 'Failed to get table seats', 'Failed to get table with seats', ['event_plan_id', 'table_id', 'error']],
        'applyPresetPositions' => [500, 'Failed to apply preset positions', 'Failed to apply preset positions', ['event_plan_id', 'table_id', 'error']],
        'bulkAssignSeats' => [500, 'Failed to bulk assign guests', 'Failed to bulk assign guests', ['event_plan_id', 'seat_plan_id', 'error']],
        'autoAssignSeats' => [500, 'Failed to auto-assign guests', 'Failed to auto-assign guests', ['event_plan_id', 'seat_plan_id', 'error']],
        'checkInGuest' => [500, 'Failed to check in guest', 'Failed to check in guest', ['event_plan_id', 'seat_plan_id', 'assignment_id', 'error']],
        'undoCheckIn' => [500, 'Failed to undo check-in', 'Failed to undo check-in', ['event_plan_id', 'seat_plan_id', 'assignment_id', 'error']],
        'seatPlanStats' => [500, 'Failed to get statistics', 'Failed to get seat plan stats', ['event_plan_id', 'seat_plan_id', 'error']],
        'autoArrangeTables' => [500, 'Failed to arrange tables', 'Failed to auto-arrange tables', ['event_plan_id', 'seat_plan_id', 'error']],
    ];

    /** The failure the next query raises, once the action has started (see arm()). */
    private static ?\Throwable $armed = null;

    private static ?\Throwable $pending = null;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    /** @var list<string> */
    private array $nodes = [];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$armed = null;
        self::$pending = null;

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-fail', 'name' => 'Fail', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-fail', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-fail-{$action}",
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
            'record_id' => 'user-ep-fail-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epfailowner',
            'email' => 'epfailowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-fail', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->table = SeatTable::create(['record_id' => 'st-ep-fail', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
        foreach (['node-ep-fail-1', 'node-ep-fail-2'] as $i => $nodeId) {
            EventPlanNode::create(['record_id' => $nodeId, 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'entity_type' => 'person', 'entity_id' => "person-{$i}", 'x' => 0, 'y' => 0]);
            $this->nodes[] = $nodeId;
        }

        // the failure is raised by the first query after the action starts: the route's
        // middleware and its form request (resolved with the parameters) have run by then
        $this->app->bind(ControllerDispatcherContract::class, static fn (Container $app) => new class($app) extends ControllerDispatcher
        {
            public function dispatch(RoutingRoute $route, $controller, $method)
            {
                $parameters = $this->resolveParameters($route, $controller, $method);
                EventPlanActionFailuresTest::arm();

                return $controller->callAction($method, $parameters);
            }
        });
        DB::connection()->beforeExecuting(static function (): void {
            $failure = self::$armed;
            if ($failure !== null) {
                self::$armed = null;
                throw $failure;
            }
        });
        Log::listen(function (MessageLogged $message): void {
            $this->logged[] = [$message->level, $message->message, $message->context];
        });
    }

    public static function arm(): void
    {
        self::$armed = self::$pending;
        self::$pending = null;
    }

    #[Test]
    public function test_an_unexpected_error_in_any_action_answers_its_own_message_and_is_logged_with_its_ids(): void
    {
        $values = $this->contextValues();
        foreach ($this->routes() as $action => [$method, $uri]) {
            [$status, $answer, $logMessage, $keys] = self::FAILURES[$action];
            $response = $this->failing($method, $uri, $action, new \RuntimeException(self::ERROR));

            $response->assertStatus($status);
            $this->assertSame(['value' => false, 'result' => $answer, 'code' => $status], $response->json(), $action);
            $errors = [];
            foreach ($this->logged as [$level, $message, $context]) {
                if ($level === 'error') {
                    unset($context['request_id']); // every log entry's (core's request context), not the action's
                    $errors[] = [$level, $message, $context];
                }
            }
            $expected = [];
            foreach ($keys as $key) {
                $expected[$key] = $values[$key];
            }
            $this->assertEquals([['error', $logMessage, $expected]], $errors, $action);
        }
    }

    #[Test]
    public function test_an_http_error_in_any_action_keeps_its_status(): void
    {
        foreach ($this->routes() as $action => [$method, $uri]) {
            $this->failing($method, $uri, $action, new HttpException(409, 'injected conflict'))
                ->assertStatus(409);
        }
    }

    #[Test]
    public function test_a_validation_error_in_any_action_is_a_422_with_its_message(): void
    {
        foreach ($this->routes() as $action => [$method, $uri]) {
            $response = $this->failing($method, $uri, $action, ValidationException::withMessages(['injected' => 'injected invalid']));
            $response->assertStatus(422);
            $this->assertStringContainsString('injected invalid', (string) $response->getContent(), $action);
        }
    }

    #[Test]
    public function test_every_routed_action_has_its_failure_answer(): void
    {
        $this->assertSame(array_keys(self::FAILURES), array_keys($this->routes()));
    }

    private function failing(string $method, string $uri, string $action, \Throwable $failure): \Illuminate\Testing\TestResponse
    {
        $this->logged = [];
        self::$pending = $failure;
        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->json($method, $uri, $this->body($action));
        // the action reached the database (else the answer above says nothing about its handling)
        $this->assertNull(self::$pending, "{$action}: the action did not start");
        $this->assertNull(self::$armed, "{$action}: the action made no query");

        return $response;
    }

    /** @return array<string, array{0: string, 1: string}> action => [method, uri], in route order */
    private function routes(): array
    {
        $params = [
            'id' => $this->plan->record_id, 'planId' => $this->seatPlan->record_id, 'tableId' => $this->table->record_id,
            'assignmentId' => 'assignment-x', 'patternId' => 'pattern-x', 'nodeId' => 'node-x', 'connId' => 'connection-x',
            'drawingId' => 'drawing-x', 'date' => '2026-12-08', 'year' => '2026', 'month' => '12',
        ];
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getActionName(), EventPlanningController::class.'@')) {
                continue;
            }
            $action = $route->getActionMethod();
            $uri = preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $params[$m[1]], $route->uri());
            $routes[$action] = [array_values(array_diff($route->methods(), ['HEAD']))[0], '/'.$uri.($action === 'search' ? '?q=plan' : '')];
        }
        // in the table's order, then any action the table lacks (so a missing or extra one shows)
        $ordered = [];
        foreach (array_keys(self::FAILURES) as $action) {
            if (isset($routes[$action])) {
                $ordered[$action] = $routes[$action];
                unset($routes[$action]);
            }
        }

        return $ordered + $routes;
    }

    /** @return array<string, mixed> */
    private function contextValues(): array
    {
        return [
            'event_plan_id' => $this->plan->record_id, 'seat_plan_id' => $this->seatPlan->record_id,
            'table_id' => $this->table->record_id, 'assignment_id' => 'assignment-x', 'pattern_id' => 'pattern-x',
            'node_id' => 'node-x', 'connection_id' => 'connection-x', 'drawing_id' => 'drawing-x',
            'date' => '2026-12-08', 'year' => 2026, 'month' => 12, 'error' => self::ERROR, 'user_id' => $this->owner->record_id,
        ];
    }

    /** @return array<string, mixed> a body the action's form request accepts (the others read theirs after the failure) */
    private function body(string $action): array
    {
        return match ($action) {
            'store' => ['title' => 'Plan'],
            'storeRecurringPattern' => ['name' => 'Weekly', 'recurrence_type' => 'daily', 'start_date' => '2026-12-08'],
            'storeNode' => ['entity_type' => 'person', 'entity_id' => 'person-x'],
            'storeConnection' => ['from_node_id' => $this->nodes[0], 'to_node_id' => $this->nodes[1]],
            'storeSeatPlan' => ['name' => 'Seating 2'],
            'storeSeatTable' => ['name' => 'T2'],
            'storeSeatAssignment' => ['seat_table_id' => $this->table->record_id, 'guest_name' => 'Guest', 'seat_number' => 1],
            default => [],
        };
    }
}
