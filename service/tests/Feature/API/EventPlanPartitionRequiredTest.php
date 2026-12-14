<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan list, search, statistics and a plan's own read / change / delete need a partition:
 * a regular user's request that reaches them with none (the authentication middleware normally
 * sets her home partition) is refused with 400, never answered from no partition or all of them.
 * The actions are called directly: the routes' middleware would set the partition.
 */
class EventPlanPartitionRequiredTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_the_plan_actions_refuse_a_regular_user_without_a_partition(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-nopart', 'name' => 'NP', 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-nopart', 'partition_id' => $partition->record_id, 'username' => 'epnopart',
            'email' => 'epnopart@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => $user->record_id,
        ]);
        $controller = app(EventPlanningController::class);
        $calls = [
            'index' => fn (Request $r): JsonResponse => $controller->index($r),
            'search' => fn (Request $r): JsonResponse => $controller->search($r),
            'statistics' => fn (Request $r): JsonResponse => $controller->statistics($r),
            'show' => fn (Request $r): JsonResponse => $controller->show($r, $plan->record_id),
            'update' => fn (Request $r): JsonResponse => $controller->update($r, $plan->record_id),
            'destroy' => fn (Request $r): JsonResponse => $controller->destroy($r, $plan->record_id),
        ];
        foreach ($calls as $action => $call) {
            $request = Request::create('/api/event-plans', 'GET', ['q' => 'Plan', 'title' => 'Changed']);
            $request->attributes->set('authenticated_user', $user); // no partition: neither attribute nor header
            $this->app->instance('request', $request);

            $response = $call($request);
            $this->assertSame(400, $response->getStatusCode(), $action);
            $this->assertSame(['value' => false, 'result' => 'Partition ID is required', 'code' => 400], $response->getData(true), $action);
        }
        $this->assertSame('Plan', $plan->fresh()?->title);
    }
}
