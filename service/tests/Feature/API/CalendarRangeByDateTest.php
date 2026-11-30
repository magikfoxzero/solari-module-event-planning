<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * GET /api/event-plans/{id}/calendar?start_date&end_date is a range of whole days in the plan's
 * timezone (decided 2026-11-30). The bounds were read as instants in the app's timezone and every
 * occurrence (a date: midnight) compared with them, so a start with a time of day dropped that
 * day's occurrences (from 2026-06-01T15:00Z: no June 1), and an end given as an instant took the
 * next day's (to 03:00Z on June 4, which is June 3 in Chicago: June 4 too). Each bound is now its
 * date in the plan's timezone: a plain date is that date there, an instant is the date the plan's
 * zone shows at it; the range is the first to the last of those days.
 */
class CalendarRangeByDateTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-range', 'name' => 'Range', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-range', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-range-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-range-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'eprangeplanner', 'email' => 'eprangeplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /** A plan in $zone with a daily pattern from 2026-05-25; its id. */
    private function dailyPlan(string $zone): string
    {
        $planId = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'timezone' => $zone])->assertStatus(201)->json('result.event_plan.record_id');
        $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Daily', 'recurrence_type' => 'daily', 'start_date' => '2026-05-25', 'event_template' => ['title' => 'Daily'],
        ])->assertStatus(201);

        return $planId;
    }

    /** @return list<string> the recurring occurrences' days the calendar shows for the range */
    private function days(string $planId, string $start, string $end): array
    {
        $response = $this->as()->getJson("/api/event-plans/{$planId}/calendar?".http_build_query(['start_date' => $start, 'end_date' => $end]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $days = [];
        foreach ($response->json('result.events') as $event) {
            if ($event['type'] === 'recurring') {
                $days[] = substr($event['start_date'], 0, 10);
            }
        }

        return $days;
    }

    public function test_a_start_with_a_time_of_day_keeps_that_days_occurrences(): void
    {
        $utc = $this->dailyPlan('UTC');
        $this->assertSame(['2026-06-01', '2026-06-02'], $this->days($utc, '2026-06-01T15:00:00Z', '2026-06-02'));
        $this->assertSame(['2026-06-01', '2026-06-02'], $this->days($utc, '2026-06-01 15:00:00', '2026-06-02 08:00:00'));
    }

    public function test_the_bounds_are_the_plans_dates(): void
    {
        $chicago = $this->dailyPlan('America/Chicago');
        // 03:00Z on June 2 and June 4 are 22:00 on June 1 and June 3 in Chicago
        $this->assertSame(['2026-06-01', '2026-06-02', '2026-06-03'], $this->days($chicago, '2026-06-02T03:00:00Z', '2026-06-04T03:00:00Z'));
        // a plain date is that date in the plan's zone, not moved by the offset
        $this->assertSame(['2026-06-01'], $this->days($chicago, '2026-06-01', '2026-06-01'));
        $this->assertSame(['2026-06-01', '2026-06-02'], $this->days($chicago, '2026-06-01', '2026-06-02'));
    }
}
