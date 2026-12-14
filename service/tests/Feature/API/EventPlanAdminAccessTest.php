<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A partition's admin sees and manages every plan of the partition: the list, the search and the
 * statistics count a colleague's private plan, and she may change and delete it. A member who is
 * not an admin sees only her own, public and shared plans, and may change only her own.
 */
class EventPlanAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $admin;

    private IdentityUser $member;

    private EventPlan $private;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-admin', 'name' => 'Admin', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-admin-planners', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-admin-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $planners->assignPermission($permission->record_id);
        }
        $admins = Group::create(['record_id' => 'group-ep-admin-admins', 'name' => 'Partition Admins', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        $admins->assignPermission(Permission::create([
            'record_id' => 'perm-ep-admin-partitions-admin',
            'name' => 'partitions.admin',
            'permission_type' => 'Admin',
            'entity_type' => 'Partition',
            'partition_id' => $this->partition->record_id,
        ])->record_id);

        $this->owner = $this->user('owner');
        $this->admin = $this->user('admin');
        $this->member = $this->user('member');
        foreach ([$this->owner, $this->admin, $this->member] as $user) {
            $planners->addUser($user->record_id);
        }
        $admins->addUser($this->admin->record_id);

        $this->private = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Board retreat',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-admin-{$name}",
            'partition_id' => $this->partition->record_id,
            'username' => "epadmin{$name}",
            'email' => "epadmin{$name}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    /** @return list<string> the plan ids an endpoint's answer lists */
    private function listed(IdentityUser $user, string $uri): array
    {
        $response = $this->as($user)->getJson($uri)->assertOk();

        return array_column($response->json('result.event_plans'), 'record_id');
    }

    #[Test]
    public function test_a_partition_admin_lists_searches_and_counts_a_colleagues_private_plan(): void
    {
        $this->assertSame([$this->private->record_id], $this->listed($this->admin, '/api/event-plans'));
        $this->assertSame([$this->private->record_id], $this->listed($this->admin, '/api/event-plans/search?q=retreat'));
        $this->assertSame(1, $this->as($this->admin)->getJson('/api/event-plans/stats')->assertOk()->json('result.total'));

        // a member who is not an admin does not see it anywhere
        $this->assertSame([], $this->listed($this->member, '/api/event-plans'));
        $this->assertSame([], $this->listed($this->member, '/api/event-plans/search?q=retreat'));
        $this->assertSame(0, $this->as($this->member)->getJson('/api/event-plans/stats')->assertOk()->json('result.total'));
    }

    #[Test]
    public function test_a_partition_admin_may_change_and_delete_a_colleagues_private_plan(): void
    {
        $this->as($this->member)->putJson("/api/event-plans/{$this->private->record_id}", ['title' => 'Mine now'])
            ->assertStatus(404);
        $this->as($this->member)->deleteJson("/api/event-plans/{$this->private->record_id}")->assertStatus(404);
        $this->assertSame('Board retreat', $this->private->fresh()->title);

        $this->as($this->admin)->putJson("/api/event-plans/{$this->private->record_id}", ['title' => 'Board retreat (moved)'])
            ->assertOk()
            ->assertJsonPath('result.event_plan.title', 'Board retreat (moved)');
        $this->assertSame('Board retreat (moved)', $this->private->fresh()->title);

        $this->as($this->admin)->deleteJson("/api/event-plans/{$this->private->record_id}")->assertOk();
        $this->assertNull(EventPlan::find($this->private->record_id));
    }
}
