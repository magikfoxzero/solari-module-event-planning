<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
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
 * Every seat in a seat plan or table response carries its person: the seated person (when the
 * caller may read them), null for a guest without one - in the seat plan list and in a table
 * update's answer alike (EventPlanningController::hideUnreadableLinks() loads them before it
 * checks them; MUT8-INV, 2026-12-08: mutation testing found the guests' key unchecked).
 */
class SeatResponsesNameEachGuestsPersonTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-seatp';

    private IdentityUser $member;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Seat P', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-seatp', 'name' => 'Planners', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $planners->assignPermission(Permission::create([
                'record_id' => "perm-ep-seatp-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => self::P,
                'plugin_id' => 'event-planning-meta-app',
            ])->record_id);
        }
        $this->member = IdentityUser::create([
            'record_id' => 'user-ep-seatp', 'partition_id' => self::P, 'username' => 'epseatp',
            'email' => 'epseatp@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->member->partitions()->attach(self::P);
        $planners->addUser($this->member->record_id);

        DB::table('people')->insert([
            'record_id' => 'person-ep-seatp', 'first_name' => 'Seated', 'last_name' => 'Person', 'partition_id' => self::P,
            'created_by' => $this->member->record_id, 'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'title' => 'Dinner', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $this->seatPlan = SeatPlan::create([
            'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet',
        ]);
        $this->table = SeatTable::create([
            'partition_id' => self::P, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'T1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ]);
        SeatAssignment::create([
            'partition_id' => self::P, 'seat_table_id' => $this->table->record_id, 'seat_number' => 1,
            'guest_name' => 'Walk-in', 'rsvp_status' => 'pending',
        ]);
        SeatAssignment::create([
            'partition_id' => self::P, 'seat_table_id' => $this->table->record_id, 'seat_number' => 2,
            'person_id' => 'person-ep-seatp', 'rsvp_status' => 'pending',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $assignments
     * @return array<int, string|null> seat number => the person's record_id (null: a guest)
     */
    private function personsBySeat(array $assignments): array
    {
        $persons = [];
        foreach ($assignments as $assignment) {
            $this->assertArrayHasKey('person', $assignment, "seat {$assignment['seat_number']}");
            $persons[(int) $assignment['seat_number']] = $assignment['person']['record_id'] ?? null;
        }
        ksort($persons);

        return $persons;
    }

    #[Test]
    public function test_the_seat_plan_list_gives_every_seat_its_person(): void
    {
        $plans = $this->authenticateAs($this->member, self::P)
            ->getJson("/api/event-plans/{$this->plan->record_id}/seat-plans")
            ->assertOk()
            ->json('result.seat_plans');

        $this->assertSame([1 => null, 2 => 'person-ep-seatp'], $this->personsBySeat($plans[0]['tables'][0]['assignments']));
    }

    #[Test]
    public function test_a_table_update_answers_with_every_seats_person(): void
    {
        $table = $this->authenticateAs($this->member, self::P)
            ->putJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/tables/{$this->table->record_id}", ['name' => 'Top table'])
            ->assertOk()
            ->assertJsonPath('result.table.name', 'Top table')
            ->json('result.table');

        $this->assertSame([1 => null, 2 => 'person-ep-seatp'], $this->personsBySeat($table['assignments']));
    }
}
