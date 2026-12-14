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
 * A table's seats: the next free seat is the lowest number from 1 to its capacity nobody holds
 * (none when every seat is taken); its guests are listed by seat with name, RSVP and check-in; it
 * is named "Table <n>: <name>" when numbered; a seat's own position is kept per seat number,
 * read back as numbers, and taken away again (none left: no custom positions at all). An RSVP
 * is changed only to a known status.
 */
class SeatTableSeatsTest extends TestCase
{
    use RefreshDatabase;

    private SeatTable $table;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-seats', 'name' => 'S', 'is_active' => true]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        $this->seatPlan = SeatPlan::create([
            'record_id' => 'sp-seats', 'partition_id' => $partition->record_id, 'event_plan_id' => $plan->record_id,
            'name' => 'Dinner', 'layout_type' => 'banquet',
        ]);
        $this->table = SeatTable::create([
            'record_id' => 'st-seats', 'partition_id' => $partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'Window', 'table_number' => 4, 'table_type' => 'round', 'capacity' => 3, 'x' => 0, 'y' => 0,
        ]);
    }

    private function seat(int $number, string $guest, string $rsvp = 'pending', bool $checkedIn = false): SeatAssignment
    {
        return SeatAssignment::create([
            'record_id' => "sa-seats-{$number}", 'partition_id' => $this->table->partition_id, 'seat_table_id' => $this->table->record_id,
            'seat_number' => $number, 'guest_name' => $guest, 'rsvp_status' => $rsvp, 'checked_in' => $checkedIn,
        ]);
    }

    #[Test]
    public function test_the_next_free_seat_and_the_guests_by_seat(): void
    {
        $this->assertSame(1, $this->table->fresh()?->getNextAvailableSeatNumber());

        $this->seat(2, 'Bea', 'confirmed', true);
        $this->seat(1, 'Al');
        $table = $this->table->fresh();
        $this->assertNotNull($table);
        $this->assertSame(3, $table->getNextAvailableSeatNumber());
        $this->assertEquals([
            ['seat_number' => 1, 'name' => 'Al', 'rsvp_status' => 'pending', 'checked_in' => false],
            ['seat_number' => 2, 'name' => 'Bea', 'rsvp_status' => 'confirmed', 'checked_in' => true],
        ], $table->assigned_guests);

        $this->seat(3, 'Cy');
        $this->assertNull($this->table->fresh()?->getNextAvailableSeatNumber(), 'every seat is taken');
    }

    #[Test]
    public function test_a_numbered_table_is_named_with_its_number(): void
    {
        $this->assertSame('Table 4: Window', $this->table->display_name);
        $this->table->table_number = 0;
        $this->assertSame('Window', $this->table->display_name);
    }

    #[Test]
    public function test_a_seats_own_position_is_kept_read_and_taken_away(): void
    {
        $this->assertFalse($this->table->hasCustomPositions());
        $this->assertNull($this->table->getCustomSeatPosition(1));

        $this->table->setSeatPosition(1, 10.5, 20.0);
        $this->table->setSeatPosition(2, 30.0, 40.25);
        $table = $this->table->fresh();
        $this->assertNotNull($table);
        $this->assertTrue($table->hasCustomPositions());
        $this->assertEquals(['x' => 10.5, 'y' => 20.0], $table->getCustomSeatPosition(1));
        $this->assertEquals(['x' => 30.0, 'y' => 40.25], $table->getCustomSeatPosition(2));
        $this->assertNull($table->getCustomSeatPosition(3));

        $table->resetSeatPosition(1);
        $table = $table->fresh();
        $this->assertNotNull($table);
        $this->assertNull($table->getCustomSeatPosition(1));
        $this->assertEquals(['x' => 30.0, 'y' => 40.25], $table->getCustomSeatPosition(2));
        $this->assertTrue($table->hasCustomPositions());

        $table->resetSeatPosition(2);
        $table = $table->fresh();
        $this->assertNotNull($table);
        $this->assertNull($table->custom_seat_positions, 'none left: no custom positions at all');
        $this->assertFalse($table->hasCustomPositions());
    }

    #[Test]
    public function test_a_seat_plans_counts_and_canvas_state(): void
    {
        $this->seat(1, 'Al', 'confirmed', true);
        $this->seat(2, 'Bea', 'pending', false);
        $seatPlan = $this->seatPlan->fresh() ?? $this->fail('no seat plan');

        $this->assertSame(1, $seatPlan->available_seats, 'capacity 3, two seats taken');
        $this->assertSame(1, $seatPlan->checked_in_count);
        $this->assertSame(1, $seatPlan->confirmed_count);

        $seatPlan->updateCanvasState(['zoom' => 1.5, 'pan_x' => 10]);
        $seatPlan->updateCanvasState(['zoom' => 2]);
        $this->assertEquals(['zoom' => 2, 'pan_x' => 10], $this->seatPlan->fresh()?->canvas_state);
    }

    #[Test]
    public function test_an_rsvp_changes_only_to_a_known_status(): void
    {
        $seat = $this->seat(1, 'Al');
        $seat->updateRsvpStatus('confirmed');
        $this->assertSame('confirmed', $seat->fresh()?->rsvp_status);
        $seat->updateRsvpStatus('maybe-later');
        $this->assertSame('confirmed', $seat->fresh()?->rsvp_status);
    }
}
