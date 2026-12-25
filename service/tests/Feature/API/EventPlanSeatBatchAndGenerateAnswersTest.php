<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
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
 * The batch seat-plan writes and a pattern's generate: batchUpdateTablePositions() saves every
 * position sent and needs a list of tables; bulkAssignSeats() names each seat it refuses and
 * counts the guests it seated; generateFromPattern() makes 10 events unless told (50 at most),
 * validates its options and answers with the pattern and a count.
 */
class EventPlanSeatBatchAndGenerateAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-sbg', 'name' => 'Batches', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-sbg', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-sbg-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-sbg-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epsbgowner',
            'email' => 'epsbgowner@example.com',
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
        $this->seatPlan = SeatPlan::create(['record_id' => 'sp-ep-sbg', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function seatPlanUrl(): string
    {
        return "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}";
    }

    /** @param array<string, mixed> $fields */
    private function table(array $fields): SeatTable
    {
        $id = $this->asOwner()->postJson($this->seatPlanUrl().'/tables', ['table_type' => 'round'] + $fields)->assertStatus(201)->json('result.table.record_id');

        return SeatTable::findOrFail($id);
    }

    private function pattern(string $name): string
    {
        return RecurringEventPattern::create([
            'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => $name,
            'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10',
            'event_template' => ['title' => $name, 'start_time' => '09:00'],
        ])->record_id;
    }

    #[Test]
    public function test_table_positions_are_saved_for_every_table_sent(): void
    {
        $a = $this->table(['name' => 'A']);
        $b = $this->table(['name' => 'B', 'rotation' => 15]);

        $this->asOwner()->putJson($this->seatPlanUrl().'/tables/positions', ['positions' => [
            ['table_id' => $a->record_id, 'x' => 11, 'y' => 12, 'rotation' => 30],
            ['table_id' => $b->record_id, 'x' => 21, 'y' => 22],
        ]])->assertOk()->assertJsonPath('result.message', 'Table positions updated successfully');

        $a->refresh();
        $b->refresh();
        $this->assertEquals([11, 12, 30], [$a->x, $a->y, $a->rotation]);
        $this->assertEquals([21, 22, 15], [$b->x, $b->y, $b->rotation], 'a rotation not sent is kept');
    }

    #[Test]
    public function test_table_positions_need_a_list_and_a_table_in_each(): void
    {
        $a = $this->table(['name' => 'A']);

        $this->asOwner()->putJson($this->seatPlanUrl().'/tables/positions', ['positions' => []])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The positions field is required.', 'code' => 422]);
        $this->asOwner()->putJson($this->seatPlanUrl().'/tables/positions', ['positions' => [['x' => 1, 'y' => 2]]])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The positions.0.table_id field is required.', 'code' => 422]);

        $a->refresh();
        $this->assertEquals([100, 100], [$a->x, $a->y]);
    }

    #[Test]
    public function test_bulk_seating_names_each_seat_it_refuses_and_counts_the_guests_seated(): void
    {
        $table = $this->table(['name' => 'Two', 'capacity' => 2]);

        $response = $this->asOwner()->postJson($this->seatPlanUrl().'/assignments/bulk', ['assignments' => [
            ['seat_table_id' => $table->record_id, 'seat_number' => 1, 'guest_name' => 'Ann', 'rsvp_status' => 'confirmed'],
            ['seat_table_id' => $table->record_id, 'seat_number' => 1, 'guest_name' => 'Bob'],
            ['seat_table_id' => $table->record_id, 'seat_number' => 3, 'guest_name' => 'Cy'],
            ['seat_table_id' => $table->record_id, 'seat_number' => 2, 'guest_name' => 'Di'],
        ]]);

        $response->assertStatus(201)
            ->assertJsonPath('result.created_count', 2)
            ->assertJsonPath('result.errors', ['Seat 1 at table is already assigned', "Seat 3 exceeds the table's capacity"])
            ->assertJsonPath('result.message', '2 guests assigned successfully');
        $seated = SeatAssignment::where('seat_table_id', $table->record_id)->orderBy('seat_number')->get();
        $this->assertSame(['Ann', 'Di'], $seated->pluck('guest_name')->all());
        $this->assertSame(['confirmed', 'pending'], $seated->pluck('rsvp_status')->all());
    }

    #[Test]
    public function test_bulk_seating_needs_a_list_and_a_table_in_each(): void
    {
        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments/bulk', ['assignments' => []])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The assignments field is required.', 'code' => 422]);
        $this->asOwner()->postJson($this->seatPlanUrl().'/assignments/bulk', ['assignments' => [['seat_number' => 1, 'guest_name' => 'Ann']]])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The assignments.0.seat_table_id field is required.', 'code' => 422]);
        $this->assertSame(0, SeatAssignment::count());
    }

    #[Test]
    public function test_generate_makes_ten_events_unless_told_and_fifty_at_most(): void
    {
        $standup = $this->pattern('Standup');
        $response = $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$standup}/generate", ['add_to_canvas' => false]);
        $response->assertOk()
            ->assertJsonPath('result.generated_count', 10)
            ->assertJsonPath('result.pattern.record_id', $standup)
            ->assertJsonPath('result.message', '10 events generated successfully');

        $review = $this->pattern('Review');
        $this->asOwner()->postJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$review}/generate", ['add_to_canvas' => false, 'limit' => 100])
            ->assertOk()->assertJsonPath('result.generated_count', 50);
        $this->assertSame(50, DB::table('events')->where('source_pattern_id', $review)->count());
    }

    #[Test]
    public function test_generate_refuses_a_start_that_is_not_a_date_and_a_canvas_choice_that_is_not_a_boolean(): void
    {
        $standup = $this->pattern('Standup');
        $url = "/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$standup}/generate";

        $this->asOwner()->postJson($url, ['start_from' => 'next blursday'])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The start from field must be a valid date.', 'code' => 422]);
        $this->asOwner()->postJson($url, ['add_to_canvas' => 'maybe'])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'The add to canvas field must be true or false.', 'code' => 422]);
        $this->assertSame(0, DB::table('events')->where('source_pattern_id', $standup)->count());
    }
}
