<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use NewSolari\EventPlanning\Http\Middleware\RequireEventPlanWriteAccess;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Requests\LinkedRecordRules;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Route parameters that are no string, on a hand-built route (MUT8-INV, 2026-12-12; the router gives route
 * parameters as strings, a direct caller need not). Both are security code:
 *
 * - RequireEventPlanWriteAccess looks the plan up by the route id AS TEXT: an int 7 is not the plan '7-x'
 *   (MySQL compares a varchar with a number as numbers, so '7-x' = 7 there; this test decides on MySQL);
 * - LinkedRecordRules::tableOfSeatPlan accepts a table only under its own seat plan's id, as text: not
 *   under another plan's id, and not under a planId that is an array (even one holding the right id).
 *   (An int needs no test: the Exists rule's where() casts its value to a string itself.)
 */
class RouteParameterCastsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-routecast', 'name' => 'Route casts', 'is_active' => true]);
        $this->member = IdentityUser::create([
            'record_id' => 'user-ep-routecast', 'partition_id' => $this->partition->record_id, 'username' => 'eproutecast',
            'email' => 'eproutecast@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->member->partitions()->attach($this->partition->record_id);
    }

    /** A request on a hand-built route whose parameter $name is $value (any type). */
    private function requestWith(string $name, mixed $value): Request
    {
        $request = Request::create('/api/event-plans/x', 'PUT', [], [], [], ['HTTP_X_PARTITION_ID' => $this->partition->record_id]);
        $route = new Route('PUT', 'api/event-plans/{'.$name.'}', fn () => null);
        $route->bind($request);
        $route->setParameter($name, $value);
        $request->setRouteResolver(fn () => $route);
        $request->attributes->set('authenticated_user', $this->member);
        $request->attributes->set('partition_id', $this->partition->record_id);

        return $request;
    }

    #[Test]
    public function test_the_write_gate_reads_the_route_id_as_text(): void
    {
        EventPlan::create([
            'record_id' => '7-routecast-plan', 'partition_id' => $this->partition->record_id, 'title' => 'Mine',
            'status' => 'planning', 'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $gate = app(RequireEventPlanWriteAccess::class);
        $passed = [];
        $next = function () use (&$passed) {
            $passed[] = true;

            return response('passed', 200);
        };

        // the control: the plan's own id lets its creator through
        $this->assertSame(200, $gate->handle($this->requestWith('id', '7-routecast-plan'), $next)->getStatusCode());

        // the number 7 names no plan: not the plan whose id only starts with 7
        $answer = $gate->handle($this->requestWith('id', 7), $next);
        $this->assertSame(404, $answer->getStatusCode());
        $this->assertCount(1, $passed, 'the gate let a request for plan 7 through');
    }

    #[Test]
    public function test_a_table_is_accepted_only_under_its_own_seat_plan_id_as_text(): void
    {
        $plan = EventPlan::create([
            'record_id' => 'routecast-plan', 'partition_id' => $this->partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $mine = SeatPlan::create(['record_id' => 'routecast-sp-mine', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $plan->record_id, 'name' => 'Mine', 'layout_type' => 'banquet']);
        $other = SeatPlan::create(['record_id' => 'routecast-sp-other', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $plan->record_id, 'name' => 'Other', 'layout_type' => 'banquet']);
        $table = SeatTable::create(['partition_id' => $this->partition->record_id, 'seat_plan_id' => $other->record_id, 'name' => 'T', 'table_type' => 'round', 'capacity' => 4, 'table_number' => 1, 'x' => 1, 'y' => 1, 'width' => 120, 'height' => 120, 'rotation' => 0, 'color' => '#e5e7eb']);

        $accepted = function (mixed $planId) use ($table): bool {
            try {
                return Validator::make(['seat_table_id' => $table->record_id], [
                    'seat_table_id' => [LinkedRecordRules::tableOfSeatPlan($this->requestWith('planId', $planId))],
                ])->passes();
            } catch (\Throwable) {
                return false; // refused by an error: not accepted either
            }
        };

        $this->assertTrue($accepted($other->record_id), 'the control: the table\'s own seat plan accepts it');
        $this->assertFalse($accepted($mine->record_id));
        // an array is no seat plan id, even one holding the table's plan
        $this->assertFalse($accepted([$other->record_id]), 'a planId that is no string accepted a table');
    }
}
