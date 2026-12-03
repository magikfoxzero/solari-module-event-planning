<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Two seat requests on one table at once, on MySQL (EVP-06). The routes checked a seat (free?
 * inside the capacity?), then wrote, with nothing between: two stores of one seat both found it
 * free and the second was a 500 (the unique index), and an assignment and a capacity cut could
 * each pass its check before the other wrote, leaving a guest past the capacity. Every seat change
 * now runs in one transaction that first locks the table's row (Seating::lockTables()), so the
 * second request waits for the first and then sees what it did.
 *
 * Request A runs on `ep_seat_a`; when A first reads the table's guests, request B runs to its end
 * on `ep_seat_b`, as another request meanwhile. With the lock B waits for A's, and as A cannot go
 * on while B runs in this one process, B's wait times out (innodb_lock_wait_timeout 2 s, logged as
 * the route's 500) and B is run again after A, as it would have gone on after its wait. Either way
 * the seats must end valid, and no request answers 500 but for that wait. Rows are committed and
 * deleted afterwards. Run with `docker/bin/solari test-backend event-planning --db=mysql`
 * (pattern: RecurringPatternGenerateConcurrencyMySqlTest).
 */
class SeatAssignmentConcurrencyMySqlTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'ep_seat_a';

    private const B = 'ep_seat_b';

    private string $defaultConnection = '';

    private string $partitionId = '';

    private IdentityUser $user;

    private string $planId = '';

    private string $seatPlanId = '';

    private string $tableId = '';

    /** @var list<string> the errors the routes logged */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('needs MySQL row locks and a second connection: run `docker/bin/solari test-backend event-planning --db=mysql`');
        }

        $this->defaultConnection = DB::getDefaultConnection();
        $base = config("database.connections.{$this->defaultConnection}");
        config(['database.connections.'.self::A => $base, 'database.connections.'.self::B => $base]);
        DB::connection(self::B)->statement('SET SESSION innodb_lock_wait_timeout = 2');
        DB::setDefaultConnection(self::A);

        $suffix = substr(uniqid(), -8);
        $this->partitionId = 'seat-race-part-'.$suffix;
        IdentityPartition::create(['record_id' => $this->partitionId, 'name' => 'Seat Race '.$suffix, 'is_active' => true]);
        $this->user = IdentityUser::create([
            'record_id' => 'seat-race-user-'.$suffix, 'partition_id' => $this->partitionId, 'username' => 'seatrace'.$suffix,
            'email' => 'seatrace'.$suffix.'@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true); // the write and permission checks are not what is raced here
        $this->planId = EventPlan::create(['partition_id' => $this->partitionId, 'title' => 'Race', 'timezone' => 'UTC', 'created_by' => $this->user->record_id])->record_id;
        $this->seatPlanId = SeatPlan::forceCreate(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId, 'event_plan_id' => $this->planId, 'name' => 'Seating', 'layout_type' => 'banquet'])->record_id;
        $this->tableId = SeatTable::forceCreate([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId, 'seat_plan_id' => $this->seatPlanId,
            'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ])->record_id;

        Event::listen(MessageLogged::class, function (MessageLogged $message): void {
            $error = $message->context['error'] ?? null;
            $this->logged[] = is_string($error) ? $error : $message->message;
        });
    }

    protected function tearDown(): void
    {
        if ($this->defaultConnection !== '') {
            DB::setDefaultConnection(self::A);
            $a = DB::connection(self::A);
            $a->table('seat_assignments')->where('partition_id', $this->partitionId)->delete();
            $a->table('seat_assignments_archive')->where('partition_id', $this->partitionId)->delete();
            $a->table('seat_tables')->where('partition_id', $this->partitionId)->delete();
            $a->table('seat_plans')->where('partition_id', $this->partitionId)->delete();
            $a->table('event_plans')->where('partition_id', $this->partitionId)->delete();
            $a->table('identity_users')->where('partition_id', $this->partitionId)->delete();
            $a->table('identity_partitions')->where('record_id', $this->partitionId)->delete();
            DB::disconnect(self::A);
            DB::disconnect(self::B);
            DB::setDefaultConnection($this->defaultConnection);
        }

        parent::tearDown();
    }

    public function test_two_guests_given_one_seat_at_once_get_it_once(): void
    {
        [$a, $b, $ran] = $this->race(fn () => $this->store(3, 'Ann'), fn () => $this->store(3, 'Ben'));

        $this->assertValidSeats();
        $this->assertSame([3], $this->liveSeats(), 'one guest at seat 3');
        $this->assertSame([201, 422], [min($a, $b), max($a, $b)], "one request seats its guest, the other is told the seat is taken (A {$a}, B {$b})");
        $this->assertTrue($ran['during'], 'the second request never ran during the first');
    }

    public function test_a_guest_seated_while_the_capacity_is_cut_never_ends_past_it(): void
    {
        [$a, $b, $ran] = $this->race(fn () => $this->store(8, 'Ann'), fn () => $this->capacity(6));

        $this->assertValidSeats();
        $this->assertNotContains(500, [$a, $b], "no 500 (A {$a}, B {$b})");
        $this->assertTrue($ran['during'], 'the second request never ran during the first');
    }

    public function test_a_guest_seated_while_the_table_is_deleted_is_not_left_at_it(): void
    {
        SeatAssignment::forceCreate(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId, 'seat_table_id' => $this->tableId, 'seat_number' => 1, 'guest_name' => 'Seated', 'rsvp_status' => 'pending']);

        [$a, $b, $ran] = $this->race(fn () => $this->deleteTable(), fn () => $this->store(2, 'Late'));

        $this->assertValidSeats();
        $this->assertSame([], $this->liveSeats(), 'no live guest at the deleted table');
        $this->assertSame(200, $a, 'the table is deleted');
        $this->assertNotContains(500, [$a, $b], "no 500 (A {$a}, B {$b})");
        $this->assertTrue($ran['during'], 'the second request never ran during the first');
    }

    /**
     * Run $first (request A, connection A); when A first reads seat_assignments, run $second
     * (request B) on connection B. A lock wait B could not finish is run again after A. When A
     * never reads seat_assignments, B runs after A. Returns [A's status, B's status, ['during' =>
     * whether B ran during A, 'waited' => whether it waited]].
     *
     * @param  callable(): \Illuminate\Testing\TestResponse  $first
     * @param  callable(): \Illuminate\Testing\TestResponse  $second
     * @return array{int, int, array{during: bool, waited: bool}}
     */
    private function race(callable $first, callable $second): array
    {
        $during = ['ran' => false, 'status' => 0];
        DB::listen(function (QueryExecuted $query) use (&$during, $second): void {
            if ($during['ran'] || $query->connectionName !== self::A || ! str_contains(strtolower($query->sql), 'from `seat_assignments`')) {
                return;
            }
            $during['ran'] = true; // A has read the table's guests: B now
            $this->logged = [];
            $during['status'] = $this->on(self::B, $second)->status();
            $during['waits'] = $this->lockWaitLogged();
        });

        $a = $first()->status();

        $waited = $during['ran'] && $during['status'] === 500 && ($during['waits'] ?? false);
        $b = (! $during['ran'] || $waited) ? $this->on(self::B, $second)->status() : $during['status'];

        return [$a, $b, ['during' => $during['ran'], 'waited' => $waited]];
    }

    private function lockWaitLogged(): bool
    {
        foreach ($this->logged as $error) {
            if (str_contains($error, 'Lock wait timeout')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run $work as another request: every query on $connection.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function on(string $connection, callable $work): mixed
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function as()
    {
        $this->app['auth']->forgetGuards();

        return $this->authenticateAs($this->user, $this->partitionId);
    }

    private function url(string $path): string
    {
        return "/api/event-plans/{$this->planId}/seat-plans/{$this->seatPlanId}{$path}";
    }

    private function store(int $seat, string $name)
    {
        return $this->as()->postJson($this->url('/assignments'), ['seat_table_id' => $this->tableId, 'seat_number' => $seat, 'guest_name' => $name]);
    }

    private function capacity(int $capacity)
    {
        return $this->as()->putJson($this->url("/tables/{$this->tableId}"), ['capacity' => $capacity]);
    }

    private function deleteTable()
    {
        return $this->as()->deleteJson($this->url("/tables/{$this->tableId}"));
    }

    /** @return list<int> the live guests' seats, as committed (read on B) */
    private function liveSeats(): array
    {
        return DB::connection(self::B)->table('seat_assignments')->where('seat_table_id', $this->tableId)->where('deleted', false)
            ->orderBy('seat_number')->pluck('seat_number')->map(fn ($n) => (int) $n)->all();
    }

    /** Every live guest of the table sits at a seat 1..capacity of a live table, one per seat. */
    private function assertValidSeats(): void
    {
        $table = DB::connection(self::B)->table('seat_tables')->where('record_id', $this->tableId)->first();
        $this->assertNotNull($table);
        $seats = $this->liveSeats();
        $this->assertSame(array_values(array_unique($seats)), $seats, 'one guest per seat');
        if ((bool) $table->deleted) {
            $this->assertSame([], $seats, 'no live guest at a deleted table');
        }
        foreach ($seats as $seat) {
            $this->assertGreaterThanOrEqual(1, $seat);
            $this->assertLessThanOrEqual((int) $table->capacity, $seat, "seat {$seat} within the capacity {$table->capacity}");
        }
    }
}
