<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * getAuthenticatedUser() throws HttpException(401) when the request carries no user. The
 * event-planning actions reach it through getEventPlanWithPartition() inside
 * `try { ... } catch (\Exception)`, which turned the 401 into the action's own 500. They now
 * rethrow the HTTP exceptions (HttpExceptionInterface, HttpResponseException and Laravel's
 * authentication / authorization / validation exceptions) before the broad catch. The route
 * middleware normally rejects such a request first, so these run without it: the controller's
 * own check is what is tested.
 */
class HttpStatusPassThroughTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_update_positions_without_a_user_is_401_not_500(): void
    {
        // the action whose DB work moved into DB::transaction()
        $this->withoutMiddleware()->putJson('/api/event-plans/any-plan/nodes/positions', [
            'positions' => [['node_id' => 'n1', 'x' => 1, 'y' => 2]],
        ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Authentication required');
    }

    public function test_graph_without_a_user_is_401_not_500(): void
    {
        $this->withoutMiddleware()->getJson('/api/event-plans/any-plan/graph')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Authentication required');
    }
}
