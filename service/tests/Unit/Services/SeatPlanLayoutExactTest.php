<?php

namespace Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Services\Seating;
use NewSolari\EventPlanning\Services\SeatPlanLayoutService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * SeatPlanLayoutService's exact numbers (MUT8-INV, wave 8, 2026-12-12): every seat of a round,
 * rectangular and square table, the banquet layout (staggered rows), auto-assign's result and its
 * lock, and a seat plan's statistics. The expected positions were computed apart from the service
 * (verification work file seatcalc.py: the shapes' geometry as the docblocks state it, rounded half
 * away from zero to 2 places).
 */
class SeatPlanLayoutExactTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-exact';

    private SeatPlanLayoutService $service;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P, 'name' => 'Exact', 'description' => 't']);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-exact', 'partition_id' => self::P, 'username' => 'epexact',
            'email' => 'epexact@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->plan = EventPlan::create([
            'record_id' => 'ep-exact-1', 'partition_id' => self::P, 'title' => 'Exact', 'status' => 'planning',
            'created_by' => $user->record_id,
        ]);
        $this->service = new SeatPlanLayoutService;
    }

    private function seatPlan(string $id, string $layout): SeatPlan
    {
        return SeatPlan::create([
            'record_id' => $id, 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
            'name' => "Plan {$id}", 'layout_type' => $layout,
        ]);
    }

    private function table(SeatPlan $seatPlan, string $id, int $number, string $name, int $capacity): SeatTable
    {
        $table = SeatTable::create([
            'partition_id' => self::P, 'seat_plan_id' => $seatPlan->record_id, 'name' => $name,
            'table_number' => $number, 'table_type' => 'round', 'capacity' => $capacity, 'x' => 0, 'y' => 0,
        ]);
        // the model makes its own id: the test's, so the order by id is the order of creation
        DB::table('seat_tables')->where('record_id', $table->record_id)->update(['record_id' => $id]);
        $table->setAttribute('record_id', $id);
        $table->syncOriginal();

        return $table;
    }

    private function shape(string $type, int $capacity, int $width, int $height): SeatTable
    {
        return (new SeatTable)->forceFill(['table_type' => $type, 'capacity' => $capacity, 'width' => $width, 'height' => $height]);
    }

    /** @return list<array{seat_number: int, x: float|int, y: float|int}> */
    private function seats(array $rows): array
    {
        return array_map(fn (array $r): array => ['seat_number' => $r[0], 'x' => $r[1], 'y' => $r[2]], $rows);
    }

    public function test_a_round_table_seats_its_guests_evenly_around_it_from_the_top(): void
    {
        // radius min(120, 100) / 2 + 20 = 70 around (60, 50); seat 1 at the top, then every 72 degrees
        $this->assertEqualsWithDelta($this->seats([
            [1, 60.0, -20.0], [2, 126.57, 28.37], [3, 101.14, 106.63], [4, 18.86, 106.63], [5, -6.57, 28.37],
        ]), $this->service->calculatePresetSeatPositions($this->shape('round', 5, 120, 100)), 1e-9);
    }

    public function test_a_rectangular_table_seats_the_top_side_first_then_the_bottom(): void
    {
        // ceil(3 / 2) = 2 a side, 100 / 3 apart, 20 outside the edges
        $this->assertEqualsWithDelta($this->seats([
            [1, 33.33, -20], [2, 66.67, -20], [3, 33.33, 80],
        ]), $this->service->calculatePresetSeatPositions($this->shape('rectangular', 3, 100, 60)), 1e-9);
        // one seat: at the top, in the middle
        $this->assertEqualsWithDelta($this->seats([[1, 50.0, -20]]),
            $this->service->calculatePresetSeatPositions($this->shape('rectangular', 1, 100, 60)), 1e-9);
    }

    public function test_a_square_table_fills_top_right_bottom_left_spacing_each_side_by_its_own_seats(): void
    {
        // ceil(5 / 4) = 2 a side: top 2, right 2, bottom the 1 left (in its middle), left none
        $this->assertEqualsWithDelta($this->seats([
            [1, 33.33, -20], [2, 66.67, -20], [3, 120, 23.33], [4, 120, 46.67], [5, 50.0, 90],
        ]), $this->service->calculatePresetSeatPositions($this->shape('square', 5, 100, 70)), 1e-9);
    }

    public function test_the_banquet_layout_is_a_square_grid_200_apart_from_100_100_with_every_other_row_shifted_100(): void
    {
        $this->assertEqualsWithDelta([
            ['x' => 100, 'y' => 100], ['x' => 300, 'y' => 100], ['x' => 500, 'y' => 100],
            ['x' => 200, 'y' => 300], ['x' => 400, 'y' => 300],
        ], $this->service->generateBanquetLayout(5), 1e-9);
        $this->assertEqualsWithDelta([
            ['x' => 100, 'y' => 100], ['x' => 300, 'y' => 100], ['x' => 500, 'y' => 100],
            ['x' => 200, 'y' => 300], ['x' => 400, 'y' => 300], ['x' => 600, 'y' => 300],
            ['x' => 100, 'y' => 500],
        ], $this->service->generateBanquetLayout(7), 1e-9);
    }

    public function test_auto_arrange_puts_a_banquet_plans_tables_in_the_banquet_layout(): void
    {
        $seatPlan = $this->seatPlan('sp-exact-banquet', 'banquet');
        foreach (['st-exact-a1', 'st-exact-a2', 'st-exact-a3', 'st-exact-a4'] as $n => $id) {
            $this->table($seatPlan, $id, $n + 1, "T{$n}", 4);
        }

        $this->service->autoArrangeTables($seatPlan);

        $this->assertEquals(
            [['x' => 100, 'y' => 100], ['x' => 300, 'y' => 100], ['x' => 200, 'y' => 300], ['x' => 400, 'y' => 300]],
            SeatTable::where('seat_plan_id', $seatPlan->record_id)->orderBy('record_id')->get()
                ->map(fn (SeatTable $t): array => ['x' => (float) $t->x, 'y' => (float) $t->y])->all(),
        );
    }

    public function test_auto_assign_seats_people_by_default_table_by_table_and_counts_who_is_left(): void
    {
        $seatPlan = $this->seatPlan('sp-exact-assign', 'banquet');
        $this->table($seatPlan, 'st-exact-u1', 1, 'First', 2);
        $this->table($seatPlan, 'st-exact-u2', 2, 'Second', 1);

        // by person unless told otherwise (the fourth argument left out)
        $result = $this->service->autoAssignGuests($seatPlan, ['p-1', 'p-2', 'p-3', 'p-4'], self::P);

        $this->assertSame(3, $result['assigned']);
        $this->assertSame(1, $result['remaining']);
        $this->assertSame(
            [['st-exact-u1', 1, 'p-1', null], ['st-exact-u1', 2, 'p-2', null], ['st-exact-u2', 1, 'p-3', null]],
            SeatAssignment::orderBy('seat_table_id')->orderBy('seat_number')->get()
                ->map(fn (SeatAssignment $a): array => [$a->seat_table_id, (int) $a->seat_number, $a->person_id, $a->guest_name])->all(),
        );
    }

    public function test_auto_assign_locks_the_plans_tables_before_it_reads_them(): void
    {
        $seatPlan = $this->seatPlan('sp-exact-lock', 'banquet');
        $this->table($seatPlan, 'st-exact-l1', 1, 'Only', 2);
        DB::enableQueryLog();
        Seating::lockTablesOf($seatPlan->record_id);
        $lock = DB::getQueryLog()[0]['query'];
        DB::flushQueryLog();

        $this->service->autoAssignGuests($seatPlan, ['Ann'], self::P, false);

        // on SQLite the transaction's first statement is now the write lock (WriteLock::transaction, SQLITE-SWEEP-PLAN
        // R8: one more statement there, none on MySQL), and the tables' lock read is the next
        $log = array_column(DB::getQueryLog(), 'query');
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->assertSame('update "seat_plans" set "record_id" = "record_id" where 0 = 1', array_shift($log));
        }
        $this->assertSame($lock, $log[0]);
        $this->assertSame(['Ann'], SeatAssignment::pluck('guest_name')->all());
    }

    public function test_the_statistics_of_a_seat_plan_and_of_one_without_tables(): void
    {
        $seatPlan = $this->seatPlan('sp-exact-stats', 'banquet');
        $head = $this->table($seatPlan, 'st-exact-s1', 1, 'Head', 4);
        $side = $this->table($seatPlan, 'st-exact-s2', 2, 'Side', 3);
        $seat = fn (SeatTable $t, int $n, string $rsvp, bool $in): SeatAssignment => SeatAssignment::create([
            'partition_id' => self::P, 'seat_table_id' => $t->record_id, 'seat_number' => $n, 'guest_name' => "G{$n}",
            'rsvp_status' => $rsvp, 'checked_in' => $in,
        ]);
        $seat($head, 1, 'confirmed', true);
        $seat($head, 2, 'confirmed', false);
        $seat($side, 1, 'tentative', false);

        $stats = $this->service->calculateStats($seatPlan);
        $stats['tables'] = $stats['tables']->all();

        $this->assertEquals([
            'total_tables' => 2, 'total_capacity' => 7, 'total_assigned' => 3, 'total_available' => 4, 'total_checked_in' => 1,
            'occupancy_rate' => 42.9, 'check_in_rate' => 33.3,
            'rsvp_counts' => ['pending' => 0, 'confirmed' => 2, 'declined' => 0, 'tentative' => 1],
            'tables' => [
                ['record_id' => 'st-exact-s1', 'name' => 'Table 1: Head', 'capacity' => 4, 'assigned' => 2, 'available' => 2, 'checked_in' => 1],
                ['record_id' => 'st-exact-s2', 'name' => 'Table 2: Side', 'capacity' => 3, 'assigned' => 1, 'available' => 2, 'checked_in' => 0],
            ],
        ], $stats);

        $empty = $this->service->calculateStats($this->seatPlan('sp-exact-empty', 'banquet'));
        $this->assertSame(0, $empty['occupancy_rate']);
        $this->assertSame(0, $empty['check_in_rate']);
        $this->assertSame(0, $empty['total_tables']);
    }
}
