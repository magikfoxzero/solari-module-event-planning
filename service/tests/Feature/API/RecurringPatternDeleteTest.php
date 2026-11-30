<?php

namespace Tests\Feature\API;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Deleting a recurring pattern deleted only the pattern: destroyRecurringPattern() never called
 * EventInstanceGeneratorService::deleteGeneratedEvents() and nothing else did, so the events
 * generated from a deleted pattern stayed on the calendar for good (reproduced 2026-11-29).
 *
 * Decided 2026-11-29: deleting a pattern also deletes its generated events that start from now
 * on, in the plan's timezone; the ones that have started stay (they may carry attendance or
 * history). Other patterns' events and events made by hand are not touched, and a caller who
 * may not delete the pattern removes nothing.
 *
 * The clock is 2026-12-15 15:00 UTC = 09:00 in Chicago, the plan's timezone, so an event at 10:00
 * on the 15th has not started (in UTC wall-clock it would have).
 */
class RecurringPatternDeleteTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    private IdentityUser $member;

    private IdentityUser $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-del', 'name' => 'DEL', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-del', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-del-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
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
            'record_id' => "user-ep-del-{$name}", 'partition_id' => $this->partition->record_id,
            'username' => "epdel{$name}", 'email' => "epdel{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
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
     * A daily pattern from $startDate with $limit events generated from it (on the canvas);
     * returns its id.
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

    /** An event made by hand (the events module's, no pattern), on the plan's canvas; returns its id. */
    private function manualEvent(string $planId, string $date): string
    {
        $id = (string) Str::uuid();
        DB::table('events')->insert([
            'record_id' => $id, 'title' => 'By hand', 'start_date' => $date, 'start_time' => '10:00:00',
            'end_date' => $date, 'end_time' => '11:00:00', 'timezone' => 'America/Chicago',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->planner->record_id,
            'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        EventPlanNode::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId,
            'entity_type' => 'event', 'entity_id' => $id, 'x' => 0, 'y' => 0,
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

    /** How many canvas nodes show one of these events. */
    private function nodesOf(string ...$eventIds): int
    {
        return DB::table('event_plan_nodes')->where('entity_type', 'event')->whereIn('entity_id', $eventIds)->count();
    }

    /** @return list<string> */
    private function eventIds(string $patternId, bool $deleted): array
    {
        return DB::table('events')->where('source_pattern_id', $patternId)->where('deleted', $deleted)
            ->pluck('record_id')->all();
    }

    private function deletePattern(IdentityUser $user, string $planId, string $patternId)
    {
        return $this->as($user)->deleteJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}");
    }

    public function test_deleting_a_pattern_removes_its_future_generated_events_and_keeps_its_past_ones(): void
    {
        $planId = $this->plan();
        // the 13th to the 17th at 10:00 (Chicago); now is the 15th at 09:00 there
        $patternId = $this->generatedPattern($planId, '2026-12-13', ['title' => 'Standup', 'start_time' => '10:00', 'end_time' => '11:00'], 5);
        $otherId = $this->generatedPattern($planId, '2026-12-13', ['title' => 'Lunch', 'start_time' => '12:00', 'end_time' => '13:00'], 5);
        $manualId = $this->manualEvent($planId, '2026-12-20');
        $this->assertSame(11, $this->nodesOf(...$this->eventIds($patternId, false), ...$this->eventIds($otherId, false), ...[$manualId]));

        $response = $this->deletePattern($this->planner, $planId, $patternId);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertTrue((bool) DB::table('recurring_event_patterns')->where('record_id', $patternId)->value('deleted'), 'the pattern is deleted');

        // started (the 13th, the 14th) stay; not started (the 15th at 10:00, the 16th, the 17th) go
        $this->assertSame(['2026-12-13', '2026-12-14'], $this->days($patternId));
        $this->assertSame(['2026-12-15', '2026-12-16', '2026-12-17'], $this->days($patternId, deleted: true));
        $this->assertSame(3, $response->json('result.deleted_events_count'));
        // soft-deleted as the events module deletes, recording who did it
        $this->assertSame(
            [$this->planner->record_id],
            DB::table('events')->where('source_pattern_id', $patternId)->where('deleted', true)->distinct()->pluck('deleted_by')->all()
        );
        // the deleted events leave the canvas, the kept ones stay on it
        $this->assertSame(0, $this->nodesOf(...$this->eventIds($patternId, true)));
        $this->assertSame(2, $this->nodesOf(...$this->eventIds($patternId, false)));

        // another pattern's events, past and future, and an event made by hand are untouched
        $this->assertSame(['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'], $this->days($otherId));
        $this->assertSame(5, $this->nodesOf(...$this->eventIds($otherId, false)));
        $this->assertFalse((bool) DB::table('recurring_event_patterns')->where('record_id', $otherId)->value('deleted'));
        $this->assertFalse((bool) DB::table('events')->where('record_id', $manualId)->value('deleted'));
        $this->assertSame(1, $this->nodesOf($manualId));
    }

    public function test_an_all_day_event_has_started_from_midnight_in_the_plans_timezone(): void
    {
        // 2026-12-16 03:00 UTC is still the 15th (21:00) in Chicago: the 16th has not started there
        $this->travelTo(Carbon::parse('2026-12-16 03:00:00', 'UTC'));
        $planId = $this->plan();
        $patternId = $this->generatedPattern($planId, '2026-12-14', ['title' => 'Holiday'], 4); // the 14th to the 17th

        $response = $this->deletePattern($this->planner, $planId, $patternId);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(['2026-12-14', '2026-12-15'], $this->days($patternId), "today's all-day event has started: it stays");
        $this->assertSame(['2026-12-16', '2026-12-17'], $this->days($patternId, deleted: true));
        $this->assertSame(2, $response->json('result.deleted_events_count'));
    }

    public function test_a_caller_who_may_not_delete_the_pattern_removes_nothing(): void
    {
        $planId = $this->plan(public: true); // the member can read it, not change it
        $patternId = $this->generatedPattern($planId, '2026-12-16', ['title' => 'Standup', 'start_time' => '10:00'], 3);

        foreach (['a reader of a public plan' => $this->member, 'a user without event-planning.update' => $this->outsider] as $case => $user) {
            $response = $this->deletePattern($user, $planId, $patternId);
            $this->assertSame(403, $response->status(), "{$case}: ".$response->getContent());
        }

        $this->assertFalse((bool) DB::table('recurring_event_patterns')->where('record_id', $patternId)->value('deleted'), 'the pattern stays');
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], $this->days($patternId), 'its events stay');
        $this->assertSame(3, $this->nodesOf(...$this->eventIds($patternId, false)));

        // the plan's owner may: the same request then removes them
        $this->assertSame(200, $this->deletePattern($this->planner, $planId, $patternId)->status());
        $this->assertSame([], $this->days($patternId));
    }

    public function test_the_events_stay_when_the_pattern_cannot_be_deleted(): void
    {
        $planId = $this->plan();
        $patternId = $this->generatedPattern($planId, '2026-12-16', ['title' => 'Standup', 'start_time' => '10:00'], 3);
        // the pattern's own delete fails after its events were deleted: one transaction undoes both
        RecurringEventPattern::deleting(function () {
            throw new \RuntimeException('simulated failure deleting the pattern');
        });

        $this->assertSame(500, $this->deletePattern($this->planner, $planId, $patternId)->status());

        $this->assertFalse((bool) DB::table('recurring_event_patterns')->where('record_id', $patternId)->value('deleted'));
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], $this->days($patternId), 'its events were not deleted without it');
        $this->assertSame(3, $this->nodesOf(...$this->eventIds($patternId, false)));
    }
}
