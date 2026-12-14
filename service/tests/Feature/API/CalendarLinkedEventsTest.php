<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The plan's calendar shows the dated records its canvas links (events by default, or the types
 * asked for) that fall in the range asked for: a linked record that is gone, a type with no date,
 * and a date outside the range add nothing (a record without a date is not put on today), and the
 * records linked after them are still listed. Every readable one is listed, also after one the
 * caller may not read (which is left out).
 */
class CalendarLinkedEventsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-cal-linked';

    private IdentityUser $member;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Cal', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-cal-linked', 'name' => 'Planners', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $planners->assignPermission(Permission::create([
                'record_id' => "perm-ep-cal-linked-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => self::P,
                'plugin_id' => 'event-planning-meta-app',
            ])->record_id);
        }
        $this->member = IdentityUser::create([
            'record_id' => 'user-ep-cal-linked', 'partition_id' => self::P, 'username' => 'epcallinked',
            'email' => 'epcallinked@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->member->partitions()->attach(self::P);
        $planners->addUser($this->member->record_id);

        $this->plan = EventPlan::create([
            'record_id' => 'ep-cal-linked-plan', 'partition_id' => self::P, 'title' => 'Plan', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $this->event('event-in-range', 'Rehearsal', '2030-06-10');
        $this->event('event-out-of-range', 'Wrap party', '2030-07-15');
        DB::table('people')->insert([
            'record_id' => 'person-cal-linked', 'first_name' => 'Dated', 'last_name' => 'Never', 'partition_id' => self::P,
            'created_by' => $this->member->record_id, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([
            'event' => ['event-in-range', 'event-out-of-range', 'event-that-is-gone'],
            'person' => ['person-cal-linked'],
        ] as $type => $ids) {
            foreach ($ids as $id) {
                EventPlanNode::create([
                    'record_id' => "node-{$id}", 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
                    'entity_type' => $type, 'entity_id' => $id, 'x' => 0, 'y' => 0,
                ]);
            }
        }
    }

    private function event(string $id, string $title, string $date): void
    {
        DB::table('events')->insert([
            'record_id' => $id, 'partition_id' => self::P, 'is_public' => false, 'created_by' => $this->member->record_id,
            'deleted' => 0, 'title' => $title, 'start_date' => $date, 'end_date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $query @return list<string> the titles of the calendar's linked records */
    private function linked(array $query): array
    {
        $response = $this->authenticateAs($this->member, self::P)
            ->getJson("/api/event-plans/{$this->plan->record_id}/calendar?".http_build_query($query + ['start_date' => '2030-06-01', 'end_date' => '2030-06-30']))
            ->assertOk();

        return collect($response->json('result.events'))->pluck('title')->all();
    }

    #[Test]
    public function test_the_calendar_shows_the_linked_records_dated_in_the_range_of_the_types_asked_for(): void
    {
        $this->assertSame(['Rehearsal'], $this->linked([]), 'events by default');
        $this->assertSame(['Rehearsal'], $this->linked(['entity_types' => ['event', 'person']]), 'a person has no date');
        $this->assertSame([], $this->linked(['entity_types' => ['person']]), 'only the types asked for');
    }

    #[Test]
    public function test_every_readable_linked_record_is_listed_after_one_the_caller_may_not_read(): void
    {
        $colleague = IdentityUser::create([
            'record_id' => 'user-ep-cal-linked-colleague', 'partition_id' => self::P, 'username' => 'epcallinkedcolleague',
            'email' => 'epcallinkedcolleague@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        DB::table('events')->insert([
            'record_id' => 'event-a-private', 'partition_id' => self::P, 'is_public' => false, 'created_by' => $colleague->record_id,
            'deleted' => 0, 'title' => 'Private', 'start_date' => '2030-06-05', 'end_date' => '2030-06-05', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->event('event-b-briefing', 'Briefing', '2030-06-12');
        $this->event('event-c-cleanup', 'Cleanup', '2030-06-20');
        $this->plan = EventPlan::create([
            'record_id' => 'ep-cal-linked-plan-2', 'partition_id' => self::P, 'title' => 'Plan 2', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        // the unreadable record's node first (insertion and record_id order alike)
        foreach (['event-a-private', 'event-b-briefing', 'event-c-cleanup'] as $id) {
            EventPlanNode::create([
                'record_id' => "node-2-{$id}", 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
                'entity_type' => 'event', 'entity_id' => $id, 'x' => 0, 'y' => 0,
            ]);
        }

        $titles = $this->linked([]);
        sort($titles);
        $this->assertSame(['Briefing', 'Cleanup'], $titles);
    }

    /**
     * A linked node that adds nothing - its record gone, a record without a date, a date outside the
     * range - does not end the list: the dated record linked after them is still shown
     * (CalendarService::getLinkedEventsFromNodes(); MUT8-INV, 2026-12-08: the record shown was
     * always linked first).
     */
    #[Test]
    public function test_a_linked_record_that_adds_nothing_does_not_end_the_list(): void
    {
        $this->event('event-z-late', 'Late briefing', '2030-06-25');
        $this->plan = EventPlan::create([
            'record_id' => 'ep-cal-linked-plan-3', 'partition_id' => self::P, 'title' => 'Plan 3', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        // the three that add nothing first (insertion and record_id order alike)
        foreach ([
            'a' => ['event', 'event-that-is-gone'], 'b' => ['person', 'person-cal-linked'],
            'c' => ['event', 'event-out-of-range'], 'd' => ['event', 'event-z-late'],
        ] as $key => [$type, $id]) {
            EventPlanNode::create([
                'record_id' => "node-3{$key}-{$id}", 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
                'entity_type' => $type, 'entity_id' => $id, 'x' => 0, 'y' => 0,
            ]);
        }

        $this->assertSame(['Late briefing'], $this->linked(['entity_types' => ['event', 'person']]));
    }

    /**
     * A readable linked record of a type without dates (a budget) does not end the list either: the
     * event linked with it is still shown. (The plan's nodes are read by type, then record:
     * unique_entity_per_plan; a budget's node comes before an event's. MUT8-INV, 2026-12-11: the
     * person of the test above comes after the events, so it could not show this.)
     */
    #[Test]
    public function test_a_readable_record_without_a_date_does_not_end_the_list(): void
    {
        DB::table('budgets')->insert([
            'record_id' => 'budget-cal-linked', 'name' => 'Gala budget', 'partition_id' => self::P,
            'created_by' => $this->member->record_id, 'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->event('event-z-late', 'Late briefing', '2030-06-25');
        $this->plan = EventPlan::create([
            'record_id' => 'ep-cal-linked-plan-4', 'partition_id' => self::P, 'title' => 'Plan 4', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        foreach (['budget' => 'budget-cal-linked', 'event' => 'event-z-late'] as $type => $id) {
            EventPlanNode::create([
                'record_id' => "node-4-{$id}", 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
                'entity_type' => $type, 'entity_id' => $id, 'x' => 0, 'y' => 0,
            ]);
        }

        $this->assertSame(['Late briefing'], $this->linked(['entity_types' => ['budget', 'event']]));
        $this->assertSame([], $this->linked(['entity_types' => ['budget']]), 'the budget itself is not on the calendar');
    }

    /** A linked record without a date is not put on the calendar at all, not on today either. */
    #[Test]
    public function test_a_linked_record_without_a_date_is_not_put_on_today(): void
    {
        $this->assertSame([], $this->linked([
            'entity_types' => ['person'],
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]));
    }
}
