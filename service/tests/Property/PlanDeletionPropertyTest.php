<?php

namespace Tests\Property;

// round one's base class (PBT_SEED / PBT_ITERATIONS): test-backend bind-mounts the local core
// (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyTestCase.php';
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyIterationsRollBack.php';

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Eris\Generators;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Property\Support\PropertyIterationsRollBack;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Deleting a plan, or one of its recurring patterns (a series), through the routes
 * (DELETE /api/event-plans/{id}, DELETE /api/event-plans/{id}/recurring-patterns/{patternId}),
 * in random worlds (EVP-08): two plans in a partition, each in a timezone (UTC, Chicago, Berlin,
 * Tokyo), with 1-2 daily patterns whose events were generated around now (some started, some
 * not, all-day ones included), participants on the events, canvas nodes (generation adds one per
 * event), a connection and a drawing, seat plans with tables and guests (some guests already
 * removed), and an event made by hand.
 *
 * After the delete:
 *  1. the past stays: every generated event that has started (its start_date at its start_time,
 *     midnight for an all-day one, read in the plan's timezone - computed here with PHP's zone
 *     data; the DST edge cases of that reading are EVP-02's) is live, with its participants;
 *  2. the future goes: every one that has not started is deleted (of the plan's patterns, or of
 *     the deleted pattern's), with its participants and its canvas node;
 *  3. a plan's delete takes all it holds: its patterns, nodes, connections, drawings, seat plans,
 *     their tables and guests; a pattern's delete takes nothing else of the plan;
 *  4. no orphan anywhere: no live row whose parent is deleted or gone (guest -> table -> seat
 *     plan -> plan; node, connection, drawing, pattern -> plan; connection -> both nodes;
 *     participant -> event);
 *  5. nothing else changes: the other plan's rows and the event made by hand are as they were.
 * Non-vacuity: started and not-started events, participants on both, seat guests and both kinds
 * of delete all occur during the run.
 *
 * The extension of EVP-02 (a pattern's deletion from a time, the DST cases): this one runs the
 * routes end to end and checks what goes with an event and with a plan. Each iteration runs in a
 * rolled-back savepoint; the global rate limit is lifted (not what is tested).
 */
class PlanDeletionPropertyTest extends PropertyTestCase
{
    use RefreshDatabase;
    use PropertyIterationsRollBack;

    private const ZONES = ['UTC', 'America/Chicago', 'Europe/Berlin', 'Asia/Tokyo'];

    private const NOW = '2026-12-15 15:00:00';

    private IdentityPartition $partition;

    private IdentityUser $planner;

    /** @var array<string, int> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-pbt-del', 'name' => 'Deletes', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-pbt-del', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-pbt-del-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->mayDeleteEvents($group);
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-pbt-del', 'partition_id' => $this->partition->record_id,
            'username' => 'eppbtdel', 'email' => 'eppbtdel@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
        $this->travelTo(Carbon::parse(self::NOW, 'UTC'));
    }

    public function test_deleting_a_plan_or_a_series_keeps_the_past_removes_the_future_and_leaves_no_orphan(): void
    {
        $this->property(30)->forAll(Generators::choose(0, PHP_INT_MAX))->then(function (int $seed): void {
            self::rolledBack(fn () => $this->iteration($seed));
        });

        foreach (['plan', 'pattern', 'started', 'not-started', 'participant-kept', 'participant-deleted', 'guest'] as $what) {
            $this->assertGreaterThan(0, $this->seen[$what] ?? 0, "never seen: {$what} (the property is vacuous for it)");
        }
    }

    private function iteration(int $seed): void
    {
        $rnd = new Randomizer(new Mt19937($seed));
        $target = $this->world($rnd);
        $bystander = $this->world($rnd);
        $manual = $this->manualEvent();
        $byPlan = $rnd->getInt(0, 1) === 0;
        $pattern = $target['patterns'][$rnd->getInt(0, count($target['patterns']) - 1)];

        $before = $this->snapshot($bystander['plan']) + $this->eventSnapshot([$manual]);
        $targetBefore = $this->snapshot($target['plan']);
        $events = $this->eventsOf($target['patterns']);
        $what = $byPlan ? "plan {$target['plan']}" : "pattern {$pattern} of plan {$target['plan']}";

        $response = $byPlan
            ? $this->as()->deleteJson("/api/event-plans/{$target['plan']}")
            : $this->as()->deleteJson("/api/event-plans/{$target['plan']}/recurring-patterns/{$pattern}");
        $this->assertSame(200, $response->status(), "delete {$what}: ".$response->getContent());
        $this->seen[$byPlan ? 'plan' : 'pattern'] = ($this->seen[$byPlan ? 'plan' : 'pattern'] ?? 0) + 1;

        // 1, 2: each generated event the delete concerns: started stays, not started goes, with its participants and node
        $now = Carbon::now()->getTimestamp();
        foreach ($events as $event) {
            $concerned = $byPlan || $event->source_pattern_id === $pattern;
            $started = self::startsAt($event, $target['zone']) < $now; // one that starts now has not started: it goes
            $deleted = (bool) DB::table('events')->where('record_id', $event->record_id)->value('deleted');
            $label = "{$what}: event {$event->start_date} {$event->start_time} ({$target['zone']}) of pattern {$event->source_pattern_id}";
            $this->assertSame($concerned && ! $started, $deleted, $label.($concerned ? ($started ? ' has started: it stays' : ' has not started: it goes') : ' is another series\': it stays'));
            foreach (DB::table('event_participants')->where('event_id', $event->record_id)->get() as $p) {
                $this->assertSame($deleted, (bool) $p->deleted, "{$label}: its participant goes with it, or stays with it");
                $this->seen[$deleted ? 'participant-deleted' : 'participant-kept'] = ($this->seen[$deleted ? 'participant-deleted' : 'participant-kept'] ?? 0) + 1;
            }
            if ($deleted) {
                $this->assertSame(0, DB::table('event_plan_nodes')->where('entity_type', 'event')->where('entity_id', $event->record_id)->where('deleted', false)->count(), "{$label}: its canvas node goes");
            }
            if ($concerned) {
                $this->seen[$started ? 'started' : 'not-started'] = ($this->seen[$started ? 'started' : 'not-started'] ?? 0) + 1;
            }
        }

        // 3: what a plan's delete takes, and what a pattern's leaves
        if ($byPlan) {
            $this->assertTrue((bool) DB::table('event_plans')->where('record_id', $target['plan'])->value('deleted'), 'the plan is deleted');
            foreach (['recurring_event_patterns', 'event_plan_nodes', 'event_plan_connections', 'event_plan_drawings', 'seat_plans'] as $table) {
                $this->assertSame(0, DB::table($table)->where('event_plan_id', $target['plan'])->where('deleted', false)->count(), "{$what}: a live row of {$table} is left");
            }
            $this->assertSame(0, DB::table('seat_tables')->whereIn('seat_plan_id', $target['seatPlans'])->where('deleted', false)->count(), "{$what}: a live table is left");
            $this->assertSame(0, DB::table('seat_assignments')->whereIn('seat_table_id', $target['tables'])->where('deleted', false)->count(), "{$what}: a live guest is left");
        } else {
            $this->assertTrue((bool) DB::table('recurring_event_patterns')->where('record_id', $pattern)->value('deleted'), 'the pattern is deleted');
            $after = $this->snapshot($target['plan']);
            unset($after['recurring_event_patterns'][$pattern], $targetBefore['recurring_event_patterns'][$pattern]);
            // the deleted series' future events' nodes went (checked above); every other row of the plan is as it was
            $gone = $this->eventIds($events, fn ($e) => $e->source_pattern_id === $pattern && (bool) DB::table('events')->where('record_id', $e->record_id)->value('deleted'));
            $targetBefore['event_plan_nodes'] = array_filter($targetBefore['event_plan_nodes'], fn ($n) => ! in_array($n['entity_id'], $gone, true));
            $targetBefore['event_plan_connections'] = array_filter($targetBefore['event_plan_connections'], fn ($c) => isset($targetBefore['event_plan_nodes'][$c['from_node_id']], $targetBefore['event_plan_nodes'][$c['to_node_id']]));
            // the deleted series' future events and their participants: judged in 1 and 2
            foreach ([&$targetBefore, &$after] as &$side) {
                $side['events'] = array_diff_key($side['events'], array_flip($gone));
                $side['event_participants'] = array_filter($side['event_participants'], fn ($p) => ! in_array($p['event_id'], $gone, true));
            }
            unset($side);
            $this->assertEquals($targetBefore, $after, "{$what}: the rest of the plan is unchanged");
        }

        // 4: no orphan anywhere in the partition
        $this->assertNoOrphan($what);

        // 5: nothing else changes
        $this->assertEquals($before, $this->snapshot($bystander['plan']) + $this->eventSnapshot([$manual]), "{$what}: the other plan or the event made by hand changed");
    }

    /**
     * A plan in a random zone with 1-2 daily patterns generated around now, participants on their
     * events, a connection and a drawing on its canvas, 0-2 seat plans with tables and guests.
     *
     * @return array{plan: string, zone: string, patterns: list<string>, seatPlans: list<string>, tables: list<string>}
     */
    private function world(Randomizer $rnd): array
    {
        $zone = self::ZONES[$rnd->getInt(0, count(self::ZONES) - 1)];
        $created = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'status' => 'planning', 'timezone' => $zone]);
        $this->assertSame(201, $created->status(), $created->getContent());
        $planId = (string) $created->json('result.event_plan.record_id');
        $this->assertNotSame('', $planId, $created->getContent());

        $patterns = [];
        for ($i = $rnd->getInt(1, 2); $i > 0; $i--) {
            $template = ['title' => "Series {$i}"];
            if ($rnd->getInt(0, 3) > 0) { // a quarter all day
                $template['start_time'] = sprintf('%02d:%02d', $rnd->getInt(0, 23), [0, 15, 30, 45][$rnd->getInt(0, 3)]);
            }
            $p = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
                'name' => "Series {$i}", 'recurrence_type' => 'daily', 'start_date' => '2026-12-'.$rnd->getInt(12, 16), 'event_template' => $template,
            ]);
            $this->assertSame(201, $p->status(), $p->getContent());
            $patternId = (string) $p->json('result.pattern.record_id');
            $g = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate", ['limit' => $rnd->getInt(2, 5)]);
            $this->assertSame(200, $g->status(), $g->getContent());
            $patterns[] = $patternId;
        }
        foreach ($this->eventsOf($patterns) as $event) {
            for ($k = $rnd->getInt(0, 2); $k > 0; $k--) {
                DB::table('event_participants')->insert([
                    'record_id' => (string) Str::uuid(), 'event_id' => $event->record_id, 'participant_type' => 'other', 'participant_name' => 'Guest',
                    'status' => 'invited', 'created_by' => $this->planner->record_id, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $nodes = DB::table('event_plan_nodes')->where('event_plan_id', $planId)->pluck('record_id')->all();
        if (count($nodes) >= 2) {
            DB::table('event_plan_connections')->insert(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId,
                'from_node_id' => $nodes[0], 'to_node_id' => $nodes[count($nodes) - 1], 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('event_plan_drawings')->insert(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId,
            'tool' => 'pen', 'points' => '[]', 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);

        $seatPlans = $tables = [];
        for ($s = $rnd->getInt(0, 2); $s > 0; $s--) {
            $sp = (string) Str::uuid();
            DB::table('seat_plans')->insert(['record_id' => $sp, 'partition_id' => $this->partition->record_id, 'event_plan_id' => $planId, 'name' => 'S', 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
            $seatPlans[] = $sp;
            for ($t = $rnd->getInt(1, 2); $t > 0; $t--) {
                $table = (string) Str::uuid();
                DB::table('seat_tables')->insert(['record_id' => $table, 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $sp, 'name' => 'T', 'table_number' => $t, 'capacity' => 4, 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
                $tables[] = $table;
                for ($n = $rnd->getInt(0, 3); $n > 0; $n--) {
                    DB::table('seat_assignments')->insert(['record_id' => (string) Str::uuid(), 'partition_id' => $this->partition->record_id, 'seat_table_id' => $table,
                        'seat_number' => $n, 'guest_name' => 'G', 'rsvp_status' => 'pending', 'deleted' => $rnd->getInt(0, 3) === 0, 'created_at' => now(), 'updated_at' => now()]);
                    $this->seen['guest'] = ($this->seen['guest'] ?? 0) + 1;
                }
            }
        }

        return ['plan' => $planId, 'zone' => $zone, 'patterns' => $patterns, 'seatPlans' => $seatPlans, 'tables' => $tables];
    }

    private function manualEvent(): string
    {
        $id = (string) Str::uuid();
        DB::table('events')->insert(['record_id' => $id, 'title' => 'By hand', 'start_date' => '2026-12-20', 'start_time' => '10:00:00', 'end_date' => '2026-12-20',
            'timezone' => 'UTC', 'partition_id' => $this->partition->record_id, 'created_by' => $this->planner->record_id, 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('event_participants')->insert(['record_id' => (string) Str::uuid(), 'event_id' => $id, 'participant_type' => 'other', 'participant_name' => 'Guest',
            'status' => 'invited', 'created_by' => $this->planner->record_id, 'deleted' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** When an event starts, in seconds: its date at its time (midnight when all day) in $zone - PHP's zone data, no DST near December's dates. */
    private static function startsAt(object $event, string $zone): int
    {
        $wall = substr((string) $event->start_date, 0, 10).' '.($event->start_time ?? '00:00:00');

        return (new DateTimeImmutable($wall, new DateTimeZone($zone)))->getTimestamp();
    }

    /**
     * @param  list<string>  $patterns
     * @return list<object>
     */
    private function eventsOf(array $patterns): array
    {
        return DB::table('events')->whereIn('source_pattern_id', $patterns)->orderBy('start_date')->get()->all();
    }

    /**
     * @param  list<object>  $events
     * @return list<string>
     */
    private function eventIds(array $events, callable $keep): array
    {
        return array_values(array_map(fn ($e) => $e->record_id, array_filter($events, $keep)));
    }

    /**
     * Every row a plan holds, by table and id (timestamps left out: a delete's soft delete is the
     * change looked for, through `deleted`).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function snapshot(string $planId): array
    {
        $rows = fn ($query) => collect($query->get())->mapWithKeys(fn ($r) => [$r->record_id => array_diff_key((array) $r, ['created_at' => 1, 'updated_at' => 1])])->all();
        $patterns = DB::table('recurring_event_patterns')->where('event_plan_id', $planId)->pluck('record_id')->all();
        $seatPlans = DB::table('seat_plans')->where('event_plan_id', $planId)->pluck('record_id')->all();
        $tables = DB::table('seat_tables')->whereIn('seat_plan_id', $seatPlans)->pluck('record_id')->all();
        $events = DB::table('events')->whereIn('source_pattern_id', $patterns)->pluck('record_id')->all();

        return [
            'event_plans' => $rows(DB::table('event_plans')->where('record_id', $planId)),
            'recurring_event_patterns' => $rows(DB::table('recurring_event_patterns')->where('event_plan_id', $planId)),
            'event_plan_nodes' => $rows(DB::table('event_plan_nodes')->where('event_plan_id', $planId)),
            'event_plan_connections' => $rows(DB::table('event_plan_connections')->where('event_plan_id', $planId)),
            'event_plan_drawings' => $rows(DB::table('event_plan_drawings')->where('event_plan_id', $planId)),
            'seat_plans' => $rows(DB::table('seat_plans')->where('event_plan_id', $planId)),
            'seat_tables' => $rows(DB::table('seat_tables')->whereIn('seat_plan_id', $seatPlans)),
            'seat_assignments' => $rows(DB::table('seat_assignments')->whereIn('seat_table_id', $tables)),
            'events' => $rows(DB::table('events')->whereIn('record_id', $events)->select(['record_id', 'deleted'])),
            'event_participants' => $rows(DB::table('event_participants')->whereIn('event_id', $events)->select(['record_id', 'event_id', 'deleted'])),
        ];
    }

    /**
     * @param  list<string>  $events
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function eventSnapshot(array $events): array
    {
        $rows = fn ($query) => collect($query->get())->mapWithKeys(fn ($r) => [$r->record_id => (array) $r])->all();

        return [
            'manual_events' => $rows(DB::table('events')->whereIn('record_id', $events)->select(['record_id', 'deleted'])),
            'manual_participants' => $rows(DB::table('event_participants')->whereIn('event_id', $events)->select(['record_id', 'deleted'])),
        ];
    }

    /** No live row whose parent is deleted or gone, in this partition. */
    private function assertNoOrphan(string $what): void
    {
        $links = [
            ['seat_assignments', 'seat_table_id', 'seat_tables'],
            ['seat_tables', 'seat_plan_id', 'seat_plans'],
            ['seat_plans', 'event_plan_id', 'event_plans'],
            ['event_plan_nodes', 'event_plan_id', 'event_plans'],
            ['event_plan_connections', 'event_plan_id', 'event_plans'],
            ['event_plan_connections', 'from_node_id', 'event_plan_nodes'],
            ['event_plan_connections', 'to_node_id', 'event_plan_nodes'],
            ['event_plan_drawings', 'event_plan_id', 'event_plans'],
            ['recurring_event_patterns', 'event_plan_id', 'event_plans'],
            ['event_participants', 'event_id', 'events'],
        ];
        foreach ($links as [$child, $fk, $parent]) {
            $orphans = DB::table($child)->where("{$child}.deleted", false)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from($parent)->whereColumn("{$parent}.record_id", "{$child}.{$fk}")->where("{$parent}.deleted", false))
                ->pluck("{$child}.record_id")->all();
            $this->assertSame([], $orphans, "{$what}: live {$child} rows whose {$fk} ({$parent}) is deleted or gone");
        }
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }
}
