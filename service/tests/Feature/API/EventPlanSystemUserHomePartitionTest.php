<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A system user who selects no partition works in her home partition: the authentication
 * middleware sets no partition for her, core's PartitionScope falls back to her home, and the
 * plan's own read, change and delete skip the partition filter for system users. Under a
 * filter by the (absent) selected partition she would find nothing in her home partition.
 */
class EventPlanSystemUserHomePartitionTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $home;

    private IdentityUser $system;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->home = IdentityPartition::create(['record_id' => 'partition-ep-syshome', 'name' => 'Home', 'is_active' => true]);
        $this->system = IdentityUser::create([
            'record_id' => 'user-ep-syshome',
            'partition_id' => $this->home->record_id,
            'username' => 'epsyshome',
            'email' => 'epsyshome@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->system->setSystemUser(true);
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->home->record_id,
            'title' => 'Home plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => 'user-ep-someone-else',
        ]);
    }

    #[Test]
    public function test_a_system_user_without_a_selected_partition_reads_a_plan_of_her_home_partition(): void
    {
        $response = $this->authenticateAs($this->system)->getJson("/api/event-plans/{$this->plan->record_id}");

        $response->assertStatus(200);
        $this->assertSame($this->plan->record_id, $response->json('result.event_plan.record_id'));
    }

    #[Test]
    public function test_a_system_user_without_a_selected_partition_changes_a_plan_of_her_home_partition(): void
    {
        $this->authenticateAs($this->system)
            ->putJson("/api/event-plans/{$this->plan->record_id}", ['title' => 'Changed'])
            ->assertStatus(200);

        $this->assertSame('Changed', EventPlan::withoutGlobalScopes()->find($this->plan->record_id)?->title);
    }

    #[Test]
    public function test_a_system_user_without_a_selected_partition_deletes_a_plan_of_her_home_partition(): void
    {
        $this->authenticateAs($this->system)
            ->deleteJson("/api/event-plans/{$this->plan->record_id}")
            ->assertStatus(200);

        $this->assertNull(EventPlan::find($this->plan->record_id));
    }

    /**
     * EVP-17: the plan was created with no partition (a NOT NULL column), answered 500 "Failed to
     * create event plan"; it is created in her home partition, as core stores a system user's
     * records when she selected none.
     */
    #[Test]
    public function test_a_system_user_without_a_selected_partition_creates_a_plan_in_her_home_partition(): void
    {
        $response = $this->authenticateAs($this->system)->postJson('/api/event-plans', ['title' => 'New']);

        $response->assertStatus(201);
        $created = EventPlan::withoutGlobalScopes()->where('title', 'New')->first();
        $this->assertNotNull($created);
        $this->assertSame($this->home->record_id, $created->partition_id);
        $this->assertSame($this->system->record_id, $created->created_by);
    }
}
