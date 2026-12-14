<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Requests\StoreSeatAssignmentRequest;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A seat number that is no integer, reaching the action without StoreSeatAssignmentRequest's rules
 * (MUT8-INV, 2026-12-12: validatedInteger() was accounted as unreachable because every caller's rules
 * check `integer`; the action called directly with a request validated by other rules reaches it):
 * the answer is the malformed input (422, the field named), not a TypeError.
 */
class EventPlanSeatNumberDirectTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_seat_number_that_is_no_integer_is_malformed_input(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-seatno', 'name' => 'Seat numbers', 'is_active' => true]);
        $root = IdentityUser::create([
            'record_id' => 'user-ep-seatno-root', 'partition_id' => $partition->record_id, 'username' => 'epseatnoroot',
            'email' => 'epseatnoroot@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $root->partitions()->attach($partition->record_id);
        $root->setSystemUser(true);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => $root->record_id,
        ]);
        $seatPlan = SeatPlan::create(['partition_id' => $partition->record_id, 'event_plan_id' => $plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $table = SeatTable::create(['partition_id' => $partition->record_id, 'seat_plan_id' => $seatPlan->record_id, 'name' => 'T', 'table_type' => 'round', 'capacity' => 4, 'table_number' => 1, 'x' => 1, 'y' => 1, 'width' => 120, 'height' => 120, 'rotation' => 0, 'color' => '#e5e7eb']);

        $data = ['seat_table_id' => $table->record_id, 'seat_number' => 'first', 'guest_name' => 'Walk-in'];
        $request = StoreSeatAssignmentRequest::create("/api/event-plans/{$plan->record_id}/seat-plans/{$seatPlan->record_id}/assignments", 'POST', $data);
        // validated by rules that let the seat number through (the request's own say integer|min:1)
        $request->setValidator(Validator::make($data, ['seat_table_id' => 'required|string', 'seat_number' => 'present', 'guest_name' => 'nullable|string']));
        $request->attributes->set('authenticated_user', $root);
        $request->attributes->set('partition_id', $partition->record_id);
        $this->app->instance('request', $request);
        Auth::setUser($root);

        try {
            app(EventPlanningController::class)->storeSeatAssignment($request, $plan->record_id, $seatPlan->record_id);
            $this->fail('a seat number of "first" was taken');
        } catch (MalformedDataException $e) {
            $this->assertSame(DataOrigin::Input, $e->origin);
            $this->assertSame('seat_number', $e->path);
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame(0, SeatAssignment::count());
    }
}
