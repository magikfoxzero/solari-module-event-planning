<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * /api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}… and …/assignments/{assignmentId}…
 * checked access to plan {id}, then looked the table or assignment up by {planId} alone, never
 * checking that seat plan {planId} belongs to plan {id}. With write access to her own plan, a
 * member could read the guests of a colleague's private plan (…/tables/{tableId}/seats) and
 * rename, move, delete, check in and re-seat its tables and guests by putting her plan's id in
 * the URL with the other plan's seat-plan, table and assignment ids (reproduced 2026-11-29).
 * Every sub-resource is now looked up through the seat plan of the plan in the URL: 404 otherwise.
 */
class EventPlanSeatScopeTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $member;

    /** her own plan, and the colleague's private one */
    private EventPlan $mine;

    private EventPlan $theirs;

    /** @var array{plan: SeatPlan, table: SeatTable, seat: SeatAssignment} */
    private array $my;

    /** @var array{plan: SeatPlan, table: SeatTable, seat: SeatAssignment} */
    private array $their;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-ss', 'name' => 'SS', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-ss', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = \NewSolari\Identity\Models\Permission::create([
                'record_id' => "perm-ep-ss-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        foreach (['owner', 'member'] as $name) {
            $this->{$name} = IdentityUser::create([
                'record_id' => "user-ep-ss-{$name}", 'partition_id' => $this->partition->record_id,
                'username' => "epss{$name}", 'email' => "epss{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            $this->{$name}->partitions()->attach($this->partition->record_id);
            $group->addUser($this->{$name}->record_id);
        }

        $this->theirs = $this->plan($this->owner, 'Their private plan');
        $this->mine = $this->plan($this->member, 'My plan');
        $this->their = $this->seating($this->theirs, 'their');
        $this->my = $this->seating($this->mine, 'my');
    }

    private function plan(IdentityUser $owner, string $title): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id,
            'title' => $title, 'status' => 'planning', 'is_public' => false, 'created_by' => $owner->record_id,
        ]);
    }

    private function seating(EventPlan $plan, string $prefix): array
    {
        $p = $this->partition->record_id;
        $seatPlan = SeatPlan::create(['record_id' => "sp-{$prefix}", 'partition_id' => $p, 'event_plan_id' => $plan->record_id, 'name' => "{$prefix} seating", 'layout_type' => 'banquet']);
        $table = SeatTable::create(['record_id' => "st-{$prefix}", 'partition_id' => $p, 'seat_plan_id' => $seatPlan->record_id, 'name' => "{$prefix} table", 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 10, 'y' => 20]);
        $seat = SeatAssignment::create(['record_id' => "sa-{$prefix}", 'partition_id' => $p, 'seat_table_id' => $table->record_id, 'seat_number' => 1, 'guest_name' => "{$prefix} guest", 'rsvp_status' => 'confirmed']);

        return ['plan' => $seatPlan, 'table' => $table, 'seat' => $seat];
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    /** Every row of the other plan's seating, as stored. */
    private function theirRows(): array
    {
        return [
            DB::table('seat_plans')->where('record_id', $this->their['plan']->record_id)->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('seat_tables')->where('seat_plan_id', $this->their['plan']->record_id)->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('seat_assignments')->where('seat_table_id', $this->their['table']->record_id)->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /**
     * Every route with a {planId}, with a request that would succeed on the plan's own seating.
     *
     * @return array<string, array{0: string, 1: string, 2: array}> "METHOD uri" => [method, uri, body]
     */
    private function seatRoutes(): array
    {
        return [
            'GET api/event-plans/{id}/seat-plans/{planId}' => ['GET', 'api/event-plans/{id}/seat-plans/{planId}', []],
            'GET api/event-plans/{id}/seat-plans/{planId}/stats' => ['GET', 'api/event-plans/{id}/seat-plans/{planId}/stats', []],
            'GET api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seats' => ['GET', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seats', []],
            'PUT api/event-plans/{id}/seat-plans/{planId}' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}', ['name' => 'Hijacked']],
            'DELETE api/event-plans/{id}/seat-plans/{planId}' => ['DELETE', 'api/event-plans/{id}/seat-plans/{planId}', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/auto-arrange' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/auto-arrange', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/tables' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/tables', ['name' => 'Extra', 'table_type' => 'round', 'capacity' => 4]],
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/positions' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}/tables/positions', ['positions' => [['table_id' => '{tableId}', 'x' => 999, 'y' => 999]]]],
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}', ['name' => 'Hijacked']],
            'DELETE api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}' => ['DELETE', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/assignments', ['seat_table_id' => '{tableId}', 'seat_number' => 2, 'guest_name' => 'Intruder']],
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments/bulk' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/assignments/bulk', ['assignments' => [['seat_table_id' => '{tableId}', 'seat_number' => 3, 'guest_name' => 'Intruder']]]],
            'POST api/event-plans/{id}/seat-plans/{planId}/auto-assign' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/auto-assign', ['guest_ids' => ['Intruder'], 'by_person' => false]],
            'PUT api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}', ['guest_name' => 'Hijacked']],
            'DELETE api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}' => ['DELETE', 'api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/check-in/{assignmentId}' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/check-in/{assignmentId}', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/undo-check-in/{assignmentId}' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/undo-check-in/{assignmentId}', []],
            'PUT api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/position' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/position', ['seat_x' => 5, 'seat_y' => 6]],
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/reset-position' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/reset-position', []],
            'POST api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/apply-preset' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/apply-preset', []],
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seat-position' => ['PUT', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seat-position', ['seat_number' => 1, 'x' => 5, 'y' => 6]],
            'POST api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/reset-seat-positions' => ['POST', 'api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/reset-seat-positions', []],
        ];
    }

    private function url(string $uri, array $ids): string
    {
        return '/'.strtr($uri, $ids);
    }

    private function body(array $body, array $ids): array
    {
        array_walk_recursive($body, function (&$value) use ($ids) {
            if (is_string($value)) {
                $value = strtr($value, $ids);
            }
        });

        return $body;
    }

    public function test_the_sweep_covers_every_seat_route(): void
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->getActionName(), EventPlanningController::class.'@') && str_contains($route->uri(), '{planId}')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $routes[] = "{$method} {$route->uri()}";
                }
            }
        }
        sort($routes);
        $listed = array_keys($this->seatRoutes());
        sort($listed);
        $this->assertSame($routes, $listed, 'a seat route was added or removed: add it to seatRoutes()');
    }

    public function test_another_plans_seating_is_not_reachable_through_my_plan(): void
    {
        $before = $this->theirRows();
        $base = [
            '{id}' => $this->mine->record_id, // write access: her own plan
            '{planId}' => $this->their['plan']->record_id,
            '{tableId}' => $this->their['table']->record_id,
            '{assignmentId}' => $this->their['seat']->record_id,
        ];
        // her own seat plan with the other plan's table / assignment
        $mixed = ['{planId}' => $this->my['plan']->record_id] + $base;

        $wrong = [];
        foreach (['their seat plan' => $base, 'my seat plan, their table' => $mixed] as $case => $ids) {
            foreach ($this->seatRoutes() as $name => [$method, $uri, $body]) {
                if ($case !== 'their seat plan' && ! str_contains($uri, '{tableId}') && ! str_contains($uri, '{assignmentId}')
                    && ! str_contains(json_encode($body), '{tableId}')) {
                    continue; // only her own seat plan in the URL: nothing of theirs to reach
                }
                // each request on the same seating: a delete must not hide what a later route does
                DB::beginTransaction();
                $response = $this->as($this->member)->json($method, $this->url($uri, $ids), $this->body($body, $ids));
                $changed = $this->theirRows() != $before;
                DB::rollBack();
                $content = (string) $response->getContent();
                // 404: not a seat plan / table / assignment of her plan; 422: a table id in the
                // body that is not a table of that seat plan (LinkedRecordRules::tableOfSeatPlan)
                $expected = str_contains(json_encode($body), '{tableId}') ? [404, 422] : [404];
                if ($changed || ! in_array($response->status(), $expected, true)
                    || str_contains($content, 'their guest') || str_contains($content, 'their table')) {
                    $wrong[] = "{$case}: {$name} -> {$response->status()}".($changed ? ' CHANGED their seating' : '').' '.substr($content, 0, 120);
                }
            }
        }

        $this->assertSame([], $wrong, "reached the other plan's seating:\n".implode("\n", $wrong));
        $this->assertEquals($before, $this->theirRows(), 'nothing of the other plan changed');
        $this->assertSame(1, SeatAssignment::where('seat_table_id', $this->their['table']->record_id)->count());
    }

    public function test_the_routes_still_work_on_the_plans_own_seating(): void
    {
        $ids = [
            '{id}' => $this->mine->record_id,
            '{planId}' => $this->my['plan']->record_id,
            '{tableId}' => $this->my['table']->record_id,
            '{assignmentId}' => $this->my['seat']->record_id,
        ];
        $deleting = ['DELETE api/event-plans/{id}/seat-plans/{planId}', 'DELETE api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}', 'DELETE api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}'];

        foreach ($this->seatRoutes() as $name => [$method, $uri, $body]) {
            if (in_array($name, $deleting, true)) {
                continue; // last, below
            }
            $response = $this->as($this->member)->json($method, $this->url($uri, $ids), $this->body($body, $ids));
            $this->assertContains($response->status(), [200, 201], "{$name} -> ".$response->getContent());
        }
        $seats = $this->as($this->member)->getJson($this->url('api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seats', $ids));
        $this->assertContains('Hijacked', array_column($seats->json('result.table.assignments'), 'guest_name'), 'her own guest, renamed above');

        foreach (array_reverse($deleting) as $name) {
            [$method, $uri] = $this->seatRoutes()[$name];
            $this->as($this->member)->json($method, $this->url($uri, $ids))->assertOk();
        }
    }
}
