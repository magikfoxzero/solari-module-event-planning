<?php

namespace Tests\Feature\API;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\PartitionApp;
use NewSolari\Identity\Models\Permission;
use NewSolari\Identity\Services\PartitionAppService;
use Random\Engine\Mt19937;
use Random\Randomizer;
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
 * Decided 2026-12-25: of those, only the ones the caller may delete themselves. Whoever may change a
 * plan need not be able to read its events, which are the planner's private ones; they were deleted
 * unread, and Recently deleted then listed them, by title, to whoever had removed the pattern.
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

    /**
     * A removed event goes off the plan it was generated for. Its node on another plan is that plan's: with
     * what its members wrote on it and on its connections it stays, as the node of a deleted record, and it
     * shows the event again once that is restored.
     */
    public function test_a_removed_events_node_on_another_plan_stays_with_its_text_and_connections(): void
    {
        foreach (['pattern', 'plan'] as $deleted) {
            $planId = $this->plan();
            $patternId = $this->generatedPattern($planId, '2026-12-20', ['title' => 'Weekly', 'start_time' => '10:00'], 2);
            [$event] = $this->eventIds($patternId, false);
            DB::table('events')->where('record_id', $event)->update(['is_public' => 1]);
            $other = EventPlan::create([
                'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'title' => 'Another person\'s',
                'status' => 'planning', 'timezone' => 'America/Chicago', 'is_public' => false, 'created_by' => $this->member->record_id,
            ])->record_id;
            $byHand = $this->manualEvent($planId, '2026-12-22');
            DB::table('events')->where('record_id', $byHand)->update(['created_by' => $this->member->record_id]);
            $api = "/api/event-plans/{$other}";
            $nodes = [];
            foreach ([$event, $byHand] as $id) {
                $nodes[] = $this->as($this->member)->postJson("{$api}/nodes", ['entity_type' => 'event', 'entity_id' => $id, 'x' => 1, 'y' => 1, 'label_override' => 'My label', 'notes' => 'My notes'])
                    ->assertCreated()->json('result.node.record_id');
            }
            $this->as($this->member)->postJson("{$api}/connections", ['from_node_id' => $nodes[0], 'to_node_id' => $nodes[1], 'from_side' => 'right', 'to_side' => 'left', 'notes' => 'My connection'])->assertCreated();
            $rows = static fn (): array => array_map(
                static fn (string $table): array => array_map(static fn (object $row): array => (array) $row, DB::table($table)->where('event_plan_id', $other)->orderBy('record_id')->get()->all()),
                ['event_plan_nodes', 'event_plan_connections'],
            );
            $before = $rows();
            $this->assertSame([2, 1], array_map('count', $before));

            $answer = $deleted === 'pattern' ? $this->deletePattern($this->planner, $planId, $patternId) : $this->as($this->planner)->deleteJson("/api/event-plans/{$planId}");
            $answer->assertOk()->assertJsonPath('result.deleted_events_count', 2);

            $this->assertCount(2, $this->eventIds($patternId, true));
            $this->assertSame(0, DB::table('event_plan_nodes')->where('event_plan_id', $planId)->whereIn('entity_id', $this->eventIds($patternId, true))->count(), 'off its own plan');
            $this->assertSame($before, $rows(), "the other plan, after the {$deleted}'s delete");

            // it is cleared by that plan's owner, or shows the event again
            Event::withoutGlobalScopes()->findOrFail($event)->restore();
            $this->assertSame([$event], array_column(array_filter((array) $this->as($this->member)->getJson("{$api}/graph")->assertOk()->json('result.nodes'), static fn (array $n): bool => $n['notes'] === 'My notes' && $n['record_id'] === $nodes[0]), 'entity_id'));
            Event::withoutGlobalScopes()->findOrFail($event)->deleteWithValidation($this->planner->record_id);
            $this->as($this->member)->deleteJson("{$api}/nodes/{$nodes[0]}")->assertOk();
        }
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

    public function test_a_member_who_may_change_the_plan_removes_only_the_events_they_may_delete(): void
    {
        $planId = $this->plan();
        EventPlan::findOrFail($planId)->shareWith($this->member, $this->planner, 'write');
        $patternId = $this->generatedPattern($planId, '2026-12-16', ['title' => 'Surprise party', 'start_time' => '10:00'], 4);
        [$hidden, $read, $write, $own] = Event::where('source_pattern_id', $patternId)->orderBy('start_date')->get()->all();
        $read->shareWith($this->member, $this->planner, 'read');
        $write->shareWith($this->member, $this->planner, 'write');
        DB::table('events')->where('record_id', $own->record_id)->update(['created_by' => $this->member->record_id]);
        $may = $this->eventsMayBeDeletedByTheirOwnRoute($this->member, [$hidden, $read, $write, $own]);
        $this->assertSame([false, false, false, true], $may, 'a share never lets anybody delete (RecordShare)');

        $response = $this->deletePattern($this->member, $planId, $patternId)->assertOk();

        // the answer has the number of those deleted and nothing about the others
        $this->assertSame(['message' => 'Recurring pattern deleted successfully', 'deleted_events_count' => 1], $response->json('result'));
        foreach ([$hidden, $read, $write, $own] as $i => $event) {
            $this->assertSame($may[$i], (bool) DB::table('events')->where('record_id', $event->record_id)->value('deleted'), "event {$i}");
            $this->assertSame((int) ! $may[$i], $this->nodesOf($event->record_id));
        }
        // they are on the planner's calendar as they were, and still say what they were made from
        $this->assertSame(array_fill(0, 4, $patternId), DB::table('events')->orderBy('start_date')->pluck('source_pattern_id')->all());
        $this->assertTrue((bool) DB::table('recurring_event_patterns')->where('record_id', $patternId)->value('deleted'));
        // theirs to delete, one by one
        $this->as($this->planner)->deleteJson("/api/events/{$hidden->record_id}")->assertOk();
    }

    /**
     * What the events module's own route answers, each in a transaction that is rolled back.
     *
     * @param  list<Event>  $events
     * @return list<bool>
     */
    private function eventsMayBeDeletedByTheirOwnRoute(IdentityUser $user, array $events): array
    {
        return array_map(function (Event $event) use ($user): bool {
            DB::beginTransaction();
            $deleted = $this->as($user)->deleteJson("/api/events/{$event->record_id}")->isSuccessful();
            DB::rollBack();

            return $deleted;
        }, $events);
    }

    /**
     * Any member, any events: the pattern and the plan remove exactly the events that have not started and
     * that the events module's own delete route would let the caller delete, one by one.
     */
    public function test_a_pattern_and_a_plan_remove_what_the_events_own_delete_route_would(): void
    {
        $r = new Randomizer(new Mt19937($seed = (int) (getenv('PBT_SEED') ?: 20261225)));
        $seen = ['removed' => 0, 'left' => 0, 'no permission' => 0, 'app off' => 0, 'plan' => 0];
        $n = max(12, (int) ((int) (getenv('PBT_ITERATIONS') ?: 100) / 4));
        for ($i = 0; $i < $n; $i++) {
            DB::beginTransaction();
            $planId = $this->plan();
            $patternId = $this->generatedPattern($planId, '2026-12-14', ['title' => 'Standup', 'start_time' => '10:00'], 6);
            $events = Event::where('source_pattern_id', $patternId)->orderBy('start_date')->get()->all();
            $byPlan = $r->getInt(0, 2) === 0; // the plan is its owner's to delete
            EventPlan::findOrFail($planId)->shareWith($this->member, $this->planner, 'write');
            if ($byPlan) {
                DB::table('event_plans')->where('record_id', $planId)->update(['created_by' => $this->member->record_id]);
            }
            foreach ($events as $event) {
                $share = [null, 'read', 'write'][$r->getInt(0, 2)];
                if ($share !== null) {
                    $event->shareWith($this->member, $this->planner, $share);
                }
                DB::table('events')->where('record_id', $event->record_id)->update([
                    'created_by' => $r->getInt(0, 1) === 0 ? $this->member->record_id : $this->planner->record_id, 'is_public' => $r->getInt(0, 1),
                ]);
            }
            $gate = ['open', 'open', 'open', 'no permission', 'app off'][$r->getInt(0, 4)];
            if ($gate === 'no permission') {
                Group::findOrFail('group-ep-del')->permissions()->detach(Permission::where('name', 'events.delete')->valueOrFail('record_id'));
            } elseif ($gate === 'app off') {
                PartitionApp::updateOrCreate(['partition_id' => $this->partition->record_id, 'plugin_id' => 'events-mini-app'], ['is_enabled' => false]);
            }
            $this->forgetRights();

            $may = $this->eventsMayBeDeletedByTheirOwnRoute($this->member, $events);
            $may[0] = false; // the 14th has started; the 15th, at 10:00, has not (it is 09:00 in Chicago)
            $what = "seed {$seed}, iteration {$i}, {$gate}, ".json_encode([$byPlan, $may]);
            $response = $byPlan ? $this->as($this->member)->deleteJson("/api/event-plans/{$planId}") : $this->deletePattern($this->member, $planId, $patternId);
            $this->assertSame(200, $response->status(), $what.$response->getContent());
            $this->assertSame(count(array_filter($may)), $response->json('result.deleted_events_count'), $what);
            $this->assertSame($may, array_map(static fn (Event $e): bool => (bool) DB::table('events')->where('record_id', $e->record_id)->value('deleted'), $events), $what);
            $seen['removed'] += count(array_filter($may));
            $seen['left'] += count($may) - count(array_filter($may));
            $seen[$gate] = ($seen[$gate] ?? 0) + 1;
            $seen['plan'] += (int) $byPlan;
            DB::rollBack();
            $this->forgetRights();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }
    }

    /** Rights and enabled apps are cached; the rows under them have changed. */
    private function forgetRights(): void
    {
        app(PartitionAppService::class)->clearCache($this->partition->record_id, 'events-mini-app');
        Cache::flush();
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
