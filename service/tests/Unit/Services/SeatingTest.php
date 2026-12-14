<?php

namespace Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Services\Seating;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Seating's helpers as their callers rely on them: lockTablesOf() gives every live table of the
 * seat plan (and only those), keyed by id; lockTables() the live ones of the seat plan among the
 * ids asked for, each once; highestSeat() is the highest seat a live guest holds, 0 for a table
 * without guests (a removed guest does not count), so any capacity of 1 or more passes the
 * capacity check of an empty table.
 */
class SeatingTest extends TestCase
{
    use RefreshDatabase;

    private SeatPlan $seatPlan;

    /** @var array<string, SeatTable> */
    private array $tables = [];

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-seating', 'name' => 'S', 'is_active' => true]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        [$this->seatPlan, $other] = array_map(static fn (string $id): SeatPlan => SeatPlan::create([
            'record_id' => $id, 'partition_id' => $partition->record_id, 'event_plan_id' => $plan->record_id,
            'name' => $id, 'layout_type' => 'banquet',
        ]), ['sp-seating', 'sp-seating-other']);
        foreach ([['st-c', $this->seatPlan], ['st-a', $this->seatPlan], ['st-b', $this->seatPlan], ['st-gone', $this->seatPlan], ['st-other', $other]] as $n => [$id, $seatPlan]) {
            $this->tables[$id] = SeatTable::create([
                'record_id' => $id, 'partition_id' => $partition->record_id, 'seat_plan_id' => $seatPlan->record_id,
                'name' => $id, 'table_number' => $n + 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
            ]);
        }
        $this->tables['st-gone']->delete();
    }

    #[Test]
    public function test_lock_tables_of_gives_every_live_table_of_the_seat_plan(): void
    {
        $locked = DB::transaction(fn (): array => Seating::lockTablesOf($this->seatPlan->record_id));

        $this->assertSame($this->sortedIds('st-a', 'st-b', 'st-c'), array_keys($locked));
        foreach ($locked as $id => $table) {
            $this->assertSame($id, $table->record_id);
        }
    }

    #[Test]
    public function test_lock_tables_gives_the_live_tables_of_the_seat_plan_among_those_asked_for(): void
    {
        $asked = [...$this->ids('st-c', 'st-gone', 'st-other', 'st-a', 'st-c'), 'st-none'];
        $locked = DB::transaction(fn (): array => Seating::lockTables($this->seatPlan->record_id, $asked));

        $this->assertSame($this->sortedIds('st-a', 'st-c'), array_keys($locked));
        $this->assertSame([], DB::transaction(fn (): array => Seating::lockTables($this->seatPlan->record_id, [])));
    }

    /** @return list<string> the named tables' ids (the model makes its own), as named */
    private function ids(string ...$names): array
    {
        return array_map(fn (string $name): string => $this->tables[$name]->record_id, $names);
    }

    /** @return list<string> the named tables' ids in record_id order */
    private function sortedIds(string ...$names): array
    {
        $ids = $this->ids(...$names);
        sort($ids, SORT_STRING);

        return $ids;
    }

    #[Test]
    public function test_the_highest_seat_is_that_of_a_live_guest_and_zero_without_guests(): void
    {
        $table = $this->tables['st-a'];
        $this->assertSame(0, Seating::highestSeat($table));

        foreach ([3 => false, 7 => true] as $seat => $removed) {
            $guest = SeatAssignment::create([
                'record_id' => "sa-seating-{$seat}", 'partition_id' => $table->partition_id, 'seat_table_id' => $table->record_id,
                'seat_number' => $seat, 'guest_name' => "Guest {$seat}", 'rsvp_status' => 'pending',
            ]);
            if ($removed) {
                $guest->delete();
            }
        }

        $this->assertSame(3, Seating::highestSeat($table));
    }
}
