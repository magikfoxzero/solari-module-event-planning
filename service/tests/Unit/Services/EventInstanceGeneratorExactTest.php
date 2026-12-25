<?php

namespace Tests\Unit\Services;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use RuntimeException;
use Tests\TestCase;

/**
 * EventInstanceGeneratorService's exact results (MUT8-INV, wave 8, 2026-12-12): its defaults (ten
 * occurrences, on the canvas), a preview instance, where each new node goes on the canvas, the
 * minutes of duration_hours, the pattern's lock and last generated date, a pattern without a plan,
 * and deleting from a moment on. createEventFromPattern() is the seam TransactionRollsBackOnErrorTest
 * overrides: a subclass's override is the one generate calls.
 */
class EventInstanceGeneratorExactTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-gen-exact';

    private EventPlan $plan;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P, 'name' => 'Gen', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'user-ep-gen-exact', 'partition_id' => self::P, 'username' => 'epgenexact',
            'email' => 'epgenexact@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->mayDeleteEvents($this->user);
        $this->plan = EventPlan::create([
            'record_id' => 'ep-gen-exact', 'partition_id' => self::P, 'title' => 'Gen', 'status' => 'planning',
            'timezone' => 'UTC', 'created_by' => $this->user->record_id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $template */
    private function pattern(string $id, array $template): RecurringEventPattern
    {
        return RecurringEventPattern::create([
            'record_id' => $id, 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
            'name' => "Pattern {$id}", 'recurrence_type' => 'daily', 'interval_value' => 1,
            'start_date' => '2099-01-01', 'event_template' => $template,
        ]);
    }

    public function test_a_preview_is_ten_instances_each_with_the_templates_fields(): void
    {
        $pattern = $this->pattern('pat-gen-preview', [
            'title' => 'Standup', 'description' => 'Daily', 'start_time' => '10:00', 'end_time' => '11:30',
        ]);

        $preview = (new EventInstanceGeneratorService)->previewInstances($pattern);

        $this->assertCount(10, $preview);
        $this->assertSame([
            'preview' => true, 'date' => '2099-01-01', 'title' => 'Standup', 'description' => 'Daily',
            'start_time' => '10:00', 'end_time' => '11:30', 'pattern_id' => 'pat-gen-preview',
            'pattern_name' => 'Pattern pat-gen-preview',
        ], $preview[0]);
        $this->assertSame('2099-01-10', $preview[9]['date']);
    }

    public function test_generate_makes_ten_events_on_the_canvas_four_a_row_and_stamps_the_pattern(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');
        $pattern = $this->pattern('pat-gen-canvas', ['title' => 'Shift', 'start_time' => '10:00', 'event_type' => 'meeting']);
        DB::enableQueryLog();

        $events = (new EventInstanceGeneratorService)->generateFromPattern($pattern);

        // the pattern row locked in the transaction, one generate at a time: lockIfLive()'s read, by the
        // key without the scopes (a deleted pattern is refused, D8C-R)
        $lock = $pattern->newQueryWithoutScopes()->whereKey($pattern->getKey())->lockForUpdate()->limit(1)->toSql();
        $this->assertContains($lock, array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertCount(10, $events);
        $this->assertSame(['meeting'], array_values(array_unique(array_map(fn (Event $e): string => (string) $e->event_type, $events))));
        // each node 250 right of the one before, four a row, rows 150 apart, from (100, 100)
        $nodes = EventPlanNode::where('event_plan_id', $this->plan->record_id)->orderBy('z_index')->get();
        $this->assertSame([
            [100.0, 100.0], [350.0, 100.0], [600.0, 100.0], [850.0, 100.0],
            [100.0, 250.0], [350.0, 250.0], [600.0, 250.0], [850.0, 250.0],
            [100.0, 400.0], [350.0, 400.0],
        ], $nodes->map(fn (EventPlanNode $n): array => [(float) $n->x, (float) $n->y])->all());
        $this->assertSame(range(0, 9), $nodes->map(fn (EventPlanNode $n): int => (int) $n->z_index)->all());
        foreach ($nodes as $node) {
            $this->assertSame([200.0, 100.0, false, false, 'event'],
                [(float) $node->width, (float) $node->height, (bool) $node->is_pinned, (bool) $node->is_collapsed, $node->entity_type]);
        }
        $this->assertSame(array_map(fn (Event $e): string => $e->record_id, $events), $nodes->pluck('entity_id')->all());
        // last_generated_date is a date: today's
        $this->assertSame('2026-12-12', $pattern->fresh()?->last_generated_date?->format('Y-m-d'));
    }

    public function test_duration_hours_end_the_event_after_the_nearest_whole_minute(): void
    {
        $service = new EventInstanceGeneratorService;
        // 1.51 hours = 90.6 minutes: 91; 1.505 hours = 90.3 minutes: 90
        $up = $service->generateFromPattern($this->pattern('pat-gen-up', ['start_time' => '10:00', 'duration_hours' => 1.51]), 1, null, false);
        $down = $service->generateFromPattern($this->pattern('pat-gen-down', ['start_time' => '10:00', 'duration_hours' => 1.505]), 1, null, false);

        $this->assertSame(['10:00:00', '11:31:00'], [$up[0]->start_time, $up[0]->end_time]);
        $this->assertSame(['10:00:00', '11:30:00'], [$down[0]->start_time, $down[0]->end_time]);
    }

    public function test_a_subclass_override_of_create_event_from_pattern_is_the_one_generate_calls(): void
    {
        $service = new class extends EventInstanceGeneratorService
        {
            public int $calls = 0;

            protected function createEventFromPattern(RecurringEventPattern $pattern, Carbon $date, EventPlan $eventPlan): Event
            {
                $this->calls++;

                return parent::createEventFromPattern($pattern, $date, $eventPlan);
            }
        };

        $events = $service->generateFromPattern($this->pattern('pat-gen-seam', ['title' => 'Seam']), 3, null, false);

        $this->assertSame(3, $service->calls);
        $this->assertCount(3, $events);
    }

    public function test_generate_refuses_a_pattern_without_a_plan(): void
    {
        $pattern = $this->pattern('pat-gen-noplan', ['title' => 'Orphan']);
        $pattern->setRelation('eventPlan', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Recurring pattern pat-gen-noplan has no event plan');
        (new EventInstanceGeneratorService)->generateFromPattern($pattern, 1, null, false);
    }

    public function test_delete_from_a_moment_refuses_a_pattern_without_a_plan(): void
    {
        $pattern = $this->pattern('pat-gen-noplan2', ['title' => 'Orphan']);
        $pattern->setRelation('eventPlan', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Recurring pattern pat-gen-noplan2 has no event plan');
        (new EventInstanceGeneratorService)->deleteGeneratedEvents($pattern, Carbon::parse('2099-01-02 09:00:00', 'UTC'), $this->user);
    }

    public function test_delete_from_a_moment_keeps_the_timed_events_that_started_before_it(): void
    {
        $service = new EventInstanceGeneratorService;
        $pattern = $this->pattern('pat-gen-delete', ['title' => 'Timed', 'start_time' => '10:00', 'end_time' => '11:00']);
        $service->generateFromPattern($pattern, 3, null, false);

        // 2099-01-01 10:00 started before 2099-01-02 09:00; the 2nd's and the 3rd's had not
        $this->assertSame(2, $service->deleteGeneratedEvents($pattern, Carbon::parse('2099-01-02 09:00:00', 'UTC'), $this->user));
        $this->assertSame(['2099-01-01'], Event::where('source_pattern_id', 'pat-gen-delete')->where('deleted', false)->get()
            ->map(fn (Event $e): string => $e->start_date->format('Y-m-d'))->all());
    }
}
