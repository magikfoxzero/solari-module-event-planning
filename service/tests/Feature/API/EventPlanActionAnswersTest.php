<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanDrawing;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the plan's smaller actions answer and keep: the search's limit, the calendar views'
 * dates, patterns, the graph, nodes, drawings, seat plans, deletes, check-in, a guest's position,
 * auto-assign's guest list, auto-arrange and the seat preset.
 */
class EventPlanActionAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-act', 'name' => 'Actions', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-act', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-act-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-act-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epactowner',
            'email' => 'epactowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $this->plan = $this->makePlan('Plan');
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-act', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        for ($i = 1; $i <= 3; $i++) {
            DB::table('people')->insert([
                'record_id' => "person-ep-act-{$i}", 'first_name' => 'P', 'last_name' => (string) $i, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function makePlan(string $title): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => $title,
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function planUrl(): string
    {
        return "/api/event-plans/{$this->plan->record_id}";
    }

    private function seatPlanUrl(): string
    {
        return $this->planUrl()."/seat-plans/{$this->seatPlan->record_id}";
    }

    private function table(string $name): SeatTable
    {
        $id = $this->asOwner()->postJson($this->seatPlanUrl().'/tables', ['name' => $name, 'table_type' => 'round'])->assertStatus(201)->json('result.table.record_id');

        return SeatTable::findOrFail($id);
    }

    private function seat(SeatTable $table, int $seat, string $personId): string
    {
        return $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table->record_id, 'seat_number' => $seat, 'person_id' => $personId])
            ->assertStatus(201)->json('result.assignment.record_id');
    }

    private function node(string $personId): string
    {
        return $this->asOwner()->postJson($this->planUrl().'/nodes', ['entity_type' => 'person', 'entity_id' => $personId])->assertStatus(201)->json('result.node.record_id');
    }

    private function connect(string $from, string $to): string
    {
        return $this->asOwner()->postJson($this->planUrl().'/connections', ['from_node_id' => $from, 'to_node_id' => $to])->assertStatus(201)->json('result.connection.record_id');
    }

    #[Test]
    public function test_the_search_answers_twenty_plans_at_most(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->makePlan("Gala {$i}");
        }

        $this->assertCount(20, $this->asOwner()->getJson('/api/event-plans/search?q=Gala')->assertOk()->json('result.event_plans'));
    }

    #[Test]
    public function test_the_day_and_week_views_answer_their_dates(): void
    {
        $this->asOwner()->getJson($this->planUrl().'/calendar/day/2026-12-10')->assertOk()->assertJsonPath('result.date', '2026-12-10');
        $this->asOwner()->getJson($this->planUrl().'/calendar/week/2026-12-10')->assertOk()
            ->assertJsonPath('result.week_start', '2026-12-07')
            ->assertJsonPath('result.week_end', '2026-12-13');
    }

    #[Test]
    public function test_a_date_with_a_trailing_newline_is_refused(): void
    {
        // PCRE's $ matches before a final newline: the pattern takes it, the parse does not
        foreach (['day', 'week'] as $view) {
            $this->asOwner()->getJson($this->planUrl()."/calendar/{$view}/2026-12-10%0A")
                ->assertStatus(422)->assertJson(['value' => false, 'result' => 'Invalid date: expected YYYY-MM-DD', 'code' => 422]);
        }
    }

    #[Test]
    public function test_patterns_are_listed_and_repeat_every_period_unless_sent(): void
    {
        $every = $this->asOwner()->postJson($this->planUrl().'/recurring-patterns', ['name' => 'Every', 'recurrence_type' => 'daily', 'start_date' => '2026-12-10'])
            ->assertStatus(201)->json('result.pattern');
        $third = $this->asOwner()->postJson($this->planUrl().'/recurring-patterns', ['name' => 'Third', 'recurrence_type' => 'daily', 'start_date' => '2026-12-10', 'interval_value' => 3])
            ->assertStatus(201)->json('result.pattern');
        $this->assertSame([1, 3], [$every['interval_value'], $third['interval_value']]);

        $listed = $this->asOwner()->getJson($this->planUrl().'/recurring-patterns')->assertOk()->json('result.patterns');
        $names = array_column($listed, 'name');
        sort($names);
        $this->assertSame(['Every', 'Third'], $names);
    }

    #[Test]
    public function test_the_graph_answers_the_canvas_state(): void
    {
        $this->plan->update(['canvas_state' => ['zoom' => 2]]);

        $this->asOwner()->getJson($this->planUrl().'/graph')->assertOk()->assertJsonPath('result.canvas_state.zoom', 2);
    }

    #[Test]
    public function test_deleting_a_node_takes_its_own_connections_only(): void
    {
        [$a, $b, $c] = [$this->node('person-ep-act-1'), $this->node('person-ep-act-2'), $this->node('person-ep-act-3')];
        $ab = $this->connect($a, $b);
        $bc = $this->connect($b, $c);

        $this->asOwner()->deleteJson($this->planUrl()."/nodes/{$a}")->assertOk()->assertJsonPath('result.message', 'Node deleted successfully');

        $this->assertNull(EventPlanConnection::find($ab));
        $this->assertNotNull(EventPlanConnection::find($bc), "another node's connection went with it");
    }

    #[Test]
    public function test_node_positions_need_a_list_and_are_saved(): void
    {
        $a = $this->node('person-ep-act-1');

        $this->asOwner()->putJson($this->planUrl().'/nodes/positions', ['positions' => []])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The positions field is required.', 'code' => 422]);
        $this->asOwner()->putJson($this->planUrl().'/nodes/positions', ['positions' => [['node_id' => $a, 'x' => 7, 'y' => 8]]])
            ->assertOk()->assertJsonPath('result.message', 'Positions updated successfully');

        $node = EventPlanNode::findOrFail($a);
        $this->assertEquals([7, 8], [$node->x, $node->y]);
    }

    #[Test]
    public function test_a_drawing_is_answered_and_deleted(): void
    {
        $drawing = $this->asOwner()->postJson($this->planUrl().'/drawings', ['tool' => 'pencil', 'points' => [[1, 2], [3, 4]]])
            ->assertStatus(201)->json('result.drawing.record_id');
        $this->assertNotNull(EventPlanDrawing::find($drawing));

        $this->asOwner()->deleteJson($this->planUrl()."/drawings/{$drawing}")->assertOk()->assertJsonPath('result.message', 'Drawing deleted successfully');
        $this->assertNull(EventPlanDrawing::find($drawing));
    }

    #[Test]
    public function test_seat_plans_are_listed_and_shown_with_their_tables_and_guests(): void
    {
        $table = $this->table('T');
        $guest = $this->seat($table, 1, 'person-ep-act-1');

        $this->asOwner()->getJson($this->planUrl().'/seat-plans')->assertOk()
            ->assertJsonPath('result.seat_plans.0.tables.0.record_id', $table->record_id)
            ->assertJsonPath('result.seat_plans.0.tables.0.assignments.0.record_id', $guest);
        $this->asOwner()->getJson($this->seatPlanUrl())->assertOk()
            ->assertJsonPath('result.seat_plan.tables.0.assignments.0.person.record_id', 'person-ep-act-1');
    }

    #[Test]
    public function test_a_seat_plan_keeps_the_layout_sent_and_is_answered_when_stored_and_updated(): void
    {
        $theater = $this->asOwner()->postJson($this->planUrl().'/seat-plans', ['name' => 'Talk', 'layout_type' => 'theater'])->assertStatus(201)->json('result.seat_plan');
        $plain = $this->asOwner()->postJson($this->planUrl().'/seat-plans', ['name' => 'Dinner'])->assertStatus(201)->json('result.seat_plan');
        $this->assertSame(['theater', 'banquet'], [$theater['layout_type'], $plain['layout_type']]);
        $this->assertSame('theater', SeatPlan::findOrFail($theater['record_id'])->layout_type);

        $this->asOwner()->putJson($this->planUrl()."/seat-plans/{$theater['record_id']}", ['name' => 'Keynote'])
            ->assertOk()->assertJsonPath('result.seat_plan.name', 'Keynote');
        $this->assertSame('Keynote', SeatPlan::findOrFail($theater['record_id'])->name);
    }

    #[Test]
    public function test_deleting_a_seat_plan_locks_its_tables_first(): void
    {
        $this->table('T');
        $statements = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($statements): void {
            $statements->append(['sql' => strtolower(str_replace(['"', '`'], '', $query->sql)), 'bindings' => array_values($query->bindings)]);
        });

        $this->asOwner()->deleteJson($this->seatPlanUrl())->assertOk()->assertJsonPath('result.message', 'Seat plan deleted successfully');

        $lock = $firstWrite = null;
        foreach ($statements as $i => $s) {
            if ($lock === null && str_starts_with($s['sql'], 'select * from seat_tables ') && str_contains($s['sql'], 'order by record_id')
                && in_array($this->seatPlan->record_id, $s['bindings'], true)) {
                $lock = $i;
            }
            // not the write lock SQLite's WriteLock::transaction takes first (a no-op UPDATE ... where 0 = 1; R8)
            if ($firstWrite === null && preg_match('/^(update|delete|insert) /', $s['sql']) && ! str_contains($s['sql'], 'where 0 = 1')) {
                $firstWrite = $i;
            }
        }
        $this->assertNotNull($lock, 'the tables were never locked');
        $this->assertNotNull($firstWrite);
        $this->assertLessThan($firstWrite, $lock, 'the tables are locked after the delete began');
        $this->assertNull(SeatPlan::find($this->seatPlan->record_id));
    }

    #[Test]
    public function test_each_delete_answers_its_message(): void
    {
        $table = $this->table('T');
        $other = $this->table('U');
        $guest = $this->seat($table, 1, 'person-ep-act-1');
        $connection = $this->connect($this->node('person-ep-act-1'), $this->node('person-ep-act-2'));
        $pattern = $this->asOwner()->postJson($this->planUrl().'/recurring-patterns', ['name' => 'Every', 'recurrence_type' => 'daily', 'start_date' => '2026-12-10'])
            ->assertStatus(201)->json('result.pattern.record_id');

        $this->asOwner()->deleteJson($this->seatPlanUrl()."/assignments/{$guest}")->assertOk()->assertJsonPath('result.message', 'Assignment removed successfully');
        $this->asOwner()->deleteJson($this->seatPlanUrl()."/tables/{$other->record_id}")->assertOk()->assertJsonPath('result.message', 'Table deleted successfully');
        $this->asOwner()->deleteJson($this->planUrl()."/connections/{$connection}")->assertOk()->assertJsonPath('result.message', 'Connection deleted successfully');
        $this->asOwner()->deleteJson($this->planUrl()."/recurring-patterns/{$pattern}")->assertOk()->assertJsonPath('result.message', 'Recurring pattern deleted successfully');
    }

    #[Test]
    public function test_check_in_and_its_undo_answer_the_guest(): void
    {
        $guest = $this->seat($this->table('T'), 1, 'person-ep-act-1');

        $this->asOwner()->postJson($this->seatPlanUrl()."/check-in/{$guest}")->assertOk()->assertJsonPath('result.assignment.checked_in', true);
        $this->assertTrue(SeatAssignment::findOrFail($guest)->checked_in);
        $this->asOwner()->postJson($this->seatPlanUrl()."/undo-check-in/{$guest}")->assertOk()->assertJsonPath('result.assignment.checked_in', false);
        $this->assertFalse(SeatAssignment::findOrFail($guest)->checked_in);
    }

    #[Test]
    public function test_a_guest_position_is_answered_when_set_and_reset(): void
    {
        $guest = $this->seat($this->table('T'), 1, 'person-ep-act-1');

        $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$guest}/position", ['seat_x' => 3, 'seat_y' => 4])->assertOk()
            ->assertJsonPath('result.assignment.seat_x', 3)
            ->assertJsonPath('result.assignment.custom_position', true);
        $this->asOwner()->postJson($this->seatPlanUrl()."/assignments/{$guest}/reset-position")->assertOk()
            ->assertJsonPath('result.assignment.seat_x', null)
            ->assertJsonPath('result.assignment.custom_position', false);
    }

    #[Test]
    public function test_auto_assign_needs_a_list_of_guests(): void
    {
        $this->table('T');

        $this->asOwner()->postJson($this->seatPlanUrl().'/auto-assign', ['guest_ids' => []])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The guest ids field is required.', 'code' => 422]);
        $this->assertSame(0, SeatAssignment::count());
    }

    #[Test]
    public function test_auto_arrange_lays_a_banquet_plans_tables_out_and_answers_them(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->table($name);
        }

        $tables = $this->asOwner()->postJson($this->seatPlanUrl().'/auto-arrange')->assertOk()->json('result.seat_plan.tables');

        // two columns 200 apart from (100, 100), the second row shifted by half a column
        $expected = ['100,100', '200,300', '300,100'];
        $answered = array_map(fn (array $t): string => ((int) $t['x']).','.((int) $t['y']), $tables);
        sort($answered);
        $this->assertSame($expected, $answered);
        $stored = SeatTable::where('seat_plan_id', $this->seatPlan->record_id)->get()->map(fn (SeatTable $t): string => ((int) $t->x).','.((int) $t->y))->all();
        sort($stored);
        $this->assertSame($expected, $stored);
    }

    #[Test]
    public function test_the_seat_preset_answers_the_table_as_stored_with_its_guests(): void
    {
        $table = $this->table('T');
        $this->seat($table, 1, 'person-ep-act-1');
        $done = false;
        DB::connection()->beforeExecuting(function (string $query) use ($table, &$done): void {
            if (! $done && str_starts_with(strtolower(str_replace(['"', '`'], '', $query)), 'update seat_assignments') && $this->inAction('applyPresetPositions')) {
                $done = true;
                // another request renames the table while the preset is applied
                DB::table('seat_tables')->where('record_id', $table->record_id)->update(['name' => 'Renamed']);
            }
        });

        $this->asOwner()->postJson($this->seatPlanUrl()."/tables/{$table->record_id}/apply-preset")->assertOk()
            ->assertJsonPath('result.table.name', 'Renamed')
            ->assertJsonPath('result.table.assignments.0.person.record_id', 'person-ep-act-1');
        $this->assertTrue($done);
    }

    private function inAction(string $action): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === EventPlanningController::class && $frame['function'] === $action) {
                return true;
            }
        }

        return false;
    }
}
