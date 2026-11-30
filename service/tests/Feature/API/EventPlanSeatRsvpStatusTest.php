<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * PUT /api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId} accepted
 * rsvp_status: null (UpdateSeatAssignmentRequest: nullable) on a NOT NULL column, so the UPDATE
 * failed and the request answered 500. A null is now refused with 422 and the stored status is
 * kept; the SPA never sends one (it omits the key to keep the status).
 */
class EventPlanSeatRsvpStatusTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatAssignment $seat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-rsvp', 'name' => 'RSVP', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-rsvp', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-rsvp-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-rsvp', 'partition_id' => $this->partition->record_id,
            'username' => 'eprsvp', 'email' => 'eprsvp@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);

        $p = $this->partition->record_id;
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $p, 'title' => 'Dinner',
            'status' => 'planning', 'is_public' => false, 'created_by' => $this->planner->record_id,
        ]);
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-rsvp', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $table = SeatTable::create(['record_id' => 'st-rsvp', 'partition_id' => $p, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'Table 1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 10, 'y' => 20]);
        $this->seat = SeatAssignment::create(['record_id' => 'sa-rsvp', 'partition_id' => $p, 'seat_table_id' => $table->record_id, 'seat_number' => 1, 'guest_name' => 'Guest', 'rsvp_status' => 'confirmed']);
    }

    private function updateSeat(array $body)
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/assignments/{$this->seat->record_id}", $body);
    }

    private function storedStatus(): ?string
    {
        return SeatAssignment::where('record_id', $this->seat->record_id)->value('rsvp_status');
    }

    public function test_a_null_rsvp_status_is_refused_with_422_and_the_status_is_kept(): void
    {
        $response = $this->updateSeat(['rsvp_status' => null]);

        $this->assertSame(422, $response->status(), 'a null status was a 500 (NOT NULL column): '.$response->getContent());
        $this->assertArrayHasKey('rsvp_status', (array) $response->json('errors'), $response->getContent());
        $this->assertSame('confirmed', $this->storedStatus());

        // a null with other changes is refused as a whole: nothing is written
        $this->updateSeat(['rsvp_status' => null, 'guest_name' => 'Renamed'])->assertStatus(422);
        $this->assertSame('Guest', SeatAssignment::where('record_id', $this->seat->record_id)->value('guest_name'));
    }

    public function test_a_status_still_updates_and_an_omitted_one_is_kept(): void
    {
        $this->updateSeat(['rsvp_status' => 'declined'])->assertStatus(200)->assertJsonPath('result.assignment.rsvp_status', 'declined');
        $this->assertSame('declined', $this->storedStatus());

        $this->updateSeat(['guest_name' => 'Renamed'])->assertStatus(200);
        $this->assertSame('declined', $this->storedStatus(), 'leaving the key out keeps the status');

        $this->updateSeat(['rsvp_status' => 'maybe'])->assertStatus(422);
        $this->assertSame('declined', $this->storedStatus());
    }
}
