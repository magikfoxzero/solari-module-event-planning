<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A seated guest as the seat answers name it: a person by "first last", with no e-mail when the
 * person has none; undoing a check-in stores the guest as not checked in; a seat plan counts the
 * guests checked in (not the others).
 */
class SeatAssignmentGuestTest extends TestCase
{
    use RefreshDatabase;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'partition-ep-guest', 'name' => 'G', 'is_active' => true]);
        DB::table('people')->insert([
            'record_id' => 'person-ep-guest', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'partition_id' => 'partition-ep-guest',
            'created_by' => 'someone', 'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => 'partition-ep-guest', 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        $this->seatPlan = SeatPlan::create([
            'partition_id' => 'partition-ep-guest', 'event_plan_id' => $plan->record_id, 'name' => 'Dinner', 'layout_type' => 'banquet',
        ]);
        $this->table = SeatTable::create([
            'partition_id' => 'partition-ep-guest', 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'Window', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function seat(int $number, array $attributes): SeatAssignment
    {
        return SeatAssignment::create($attributes + [
            'partition_id' => 'partition-ep-guest', 'seat_table_id' => $this->table->record_id, 'seat_number' => $number, 'rsvp_status' => 'pending',
        ]);
    }

    #[Test]
    public function test_a_person_guest_is_named_first_last_and_has_no_email_without_one(): void
    {
        $guest = $this->seat(1, ['person_id' => 'person-ep-guest']);

        $this->assertSame('Ada Lovelace', $guest->display_name);
        $this->assertNull($guest->email);
        $this->assertSame('Walk-in', $this->seat(2, ['guest_name' => 'Walk-in'])->display_name);
    }

    #[Test]
    public function test_undoing_a_check_in_is_stored_and_the_seat_plan_counts_who_is_checked_in(): void
    {
        $guests = [];
        foreach ([1 => true, 2 => true, 3 => false] as $seat => $checkedIn) {
            $guests[$seat] = $this->seat($seat, ['guest_name' => "Guest {$seat}", 'checked_in' => $checkedIn]);
        }
        $this->assertSame(2, $this->seatPlan->fresh()?->checked_in_count);

        $guests[1]->undoCheckIn();

        $stored = $guests[1]->fresh();
        $this->assertFalse($stored?->checked_in);
        $this->assertNull($stored?->checked_in_at);
        $this->assertSame(1, $this->seatPlan->fresh()?->checked_in_count);
    }
}
