<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A table's defaults and seat counts: SeatTable::withDefaults() (store and update of a table) gives
 * a null sent for capacity, place, rotation, size or colour the default of the table's type (the
 * type sent, else the table's; an unknown type is round), leaves what is not sent unsent and what
 * is sent as sent, and reads a capacity sent as text as a number; a table's free seats are its
 * capacity less its guests, never below 0, and it is full when its guests reach its capacity; a
 * reset of all seat positions is stored.
 */
class SeatTableDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private const NULLS = ['capacity' => null, 'x' => null, 'y' => null, 'rotation' => null, 'width' => null, 'height' => null, 'color' => null];

    #[Test]
    public function test_a_null_gets_the_default_of_the_tables_type(): void
    {
        $this->assertSame(['table_type' => 'square', 'capacity' => 4, 'x' => 100, 'y' => 100, 'rotation' => 0, 'width' => 100, 'height' => 100, 'color' => '#e5e7eb'],
            SeatTable::withDefaults(['table_type' => 'square'] + self::NULLS, 'round'));
        // no type sent: the table's own; none added to the data
        $this->assertSame(['capacity' => 10, 'x' => 100, 'y' => 100, 'rotation' => 0, 'width' => 200, 'height' => 80, 'color' => '#e5e7eb'],
            SeatTable::withDefaults(self::NULLS, 'rectangular'));
        // an unknown type, sent or the table's, is round
        $this->assertSame(['table_type' => 'round', 'capacity' => 8, 'width' => 120],
            SeatTable::withDefaults(['table_type' => 'oval', 'capacity' => null, 'width' => null], 'square'));
        $this->assertSame(['capacity' => 8], SeatTable::withDefaults(['capacity' => null], 'oval'));
    }

    #[Test]
    public function test_what_is_sent_stays_and_what_is_not_sent_is_not_added(): void
    {
        $this->assertSame(['x' => 5, 'color' => '#000000'], SeatTable::withDefaults(['x' => 5, 'color' => '#000000'], 'round'));
        $this->assertSame([], SeatTable::withDefaults([], 'round'));
        $this->assertSame(['capacity' => 5], SeatTable::withDefaults(['capacity' => '5'], 'round'));
        $this->assertSame(['capacity' => 'many'], SeatTable::withDefaults(['capacity' => 'many'], 'round'));
    }

    #[Test]
    public function test_free_seats_full_and_a_reset_of_all_seat_positions(): void
    {
        IdentityPartition::create(['record_id' => 'partition-ep-tdef', 'name' => 'T', 'is_active' => true]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => 'partition-ep-tdef', 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        $seatPlan = SeatPlan::create(['partition_id' => 'partition-ep-tdef', 'event_plan_id' => $plan->record_id, 'name' => 'Dinner', 'layout_type' => 'banquet']);
        $table = SeatTable::create([
            'partition_id' => 'partition-ep-tdef', 'seat_plan_id' => $seatPlan->record_id, 'name' => 'T', 'table_number' => 1,
            'table_type' => 'round', 'capacity' => 2, 'x' => 0, 'y' => 0, 'custom_seat_positions' => ['1' => ['x' => 1, 'y' => 2]],
        ]);
        // seats the guests up to $guests (the ones before stay) and reads the table again
        $seated = function (int $guests) use ($table): SeatTable {
            for ($seat = SeatAssignment::where('seat_table_id', $table->record_id)->count() + 1; $seat <= $guests; $seat++) {
                SeatAssignment::create(['partition_id' => 'partition-ep-tdef', 'seat_table_id' => $table->record_id, 'seat_number' => $seat, 'guest_name' => "G{$seat}", 'rsvp_status' => 'pending']);
            }

            return $table->fresh() ?? $this->fail('no table');
        };

        $none = $seated(0);
        $this->assertSame([2, false], [$none->available_seats, $none->is_full]);
        $one = $seated(1);
        $this->assertSame([1, false], [$one->available_seats, $one->is_full]);
        $two = $seated(2);
        $this->assertSame([0, true], [$two->available_seats, $two->is_full]);
        $two->capacity = 1; // a capacity below its guests (not stored): no free seat, full
        $this->assertSame([0, true], [$two->available_seats, $two->is_full]);

        $table->resetAllSeatPositions();
        $this->assertNull($table->fresh()?->custom_seat_positions);
    }
}
