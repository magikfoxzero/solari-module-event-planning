<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Requests\LinkedRecordRules;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The partition a plan's linked records must be in: the plan's own when the route names a plan
 * that exists (whatever partition the request works in), else the request's partition - for a
 * route without a plan id and for a plan id that names no plan.
 */
class LinkedRecordPlanPartitionTest extends TestCase
{
    use RefreshDatabase;

    private function request(?string $planId): Request
    {
        $request = Request::create('/api/event-plans/x/nodes', 'POST');
        $request->attributes->set('partition_id', 'partition-of-the-request');
        $route = new Route('POST', $planId === null ? 'api/event-plans/nodes' : 'api/event-plans/{id}/nodes', []);
        $route->bind($request);
        if ($planId !== null) {
            $route->setParameter('id', $planId);
        }
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    #[Test]
    public function test_the_plans_own_partition_else_the_requests(): void
    {
        IdentityPartition::create(['record_id' => 'partition-of-the-plan', 'name' => 'Plan', 'is_active' => true]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => 'partition-of-the-plan', 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);

        $this->assertSame('partition-of-the-plan', LinkedRecordRules::planPartition($this->request($plan->record_id)));
        $this->assertSame('partition-of-the-request', LinkedRecordRules::planPartition($this->request('plan-that-is-not-there')));
        $this->assertSame('partition-of-the-request', LinkedRecordRules::planPartition($this->request(null)));
    }
}
