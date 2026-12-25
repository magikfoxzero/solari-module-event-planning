<?php

namespace Tests\Feature\API;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Deleting a whole event plan cascaded to its recurring patterns ($cascadeOnDelete), a soft
 * delete of the pattern rows only, so every event the patterns had generated stayed on the
 * calendar for good (reproduced 2026-11-29).
 *
 * The rule of a pattern's own delete (RecurringPatternDeleteTest) applies now: each pattern's
 * generated events that have not started, in the plan's timezone, are deleted with the plan; the
 * ones that have started stay. Events made by hand and another plan's are not touched, a caller
 * who may not delete the plan removes nothing, and it is one transaction with the plan's delete.
 *
 * The clock is 2026-12-15 15:00 UTC = 09:00 in Chicago, the plan's timezone, so an event at 10:00
 * on the 15th has not started (in UTC wall-clock it would have).
 */
class EventPlanDeleteGeneratedEventsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    private IdentityUser $member;

    private IdentityUser $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-pdel', 'name' => 'PDEL', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-pdel', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-pdel-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->mayDeleteEvents($group);
        $this->planner = $this->user('planner');
        $this->member = $this->user('member');
        $this->outsider = $this->user('outsider'); // in the partition, in no group: no permissions
        $group->addUser($this->planner->record_id);
        $group->addUser($this->member->record_id);

        $this->travelTo(Carbon::parse('2026-12-15 15:00:00', 'UTC'));
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-pdel-{$name}", 'partition_id' => $this->partition->record_id,
            'username' => "eppdel{$name}", 'email' => "eppdel{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    /** The planner's plan, in Chicago; returns its id. */
    private function plan(bool $public = false): string
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id,
            'title' => 'Plan', 'status' => 'planning', 'timezone' => 'America/Chicago',
            'is_public' => $public, 'created_by' => $this->planner->record_id,
        ])->record_id;
    }

    /**
     * A daily pattern from $startDate with $limit events generated from it; returns its id.
     *
     * @param  array<string, mixed>  $template
     */
    private function generatedPattern(string $planId, string $startDate, array $template, int $limit): string
    {
        $pattern = $this->as($this->planner)->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => $template['title'] ?? 'Pattern', 'recurrence_type' => 'daily', 'start_date' => $startDate,
            'event_template' => $template,
        ]);
        $this->assertSame(201, $pattern->status(), $pattern->getContent());
        $patternId = $pattern->json('result.pattern.record_id');

        $generated = $this->as($this->planner)->postJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate", ['limit' => $limit]);
        $this->assertSame(200, $generated->status(), 'generate: '.$generated->getContent());
        $this->assertSame($limit, $generated->json('result.generated_count'));

        return $patternId;
    }

    /** An event made by hand (the events module's, no pattern); returns its id. */
    private function manualEvent(string $date): string
    {
        $id = (string) Str::uuid();
        DB::table('events')->insert([
            'record_id' => $id, 'title' => 'By hand', 'start_date' => $date, 'start_time' => '10:00:00',
            'end_date' => $date, 'end_time' => '11:00:00', 'timezone' => 'America/Chicago',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->planner->record_id,
            'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * The days of a pattern's events, oldest first: the live ones (deleted = false) or the
     * deleted ones.
     *
     * @return list<string>
     */
    private function days(string $patternId, bool $deleted = false): array
    {
        return DB::table('events')->where('source_pattern_id', $patternId)->where('deleted', $deleted)
            ->orderBy('start_date')->pluck('start_date')
            ->map(fn ($date) => substr((string) $date, 0, 10)) // SQLite '2026-12-10 00:00:00', MySQL '2026-12-10'
            ->values()->all();
    }

    private function deletePlan(IdentityUser $user, string $planId)
    {
        return $this->as($user)->deleteJson("/api/event-plans/{$planId}");
    }

    private function isDeleted(string $table, string $id): bool
    {
        return (bool) DB::table($table)->where('record_id', $id)->value('deleted');
    }

    public function test_deleting_a_plan_removes_its_patterns_future_generated_events_and_keeps_their_past_ones(): void
    {
        $planId = $this->plan();
        // the 13th to the 17th; now is the 15th at 09:00 in Chicago
        $standup = $this->generatedPattern($planId, '2026-12-13', ['title' => 'Standup', 'start_time' => '10:00', 'end_time' => '11:00'], 5);
        $holiday = $this->generatedPattern($planId, '2026-12-13', ['title' => 'Holiday'], 5); // all day
        $manualId = $this->manualEvent('2026-12-20');
        $otherPlanId = $this->plan();
        $otherPattern = $this->generatedPattern($otherPlanId, '2026-12-13', ['title' => 'Elsewhere', 'start_time' => '10:00'], 5);

        $response = $this->deletePlan($this->planner, $planId);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertTrue($this->isDeleted('event_plans', $planId), 'the plan is deleted');
        $this->assertTrue($this->isDeleted('recurring_event_patterns', $standup), 'its patterns are deleted (the cascade)');
        $this->assertTrue($this->isDeleted('recurring_event_patterns', $holiday));

        // started stay: the 13th, the 14th, and today's all-day event (from midnight in Chicago);
        // not started go: the 15th at 10:00 (09:00 now in Chicago), the 16th, the 17th
        $this->assertSame(['2026-12-13', '2026-12-14'], $this->days($standup));
        $this->assertSame(['2026-12-15', '2026-12-16', '2026-12-17'], $this->days($standup, deleted: true));
        $this->assertSame(['2026-12-13', '2026-12-14', '2026-12-15'], $this->days($holiday));
        $this->assertSame(['2026-12-16', '2026-12-17'], $this->days($holiday, deleted: true));
        $this->assertSame(5, $response->json('result.deleted_events_count'));
        // soft-deleted as the events module deletes, recording who did it
        $this->assertSame(
            [$this->planner->record_id],
            DB::table('events')->whereIn('source_pattern_id', [$standup, $holiday])->where('deleted', true)->distinct()->pluck('deleted_by')->all()
        );

        // an event made by hand and another plan's pattern and events are untouched
        $this->assertFalse($this->isDeleted('events', $manualId));
        $this->assertFalse($this->isDeleted('event_plans', $otherPlanId));
        $this->assertFalse($this->isDeleted('recurring_event_patterns', $otherPattern));
        $this->assertSame(['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'], $this->days($otherPattern));
    }

    public function test_a_caller_who_may_not_delete_the_plan_removes_nothing(): void
    {
        $planId = $this->plan(public: true); // the member can read it, not delete it
        $patternId = $this->generatedPattern($planId, '2026-12-16', ['title' => 'Standup', 'start_time' => '10:00'], 3);

        // not the plan's owner: "not found"; without event-planning.delete: 403
        foreach (['a reader of a public plan' => [$this->member, 404], 'a user without event-planning.delete' => [$this->outsider, 403]] as $case => [$user, $status]) {
            $response = $this->deletePlan($user, $planId);
            $this->assertSame($status, $response->status(), "{$case}: ".$response->getContent());
        }

        $this->assertFalse($this->isDeleted('event_plans', $planId), 'the plan stays');
        $this->assertFalse($this->isDeleted('recurring_event_patterns', $patternId), 'its pattern stays');
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], $this->days($patternId), 'its events stay');

        // the plan's owner may: the same request then removes them
        $this->assertSame(200, $this->deletePlan($this->planner, $planId)->status());
        $this->assertSame([], $this->days($patternId));
    }

    public function test_the_events_stay_when_the_plan_cannot_be_deleted(): void
    {
        $planId = $this->plan();
        $patternId = $this->generatedPattern($planId, '2026-12-16', ['title' => 'Standup', 'start_time' => '10:00'], 3);
        // the plan's own delete fails after its events were deleted: one transaction undoes both
        EventPlan::deleting(function () {
            throw new \RuntimeException('simulated failure deleting the plan');
        });

        $this->assertSame(500, $this->deletePlan($this->planner, $planId)->status());

        $this->assertFalse($this->isDeleted('event_plans', $planId));
        $this->assertFalse($this->isDeleted('recurring_event_patterns', $patternId));
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], $this->days($patternId), 'its events were not deleted without it');
    }
}
