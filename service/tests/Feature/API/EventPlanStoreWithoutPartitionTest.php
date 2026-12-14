<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member (not a system user) whose request carries no partition gets 400 "Partition ID is
 * required" from store(), and no plan is made. Production's AuthenticationMiddleware gives her
 * request her home partition, so there it is not reached; the suites authenticate through
 * TestAuthenticationMiddleware, which sets no partition when none is sent, so here it is.
 */
class EventPlanStoreWithoutPartitionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_member_whose_request_has_no_partition_is_told_it_is_required(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-swp', 'name' => 'Home', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-swp', 'name' => 'Planners', 'partition_id' => $partition->record_id, 'is_active' => true]);
        foreach (['read', 'create'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-swp-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $member = IdentityUser::create([
            'record_id' => 'user-ep-swp-member',
            'partition_id' => $partition->record_id,
            'username' => 'epswpmember',
            'email' => 'epswpmember@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $member->partitions()->attach($partition->record_id);
        $group->addUser($member->record_id);

        // authenticateAs()'s withoutMiddleware('auth.api') binds the alias, which the router resolves to
        // the class first, so the real AuthenticationMiddleware still runs and gives her her home
        // partition; leaving it out by class leaves TestAuthenticationMiddleware, which sets none.
        $response = $this->authenticateAs($member)
            ->withoutMiddleware(\NewSolari\Core\Security\AuthenticationMiddleware::class)
            ->postJson('/api/event-plans', ['title' => 'No partition']);

        $this->assertSame(400, $response->status(), (string) $response->getContent());
        $response->assertExactJson(['value' => false, 'result' => 'Partition ID is required', 'code' => 400]);
        $this->assertSame(0, EventPlan::withoutGlobalScopes()->where('title', 'No partition')->count());
    }
}
