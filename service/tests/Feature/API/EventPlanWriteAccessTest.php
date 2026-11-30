<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Reproduced 2026-11-29: every /api/event-plans/{id}/… write (nodes, connections, drawings,
 * recurring patterns, seat plans, tables, assignments, check-in) needed only read access to the
 * plan — owner, public, or ANY share, revoked and expired ones included — so a colleague could
 * rewrite a public plan, or one shared with her read-only. Writes now need write access: owner,
 * partition admin, system user or a live write share; reads need a live share.
 */
class EventPlanWriteAccessTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-wa', 'name' => 'WA', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-wa', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-wa-{$action}",
                'name' => "event-planning.{$action}", // the names the routes check
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }

        $this->owner = $this->user('owner');
        $this->member = $this->user('member');
        $group->addUser($this->owner->record_id);
        $group->addUser($this->member->record_id);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-wa-{$name}",
            'partition_id' => $this->partition->record_id,
            'username' => "epwa{$name}",
            'email' => "epwa{$name}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function plan(bool $public = false, ?IdentityUser $owner = null): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => $public,
            'created_by' => ($owner ?? $this->owner)->record_id,
        ]);
    }

    private function share(EventPlan $plan, string $permission, array $extra = []): void
    {
        DB::table('record_shares')->insert(array_merge([
            'record_id' => (string) Str::uuid(),
            'shareable_type' => $plan->getMorphClass(),
            'shareable_id' => $plan->record_id,
            'shared_with_user_id' => $this->member->record_id,
            'permission' => $permission,
            'shared_by' => $this->owner->record_id,
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'deleted' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $extra));
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    private function createSeatPlan(IdentityUser $user, EventPlan $plan)
    {
        return $this->as($user)->postJson("/api/event-plans/{$plan->record_id}/seat-plans", ['name' => 'Seating']);
    }

    /**
     * Every write route on a plan's sub-resources (/api/event-plans/{id}/…), so a route added
     * later without the write check fails here.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function subResourceWriteRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->getActionName(), EventPlanningController::class.'@')
                || ! str_starts_with($route->uri(), 'api/event-plans/{id}/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                $routes[] = [$method, $route->uri()];
            }
        }

        return $routes;
    }

    public function test_a_public_plan_or_a_read_share_is_read_only_on_every_sub_resource_write(): void
    {
        $public = $this->plan(true);
        $readShared = $this->plan();
        $this->share($readShared, 'read');

        $routes = $this->subResourceWriteRoutes();
        $this->assertGreaterThanOrEqual(30, count($routes), 'the sweep finds the write routes');

        foreach (['public plan' => $public, 'read share' => $readShared] as $case => $plan) {
            $this->as($this->member)->getJson("/api/event-plans/{$plan->record_id}/seat-plans")
                ->assertStatus(200); // still readable
            foreach ($routes as [$method, $uri]) {
                $url = '/'.preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'id' ? $plan->record_id : 'x-'.$m[1], $uri);
                $response = $this->as($this->member)->json($method, $url, []);
                $this->assertSame(403, $response->status(), "{$case}: {$method} {$uri} -> ".$response->getContent());
            }
        }
    }

    public function test_a_read_only_reader_cannot_create_or_change_seating(): void
    {
        $public = $this->plan(true);
        $readShared = $this->plan();
        $this->share($readShared, 'read');

        foreach (['public plan' => $public, 'read share' => $readShared] as $case => $plan) {
            $seatPlan = SeatPlan::create([
                'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id,
                'event_plan_id' => $plan->record_id, 'name' => 'Original', 'layout_type' => 'banquet',
            ]);

            $this->createSeatPlan($this->member, $plan)->assertStatus(403);
            $this->as($this->member)->putJson("/api/event-plans/{$plan->record_id}/seat-plans/{$seatPlan->record_id}", ['name' => 'Hijacked'])
                ->assertStatus(403);
            $this->as($this->member)->deleteJson("/api/event-plans/{$plan->record_id}/seat-plans/{$seatPlan->record_id}")
                ->assertStatus(403);

            $this->assertSame(['Original'], SeatPlan::where('event_plan_id', $plan->record_id)->pluck('name')->all(), $case);
        }
    }

    public function test_the_owner_and_a_write_share_may_write(): void
    {
        $plan = $this->plan();
        $this->createSeatPlan($this->owner, $plan)->assertStatus(201);
        $this->createSeatPlan($this->member, $plan)->assertStatus(404); // not shared: not even readable

        $this->share($plan, 'write');
        $this->createSeatPlan($this->member, $plan)->assertStatus(201);

        $this->assertSame(2, SeatPlan::where('event_plan_id', $plan->record_id)->count());
    }

    public function test_a_revoked_or_expired_share_grants_nothing(): void
    {
        $revoked = $this->plan();
        $this->share($revoked, 'write', ['deleted' => 1]);
        $expired = $this->plan();
        $this->share($expired, 'write', ['expires_at' => now()->subDay()]);

        foreach (['revoked' => $revoked, 'expired' => $expired] as $case => $plan) {
            $this->assertSame(404, $this->as($this->member)->getJson("/api/event-plans/{$plan->record_id}")->status(), "{$case}: read");
            $this->assertSame(404, $this->createSeatPlan($this->member, $plan)->status(), "{$case}: write");
        }
        $this->assertSame(0, SeatPlan::count());
    }

    /**
     * Assignments named a seat_table_id that was never checked against the plan, so a planner
     * could seat guests at another plan's tables through her own plan.
     */
    public function test_assignments_stay_on_the_tables_of_their_own_seat_plan(): void
    {
        $theirs = $this->plan();
        $theirSeating = SeatPlan::create(['record_id' => 'sp-theirs', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $theirs->record_id, 'name' => 'Theirs', 'layout_type' => 'banquet']);
        $theirTable = SeatTable::create(['record_id' => 'st-theirs', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $theirSeating->record_id, 'name' => 'T', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);

        $mine = $this->plan(false, $this->member);
        $mySeating = SeatPlan::create(['record_id' => 'sp-mine', 'partition_id' => $this->partition->record_id, 'event_plan_id' => $mine->record_id, 'name' => 'Mine', 'layout_type' => 'banquet']);
        $myTable = SeatTable::create(['record_id' => 'st-mine', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $mySeating->record_id, 'name' => 'M', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 10, 'x' => 0, 'y' => 0]);
        $mySeat = SeatAssignment::create(['record_id' => 'sa-mine', 'partition_id' => $this->partition->record_id, 'seat_table_id' => $myTable->record_id, 'seat_number' => 1, 'guest_name' => 'Me']);

        $base = "/api/event-plans/{$mine->record_id}/seat-plans/{$mySeating->record_id}";
        $this->as($this->member)->postJson("{$base}/assignments/bulk", ['assignments' => [
            ['seat_table_id' => $theirTable->record_id, 'seat_number' => 2, 'guest_name' => 'Intruder'],
        ]])->assertStatus(422);
        $this->as($this->member)->putJson("{$base}/assignments/{$mySeat->record_id}", ['seat_table_id' => $theirTable->record_id])
            ->assertStatus(422);

        $this->assertSame(0, SeatAssignment::where('seat_table_id', $theirTable->record_id)->count());
        $this->assertSame($myTable->record_id, $mySeat->fresh()->seat_table_id);

        // her own tables still work
        $this->as($this->member)->postJson("{$base}/assignments/bulk", ['assignments' => [
            ['seat_table_id' => $myTable->record_id, 'seat_number' => 2, 'guest_name' => 'Guest'],
        ]])->assertStatus(201);
    }
}
