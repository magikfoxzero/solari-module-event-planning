<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DateOrder names the field the caller changed: both dates sent out of order -> end_date; on a
 * one-day plan, times out of order -> end_time when the end time or the end date was sent with
 * them, start_time only when the start time alone moved past the end. A field that already failed
 * its own rule is left to it: no order error is added beside it.
 */
class EventPlanDateOrderFieldsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-dof', 'name' => 'Dates', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-dof', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-dof-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-dof-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'epdofowner',
            'email' => 'epdofowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);

        // a one-day plan, 09:00 to 10:00
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'created_by' => $this->owner->record_id,
        ]);
    }

    private function asOwner(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    /** @param array<string, mixed> $fields */
    private function assertPlanRefused(array $fields, string $message): void
    {
        $this->asOwner()->putJson("/api/event-plans/{$this->plan->record_id}", $fields)
            ->assertStatus(422)->assertJson(['value' => false, 'result' => $message, 'code' => 422]);
    }

    #[Test]
    public function test_both_dates_sent_out_of_order_fault_the_end_date(): void
    {
        $this->assertPlanRefused(['start_date' => '2026-12-20', 'end_date' => '2026-12-15'], 'End date must be on or after start date.');

        $pattern = RecurringEventPattern::create([
            'partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Standup',
            'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10',
        ])->record_id;
        $this->asOwner()->putJson("/api/event-plans/{$this->plan->record_id}/recurring-patterns/{$pattern}", ['start_date' => '2026-12-20', 'end_date' => '2026-12-15'])
            ->assertStatus(422)->assertJson(['value' => false, 'result' => 'End date must be on or after start date.', 'code' => 422]);
    }

    #[Test]
    public function test_both_times_sent_out_of_order_fault_the_end_time(): void
    {
        $this->assertPlanRefused(['start_time' => '11:00', 'end_time' => '10:30'], 'End time must be on or after start time on a one-day event.');
    }

    #[Test]
    public function test_a_start_time_past_the_end_sent_with_the_end_date_faults_the_end_time(): void
    {
        $this->assertPlanRefused(['end_date' => '2026-12-10', 'start_time' => '11:00'], 'End time must be on or after start time on a one-day event.');
    }

    #[Test]
    public function test_a_start_time_alone_past_the_end_faults_the_start_time(): void
    {
        $this->assertPlanRefused(['start_time' => '11:00'], 'Start time must be on or before end time on a one-day event.');
        $this->assertSame('09:00', substr((string) $this->plan->fresh()->start_time, 0, 5));
    }

    #[Test]
    public function test_a_time_that_failed_its_rule_gets_no_order_error_beside_it(): void
    {
        $response = $this->asOwner()->postJson('/api/event-plans', [
            'title' => 'Bad time', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '25:00', 'end_time' => '09:00',
        ]);

        $response->assertStatus(422);
        $this->assertSame(['start_time'], array_keys($response->json('errors')), 'errors: '.json_encode($response->json('errors')));
    }
}
