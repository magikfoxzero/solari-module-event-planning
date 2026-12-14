<?php

namespace Tests\Feature\API;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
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
 * Seating a guest, and changing a guest's seat, check the table (and the guest) again under the
 * table's lock: a table deleted after the action looked it up, or a guest removed meanwhile, is
 * answered 404 with what is missing, and nothing is stored. The delete is made to land in that
 * window: just before the action's seat transaction starts.
 */
class EventPlanSeatRaceAnswersTest extends TestCase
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

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-race', 'name' => 'Race', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-race', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-race-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-race-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epraceowner',
            'email' => 'epraceowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-race', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->table = SeatTable::create(['record_id' => 'st-ep-race', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
    }

    #[Test]
    public function test_a_table_deleted_before_the_seat_is_taken_is_not_found_and_nobody_is_seated(): void
    {
        $this->beforeTheSeatTransactionOf('storeSeatAssignment', fn () => SeatTable::whereKey($this->table->record_id)->delete());

        $response = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/assignments", [
            'seat_table_id' => $this->table->record_id, 'seat_number' => 1, 'guest_name' => 'Guest',
        ]);

        $this->assertSame(['value' => false, 'result' => 'Table not found', 'code' => 404], $response->json());
        $response->assertStatus(404);
        $this->assertSame(0, SeatAssignment::withoutGlobalScopes()->count());
    }

    #[Test]
    public function test_a_guest_removed_before_the_change_is_not_found_and_stays_unchanged(): void
    {
        $guest = SeatAssignment::create([
            'record_id' => 'sa-ep-race', 'partition_id' => $this->partition->record_id, 'seat_table_id' => $this->table->record_id,
            'guest_name' => 'Guest', 'seat_number' => 1, 'rsvp_status' => 'pending',
        ]);
        $this->beforeTheSeatTransactionOf('updateSeatAssignment', fn () => SeatAssignment::whereKey($guest->record_id)->delete());

        $response = $this->asOwner()->putJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}/assignments/{$guest->record_id}", [
            'notes' => 'changed',
        ]);

        $this->assertSame(['value' => false, 'result' => 'Assignment not found', 'code' => 404], $response->json());
        $response->assertStatus(404);
        $this->assertNull(SeatAssignment::withoutGlobalScopes()->whereKey($guest->record_id)->value('notes'));
    }

    /** runs $delete once, as the named action starts its seat transaction (after its own lookups) */
    private function beforeTheSeatTransactionOf(string $action, Closure $delete): void
    {
        $done = false;
        DB::connection()->beforeStartingTransaction(function () use ($action, $delete, &$done): void {
            if ($done) {
                return;
            }
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) === EventPlanningController::class && $frame['function'] === $action) {
                    $done = true;
                    $delete();

                    return;
                }
            }
        });
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
