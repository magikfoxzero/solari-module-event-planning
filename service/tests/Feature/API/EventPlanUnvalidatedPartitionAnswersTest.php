<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Core\Module\Middleware\CheckPartitionAppEnabled;
use NewSolari\Core\Security\AuthenticationMiddleware;
use NewSolari\Core\Security\CheckPermission;
use NewSolari\Core\Security\TestAuthenticationMiddleware;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan actions' own partition handling, with the layers in front of them left out (as the
 * suites leave out middleware elsewhere): production's AuthenticationMiddleware always validates a
 * partition, so there the controller's own checks repeat it. Without it:
 * - a system user with no partition reads her home partition's plan through PartitionScope (the
 *   controller skips the partition filter for system users, and does not refuse a missing one);
 * - a member whose request names a partition nobody validated (a raw X-Partition-ID) is held to it
 *   by the actions' explicit `where partition_id`: PartitionScope alone would fall back to her home
 *   partition and show her home plan.
 */
class EventPlanUnvalidatedPartitionAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $home;

    private IdentityPartition $other;

    private IdentityUser $member;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->home = IdentityPartition::create(['record_id' => 'partition-ep-upa-home', 'name' => 'Home', 'is_active' => true]);
        $this->other = IdentityPartition::create(['record_id' => 'partition-ep-upa-other', 'name' => 'Other', 'is_active' => true]);
        $this->member = IdentityUser::create([
            'record_id' => 'user-ep-upa-member',
            'partition_id' => $this->home->record_id,
            'username' => 'epupamember',
            'email' => 'epupamember@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->member->partitions()->attach($this->home->record_id);
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->home->record_id,
            'title' => 'Home gala',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->member->record_id,
        ]);
    }

    #[Test]
    public function test_a_system_user_with_no_partition_reads_her_home_partitions_plan(): void
    {
        $root = IdentityUser::create([
            'record_id' => 'user-ep-upa-root',
            'partition_id' => $this->home->record_id,
            'username' => 'epuparoot',
            'email' => 'epuparoot@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $root->setSystemUser(true);

        // TestAuthenticationMiddleware sets the user and, with no partition sent, no partition
        $this->authenticateAs($root)->withoutMiddleware(AuthenticationMiddleware::class)
            ->getJson("/api/event-plans/{$this->plan->record_id}/graph")
            ->assertOk();
    }

    #[Test]
    public function test_a_member_is_held_to_the_partition_her_request_names_even_unvalidated(): void
    {
        $as = fn () => $this->withoutMiddleware([AuthenticationMiddleware::class, TestAuthenticationMiddleware::class, CheckPermission::class, CheckPartitionAppEnabled::class])
            ->actingAs($this->member)
            ->withHeader('X-Partition-ID', $this->other->record_id);
        $id = $this->plan->record_id;

        $this->assertSame([], $as()->getJson('/api/event-plans')->assertOk()->json('result.event_plans'), 'index');
        $this->assertSame([], $as()->getJson('/api/event-plans/search?q=Home')->assertOk()->json('result.event_plans'), 'search');
        $as()->getJson('/api/event-plans/stats')->assertOk()->assertJsonPath('result.total', 0);
        $as()->getJson("/api/event-plans/{$id}")->assertNotFound();
        $as()->getJson("/api/event-plans/{$id}/graph")->assertNotFound();
        $as()->putJson("/api/event-plans/{$id}", ['title' => 'Renamed'])->assertNotFound();
        $as()->deleteJson("/api/event-plans/{$id}")->assertNotFound();
        $this->assertSame('Home gala', EventPlan::withoutGlobalScopes()->findOrFail($id)->title);
    }

    #[Test]
    public function test_the_same_member_naming_her_home_partition_sees_her_plan(): void
    {
        // the control for the test above: the plan is hers and readable once the partition matches
        $as = fn () => $this->withoutMiddleware([AuthenticationMiddleware::class, TestAuthenticationMiddleware::class, CheckPermission::class, CheckPartitionAppEnabled::class])
            ->actingAs($this->member)
            ->withHeader('X-Partition-ID', $this->home->record_id);

        $this->assertCount(1, $as()->getJson('/api/event-plans')->assertOk()->json('result.event_plans'));
        $as()->getJson("/api/event-plans/{$this->plan->record_id}")->assertOk()->assertJsonPath('result.event_plan.title', 'Home gala');
    }
}
