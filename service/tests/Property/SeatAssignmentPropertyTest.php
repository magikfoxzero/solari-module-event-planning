<?php

namespace Tests\Property;

// round one's base class (PBT_SEED / PBT_ITERATIONS): test-backend bind-mounts the local core
// (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyTestCase.php';
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyIterationsRollBack.php';

use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Property\Support\PropertyIterationsRollBack;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The seat routes, as the SPA calls them, in random sequences (EVP-06, EVP-07): store, bulk,
 * auto-assign, a move (table and / or seat, an answer), remove, check-in, a capacity change (a
 * cleared one too), a table's delete, and attempts on the other seat plan's table through this
 * one's URL. Seats asked for range from 0 to past the capacity, over 1-3 tables of 1-5 seats, so
 * taken seats, full tables, freed seats and capacities cut below a guest come up often.
 *
 * After every step, from the database (whatever the reference says):
 *  1. no seat holds two live guests, and every live guest sits at a seat 1..capacity of a live
 *     table of this seat plan (none at the other seat plan's table, none at a deleted table);
 * and against an independent reference of the rules (the seats each request asks for, the
 * capacities, which guests are removed; not the code's checks):
 *  2. each request's status: accepted (2xx) exactly when its seat is free and inside the capacity
 *     (a move: not counting the guest itself; bulk: item by item, in order; auto-assign: the first
 *     free seat of the first table by number that has one), a capacity change exactly when no live
 *     guest sits above it, 404 for a removed guest or a deleted table, 422 otherwise;
 *  3. the live guests, their seats, answers and check-ins are the reference's;
 *  4. the counts the plan shows (the stats' total_assigned, rsvp_counts, total_checked_in,
 *     total_capacity; the seat plan's assigned_count) are the reference's.
 * Non-vacuity: every kind of step both succeeds and is refused during the run.
 *
 * Each iteration runs in a rolled-back savepoint (PropertyIterationsRollBack). Every request goes
 * through the global rate limit, lifted here (the property is not about it).
 */
class SeatAssignmentPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use PropertyIterationsRollBack;

    private const STATUSES = ['pending', 'confirmed', 'declined', 'tentative'];

    private IdentityPartition $partition;

    private IdentityUser $planner;

    /** @var array<string, array{ok: int, refused: int}> per step kind, across the run */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-pbt-seat', 'name' => 'Seats', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-pbt-seat', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-pbt-seat-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-pbt-seat', 'partition_id' => $this->partition->record_id,
            'username' => 'eppbtseat', 'email' => 'eppbtseat@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    public function test_every_seat_route_keeps_one_guest_per_seat_within_capacity_and_the_counts_follow(): void
    {
        $this->property(40)->forAll(Generators::choose(0, PHP_INT_MAX))->then(function (int $seed): void {
            self::rolledBack(fn () => $this->run_($seed));
        });

        foreach (['store', 'bulk', 'auto', 'move', 'remove', 'capacity', 'delete-table', 'check-in'] as $kind) {
            $this->assertGreaterThan(0, $this->seen[$kind]['ok'] ?? 0, "no {$kind} step succeeded: the property is vacuous for it");
            $this->assertGreaterThan(0, $this->seen[$kind]['refused'] ?? 0, "no {$kind} step was refused");
        }
        $this->assertGreaterThan(0, $this->seen['cross']['refused'] ?? 0, 'no attempt on the other seat plan');
    }

    /** One random world and sequence of steps, decoded from $seed. */
    private function run_(int $seed): void
    {
        $rnd = new Randomizer(new Mt19937($seed));
        $planId = (string) Str::uuid();
        EventPlan::forceCreate(['record_id' => $planId, 'partition_id' => $this->partition->record_id, 'title' => 'Dinner', 'status' => 'planning', 'timezone' => 'UTC', 'created_by' => $this->planner->record_id]);
        $sp = SeatPlan::forceCreate(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId, 'name' => 'A', 'layout_type' => 'banquet'])->record_id;
        $other = SeatPlan::forceCreate(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId, 'name' => 'B', 'layout_type' => 'banquet'])->record_id;
        $otherTable = $this->makeTable($other, 1, 4);

        $m = new SeatWorld();
        $tableCount = $rnd->getInt(1, 3);
        for ($i = 0; $i < $tableCount; $i++) {
            $cap = $rnd->getInt(1, 5);
            $m->tables[$this->makeTable($sp, $i + 1, $cap)] = ['cap' => $cap, 'live' => true, 'num' => $i + 1];
        }
        $base = "/api/event-plans/{$planId}/seat-plans/{$sp}";
        $trace = [];

        $steps = $rnd->getInt(6, 14);
        for ($step = 0; $step < $steps; $step++) {
            $tableIds = array_keys($m->tables);
            $guestIds = array_keys($m->guests);
            $table = $tableIds[$rnd->getInt(0, count($tableIds) - 1)];
            $seat = $rnd->getInt(0, 6);
            $guest = $guestIds === [] ? null : $guestIds[$rnd->getInt(0, count($guestIds) - 1)];
            $kind = ['store', 'store', 'bulk', 'auto', 'move', 'move', 'remove', 'capacity', 'delete-table', 'check-in', 'cross'][$rnd->getInt(0, 10)];
            if (in_array($kind, ['move', 'remove', 'check-in'], true) && $guest === null) {
                $kind = 'store';
            }

            switch ($kind) {
                case 'store':
                    $want = $m->seatRefusal($table, $seat) === null ? 201 : 422;
                    $r = $this->as()->postJson("{$base}/assignments", ['seat_table_id' => $table, 'seat_number' => $seat, 'guest_name' => "S{$step}"]);
                    $this->expectStatus($kind, $want, $r, $trace, "store table {$table} seat {$seat}");
                    if ($want === 201) {
                        $m->seat((string) $r->json('result.assignment.record_id'), $table, $seat, 'pending');
                    }
                    break;
                case 'bulk':
                    $items = [];
                    for ($i = $rnd->getInt(1, 3); $i > 0; $i--) {
                        $items[] = ['seat_table_id' => $tableIds[$rnd->getInt(0, count($tableIds) - 1)], 'seat_number' => $rnd->getInt(0, 6), 'guest_name' => "B{$step}-{$i}"];
                    }
                    $valid = ! in_array(false, array_map(fn ($it) => $it['seat_number'] >= 1 && $m->tables[$it['seat_table_id']]['live'], $items), true);
                    $r = $this->as()->postJson("{$base}/assignments/bulk", ['assignments' => $items]);
                    $this->expectStatus($kind, $valid ? 201 : 422, $r, $trace, 'bulk '.json_encode($items));
                    if ($valid) {
                        $created = (array) $r->json('result.assignments');
                        $expected = [];
                        foreach ($items as $it) {
                            if ($m->seatRefusal($it['seat_table_id'], $it['seat_number']) === null) {
                                $expected[] = [$it['seat_table_id'], $it['seat_number']];
                                $m->seat('pending-'.count($expected), $it['seat_table_id'], $it['seat_number'], 'pending');
                            }
                        }
                        $this->assertSame($expected, array_map(fn ($a) => [$a['seat_table_id'], (int) $a['seat_number']], $created), "bulk created: ".implode(' | ', $trace));
                        $m->rename(array_column($created, 'record_id'));
                        if ($created === []) {
                            $this->seen[$kind]['refused'] = ($this->seen[$kind]['refused'] ?? 0) + 1;
                        }
                    }
                    break;
                case 'auto':
                    $names = array_map(fn ($i) => "A{$step}-{$i}", range(1, $rnd->getInt(1, 4)));
                    $expected = $m->autoAssign(count($names));
                    $r = $this->as()->postJson("{$base}/auto-assign", ['guest_ids' => $names, 'by_person' => false]);
                    $this->expectStatus($kind, 200, $r, $trace, 'auto '.count($names));
                    $created = (array) $r->json('result.assignments');
                    $this->assertSame($expected, array_map(fn ($a) => [$a['seat_table_id'], (int) $a['seat_number']], $created), 'auto-assign seats: '.implode(' | ', $trace));
                    foreach ($expected as $i => [$t, $n]) {
                        $m->seat((string) $created[$i]['record_id'], $t, $n, 'pending');
                    }
                    if ($expected === []) {
                        $this->seen[$kind]['refused'] = ($this->seen[$kind]['refused'] ?? 0) + 1;
                    }
                    break;
                case 'move':
                    $body = [];
                    $shape = $rnd->getInt(0, 3); // seat; table; both; an answer
                    if ($shape !== 1 && $shape !== 3) {
                        $body['seat_number'] = $seat;
                    }
                    if ($shape === 1 || $shape === 2) {
                        $body['seat_table_id'] = $table;
                    }
                    if ($shape === 3 || $rnd->getInt(0, 2) === 0) {
                        $body['rsvp_status'] = self::STATUSES[$rnd->getInt(0, 3)];
                    }
                    [$want, $to] = $m->moveOutcome($guest, $body['seat_table_id'] ?? null, $body['seat_number'] ?? null);
                    $r = $this->as()->putJson("{$base}/assignments/{$guest}", $body);
                    $this->expectStatus($kind, $want, $r, $trace, "move {$guest} ".json_encode($body));
                    if ($want === 200) {
                        $m->guests[$guest]['table'] = $to[0];
                        $m->guests[$guest]['seat'] = $to[1];
                        $m->guests[$guest]['status'] = $body['rsvp_status'] ?? $m->guests[$guest]['status'];
                    }
                    break;
                case 'remove':
                    $want = $m->findable($guest) ? 200 : 404;
                    $r = $this->as()->deleteJson("{$base}/assignments/{$guest}");
                    $this->expectStatus($kind, $want, $r, $trace, "remove {$guest}");
                    if ($want === 200) {
                        $m->guests[$guest]['live'] = false;
                    }
                    break;
                case 'check-in':
                    $want = $m->findable($guest) ? 200 : 404;
                    $r = $this->as()->postJson("{$base}/check-in/{$guest}");
                    $this->expectStatus($kind, $want, $r, $trace, "check in {$guest}");
                    if ($want === 200) {
                        $m->guests[$guest]['in'] = true;
                    }
                    break;
                case 'capacity':
                    $capacity = $rnd->getInt(0, 4) === 0 ? null : $rnd->getInt(1, 6);
                    $effective = $capacity ?? SeatTable::DEFAULT_CAPACITIES['round'];
                    $want = ! $m->tables[$table]['live'] ? 404 : ($effective < $m->highest($table) ? 422 : 200);
                    $r = $this->as()->putJson("{$base}/tables/{$table}", ['capacity' => $capacity]);
                    $this->expectStatus($kind, $want, $r, $trace, "capacity of {$table} to ".json_encode($capacity));
                    if ($want === 200) {
                        $m->tables[$table]['cap'] = $effective;
                    }
                    break;
                case 'delete-table':
                    $want = $m->tables[$table]['live'] ? 200 : 404;
                    $r = $this->as()->deleteJson("{$base}/tables/{$table}");
                    $this->expectStatus($kind, $want, $r, $trace, "delete table {$table}");
                    if ($want === 200) {
                        $m->tables[$table]['live'] = false;
                        foreach ($m->guests as $id => $g) {
                            if ($g['table'] === $table) {
                                $m->guests[$id]['live'] = false;
                            }
                        }
                    }
                    break;
                default: // cross: the other seat plan's table through this seat plan's URL
                    $r = $guest !== null && $rnd->getInt(0, 1) === 0
                        ? $this->as()->putJson("{$base}/assignments/{$guest}", ['seat_table_id' => $otherTable])
                        : $this->as()->postJson("{$base}/assignments", ['seat_table_id' => $otherTable, 'seat_number' => 1, 'guest_name' => 'X']);
                    $this->expectStatus($kind, 422, $r, $trace, 'the other seat plan\'s table');
            }

            $this->checkWorld($sp, $otherTable, $m, $base, $trace);
        }
    }

    private function makeTable(string $seatPlanId, int $number, int $capacity): string
    {
        return SeatTable::forceCreate([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $seatPlanId,
            'name' => "T{$number}", 'table_number' => $number, 'table_type' => 'round', 'capacity' => $capacity, 'x' => 0, 'y' => 0,
        ])->record_id;
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /** @param list<string> $trace */
    private function expectStatus(string $kind, int $want, $response, array &$trace, string $what): void
    {
        $trace[] = "{$what} -> {$response->status()}";
        $this->assertSame($want, $response->status(), "{$what}: ".$response->getContent()."\nsteps: ".implode(' | ', $trace));
        $this->seen[$kind][$want < 300 ? 'ok' : 'refused'] = ($this->seen[$kind][$want < 300 ? 'ok' : 'refused'] ?? 0) + 1;
    }

    /** @param list<string> $trace */
    private function checkWorld(string $sp, string $otherTable, SeatWorld $m, string $base, array $trace): void
    {
        $why = ' after: '.implode(' | ', $trace);
        $tables = DB::table('seat_tables')->whereIn('seat_plan_id', [$sp])->get()->keyBy('record_id');
        $rows = DB::table('seat_assignments')->whereIn('seat_table_id', array_merge(array_keys($m->tables), [$otherTable]))->where('deleted', false)->get();

        // 1. from the database alone
        $slots = [];
        foreach ($rows as $row) {
            $this->assertNotSame($otherTable, $row->seat_table_id, 'a guest at the other seat plan\'s table'.$why);
            $table = $tables[$row->seat_table_id];
            $this->assertFalse((bool) $table->deleted, 'a live guest at a deleted table'.$why);
            $this->assertGreaterThanOrEqual(1, (int) $row->seat_number, 'a seat below 1'.$why);
            $this->assertLessThanOrEqual((int) $table->capacity, (int) $row->seat_number, 'a guest past the table\'s capacity'.$why);
            $slot = $row->seat_table_id.'#'.$row->seat_number;
            $this->assertArrayNotHasKey($slot, $slots, 'two guests at one seat'.$why);
            $slots[$slot] = true;
        }

        // 3. the reference's guests and tables
        $live = [];
        foreach ($rows as $row) {
            $live[$row->record_id] = [$row->seat_table_id, (int) $row->seat_number, $row->rsvp_status, (bool) $row->checked_in];
        }
        ksort($live);
        $this->assertSame($m->liveGuests(), $live, 'the live guests'.$why);
        foreach ($m->tables as $id => $t) {
            $this->assertSame([$t['live'], $t['cap']], [! (bool) $tables[$id]->deleted, (int) $tables[$id]->capacity], "table {$id}".$why);
        }

        // 4. the counts the plan shows
        $stats = $this->as()->getJson("{$base}/stats")->assertStatus(200);
        $guests = $m->liveGuests();
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($guests as [, , $status]) {
            $counts[$status]++;
        }
        $this->assertSame(count($guests), $stats->json('result.total_assigned'), 'total_assigned'.$why);
        $this->assertSame($counts, $stats->json('result.rsvp_counts'), 'rsvp_counts'.$why);
        $this->assertSame(count(array_filter($guests, fn ($g) => $g[3])), $stats->json('result.total_checked_in'), 'total_checked_in'.$why);
        $this->assertSame($m->totalCapacity(), $stats->json('result.total_capacity'), 'total_capacity'.$why);
        $this->assertSame(count($guests), $this->as()->getJson($base)->json('result.seat_plan.assigned_count'), 'the seat plan\'s assigned_count'.$why);
    }
}

/**
 * The reference: tables (capacity, live, number) and guests (table, seat, answer, checked in,
 * live), and the rules the routes must follow, written from the rules, not from the code.
 */
final class SeatWorld
{
    /** @var array<string, array{cap: int, live: bool, num: int}> */
    public array $tables = [];

    /** @var array<string, array{table: string, seat: int, status: string, in: bool, live: bool}> */
    public array $guests = [];

    public function seat(string $id, string $table, int $seat, string $status): void
    {
        $this->guests[$id] = ['table' => $table, 'seat' => $seat, 'status' => $status, 'in' => false, 'live' => true];
    }

    /** Give the guests a bulk request created (keys pending-1..n) the ids the response named. */
    public function rename(array $ids): void
    {
        foreach ($ids as $i => $id) {
            $this->guests[(string) $id] = $this->guests['pending-'.($i + 1)];
            unset($this->guests['pending-'.($i + 1)]);
        }
    }

    /** Why seat $seat of $table cannot take a guest (null: it can): a deleted table, past the capacity, or taken. */
    public function seatRefusal(string $table, int $seat, ?string $except = null): ?string
    {
        if (! $this->tables[$table]['live'] || $seat < 1) {
            return 'invalid';
        }
        if ($seat > $this->tables[$table]['cap']) {
            return 'capacity';
        }
        foreach ($this->guests as $id => $g) {
            if ($id !== $except && $g['live'] && $g['table'] === $table && $g['seat'] === $seat) {
                return 'taken';
            }
        }

        return null;
    }

    public function findable(string $guest): bool
    {
        $g = $this->guests[$guest];

        return $g['live'] && $this->tables[$g['table']]['live'];
    }

    /**
     * A move's status and where the guest ends: 422 for an invalid table or seat (the rules run
     * before the guest is looked up), 404 for a guest not found, 200 when it stays or the seat is
     * free and inside the capacity, else 422.
     *
     * @return array{int, array{string, int}|null}
     */
    public function moveOutcome(string $guest, ?string $table, ?int $seat): array
    {
        if (($table !== null && ! $this->tables[$table]['live']) || ($seat !== null && $seat < 1)) {
            return [422, null];
        }
        if (! $this->findable($guest)) {
            return [404, null];
        }
        $g = $this->guests[$guest];
        $to = [$table ?? $g['table'], $seat ?? $g['seat']];
        if ($to === [$g['table'], $g['seat']]) {
            return [200, $to];
        }

        return [$this->seatRefusal($to[0], $to[1], $guest) === null ? 200 : 422, $to];
    }

    public function highest(string $table): int
    {
        $max = 0;
        foreach ($this->guests as $g) {
            if ($g['live'] && $g['table'] === $table) {
                $max = max($max, $g['seat']);
            }
        }

        return $max;
    }

    /**
     * Auto-assign of $count guests: by table number, the first free seats 1..capacity of each
     * live table; returns the [table, seat] of each guest seated, in order.
     *
     * @return list<array{string, int}>
     */
    public function autoAssign(int $count): array
    {
        $tables = array_filter($this->tables, fn ($t) => $t['live']);
        uasort($tables, fn ($a, $b) => $a['num'] <=> $b['num']);
        $out = [];
        $taken = [];
        foreach ($this->guests as $g) {
            if ($g['live']) {
                $taken[$g['table']][$g['seat']] = true;
            }
        }
        foreach ($tables as $id => $t) {
            for ($n = 1; $n <= $t['cap'] && count($out) < $count; $n++) {
                if (! isset($taken[$id][$n])) {
                    $taken[$id][$n] = true;
                    $out[] = [$id, $n];
                }
            }
        }

        return $out;
    }

    public function totalCapacity(): int
    {
        return array_sum(array_map(fn ($t) => $t['live'] ? $t['cap'] : 0, $this->tables));
    }

    /** @return array<string, array{string, int, string, bool}> the live guests at live tables, by id */
    public function liveGuests(): array
    {
        $out = [];
        foreach ($this->guests as $id => $g) {
            if ($g['live'] && $this->tables[$g['table']]['live']) {
                $out[$id] = [$g['table'], $g['seat'], $g['status'], $g['in']];
            }
        }
        ksort($out);

        return $out;
    }
}
