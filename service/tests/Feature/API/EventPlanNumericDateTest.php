<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * An event plan's and a recurring pattern's dates are calendar dates, 'YYYY-MM-DD'. The `date`
 * rule alone takes a number (strtotime('20261210') is 2026-12-10), but the model's date cast
 * reads anything numeric as a UNIX timestamp, so `PUT {"start_date": 20261210}` stored
 * 1970-08-23 (2026-11-29, DateOrderPropertyTest). update, updateRecurringPattern,
 * StoreEventPlanRequest and StoreRecurringPatternRequest now also require date_format:Y-m-d.
 */
class EventPlanNumericDateTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-nd', 'name' => 'ND', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-nd', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-nd-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-nd-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epndplanner', 'email' => 'epndplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /** A plan with a start and no end, so the date order check has nothing to object to. */
    private function plan(): string
    {
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-01']);
        $response->assertStatus(201);

        return $response->json('result.event_plan.record_id');
    }

    private function pattern(string $planId): string
    {
        $response = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Weekly', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-01',
        ]);
        $response->assertStatus(201);

        return $response->json('result.pattern.record_id');
    }

    public function test_a_plan_update_refuses_a_numeric_date_instead_of_storing_1970(): void
    {
        $id = $this->plan();

        foreach ([20261210, '20261210'] as $value) {
            foreach (['start_date', 'end_date'] as $field) {
                $response = $this->as()->putJson("/api/event-plans/{$id}", [$field => $value]);
                $this->assertSame(422, $response->status(), "PUT {$field} = ".var_export($value, true).': '.$response->getContent());
                // refused by the `date` rule itself, before date_format: a number is no date (core's
                // StorableDateValidator, REVIEW8-SRC-B, 2026-12-12)
                $this->assertStringContainsString(str_replace('_', ' ', $field).' field must be a valid date.', (string) $response->json('result'), $response->getContent());
            }
        }
        $plan = EventPlan::find($id);
        $this->assertSame('2026-12-01', $plan->start_date->format('Y-m-d'));
        $this->assertNull($plan->end_date);

        $this->as()->putJson("/api/event-plans/{$id}", ['start_date' => '2026-12-10', 'end_date' => '2026-12-11'])->assertOk();
        $this->assertSame('2026-12-10', EventPlan::find($id)->start_date->format('Y-m-d'));
    }

    public function test_a_plan_create_refuses_a_numeric_date(): void
    {
        $this->as()->postJson('/api/event-plans', ['title' => 'Numeric start', 'start_date' => 20261210])->assertStatus(422);
        $this->as()->postJson('/api/event-plans', ['title' => 'Numeric end', 'start_date' => '2026-12-10', 'end_date' => '20261211'])->assertStatus(422);
        $this->assertSame(0, EventPlan::where('title', 'like', 'Numeric%')->count());
    }

    public function test_a_recurring_pattern_refuses_a_numeric_date_on_create_and_update(): void
    {
        $planId = $this->plan();

        $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Numeric', 'recurrence_type' => 'weekly', 'start_date' => 20261210,
        ])->assertStatus(422);
        $this->assertSame(0, RecurringEventPattern::where('name', 'Numeric')->count());

        $patternId = $this->pattern($planId);
        $url = "/api/event-plans/{$planId}/recurring-patterns/{$patternId}";
        foreach (['start_date' => 20261210, 'end_date' => 20261231] as $field => $value) {
            $response = $this->as()->putJson($url, [$field => $value]);
            $this->assertSame(422, $response->status(), "PUT pattern {$field} = {$value}: ".$response->getContent());
        }
        $pattern = RecurringEventPattern::find($patternId);
        $this->assertSame('2026-12-01', $pattern->start_date->format('Y-m-d'));
        $this->assertNull($pattern->end_date);
    }
}
