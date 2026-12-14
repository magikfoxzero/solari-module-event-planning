<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan lookup core's relationship routes use (RelationshipControllerTrait::findEntity): a plan
 * of a partition the caller is in, and nothing - not "forbidden" - for a plan of another
 * partition, a missing one, or a request without a user.
 */
class EventPlanEntityLookupTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_the_relationship_lookup_finds_only_plans_of_the_callers_partitions(): void
    {
        $mine = IdentityPartition::create(['record_id' => 'partition-ep-find', 'name' => 'Mine', 'is_active' => true]);
        $other = IdentityPartition::create(['record_id' => 'partition-ep-find-other', 'name' => 'Other', 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-find', 'partition_id' => $mine->record_id, 'username' => 'epfind',
            'email' => 'epfind@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach($mine->record_id);
        $plan = fn (IdentityPartition $p): EventPlan => EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $p->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => true, 'created_by' => $user->record_id,
        ]);
        $own = $plan($mine);
        $foreign = $plan($other);

        $find = function (string $id, ?IdentityUser $as): ?EventPlan {
            $request = Request::create('/api/event-plans/'.$id);
            if ($as !== null) {
                $request->attributes->set('authenticated_user', $as);
            }
            $this->app->instance('request', $request);

            return (new \ReflectionMethod(EventPlanningController::class, 'findEntity'))->invoke(app(EventPlanningController::class), $id);
        };

        $this->assertSame($own->record_id, $find($own->record_id, $user)?->record_id);
        $this->assertNull($find($foreign->record_id, $user), 'a plan of a partition she is not in');
        $this->assertNull($find('plan-that-is-not-there', $user), 'missing');
        $this->assertNull($find($own->record_id, null), 'no user on the request');
    }
}
