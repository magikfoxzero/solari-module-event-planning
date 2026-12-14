<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A canvas node links a record: adding one (alone or in bulk) needs a plan the caller may open
 * and a record she may read in the plan's partition, else "not found" and nothing is stored; a
 * record already on the canvas is not added twice. A plan is looked up in the caller's partition
 * only, and with no partition at all a regular user gets none, without a query of the plans.
 */
class EventPlanNodeLinkRefusalsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $colleague;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-link', 'name' => 'Link', 'is_active' => true]);
        IdentityPartition::create(['record_id' => 'partition-ep-link-other', 'name' => 'Other', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-link', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-link-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = $this->user('owner');
        $this->colleague = $this->user('colleague');
        $group->addUser($this->owner->record_id);
        $group->addUser($this->colleague->record_id);

        $this->plan = $this->plan($this->partition->record_id);
        $this->person('person-link-own', $this->partition->record_id, $this->owner, false);
        $this->person('person-link-new', $this->partition->record_id, $this->owner, false);
        $this->person('person-link-colleague', $this->partition->record_id, $this->colleague, false);
        $this->person('person-link-foreign', 'partition-ep-link-other', $this->owner, true);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-link-{$name}",
            'partition_id' => $this->partition->record_id,
            'username' => "eplink{$name}",
            'email' => "eplink{$name}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function plan(string $partitionId): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $partitionId,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function person(string $id, string $partitionId, IdentityUser $creator, bool $public): void
    {
        DB::table('people')->insert([
            'record_id' => $id, 'first_name' => 'Linked', 'last_name' => 'Person', 'partition_id' => $partitionId,
            'created_by' => $creator->record_id, 'is_public' => $public, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    #[Test]
    public function test_a_node_for_a_record_the_caller_may_not_link_is_not_found_and_not_stored(): void
    {
        $refused = [
            'another partition' => ['person', 'person-link-foreign'],
            'missing' => ['person', 'person-link-nobody'],
            "a colleague's private record" => ['person', 'person-link-colleague'],
            'a type whose table this service lacks' => ['hypothesis', 'hypothesis-1'],
        ];
        foreach ($refused as $case => [$type, $id]) {
            $this->as($this->owner)->postJson("/api/event-plans/{$this->plan->record_id}/nodes", ['entity_type' => $type, 'entity_id' => $id])
                ->assertStatus(404)
                ->assertJsonPath('result', 'Entity not found');
            $this->assertSame(0, EventPlanNode::count(), $case);
        }

        $this->as($this->owner)->postJson("/api/event-plans/{$this->plan->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => 'person-link-own'])
            ->assertStatus(201);
        $this->assertSame(1, EventPlanNode::count());
    }

    #[Test]
    public function test_nodes_on_a_plan_the_caller_may_not_open_are_not_found(): void
    {
        $foreign = $this->plan('partition-ep-link-other');
        foreach (["/api/event-plans/{$foreign->record_id}", '/api/event-plans/plan-that-is-not-there'] as $base) {
            $this->as($this->owner)->postJson("{$base}/nodes", ['entity_type' => 'person', 'entity_id' => 'person-link-own'])
                ->assertStatus(404);
            $this->as($this->owner)->postJson("{$base}/nodes/bulk", ['nodes' => [['entity_type' => 'person', 'entity_id' => 'person-link-own']]])
                ->assertStatus(404);
            $this->as($this->owner)->getJson("{$base}/graph")->assertStatus(404)->assertJsonPath('result', 'Event plan not found');
        }
        $this->assertSame(0, EventPlanNode::count());
    }

    #[Test]
    public function test_a_bulk_add_skips_a_record_already_on_the_canvas(): void
    {
        $this->as($this->owner)->postJson("/api/event-plans/{$this->plan->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => 'person-link-own'])
            ->assertStatus(201);

        $this->as($this->owner)->postJson("/api/event-plans/{$this->plan->record_id}/nodes/bulk", ['nodes' => [
            ['entity_type' => 'person', 'entity_id' => 'person-link-own'],
            ['entity_type' => 'person', 'entity_id' => 'person-link-new'],
        ]])
            ->assertStatus(201)
            ->assertJsonPath('result.created', 1);

        $this->assertSame(1, EventPlanNode::where('entity_id', 'person-link-own')->count());
        // the first node added goes to the grid's first cell
        $added = EventPlanNode::where('entity_id', 'person-link-new')->sole();
        $this->assertEquals([100, 100], [$added->x, $added->y]);
    }

    #[Test]
    public function test_a_regular_user_with_no_partition_gets_no_plan(): void
    {
        $lookup = new \ReflectionMethod(EventPlanningController::class, 'getEventPlanWithPartition');
        $request = Request::create('/api/event-plans/'.$this->plan->record_id.'/graph');
        $request->attributes->set('authenticated_user', $this->owner); // no partition: neither attribute nor header
        $planQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$planQueries): void {
            if (str_contains($query->sql, 'event_plans')) {
                $planQueries[] = $query->sql;
            }
        });

        $this->assertNull($lookup->invoke(app(EventPlanningController::class), $request, $this->plan->record_id));
        // refused before the plans are read at all (MUT8-INV, 2026-12-08: without the refusal the
        // lookup asks for "partition_id is null" and finds nothing - the column is NOT NULL - so
        // only the query tells the two apart)
        $this->assertSame([], $planQueries);

        $request->attributes->set('partition_id', $this->partition->record_id);
        $this->assertSame($this->plan->record_id, $lookup->invoke(app(EventPlanningController::class), $request, $this->plan->record_id)?->record_id);
    }
}
