<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NewSolari\EventPlanning\Http\Middleware\RequireEventPlanWriteAccess;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The write-access middleware refuses on its own what reaches it without a user (401) or, for a
 * user who is not a system user, without a partition (400): it never lets such a request through
 * to the plan's contents. (The routes' authentication middleware normally answers first.)
 */
class RequireEventPlanWriteAccessRefusalsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_request_without_a_user_or_a_partition_is_refused_before_the_plan(): void
    {
        $passed = false;
        $next = function () use (&$passed): Response {
            $passed = true;

            return new Response('through');
        };
        $middleware = new RequireEventPlanWriteAccess;

        $response = $middleware->handle(Request::create('/api/event-plans/plan-1/nodes', 'POST'), $next);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Authentication required', 'code' => 401], json_decode((string) $response->getContent(), true));

        $partition = IdentityPartition::create(['record_id' => 'partition-ep-mw', 'name' => 'MW', 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-mw', 'partition_id' => $partition->record_id, 'username' => 'epmw',
            'email' => 'epmw@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $request = Request::create('/api/event-plans/plan-1/nodes', 'POST');
        $request->attributes->set('authenticated_user', $user); // no partition: neither attribute nor header
        $response = $middleware->handle($request, $next);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['value' => false, 'result' => 'Partition ID is required', 'code' => 400], json_decode((string) $response->getContent(), true));

        $this->assertFalse($passed);
    }
}
