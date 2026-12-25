<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Services\SeatPlanLayoutService;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The event-planning writes that read a record, then wrote the copy they read with no lock (D8C-R, lane R-C;
 * REVIEW8CR-A F1 and lane R-C's audit of EventPlanningController; the owner's rule of 2026-12-13, DECISIONS-8C: "an
 * update that loses a race with a soft delete answers 404 with the module's usual not-found body, and stores
 * nothing"; model verification/tla/updatedelete). A record soft-deleted in between (on its own, or with its plan,
 * whose delete cascades to its nodes, connections, patterns and seat plans, and on to tables and guests) was
 * written into and the answer was 200: the plan's own update, a pattern's update and generate (its events created
 * and its last_generated_date written), a node's and a connection's update, a seat plan's update and auto-arrange
 * (its tables' positions), a table's seat position and reset, a table's preset positions (its guests'), a guest's
 * position, reset, check-in and undo. Now each writes in one transaction under the record's row lock
 * (lockIfLive(); auto-arrange: its tables' locks, then the seat plan read after them): gone, its own 404, nothing
 * written. The write is made on the locked row, so a change committed in between is kept or overwritten by what
 * this request sent, not lost to the earlier read.
 *
 * The other request runs once, on its own instance, right after the action's read of the record (the model's
 * 'retrieved' event for that key), as in investigations' InvestigationCanvasWritesRaceASoftDeleteTest. The
 * records' ids are the ones the models gave them (a record_id sent to create() is not kept).
 */
class EventPlanWritesRaceASoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, class-string<BaseEntity>> the records by name */
    private const MODELS = [
        'plan' => EventPlan::class, 'pattern' => RecurringEventPattern::class, 'node' => EventPlanNode::class,
        'connection' => EventPlanConnection::class, 'seatplan' => SeatPlan::class, 't1' => SeatTable::class, 't2' => SeatTable::class,
        'a1' => SeatAssignment::class, 'a2' => SeatAssignment::class,
    ];

    private IdentityPartition $partition;

    private IdentityUser $owner;

    /** @var array<string, string> each record's id, by name */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-wr', 'name' => 'Race', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-wr', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-wr-{$action}", 'name' => "event-planning.{$action}", 'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan', 'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-wr-owner', 'partition_id' => $this->partition->record_id, 'username' => 'epwrowner',
            'email' => 'epwrowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $p = $this->partition->record_id;
        $plan = $this->ids['plan'] = EventPlan::create(['partition_id' => $p, 'title' => 'Old', 'status' => 'planning', 'is_public' => false,
            'created_by' => $this->owner->record_id])->record_id;
        $nodes = [];
        foreach (['a', 'b'] as $name) {
            DB::table('people')->insert(['record_id' => "person-ep-wr-{$name}", 'partition_id' => $p, 'first_name' => $name, 'last_name' => 'Guest',
                'created_by' => $this->owner->record_id, 'created_at' => now(), 'updated_at' => now()]);
            $nodes[$name] = EventPlanNode::create(['partition_id' => $p, 'event_plan_id' => $plan, 'entity_type' => 'person',
                'entity_id' => "person-ep-wr-{$name}", 'x' => 100, 'y' => 100, 'label_override' => 'Old'])->record_id;
        }
        $this->ids['node'] = $nodes['a'];
        $this->ids['connection'] = EventPlanConnection::create(['partition_id' => $p, 'event_plan_id' => $plan,
            'from_node_id' => $nodes['a'], 'to_node_id' => $nodes['b'], 'notes' => 'Old'])->record_id;
        $this->ids['pattern'] = RecurringEventPattern::create(['partition_id' => $p, 'event_plan_id' => $plan, 'name' => 'Old',
            'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10', 'event_template' => ['title' => 'Standup']])->record_id;
        $seatPlan = $this->ids['seatplan'] = SeatPlan::create(['partition_id' => $p, 'event_plan_id' => $plan, 'name' => 'Old', 'layout_type' => 'banquet'])->record_id;
        $this->ids['t1'] = SeatTable::create(['partition_id' => $p, 'seat_plan_id' => $seatPlan, 'name' => 'T1', 'table_number' => 1,
            'table_type' => 'round', 'capacity' => 10, 'x' => 7, 'y' => 7])->record_id;
        $this->ids['t2'] = SeatTable::create(['partition_id' => $p, 'seat_plan_id' => $seatPlan, 'name' => 'T2', 'table_number' => 2,
            'table_type' => 'round', 'capacity' => 10, 'x' => 7, 'y' => 7, 'custom_seat_positions' => ['1' => ['x' => 1, 'y' => 1]]])->record_id;
        $this->ids['a1'] = SeatAssignment::create(['partition_id' => $p, 'seat_table_id' => $this->ids['t1'], 'guest_name' => 'One',
            'seat_number' => 1, 'rsvp_status' => 'pending', 'seat_x' => 1.5, 'seat_y' => 1.5, 'custom_position' => true])->record_id;
        $checkedIn = new SeatAssignment(['partition_id' => $p, 'seat_table_id' => $this->ids['t1'], 'guest_name' => 'Two',
            'seat_number' => 2, 'rsvp_status' => 'pending']);
        $checkedIn->forceFill(['checked_in' => true, 'checked_in_at' => now()])->save();
        $this->ids['a2'] = $checkedIn->record_id;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: string, 5: string, 6: string, 7: string}>
     *  method, path under the plan ({name}: a record's id), body; the record deleted, the read the delete follows,
     *  the record whose field must stay (names), the field; the 404's text
     */
    public static function writes(): array
    {
        $s = '/seat-plans/{seatplan}';

        return [
            'plan update' => ['PUT', '', ['title' => 'New'], 'plan', 'plan', 'plan', 'title', 'Event plan not found'],
            'pattern update' => ['PUT', '/recurring-patterns/{pattern}', ['name' => 'New'], 'pattern', 'pattern', 'pattern', 'name', 'Recurring pattern not found'],
            'pattern generate' => ['POST', '/recurring-patterns/{pattern}/generate', ['limit' => 2], 'pattern', 'pattern', 'pattern', 'last_generated_date', 'Recurring pattern not found'],
            'node update' => ['PUT', '/nodes/{node}', ['label_override' => 'New'], 'node', 'node', 'node', 'label_override', 'Node not found'],
            'connection update' => ['PUT', '/connections/{connection}', ['notes' => 'New'], 'connection', 'connection', 'connection', 'notes', 'Connection not found'],
            'seat plan update' => ['PUT', $s, ['name' => 'New'], 'seatplan', 'seatplan', 'seatplan', 'name', 'Seat plan not found'],
            // after the route's read of the seat plan (its tables went with it: before, nothing was written and
            // the answer was 200; for a delete after the tables' read, see the arrangement's own test below)
            'seat plan auto-arrange' => ['POST', $s.'/auto-arrange', [], 'seatplan', 'seatplan', 't1', 'x', 'Seat plan not found'],
            'table seat position' => ['PUT', $s.'/tables/{t1}/seat-position', ['seat_number' => 1, 'x' => 5, 'y' => 6], 't1', 't1', 't1', 'custom_seat_positions', 'Table not found'],
            'table reset seat positions' => ['POST', $s.'/tables/{t2}/reset-seat-positions', [], 't2', 't2', 't2', 'custom_seat_positions', 'Table not found'],
            // after the guests' read (the route's, with the table), the table with its guests
            'table apply preset' => ['POST', $s.'/tables/{t1}/apply-preset', [], 't1', 'a1', 'a1', 'seat_x', 'Table not found'],
            'guest position' => ['PUT', $s.'/assignments/{a1}/position', ['seat_x' => 5, 'seat_y' => 6], 'a1', 'a1', 'a1', 'seat_x', 'Assignment not found'],
            'guest reset position' => ['POST', $s.'/assignments/{a1}/reset-position', [], 'a1', 'a1', 'a1', 'seat_x', 'Assignment not found'],
            'guest check-in' => ['POST', $s.'/check-in/{a1}', [], 'a1', 'a1', 'a1', 'checked_in', 'Assignment not found'],
            'guest undo check-in' => ['POST', $s.'/undo-check-in/{a2}', [], 'a2', 'a2', 'a2', 'checked_in', 'Assignment not found'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[Test]
    #[DataProvider('writes')]
    public function test_a_write_of_a_record_deleted_after_the_read_is_its_404_and_writes_nothing(
        string $method, string $path, array $body, string $deleted, string $read, string $kept, string $field, string $notFound
    ): void {
        $before = $this->stored($kept, $field);
        $ran = $this->afterTheRead($read, fn () => $this->find($deleted)->deleteWithValidation($this->owner->record_id)); // its own delete

        $response = $this->as()->json($method, $this->url($path), $body);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(
            [['value' => false, 'result' => $notFound, 'code' => 404], [$before, true], 0],
            [$response->json(), [$this->stored($kept, $field), $this->deleted($kept)], DB::table('events')->count()],
            'its 404; nothing written into the deleted row; no event generated'
        );
    }

    /** @param  array<string, mixed>  $body */
    #[Test]
    #[DataProvider('writes')]
    public function test_a_write_of_a_record_whose_plan_is_deleted_after_the_read_is_its_404_and_writes_nothing(
        string $method, string $path, array $body, string $deleted, string $read, string $kept, string $field, string $notFound
    ): void {
        $before = $this->stored($kept, $field);
        $ran = $this->afterTheRead($read, fn () => $this->find('plan')->deleteWithValidation($this->owner->record_id)); // with its plan

        $response = $this->as()->json($method, $this->url($path), $body);

        $this->assertTrue($ran(), 'the plan\'s delete ran');
        $this->assertSame(
            [['value' => false, 'result' => $notFound, 'code' => 404], [$before, true], 0],
            [$response->json(), [$this->stored($kept, $field), $this->deleted($kept)], DB::table('events')->count()],
            'its 404; deleted with its plan, nothing written; no event generated'
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> path, the record, the field, the answer's key */
    public static function fields(): array
    {
        return [
            'plan update' => ['', 'plan', 'title', 'event_plan'],
            'pattern update' => ['/recurring-patterns/{pattern}', 'pattern', 'name', 'pattern'],
            'node update' => ['/nodes/{node}', 'node', 'label_override', 'node'],
            'connection update' => ['/connections/{connection}', 'connection', 'notes', 'connection'],
            'seat plan update' => ['/seat-plans/{seatplan}', 'seatplan', 'name', 'seat_plan'],
        ];
    }

    #[Test]
    #[DataProvider('fields')]
    public function test_a_change_committed_after_the_read_is_overwritten_with_what_the_request_sent(
        string $path, string $record, string $field, string $key
    ): void {
        $ran = $this->afterTheRead($record, function () use ($record, $field): void {
            $other = $this->find($record);
            $other->setAttribute($field, 'Other'); // another request's change, committed
            $other->save();
        });

        // the value this request read: on the stale copy it was not dirty, so nothing was written
        $response = $this->as()->putJson($this->url($path), [$field => 'Old']);

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(
            [200, 'Old', 'Old'],
            [$response->status(), $response->json("result.{$key}.{$field}"), $this->stored($record, $field)],
            'stored as sent and answered as stored'
        );
    }

    #[Test]
    public function test_a_seat_position_stored_after_the_read_is_kept(): void
    {
        $ran = $this->afterTheRead('t1', function (): void {
            $other = $this->find('t1');
            $this->assertInstanceOf(SeatTable::class, $other);
            $other->setSeatPosition(2, 9, 9); // another request's seat 2
        });

        $response = $this->as()->putJson($this->url('/seat-plans/{seatplan}/tables/{t1}/seat-position'), ['seat_number' => 1, 'x' => 5, 'y' => 6]);

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $merged = ['1' => ['x' => 5, 'y' => 6], '2' => ['x' => 9, 'y' => 9]];
        $this->assertEquals([$merged, $merged], [$this->stored('t1', 'custom_seat_positions'), $response->json('result.table.custom_seat_positions')],
            'seat 2 kept, and answered as stored');
    }

    #[Test]
    public function test_an_arrangement_of_a_seat_plan_deleted_after_its_tables_were_read_is_a_404_and_writes_nothing(): void
    {
        // before: the arrangement read the tables, then wrote each copy (into the deleted rows); now the tables'
        // read is the lock, inside the arrangement's transaction, and the seat plan is read after it. In one
        // process this delete runs inside that transaction and is rolled back with its 404 (a real request's delete
        // commits on its own connection), so the rows' deleted flag is not asserted here: the other cases are.
        $ran = $this->afterTheRead('t1', fn () => $this->find('seatplan')->deleteWithValidation($this->owner->record_id));

        $response = $this->as()->postJson($this->url('/seat-plans/{seatplan}/auto-arrange'));

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(['value' => false, 'result' => 'Seat plan not found', 'code' => 404], $response->json());
        $this->assertSame([[7.0, 7.0], [7.0, 7.0]], [$this->position('t1'), $this->position('t2')], 'no table moved');
    }

    #[Test]
    public function test_a_preset_leaves_a_guest_removed_after_the_guests_read_as_it_was(): void
    {
        // the service under the table's lock (as the route calls it), its guests read; a guest's removal takes no
        // table lock (destroySeatAssignment), so it can land after the guests' read
        DB::transaction(function (): void {
            $table = $this->find('t1')->lockIfLive(['assignments']);
            $this->assertInstanceOf(SeatTable::class, $table);
            $this->find('a1')->deleteWithValidation($this->owner->record_id);
            (new SeatPlanLayoutService())->applyPresetPositions($table);
        });

        $this->assertSame([1.5, true, true], [$this->stored('a1', 'seat_x'), (bool) $this->stored('a1', 'custom_position'), $this->deleted('a1')],
            'nothing written into the removed guest');
        $this->assertNotNull($this->stored('a2', 'seat_x'), 'the other guest has its preset');
    }

    #[Test]
    public function test_a_preset_of_a_table_deleted_after_its_guests_were_written_is_its_404(): void
    {
        // the delete lands after the preset's last guest write, before the answer's read of the table as stored
        // (DECISIONS-8C case 2: that read treats a deleted row as 404; refresh() read it and answered 200). In one
        // process it runs inside the preset's transaction and commits with it, as a real delete would after it.
        $ran = false;
        $written = 0;
        $table = $this->ids['t1'];
        Event::listen('eloquent.updated: '.SeatAssignment::class, function (SeatAssignment $guest) use ($table, &$ran, &$written): void {
            if ($ran || $guest->seat_table_id !== $table || ++$written < 2) {
                return; // t1 has two guests
            }
            $ran = true;
            $this->find('t1')->deleteWithValidation($this->owner->record_id);
        });

        $response = $this->as()->postJson($this->url('/seat-plans/{seatplan}/tables/{t1}/apply-preset'));

        $this->assertTrue($ran, 'the delete ran');
        $this->assertSame(
            [['value' => false, 'result' => 'Table not found', 'code' => 404], false, true],
            [$response->json(), (bool) $this->stored('a1', 'custom_position'), $this->deleted('t1')],
            'its 404; the preset committed before the delete'
        );
    }

    #[Test]
    public function test_a_generate_leaves_the_callers_pattern_as_stored(): void
    {
        // the service writes the locked row; the caller's instance is given the stored row, in sync (not dirty), as
        // when the service wrote that instance itself: a later save() of it has nothing to write
        $pattern = $this->find('pattern');
        $this->assertInstanceOf(RecurringEventPattern::class, $pattern);

        (new \NewSolari\EventPlanning\Services\EventInstanceGeneratorService())->generateFromPattern($pattern, 1, null, false);

        $this->assertSame([[], $this->stored('pattern', 'last_generated_date')],
            [$pattern->getDirty(), $pattern->last_generated_date?->format(DATE_ATOM)], 'as stored, nothing dirty');
    }

    #[Test]
    public function test_an_arrangement_uses_the_layout_the_seat_plan_has_under_the_tables_locks(): void
    {
        $ran = $this->afterTheRead('seatplan', fn () => $this->find('seatplan')->update(['layout_type' => 'theater'])); // another request's change

        $response = $this->as()->postJson($this->url('/seat-plans/{seatplan}/auto-arrange'));

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $layouts = new SeatPlanLayoutService();
        $theater = $this->sorted($layouts->generateTheaterLayout(2));
        $this->assertNotEquals($this->sorted($layouts->generateBanquetLayout(2)), $theater, 'the two layouts differ');
        $this->assertEquals($theater, $this->sorted([
            ['x' => $this->position('t1')[0], 'y' => $this->position('t1')[1]], ['x' => $this->position('t2')[0], 'y' => $this->position('t2')[1]],
        ]), 'arranged as theater');
        $this->assertSame('theater', $response->json('result.seat_plan.layout_type'), 'answered as it is');
    }

    #[Test]
    public function test_a_generate_uses_the_rule_the_pattern_has_under_its_lock_and_answers_it_as_stored(): void
    {
        $ran = $this->afterTheRead('pattern', fn () => $this->find('pattern')->update(['interval_value' => 2])); // every other day now

        $response = $this->as()->postJson($this->url('/recurring-patterns/{pattern}/generate'), ['limit' => 3]);

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertSame(['2026-12-10', '2026-12-12', '2026-12-14'], DB::table('events')->orderBy('start_date')->pluck('start_date')
            ->map(fn (mixed $d): string => substr((string) $d, 0, 10))->all(), 'every other day, as the pattern is now');
        $stored = $this->find('pattern');
        $this->assertInstanceOf(RecurringEventPattern::class, $stored);
        $this->assertNotNull($stored->last_generated_date);
        $this->assertSame([2, $stored->last_generated_date->toDateString()], [$response->json('result.pattern.interval_value'), $response->json('result.pattern.last_generated_date')],
            'the pattern answered as stored');
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function url(string $path): string
    {
        return '/api/event-plans/'.$this->ids['plan'].preg_replace_callback('/\{([a-z0-9]+)\}/', fn (array $m): string => $this->ids[$m[1]], $path);
    }

    private function find(string $record): BaseEntity
    {
        return self::MODELS[$record]::query()->findOrFail($this->ids[$record]);
    }

    private function stored(string $record, string $field): mixed
    {
        $value = self::MODELS[$record]::query()->withoutGlobalScopes()->findOrFail($this->ids[$record])->getAttribute($field);

        return $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value;
    }

    private function deleted(string $record): bool
    {
        return (bool) self::MODELS[$record]::query()->withoutGlobalScopes()->findOrFail($this->ids[$record])->getAttribute('deleted');
    }

    /** @return array{0: float, 1: float} */
    private function position(string $table): array
    {
        return [(float) $this->stored($table, 'x'), (float) $this->stored($table, 'y')];
    }

    /**
     * @param  list<array{x: float|int, y: float|int}>  $positions
     * @return list<array{x: float, y: float}>
     */
    private function sorted(array $positions): array
    {
        $out = array_map(fn (array $p): array => ['x' => (float) $p['x'], 'y' => (float) $p['y']], array_values($positions));
        usort($out, fn (array $a, array $b): int => [$a['x'], $a['y']] <=> [$b['x'], $b['y']]);

        return $out;
    }

    /**
     * Runs $other once, right after the first read of the named record (its model's 'retrieved' event for its key).
     *
     * @return \Closure(): bool whether it ran
     */
    private function afterTheRead(string $record, \Closure $other): \Closure
    {
        $ran = false;
        $id = $this->ids[$record];
        Event::listen('eloquent.retrieved: '.self::MODELS[$record], function (BaseEntity $model) use ($id, $other, &$ran): void {
            if ($ran || $model->getKey() !== $id) {
                return;
            }
            $ran = true; // first: the other request's own reads come through here too
            $other();
        });

        return function () use (&$ran): bool {
            return $ran;
        };
    }
}
