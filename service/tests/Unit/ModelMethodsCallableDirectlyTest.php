<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Requests\StoreEventPlanRequest;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public accessors, relations and FormRequest hook of the event-planning classes are part of
 * their interface: each is called here directly, from outside, and its result checked. A method
 * that became protected would route the call through Model::__call and throw (MUT8-PVW).
 */
class ModelMethodsCallableDirectlyTest extends TestCase
{
    use RefreshDatabase;

    private EventPlan $plan;
    private EventPlanNode $fromNode;
    private EventPlanNode $toNode;
    private EventPlanConnection $connection;
    private RecurringEventPattern $pattern;
    private SeatPlan $seatPlan;
    private SeatTable $table1;
    private SeatTable $table2;
    private SeatAssignment $ann;
    /** @var list<string> */
    private array $seatIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $p = IdentityPartition::create(['record_id' => 'pvw-ep-p', 'name' => 'P', 'is_active' => true])->record_id;
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $p, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        $node = fn (string $id, string $type) => EventPlanNode::create([
            'record_id' => $id, 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'entity_type' => $type, 'entity_id' => $id.'-e', 'x' => 1, 'y' => 2,
        ]);
        $this->fromNode = $node('pvw-ep-n1', 'person');
        $this->toNode = $node('pvw-ep-n2', 'place');
        $this->connection = EventPlanConnection::create([
            'record_id' => 'pvw-ep-c1', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'from_node_id' => 'pvw-ep-n1', 'to_node_id' => 'pvw-ep-n2', 'style' => 'dashed', 'path_type' => 'straight',
            'color' => '#ef4444', 'thickness' => 2.5, 'arrow_type' => 'both', 'from_side' => 'top', 'to_side' => 'bottom',
        ]);
        $this->pattern = RecurringEventPattern::create([
            'record_id' => 'pvw-ep-rp', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'name' => 'Weekly', 'recurrence_type' => 'weekly', 'interval_value' => 1, 'start_date' => '2099-03-10',
            'event_template' => [],
        ]);
        $this->seatPlan = SeatPlan::create([
            'record_id' => 'pvw-sp', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'name' => 'Dinner', 'layout_type' => 'banquet',
        ]);
        $this->table1 = SeatTable::create([
            'record_id' => 'pvw-st1', 'partition_id' => $p, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'Window', 'table_number' => 4, 'table_type' => 'round', 'capacity' => 3, 'x' => 0, 'y' => 0,
        ]);
        $this->table2 = SeatTable::create([
            'record_id' => 'pvw-st2', 'partition_id' => $p, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'Door', 'table_type' => 'round', 'capacity' => 5, 'x' => 0, 'y' => 0,
        ]);
        $seat = fn (string $id, string $table, int $n, string $guest, string $rsvp, bool $in, ?string $mail = null) => SeatAssignment::create([
            'record_id' => $id, 'partition_id' => $p, 'seat_table_id' => $table, 'seat_number' => $n,
            'guest_name' => $guest, 'guest_email' => $mail, 'rsvp_status' => $rsvp, 'checked_in' => $in,
        ]);
        $this->ann = $seat('pvw-sa1', $this->table1->record_id, 1, 'Ann', 'confirmed', true, 'ann@example.com');
        $this->seatIds[0] = $seat('pvw-sa2', $this->table1->record_id, 2, 'Bob', 'pending', false)->record_id;
        $this->seatIds[1] = $seat('pvw-sa3', $this->table2->record_id, 1, 'Cy', 'confirmed', false)->record_id;
    }

    public static function methods(): array
    {
        $names = [
            'StoreEventPlanRequest::after', 'RecurringEventPattern::eventPlan', 'EventPlanConnection::eventPlan',
            'EventPlanConnection::fromNode', 'EventPlanConnection::toNode', 'EventPlanConnection::getVisualPropertiesAttribute',
            'SeatAssignment::seatTable', 'SeatAssignment::getDisplayNameAttribute', 'SeatAssignment::getEmailAttribute',
            'SeatPlan::eventPlan', 'SeatPlan::assignments', 'SeatPlan::getTotalCapacityAttribute',
            'SeatPlan::getAssignedCountAttribute', 'SeatPlan::getTableCountAttribute', 'SeatPlan::getAvailableSeatsAttribute',
            'SeatPlan::getCheckedInCountAttribute', 'SeatPlan::getConfirmedCountAttribute',
            'SeatTable::seatPlan', 'SeatTable::getAssignedCountAttribute', 'SeatTable::getAvailableSeatsAttribute',
            'SeatTable::getIsFullAttribute', 'SeatTable::getAssignedGuestsAttribute', 'SeatTable::getDisplayNameAttribute',
        ];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[Test]
    #[DataProvider('methods')]
    public function test_the_method_is_callable_directly_and_returns_its_value(string $name): void
    {
        [$class, $method] = explode('::', $name);
        $this->{'check'.$class.ucfirst($method)}();
    }

    private function assertBelongsTo(BelongsTo $relation, string $class, string $key): void
    {
        $this->assertInstanceOf(BelongsTo::class, $relation);
        $this->assertInstanceOf($class, $relation->getRelated());
        $this->assertSame($key, $relation->getResults()->record_id);
    }

    private function checkStoreEventPlanRequestAfter(): void
    {
        $request = StoreEventPlanRequest::create('/x', 'POST', [
            'title' => 'T', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
            'start_time' => '11:00', 'end_time' => '10:00',
        ]);
        $hooks = $request->after();
        $this->assertCount(1, $hooks);
        $this->assertIsCallable($hooks[0]);

        $validator = Validator::make($request->all(), []);
        $hooks[0]($validator);
        $this->assertTrue($validator->errors()->isNotEmpty());
        $this->assertArrayHasKey('end_time', $validator->errors()->toArray());

        $ok = StoreEventPlanRequest::create('/x', 'POST', [
            'title' => 'T', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
            'start_time' => '10:00', 'end_time' => '11:00',
        ]);
        $validator = Validator::make($ok->all(), []);
        $ok->after()[0]($validator);
        $this->assertSame([], $validator->errors()->toArray());
    }

    private function checkRecurringEventPatternEventPlan(): void
    {
        $this->assertBelongsTo($this->pattern->eventPlan(), EventPlan::class, $this->plan->record_id);
    }

    private function checkEventPlanConnectionEventPlan(): void
    {
        $this->assertBelongsTo($this->connection->eventPlan(), EventPlan::class, $this->plan->record_id);
    }

    private function checkEventPlanConnectionFromNode(): void
    {
        $this->assertBelongsTo($this->connection->fromNode(), EventPlanNode::class, 'pvw-ep-n1');
    }

    private function checkEventPlanConnectionToNode(): void
    {
        $this->assertBelongsTo($this->connection->toNode(), EventPlanNode::class, 'pvw-ep-n2');
    }

    private function checkEventPlanConnectionGetVisualPropertiesAttribute(): void
    {
        $expected = [
            'style' => 'dashed', 'path_type' => 'straight', 'color' => '#ef4444', 'thickness' => 2.5,
            'arrow_type' => 'both', 'from_side' => 'top', 'to_side' => 'bottom',
        ];
        $this->assertSame($expected, $this->connection->getVisualPropertiesAttribute());
        $this->assertSame($expected, $this->connection->visual_properties);
    }

    private function checkSeatAssignmentSeatTable(): void
    {
        $this->assertBelongsTo($this->ann->seatTable(), SeatTable::class, $this->table1->record_id);
    }

    private function checkSeatAssignmentGetDisplayNameAttribute(): void
    {
        $this->assertSame('Ann', $this->ann->getDisplayNameAttribute());
        $this->assertSame('Ann', $this->ann->display_name);
        $this->assertSame('Unassigned', (new SeatAssignment)->getDisplayNameAttribute());
    }

    private function checkSeatAssignmentGetEmailAttribute(): void
    {
        $this->assertSame('ann@example.com', $this->ann->getEmailAttribute());
        $this->assertSame('ann@example.com', $this->ann->email);
    }

    private function checkSeatPlanEventPlan(): void
    {
        $this->assertBelongsTo($this->seatPlan->eventPlan(), EventPlan::class, $this->plan->record_id);
    }

    private function checkSeatPlanAssignments(): void
    {
        $relation = $this->seatPlan->assignments();
        $this->assertInstanceOf(HasManyThrough::class, $relation);
        $this->assertEqualsCanonicalizing([$this->ann->record_id, $this->seatIds[0], $this->seatIds[1]], $relation->pluck('seat_assignments.record_id')->all());
    }

    private function checkSeatPlanGetTotalCapacityAttribute(): void
    {
        $this->assertSame(8, $this->seatPlan->getTotalCapacityAttribute());
        $this->assertSame(8, $this->seatPlan->total_capacity);
    }

    private function checkSeatPlanGetAssignedCountAttribute(): void
    {
        $this->assertSame(3, $this->seatPlan->getAssignedCountAttribute());
        $this->assertSame(3, $this->seatPlan->assigned_count);
    }

    private function checkSeatPlanGetTableCountAttribute(): void
    {
        $this->assertSame(2, $this->seatPlan->getTableCountAttribute());
        $this->assertSame(2, $this->seatPlan->table_count);
    }

    private function checkSeatPlanGetAvailableSeatsAttribute(): void
    {
        $this->assertSame(5, $this->seatPlan->getAvailableSeatsAttribute());
        $this->assertSame(5, $this->seatPlan->available_seats);
    }

    private function checkSeatPlanGetCheckedInCountAttribute(): void
    {
        $this->assertSame(1, $this->seatPlan->getCheckedInCountAttribute());
        $this->assertSame(1, $this->seatPlan->checked_in_count);
    }

    private function checkSeatPlanGetConfirmedCountAttribute(): void
    {
        $this->assertSame(2, $this->seatPlan->getConfirmedCountAttribute());
        $this->assertSame(2, $this->seatPlan->confirmed_count);
    }

    private function checkSeatTableSeatPlan(): void
    {
        $this->assertBelongsTo($this->table1->seatPlan(), SeatPlan::class, $this->seatPlan->record_id);
    }

    private function checkSeatTableGetAssignedCountAttribute(): void
    {
        $this->assertSame(2, $this->table1->getAssignedCountAttribute());
        $this->assertSame(2, $this->table1->assigned_count);
    }

    private function checkSeatTableGetAvailableSeatsAttribute(): void
    {
        $this->assertSame(1, $this->table1->getAvailableSeatsAttribute());
        $this->assertSame(4, $this->table2->getAvailableSeatsAttribute());
        $this->assertSame(1, $this->table1->available_seats);
    }

    private function checkSeatTableGetIsFullAttribute(): void
    {
        $this->assertFalse($this->table1->getIsFullAttribute());
        $this->assertFalse($this->table1->is_full);
        SeatAssignment::create([
            'record_id' => 'pvw-sa4', 'partition_id' => $this->table1->partition_id, 'seat_table_id' => $this->table1->record_id,
            'seat_number' => 3, 'guest_name' => 'Dee',
        ]);
        $full = SeatTable::query()->findOrFail($this->table1->record_id);
        $this->assertTrue($full->getIsFullAttribute());
    }

    private function checkSeatTableGetAssignedGuestsAttribute(): void
    {
        $expected = [
            ['seat_number' => 1, 'name' => 'Ann', 'rsvp_status' => 'confirmed', 'checked_in' => true],
            ['seat_number' => 2, 'name' => 'Bob', 'rsvp_status' => 'pending', 'checked_in' => false],
        ];
        $this->assertSame($expected, $this->table1->getAssignedGuestsAttribute());
        $this->assertSame($expected, $this->table1->assigned_guests);
    }

    private function checkSeatTableGetDisplayNameAttribute(): void
    {
        $this->assertSame('Table 4: Window', $this->table1->getDisplayNameAttribute());
        $this->assertSame('Door', $this->table2->getDisplayNameAttribute());
        $this->assertSame('Table 4: Window', $this->table1->display_name);
    }
}
