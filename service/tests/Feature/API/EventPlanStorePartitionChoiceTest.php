<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Which partition store() creates a plan in (EVP-17's rule, EventPlanningController::store()):
 * the selected one when there is one; the home partition only for a system user who selected
 * none (EventPlanSystemUserHomePartitionTest).
 */
class EventPlanStorePartitionChoiceTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $home;

    private IdentityPartition $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->home = IdentityPartition::create(['record_id' => 'partition-ep-choice-home', 'name' => 'Home', 'is_active' => true]);
        $this->other = IdentityPartition::create(['record_id' => 'partition-ep-choice-other', 'name' => 'Other', 'is_active' => true]);
    }

    /** A system user who selected a partition gets the plan there, not in her home partition. */
    #[Test]
    public function test_a_system_user_who_selected_a_partition_creates_the_plan_there(): void
    {
        $system = IdentityUser::create([
            'record_id' => 'user-ep-choice-sys',
            'partition_id' => $this->home->record_id,
            'username' => 'epchoicesys',
            'email' => 'epchoicesys@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $system->setSystemUser(true);

        $this->authenticateAs($system, $this->other->record_id)
            ->postJson('/api/event-plans', ['title' => 'Chosen'])
            ->assertStatus(201);

        $created = EventPlan::withoutGlobalScopes()->where('title', 'Chosen')->first();
        $this->assertNotNull($created);
        $this->assertSame($this->other->record_id, $created->partition_id);
    }
}
