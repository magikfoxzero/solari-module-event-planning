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
 * A table that goes away while an action works on it is answered 404 "Table not found", and
 * nothing is changed: changing or deleting the table, seating a guest at it, moving a guest to
 * it, seating guests in bulk. The change is made to land in the window each action checks:
 * as the action starts its seat transaction (after its own lookups), or, for seating a guest,
 * as the action checks that the table is one of the seat plan's (after the request's rules).
 * (EventPlanSeatRaceAnswersTest covers the seat transaction of seating a guest.)
 */
class EventPlanSeatTableRaceAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatPlan $otherSeatPlan;

    private SeatTable $table;

    private SeatTable $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-trace', 'name' => 'Race', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-trace', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-trace-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-trace-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'eptraceowner',
            'email' => 'eptraceowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-trace', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $this->otherSeatPlan = SeatPlan::create(['record_id' => 'sp-ep-trace-other', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Other', 'layout_type' => 'banquet']);
        $this->table = SeatTable::create(['record_id' => 'st-ep-trace-1', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
        $this->second = SeatTable::create(['record_id' => 'st-ep-trace-2', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id, 'name' => 'T2', 'table_number' => 2, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
    }

    private const NOT_FOUND = ['value' => false, 'result' => 'Table not found', 'code' => 404];

    private function seatPlanUrl(): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}";
    }

    #[Test]
    public function test_a_table_deleted_before_its_change_is_not_found(): void
    {
        $this->beforeTheSeatTransactionOf('updateSeatTable', fn () => SeatTable::whereKey($this->table->record_id)->delete());

        $response = $this->asOwner()->putJson($this->seatPlanUrl()."/tables/{$this->table->record_id}", ['name' => 'Renamed']);

        $this->assertSame(self::NOT_FOUND, $response->json());
        $response->assertStatus(404);
        $this->assertNull(SeatTable::find($this->table->record_id));
    }

    #[Test]
    public function test_a_table_deleted_before_its_delete_is_not_found(): void
    {
        $this->beforeTheSeatTransactionOf('destroySeatTable', fn () => SeatTable::whereKey($this->table->record_id)->delete());

        $response = $this->asOwner()->deleteJson($this->seatPlanUrl()."/tables/{$this->table->record_id}");

        $this->assertSame(self::NOT_FOUND, $response->json());
        $response->assertStatus(404);
    }

    /** gone as the action checks that the table is the seat plan's (after the request's rules passed) */
    #[Test]
    public function test_a_table_deleted_before_the_seat_plan_check_is_not_found_and_nobody_is_seated(): void
    {
        $this->beforeTheTableCheckOf('storeSeatAssignment', fn () => SeatTable::whereKey($this->table->record_id)->delete());

        $response = $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', [
            'seat_table_id' => $this->table->record_id, 'seat_number' => 1, 'guest_name' => 'Guest',
        ]);

        $this->assertSame(self::NOT_FOUND, $response->json());
        $response->assertStatus(404);
        $this->assertSame(0, SeatAssignment::withoutGlobalScopes()->count());
    }

    /**
     * Not the seat plan's at the check, back by the time the seat would be taken: the check's
     * answer stands (404), and nobody is seated.
     */
    #[Test]
    public function test_a_table_of_another_seat_plan_at_the_check_is_not_found_even_if_it_comes_back(): void
    {
        $move = fn (string $to) => DB::table('seat_tables')->where('record_id', $this->table->record_id)->update(['seat_plan_id' => $to]);
        $this->beforeTheTableCheckOf('storeSeatAssignment', fn () => $move($this->otherSeatPlan->record_id));
        $this->beforeTheSeatTransactionOf('storeSeatAssignment', fn () => $move($this->seatPlan->record_id));

        $response = $this->asOwner()->postJson($this->seatPlanUrl().'/assignments', [
            'seat_table_id' => $this->table->record_id, 'seat_number' => 1, 'guest_name' => 'Guest',
        ]);

        $this->assertSame(self::NOT_FOUND, $response->json());
        $response->assertStatus(404);
        $this->assertSame(0, SeatAssignment::withoutGlobalScopes()->count());
    }

    #[Test]
    public function test_a_guest_moved_to_a_table_deleted_meanwhile_is_not_found_and_stays(): void
    {
        $guest = SeatAssignment::create([
            'record_id' => 'sa-ep-trace', 'partition_id' => $this->partition->record_id, 'seat_table_id' => $this->table->record_id,
            'guest_name' => 'Guest', 'seat_number' => 1, 'rsvp_status' => 'pending',
        ]);
        $this->beforeTheSeatTransactionOf('updateSeatAssignment', fn () => SeatTable::whereKey($this->second->record_id)->delete());

        $response = $this->asOwner()->putJson($this->seatPlanUrl()."/assignments/{$guest->record_id}", [
            'seat_table_id' => $this->second->record_id, 'seat_number' => 2,
        ]);

        $this->assertSame(self::NOT_FOUND, $response->json());
        $response->assertStatus(404);
        $stored = SeatAssignment::withoutGlobalScopes()->whereKey($guest->record_id)->first();
        $this->assertNotNull($stored);
        $this->assertSame($this->table->record_id, $stored->seat_table_id);
        $this->assertSame(1, (int) $stored->seat_number);
    }

    #[Test]
    public function test_bulk_seating_at_a_table_deleted_meanwhile_reports_it_and_seats_the_rest(): void
    {
        $this->beforeTheSeatTransactionOf('bulkAssignSeats', fn () => SeatTable::whereKey($this->second->record_id)->delete());

        $response = $this->asOwner()->postJson($this->seatPlanUrl().'/assignments/bulk', [
            'assignments' => [
                ['seat_table_id' => $this->table->record_id, 'seat_number' => 1, 'guest_name' => 'Ann'],
                ['seat_table_id' => $this->second->record_id, 'seat_number' => 3, 'guest_name' => 'Bob'],
            ],
        ]);

        $response->assertStatus(201);
        $this->assertSame(1, $response->json('result.created_count'));
        $this->assertSame(['Seat 3: table not found'], $response->json('result.errors'));
        $this->assertSame(['Ann'], SeatAssignment::withoutGlobalScopes()->pluck('guest_name')->all());
    }

    /** runs $change once, as the named action starts its seat transaction (after its own lookups) */
    private function beforeTheSeatTransactionOf(string $action, Closure $change): void
    {
        $done = false;
        DB::connection()->beforeStartingTransaction(function () use ($action, $change, &$done): void {
            if (! $done && $this->inAction($action)) {
                $done = true;
                $change();
            }
        });
    }

    /** runs $change once, just before the named action's query asking whether the table is the seat plan's */
    private function beforeTheTableCheckOf(string $action, Closure $change): void
    {
        $done = false;
        DB::connection()->beforeExecuting(function (string $query) use ($action, $change, &$done): void {
            if (! $done && str_contains($query, 'exists') && str_contains($query, 'seat_tables') && $this->inAction($action)) {
                $done = true;
                $change();
            }
        });
    }

    private function inAction(string $action): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === EventPlanningController::class && $frame['function'] === $action) {
                return true;
            }
        }

        return false;
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
