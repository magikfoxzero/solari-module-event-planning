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
 * A plan's end must not be before its start. `end_date => after_or_equal:start_date` compares
 * only when the request carries start_date, and the SPA sends only the fields that changed
 * (EventPlanFormModal leaves untouched dates out), so a PUT of only end_date / end_time stored an
 * end before the start (reproduced 2026-11-29); the same for a recurring pattern's end_date.
 * Both are now checked against the values the record will have: the request's, else the stored.
 */
class EventPlanDateOrderTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-do', 'name' => 'DO', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-do', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-do-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-do-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epdoplanner', 'email' => 'epdoplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    private function create(array $fields): string
    {
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan'] + $fields);
        $response->assertStatus(201);

        return $response->json('result.event_plan.record_id');
    }

    /** [start_date, end_date, start_time (H:i), end_time (H:i)] as stored */
    private function stored(string $id): array
    {
        $plan = EventPlan::find($id);

        return [
            $plan->start_date?->format('Y-m-d'), $plan->end_date?->format('Y-m-d'),
            $plan->start_time === null ? null : substr($plan->start_time, 0, 5),
            $plan->end_time === null ? null : substr($plan->end_time, 0, 5),
        ];
    }

    public function test_a_partial_update_cannot_put_the_end_date_before_the_stored_start(): void
    {
        $id = $this->create(['start_date' => '2026-12-10', 'end_date' => '2026-12-12', 'start_time' => '15:00', 'end_time' => '18:00']);

        $response = $this->as()->putJson("/api/event-plans/{$id}", ['end_date' => '2026-12-08']);
        $this->assertSame(422, $response->status(), 'only end_date, before the stored start_date: '.$response->getContent());
        $this->assertSame('End date must be on or after start date.', $response->json('result'));

        // what the SPA sends when only the end input changed: end_date + end_time
        $this->as()->putJson("/api/event-plans/{$id}", ['end_date' => '2026-12-09', 'end_time' => '23:00'])->assertStatus(422);

        // and the other way round: only start_date, after the stored end_date
        $response = $this->as()->putJson("/api/event-plans/{$id}", ['start_date' => '2026-12-13', 'start_time' => '09:00']);
        $this->assertSame(422, $response->status(), 'only start_date, after the stored end_date');
        $this->assertSame('Start date must be on or before end date.', $response->json('result'));
        // both sent, out of order: as before
        $this->as()->putJson("/api/event-plans/{$id}", ['start_date' => '2026-12-13', 'end_date' => '2026-12-11'])->assertStatus(422);

        $this->assertSame(['2026-12-10', '2026-12-12', '15:00', '18:00'], $this->stored($id), 'nothing was stored');

        // in order: fine (the same day, too)
        $this->as()->putJson("/api/event-plans/{$id}", ['end_date' => '2026-12-10', 'end_time' => '20:00'])->assertOk();
        $this->assertSame(['2026-12-10', '2026-12-10', '15:00', '20:00'], $this->stored($id));
        // moving both together past the old range is fine
        $this->as()->putJson("/api/event-plans/{$id}", ['start_date' => '2026-12-20', 'end_date' => '2026-12-21'])->assertOk();
        // so is clearing the end
        $this->as()->putJson("/api/event-plans/{$id}", ['end_date' => null, 'end_time' => null])->assertOk();
        $this->assertSame(['2026-12-20', null, '15:00', null], $this->stored($id));
    }

    public function test_on_the_same_day_the_end_time_must_not_be_before_the_start_time(): void
    {
        $id = $this->create(['start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '15:00', 'end_time' => '18:00']);

        $response = $this->as()->putJson("/api/event-plans/{$id}", ['end_time' => '14:00']);
        $this->assertSame(422, $response->status(), 'only end_time, before the stored start_time: '.$response->getContent());
        $this->assertSame('End time must be on or after start time on a one-day event.', $response->json('result'));
        $this->as()->putJson("/api/event-plans/{$id}", ['start_time' => '19:00'])->assertStatus(422);
        $this->assertSame(['2026-12-10', '2026-12-10', '15:00', '18:00'], $this->stored($id));

        // equal times, a later time, or a later end day: fine
        $this->as()->putJson("/api/event-plans/{$id}", ['end_time' => '15:00'])->assertOk();
        $this->as()->putJson("/api/event-plans/{$id}", ['end_date' => '2026-12-11', 'end_time' => '09:00'])->assertOk();
        $this->assertSame(['2026-12-10', '2026-12-11', '15:00', '09:00'], $this->stored($id));

        // a plan without times (all day) or with only one of them has nothing to compare
        $allDay = $this->create(['start_date' => '2026-12-10', 'end_date' => '2026-12-10']);
        $this->as()->putJson("/api/event-plans/{$allDay}", ['end_time' => '08:00'])->assertOk();
        $this->as()->putJson("/api/event-plans/{$allDay}", ['start_time' => '07:00'])->assertOk();
        $this->as()->putJson("/api/event-plans/{$allDay}", ['start_time' => '09:00'])->assertStatus(422);
    }

    public function test_create_checks_the_times_of_a_one_day_plan_too(): void
    {
        $response = $this->as()->postJson('/api/event-plans', [
            'title' => 'Backwards', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '15:00', 'end_time' => '10:00',
        ]);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(0, EventPlan::where('title', 'Backwards')->count());

        $this->as()->postJson('/api/event-plans', ['title' => 'Backwards', 'start_date' => '2026-12-10', 'end_date' => '2026-12-09'])
            ->assertStatus(422);
        $this->create(['start_date' => '2026-12-10', 'end_date' => '2026-12-11', 'start_time' => '15:00', 'end_time' => '10:00']);
    }

    public function test_a_recurring_patterns_end_date_is_checked_against_its_stored_start(): void
    {
        $id = $this->create(['start_date' => '2026-12-10']);
        $response = $this->as()->postJson("/api/event-plans/{$id}/recurring-patterns", [
            'name' => 'Weekly', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10', 'end_date' => '2027-01-10',
            'event_template' => ['title' => 'Weekly meeting'],
        ]);
        $response->assertStatus(201);
        $patternId = $response->json('result.pattern.record_id');
        $url = "/api/event-plans/{$id}/recurring-patterns/{$patternId}";

        $response = $this->as()->putJson($url, ['end_date' => '2026-12-01']);
        $this->assertSame(422, $response->status(), 'only end_date, before the stored start_date: '.$response->getContent());
        $this->as()->putJson($url, ['start_date' => '2027-02-01'])->assertStatus(422);
        $pattern = RecurringEventPattern::find($patternId);
        $this->assertSame(['2026-12-10', '2027-01-10'], [$pattern->start_date->format('Y-m-d'), $pattern->end_date->format('Y-m-d')]);

        $this->as()->putJson($url, ['end_date' => '2026-12-10'])->assertOk();
        $this->as()->putJson($url, ['start_date' => '2027-02-01', 'end_date' => '2027-03-01'])->assertOk();
        $this->as()->putJson($url, ['end_date' => null])->assertOk();
    }
}
