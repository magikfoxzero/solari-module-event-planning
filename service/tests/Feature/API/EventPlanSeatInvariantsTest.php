<?php

namespace Tests\Feature\API;

use Carbon\Carbon;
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
use Tests\TestCase;

/**
 * The seat invariants (EVP-06): no seat holds two guests, no table is over its capacity, through
 * every route that seats, moves or removes a guest or changes a table; and the counts a seat plan
 * shows are its guests' (EVP-07). Each test failed on the code before 2026-12-02 (EVENTPLAN):
 *
 *  - a removed guest kept its seat for good: seat_assignments' unique (seat_table_id, seat_number)
 *    covers soft-deleted rows, and every route checked only live ones, so giving the seat to
 *    someone else was a 500 (store, bulk, auto-assign, a move);
 *  - bulk assignment never checked the table's capacity, an assignment update checked neither the
 *    capacity nor, when only the table changed, the seat (a 500 on a taken one);
 *  - a table's capacity could drop below its guests' seats, and a null capacity was a 500 (NOT NULL);
 *  - deleting a table or a seat plan (or the plan) left its guests (and tables) live, and the seat
 *    plan's assigned_count counted the guests of deleted tables;
 *  - deleting a plan (or a pattern) removed the future generated events but left their
 *    participants live.
 */
class EventPlanSeatInvariantsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-inv', 'name' => 'INV', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-inv', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-inv-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->mayDeleteEvents($group);
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-inv', 'partition_id' => $this->partition->record_id,
            'username' => 'epinv', 'email' => 'epinv@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'title' => 'Dinner',
            'status' => 'planning', 'is_public' => false, 'timezone' => 'UTC', 'created_by' => $this->planner->record_id,
        ]);
        $this->seatPlan = $this->seatPlan('sp-inv');
    }

    // forceCreate: record_id is not fillable on the seat models, and these tests name their rows

    private function seatPlan(string $id): SeatPlan
    {
        return SeatPlan::forceCreate(['record_id' => $id, 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
    }

    private function table(string $id, int $capacity, ?string $seatPlanId = null): SeatTable
    {
        return SeatTable::forceCreate([
            'record_id' => $id, 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $seatPlanId ?? $this->seatPlan->record_id,
            'name' => $id, 'table_number' => 1, 'table_type' => 'round', 'capacity' => $capacity, 'x' => 10, 'y' => 20,
        ]);
    }

    private function guest(string $id, string $tableId, int $seat, string $status = 'pending'): SeatAssignment
    {
        return SeatAssignment::forceCreate(['record_id' => $id, 'partition_id' => $this->partition->record_id, 'seat_table_id' => $tableId, 'seat_number' => $seat, 'guest_name' => $id, 'rsvp_status' => $status]);
    }

    private function url(string $path = '', ?string $seatPlanId = null): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/".($seatPlanId ?? $this->seatPlan->record_id).$path;
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /** @return list<int> the live guests' seat numbers at a table, ascending */
    private function seats(string $tableId): array
    {
        return DB::table('seat_assignments')->where('seat_table_id', $tableId)->where('deleted', false)
            ->orderBy('seat_number')->pluck('seat_number')->map(fn ($n) => (int) $n)->all();
    }

    private function isDeleted(string $table, string $id): bool
    {
        return (bool) DB::table($table)->where('record_id', $id)->value('deleted');
    }

    public function test_a_removed_guests_seat_can_be_given_again_by_every_route_that_seats(): void
    {
        $this->table('st-a', 8);
        foreach ([1, 2, 3, 4] as $seat) {
            $this->guest("gone-{$seat}", 'st-a', $seat);
            $this->as()->deleteJson($this->url("/assignments/gone-{$seat}"))->assertStatus(200);
        }
        $this->guest('mover', 'st-a', 6);

        $store = $this->as()->postJson($this->url('/assignments'), ['seat_table_id' => 'st-a', 'seat_number' => 1, 'guest_name' => 'Ann']);
        $this->assertSame(201, $store->status(), 'store on a removed guest\'s seat: '.$store->getContent());

        $bulk = $this->as()->postJson($this->url('/assignments/bulk'), ['assignments' => [['seat_table_id' => 'st-a', 'seat_number' => 2, 'guest_name' => 'Ben']]]);
        $this->assertSame(201, $bulk->status(), 'bulk: '.$bulk->getContent());
        $this->assertSame(1, $bulk->json('result.created_count'), 'bulk: '.$bulk->getContent());

        $move = $this->as()->putJson($this->url('/assignments/mover'), ['seat_number' => 3]);
        $this->assertSame(200, $move->status(), 'a move: '.$move->getContent());

        $auto = $this->as()->postJson($this->url('/auto-assign'), ['guest_ids' => ['Cy'], 'by_person' => false]);
        $this->assertSame(200, $auto->status(), 'auto-assign: '.$auto->getContent());
        $this->assertSame(1, $auto->json('result.assigned'), 'auto-assign: '.$auto->getContent());

        $this->assertSame([1, 2, 3, 4], $this->seats('st-a'), 'the four freed seats are taken again, one guest each');
        // the removed guests are not lost: archived, as the archive daemon would have later
        foreach ([1, 2, 3, 4] as $seat) {
            $this->assertSame(1, DB::table('seat_assignments_archive')->where('original_record_id', "gone-{$seat}")->count(), "removed guest of seat {$seat} archived");
        }
    }

    public function test_bulk_assignment_never_seats_a_guest_past_the_tables_capacity(): void
    {
        $this->table('st-b', 4);

        $response = $this->as()->postJson($this->url('/assignments/bulk'), ['assignments' => [
            ['seat_table_id' => 'st-b', 'seat_number' => 2, 'guest_name' => 'In'],
            ['seat_table_id' => 'st-b', 'seat_number' => 5, 'guest_name' => 'Past the capacity'],
        ]]);

        $this->assertSame(201, $response->status(), $response->getContent());
        $this->assertSame(1, $response->json('result.created_count'), $response->getContent());
        $this->assertCount(1, (array) $response->json('result.errors'), $response->getContent());
        $this->assertSame([2], $this->seats('st-b'));
    }

    public function test_an_assignment_update_keeps_the_seat_rules(): void
    {
        $this->table('st-1', 4);
        $this->table('st-2', 4);
        $this->table('st-3', 2);
        $this->guest('g', 'st-1', 1);
        $this->guest('h', 'st-2', 1);

        $past = $this->as()->putJson($this->url('/assignments/g'), ['seat_number' => 9]);
        $this->assertSame(422, $past->status(), 'a seat past the capacity: '.$past->getContent());

        $taken = $this->as()->putJson($this->url('/assignments/g'), ['seat_table_id' => 'st-2']);
        $this->assertSame(422, $taken->status(), 'another table, the same (taken) seat: '.$taken->getContent());

        $small = $this->as()->putJson($this->url('/assignments/g'), ['seat_table_id' => 'st-3', 'seat_number' => 3]);
        $this->assertSame(422, $small->status(), 'a seat past the other table\'s capacity: '.$small->getContent());

        $this->assertSame([1], $this->seats('st-1'), 'the guest stays where it was');
        $this->assertSame([], $this->seats('st-3'));

        $ok = $this->as()->putJson($this->url('/assignments/g'), ['seat_table_id' => 'st-2', 'seat_number' => 2, 'rsvp_status' => 'confirmed']);
        $this->assertSame(200, $ok->status(), $ok->getContent());
        $this->assertSame([1, 2], $this->seats('st-2'));
        $this->assertSame([], $this->seats('st-1'));
    }

    public function test_a_tables_capacity_never_drops_below_a_guests_seat(): void
    {
        $this->table('st-c', 8);
        $this->guest('six', 'st-c', 6);

        $below = $this->as()->putJson($this->url('/tables/st-c'), ['capacity' => 5]);
        $this->assertSame(422, $below->status(), $below->getContent());
        $this->assertSame(8, (int) DB::table('seat_tables')->where('record_id', 'st-c')->value('capacity'));

        $this->as()->putJson($this->url('/tables/st-c'), ['capacity' => 6])->assertStatus(200);
        $this->assertSame(6, (int) DB::table('seat_tables')->where('record_id', 'st-c')->value('capacity'));

        // a cleared capacity is the table type's default (a round table: 8), not a 500 (NOT NULL)
        $cleared = $this->as()->putJson($this->url('/tables/st-c'), ['capacity' => null]);
        $this->assertSame(200, $cleared->status(), $cleared->getContent());
        $this->assertSame(SeatTable::DEFAULT_CAPACITIES['round'], (int) DB::table('seat_tables')->where('record_id', 'st-c')->value('capacity'));
    }

    public function test_deleting_a_table_removes_its_guests_and_the_seat_plans_counts_follow(): void
    {
        $this->table('st-x', 8);
        $this->table('st-y', 8);
        $this->guest('x1', 'st-x', 1, 'confirmed');
        $this->guest('x2', 'st-x', 2, 'declined');
        $this->guest('y1', 'st-y', 1, 'tentative');

        $this->as()->deleteJson($this->url('/tables/st-x'))->assertStatus(200);

        $this->assertTrue($this->isDeleted('seat_assignments', 'x1'), 'a deleted table\'s guests go with it');
        $this->assertTrue($this->isDeleted('seat_assignments', 'x2'));
        $this->assertFalse($this->isDeleted('seat_assignments', 'y1'));

        $shown = $this->as()->getJson($this->url())->assertStatus(200);
        $stats = $this->as()->getJson($this->url('/stats'))->assertStatus(200);
        $this->assertSame(1, $shown->json('result.seat_plan.assigned_count'), 'the seat plan counts the live guests of its live tables');
        $this->assertSame(1, $stats->json('result.total_assigned'));
        $this->assertSame(['pending' => 0, 'confirmed' => 0, 'declined' => 0, 'tentative' => 1], $stats->json('result.rsvp_counts'));
        $listed = collect((array) $this->as()->getJson("/api/event-plans/{$this->plan->record_id}/seat-plans")->json('result.seat_plans'))
            ->firstWhere('record_id', $this->seatPlan->record_id);
        $this->assertSame(1, $listed['assigned_count'] ?? null);
    }

    public function test_deleting_a_seat_plan_or_the_plan_removes_its_tables_and_guests(): void
    {
        $this->table('st-p', 8);
        $this->guest('p1', 'st-p', 1);
        $other = $this->seatPlan('sp-inv-2');
        $this->table('st-q', 8, $other->record_id);
        $this->guest('q1', 'st-q', 1);

        $this->as()->deleteJson($this->url())->assertStatus(200);
        $this->assertTrue($this->isDeleted('seat_plans', $this->seatPlan->record_id));
        $this->assertTrue($this->isDeleted('seat_tables', 'st-p'), 'a deleted seat plan\'s tables go with it');
        $this->assertTrue($this->isDeleted('seat_assignments', 'p1'), 'and their guests');
        $this->assertFalse($this->isDeleted('seat_tables', 'st-q'));

        $this->as()->deleteJson("/api/event-plans/{$this->plan->record_id}")->assertStatus(200);
        $this->assertTrue($this->isDeleted('seat_plans', $other->record_id), 'a deleted plan\'s seat plans go with it');
        $this->assertTrue($this->isDeleted('seat_tables', 'st-q'));
        $this->assertTrue($this->isDeleted('seat_assignments', 'q1'));
    }

    public function test_deleting_a_plan_or_a_pattern_removes_the_participants_of_the_events_it_removes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'UTC'));
        $byPlan = $this->generatedPattern('2026-12-13', 5); // 13th-17th at 10:00: the 16th and 17th have not started
        $byPattern = $this->generatedPattern('2026-12-13', 5);
        $participants = [];
        foreach (DB::table('events')->whereIn('source_pattern_id', [$byPlan, $byPattern])->get() as $event) {
            $id = (string) Str::uuid();
            DB::table('event_participants')->insert([
                'record_id' => $id, 'event_id' => $event->record_id, 'participant_type' => 'other', 'participant_name' => 'Guest',
                'status' => 'invited', 'created_by' => $this->planner->record_id, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $participants[$id] = [$event->source_pattern_id, substr((string) $event->start_date, 0, 10)];
        }

        $this->as()->deleteJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$byPattern}")->assertStatus(200);
        $this->as()->deleteJson("/api/event-plans/{$this->plan->record_id}")->assertStatus(200);

        foreach ($participants as $id => [$pattern, $day]) {
            $future = $day >= '2026-12-16';
            $this->assertSame($future, $this->isDeleted('event_participants', $id), "a participant of {$day} ({$pattern}): ".($future ? 'goes with its event' : 'stays with its event'));
        }
        $this->assertSame(4, DB::table('events')->whereIn('source_pattern_id', [$byPlan, $byPattern])->where('deleted', true)->count());
    }

    private function generatedPattern(string $startDate, int $limit): string
    {
        $pattern = $this->as()->postJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns", [
            'name' => 'Standup', 'recurrence_type' => 'daily', 'start_date' => $startDate,
            'event_template' => ['title' => 'Standup', 'start_time' => '10:00', 'end_time' => '11:00'],
        ]);
        $this->assertSame(201, $pattern->status(), $pattern->getContent());
        $patternId = (string) $pattern->json('result.pattern.record_id');
        $generated = $this->as()->postJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$patternId}/generate", ['limit' => $limit]);
        $this->assertSame($limit, $generated->json('result.generated_count'), $generated->getContent());

        return $patternId;
    }
}
