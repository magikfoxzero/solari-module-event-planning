<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * The calendar views take their day, week or month from the path. A segment that is no date
 * answered 500: Carbon::parse() threw inside the day / week actions' catch-all ("Failed to get
 * calendar day"), and a non-numeric year or month reached calendarMonth(int $year, int $month) as
 * a string, a TypeError before the action ran (found 2026-11-30 by core's
 * TenantIsolationPropertyTest, which fills path parameters with ids and junk). Now a day or week
 * that is not a Y-m-d calendar date is a 422, and the month route only matches digits (any other
 * path is the API's 404).
 */
class EventPlanCalendarPathTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-cal', 'name' => 'Calendar', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-cal', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-cal-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-cal-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epcalplanner', 'email' => 'epcalplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    private function plan(): string
    {
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-01']);
        $response->assertStatus(201);

        return $response->json('result.event_plan.record_id');
    }

    public function test_a_day_or_week_that_is_no_calendar_date_is_a_422_not_a_500(): void
    {
        $id = $this->plan();

        foreach (['day', 'week'] as $view) {
            foreach (['not-a-date', 'zz-junk-date', '2026-13-45', '2026-02-30'] as $date) {
                $this->as()->getJson("/api/event-plans/{$id}/calendar/{$view}/{$date}")
                    ->assertStatus(422);
            }
            $this->as()->getJson("/api/event-plans/{$id}/calendar/{$view}/2026-12-01")->assertOk();
        }
    }

    public function test_a_non_numeric_year_or_month_finds_no_route_instead_of_a_500(): void
    {
        $id = $this->plan();

        foreach (['abcd/12', '2026/xy', 'zz-junk-year/zz-junk-month'] as $segments) {
            $this->as()->getJson("/api/event-plans/{$id}/calendar/month/{$segments}")->assertNotFound();
        }
        $this->as()->getJson("/api/event-plans/{$id}/calendar/month/2026/13")->assertStatus(422);
        $this->as()->getJson("/api/event-plans/{$id}/calendar/month/2026/12")->assertOk();
    }
}
