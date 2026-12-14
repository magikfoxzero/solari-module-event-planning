<?php

namespace Tests\Feature\API;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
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
 * The plan's update actions: a calendar month's bounds, a pattern's preview and update, a
 * connection's update, a table's seat positions, and a guest's move under the tables' locks
 * (both tables locked up front, a table locked once, a guest moved meanwhile judged where it is).
 */
class EventPlanUpdateAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-upd', 'name' => 'Updates', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-upd', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-upd-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-upd-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epupdowner',
            'email' => 'epupdowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-upd', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        for ($i = 1; $i <= 2; $i++) {
            DB::table('people')->insert([
                'record_id' => "person-ep-upd-{$i}", 'first_name' => 'P', 'last_name' => (string) $i, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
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

    private function table(string $name, int $capacity = 4): SeatTable
    {
        $id = $this->asOwner()->postJson($this->seatPlanUrl().'/tables', ['name' => $name, 'table_type' => 'round', 'capacity' => $capacity])
            ->assertStatus(201)->json('result.table.record_id');

        return SeatTable::findOrFail($id);
    }

    private function seat(SeatTable $table, int $seat, string $personId): string
    {
        return $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table->record_id, 'seat_number' => $seat, 'person_id' => $personId])
            ->assertStatus(201)->json('result.assignment.record_id');
    }

    private function pattern(): string
    {
        return RecurringEventPattern::create([
            'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Standup',
            'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10',
            'event_template' => ['title' => 'Standup', 'start_time' => '09:00'],
        ])->record_id;
    }

    /**
     * The table-lock statements (Seating::lockTables(): record_id IN ... ORDER BY record_id; FOR
     * UPDATE on MySQL, which SQLite's grammar leaves out) and the guest's re-read, in order.
     *
     * @return list<array{kind: string, bindings: list<mixed>}>
     */
    private function locksDuring(Closure $act): array
    {
        $statements = new \ArrayObject;
        DB::listen(function (QueryExecuted $query) use ($statements): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
            if (str_starts_with($sql, 'select * from seat_tables ') && str_contains($sql, 'order by record_id')) {
                $statements->append(['kind' => 'tables', 'bindings' => array_values($query->bindings)]);
            } elseif (str_starts_with($sql, 'select * from seat_assignments ') && str_contains($sql, 'record_id = ?')) {
                $statements->append(['kind' => 'guest', 'bindings' => array_values($query->bindings)]);
            }
        });
        $act();

        return array_values($statements->getArrayCopy());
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

    #[Test]
    public function test_a_guest_seated_is_answered_with_the_person_and_keeps_the_rsvp_sent(): void
    {
        $table = $this->table('Four');

        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table->record_id, 'seat_number' => 1, 'person_id' => 'person-ep-upd-1', 'rsvp_status' => 'confirmed'])
            ->assertStatus(201)
            ->assertJsonPath('result.assignment.person.record_id', 'person-ep-upd-1')
            ->assertJsonPath('result.assignment.rsvp_status', 'confirmed')
            ->assertJsonPath('result.message', 'Guest assigned successfully');
        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', ['seat_table_id' => $table->record_id, 'seat_number' => 2, 'guest_name' => 'Walk-in'])
            ->assertStatus(201)->assertJsonPath('result.assignment.rsvp_status', 'pending');
        $this->assertSame(['confirmed', 'pending'], SeatAssignment::where('seat_table_id', $table->record_id)->orderBy('seat_number')->pluck('rsvp_status')->all());
    }

    #[Test]
    public function test_a_calendar_month_is_one_of_1_to_12_in_the_years_1900_to_2200(): void
    {
        foreach (['2027/1', '1900/6', '2200/6', '2027/12'] as $month) {
            $this->asOwner()->getJson($this->planUrl()."/calendar/month/{$month}")->assertOk();
        }
        foreach (['2027/0', '2027/13', '1899/6', '2201/6'] as $month) {
            $this->asOwner()->getJson($this->planUrl()."/calendar/month/{$month}")
                ->assertStatus(422)->assertJson(['value' => false, 'result' => 'Invalid year or month', 'code' => 422]);
        }
    }

    #[Test]
    public function test_a_preview_shows_ten_dates_with_the_pattern_and_refuses_a_start_that_is_not_a_date(): void
    {
        $pattern = $this->pattern();
        $url = $this->planUrl()."/recurring-patterns/{$pattern}/preview";

        $preview = $this->asOwner()->getJson($url)->assertOk();
        $preview->assertJsonPath('result.pattern.record_id', $pattern);
        $this->assertCount(10, $preview->json('result.instances'));

        $this->asOwner()->getJson($url.'?start_from=next%20blursday')
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The start from field must be a valid date.', 'code' => 422]);
    }

    #[Test]
    public function test_a_pattern_is_renamed_and_answered_and_times_sent_beside_its_dates_are_not_its_own(): void
    {
        $pattern = $this->pattern();
        $url = $this->planUrl()."/recurring-patterns/{$pattern}";

        $this->asOwner()->putJson($url, ['name' => 'Retro'])->assertOk()->assertJsonPath('result.pattern.name', 'Retro');
        $this->assertSame('Retro', RecurringEventPattern::findOrFail($pattern)->name);

        // a pattern's times are its template's: a start_time and end_time beside its dates are
        // not checked against each other (DateOrder withTimes: false)
        $this->asOwner()->putJson($url, ['start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '10:00', 'end_time' => '09:00'])
            ->assertOk()->assertJsonPath('result.pattern.end_date', fn ($date) => str_starts_with((string) $date, '2026-12-10'));
    }

    #[Test]
    public function test_a_connection_update_is_saved_and_answered(): void
    {
        $nodes = [];
        foreach (['person-ep-upd-1', 'person-ep-upd-2'] as $person) {
            $nodes[] = $this->asOwner()->postJson($this->planUrl().'/nodes', ['entity_type' => 'person', 'entity_id' => $person])->assertStatus(201)->json('result.node.record_id');
        }
        $connection = $this->asOwner()->postJson($this->planUrl().'/connections', ['from_node_id' => $nodes[0], 'to_node_id' => $nodes[1]])
            ->assertStatus(201)->json('result.connection.record_id');

        $this->asOwner()->putJson($this->planUrl()."/connections/{$connection}", ['from_side' => 'top'])
            ->assertOk()->assertJsonPath('result.connection.record_id', $connection)->assertJsonPath('result.connection.from_side', 'top');
        $this->assertSame('top', DB::table('event_plan_connections')->where('record_id', $connection)->value('from_side'));
    }

    #[Test]
    public function test_a_seat_position_inside_the_capacity_is_saved_and_reset_and_the_table_answered_with_its_guests(): void
    {
        $table = $this->table('Four', 4);
        $this->seat($table, 1, 'person-ep-upd-1');
        $url = $this->seatPlanUrl()."/tables/{$table->record_id}";

        $this->asOwner()->putJson("{$url}/seat-position", ['seat_number' => 2, 'x' => 5.5, 'y' => 6.5])
            ->assertOk()
            ->assertJsonPath('result.table.record_id', $table->record_id)
            ->assertJsonPath('result.table.assignments.0.person.record_id', 'person-ep-upd-1');
        $this->assertEquals(['2' => ['x' => 5.5, 'y' => 6.5]], $table->fresh()->custom_seat_positions);

        $this->asOwner()->putJson("{$url}/seat-position", ['seat_number' => 5, 'x' => 1, 'y' => 1])->assertStatus(422);
        $this->assertEquals(['2' => ['x' => 5.5, 'y' => 6.5]], $table->fresh()->custom_seat_positions, 'seat 5 of a 4-seat table');

        $this->asOwner()->postJson("{$url}/reset-seat-positions")
            ->assertOk()
            ->assertJsonPath('result.table.record_id', $table->record_id)
            ->assertJsonPath('result.table.assignments.0.person.record_id', 'person-ep-upd-1');
        $this->assertNull($table->fresh()->custom_seat_positions);
    }

    #[Test]
    public function test_a_guest_moved_to_another_table_has_both_tables_locked_before_it_is_read_again(): void
    {
        $from = $this->table('From');
        $to = $this->table('To');
        $guest = $this->seat($from, 1, 'person-ep-upd-1');

        $locks = $this->locksDuring(fn () => $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$guest}", ['seat_table_id' => $to->record_id, 'seat_number' => 3])
            ->assertOk()->assertJsonPath('result.assignment.person.record_id', 'person-ep-upd-1'));

        $tables = array_values(array_filter($locks, fn (array $s): bool => $s['kind'] === 'tables'));
        $this->assertNotEmpty($tables, 'no table was locked');
        $this->assertContains($from->record_id, $tables[0]['bindings'], 'the table the guest leaves is not locked up front');
        $this->assertContains($to->record_id, $tables[0]['bindings'], 'the table the guest joins is not locked up front');
        // the guest is read once before (the 404 check) and again under the locks
        $kinds = array_column($locks, 'kind');
        $firstLock = array_search('tables', $kinds, true);
        $lastGuestRead = array_search('guest', array_reverse($kinds, true), true);
        $this->assertNotFalse($lastGuestRead, 'the guest was never read');
        $this->assertGreaterThan($firstLock, $lastGuestRead, 'the guest is not read again under the locks');
        $this->assertSame([$to->record_id, 3], [SeatAssignment::findOrFail($guest)->seat_table_id, SeatAssignment::findOrFail($guest)->seat_number]);
    }

    #[Test]
    public function test_a_guest_changing_seat_at_its_table_locks_the_table_once(): void
    {
        $table = $this->table('Same');
        $guest = $this->seat($table, 1, 'person-ep-upd-1');

        $locks = $this->locksDuring(fn () => $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$guest}", ['seat_number' => 2])->assertOk());

        $tableLocks = array_filter($locks, fn (array $s): bool => $s['kind'] === 'tables' && in_array($table->record_id, $s['bindings'], true));
        $this->assertCount(1, $tableLocks, 'a table locked above is locked again');
        $this->assertSame(2, SeatAssignment::findOrFail($guest)->seat_number);
    }

    #[Test]
    public function test_a_guest_moved_meanwhile_to_another_table_changes_seat_there(): void
    {
        $from = $this->table('From');
        $elsewhere = $this->table('Elsewhere');
        $guest = $this->seat($from, 1, 'person-ep-upd-1');
        $done = false;
        DB::connection()->beforeStartingTransaction(function () use ($guest, $elsewhere, &$done): void {
            if (! $done && $this->inAction('updateSeatAssignment')) {
                $done = true;
                // another request moved the guest between this one's read and its lock
                DB::table('seat_assignments')->where('record_id', $guest)->update(['seat_table_id' => $elsewhere->record_id]);
            }
        });

        $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$guest}", ['seat_number' => 2])->assertOk();

        $this->assertTrue($done);
        $moved = SeatAssignment::findOrFail($guest);
        $this->assertSame([$elsewhere->record_id, 2], [$moved->seat_table_id, $moved->seat_number]);
    }
}
