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
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who sees a new plan, and who may be seated: a plan is private unless it is created public (a
 * public plan is readable by every member of the partition, EventPlan::canAccess()); a bulk
 * seating may name no person (a guest by name only), and auto-assigned person ids must be
 * strings before they are looked up as people the caller can read.
 */
class EventPlanStoredVisibilityAndGuestRulesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-vis', 'name' => 'Vis', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-vis', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-vis-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-vis-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epvisowner',
            'email' => 'epvisowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Gala',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-vis', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->table = SeatTable::create(['record_id' => 'st-ep-vis', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
    }

    #[Test]
    public function test_a_plan_created_without_a_visibility_is_private(): void
    {
        $this->asOwner()->postJson('/api/event-plans', ['title' => 'Quiet'])->assertStatus(201);

        $this->assertFalse((bool) EventPlan::where('title', 'Quiet')->firstOrFail()->is_public);
    }

    #[Test]
    public function test_a_plan_created_public_is_public(): void
    {
        $this->asOwner()->postJson('/api/event-plans', ['title' => 'Open', 'is_public' => true])->assertStatus(201);

        $this->assertTrue((bool) EventPlan::where('title', 'Open')->firstOrFail()->is_public);
    }

    #[Test]
    public function test_a_bulk_seating_may_name_a_guest_without_a_person(): void
    {
        $this->asOwner()
            ->postJson($this->seatPlanUri().'/assignments/bulk', ['assignments' => [
                ['seat_table_id' => $this->table->record_id, 'seat_number' => 1, 'person_id' => null, 'guest_name' => 'Walk-in'],
            ]])
            ->assertSuccessful();

        $assignment = SeatAssignment::where('seat_table_id', $this->table->record_id)->firstOrFail();
        $this->assertNull($assignment->person_id);
        $this->assertSame('Walk-in', $assignment->guest_name);
    }

    #[Test]
    public function test_auto_assigned_person_ids_must_be_strings(): void
    {
        $response = $this->asOwner()->postJson($this->seatPlanUri().'/auto-assign', ['guest_ids' => [123]]);

        $response->assertStatus(422);
        $this->assertStringContainsString('guest_ids.0 field must be a string', (string) $response->getContent());
    }

    private function seatPlanUri(): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}";
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
