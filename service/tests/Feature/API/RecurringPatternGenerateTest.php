<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Generating events from a recurring pattern wrote attributes the events table does not have
 * (all_day, tags, source_pattern_id), which Event's $fillable dropped without a word, and put the
 * template's times into start_date, a date column. So (reproduced 2026-11-29):
 *  - every generated event lost its times: start_time/end_time were never set, start_date held
 *    "2026-12-10 09:00:00" on SQLite and was truncated to the date on MySQL;
 *  - deleteGeneratedEvents() looked the events up by source_pattern_id, which was never stored
 *    (and on MySQL was an unknown column), so a pattern's events were never cleaned up;
 *  - a template without an end_time or duration_hours left end_date (NOT NULL) null: generate
 *    was a 500;
 *  - the status was 'scheduled', which is not an event status (planned, confirmed, cancelled,
 *    completed).
 * Generation now writes start_time/end_time, is_all_day, end_date, the plan's timezone (the
 * template's times are its wall-clock times; events defaulted to UTC) and the pattern link
 * (events.source_pattern_id, added by the events module's 2026_11_29_000000 migration).
 */
class RecurringPatternGenerateTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-gen', 'name' => 'GEN', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-gen', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-gen-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->mayDeleteEvents($group);
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-gen-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epgenplanner', 'email' => 'epgenplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /**
     * A plan with one daily pattern starting 2026-12-10; returns [plan id, pattern id].
     *
     * @param  array<string, mixed>  $template
     * @return array{string, string}
     */
    private function planWithPattern(array $template): array
    {
        $plan = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10', 'timezone' => 'America/Chicago']);
        $plan->assertStatus(201);
        $planId = $plan->json('result.event_plan.record_id');

        $pattern = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Standup', 'recurrence_type' => 'daily', 'start_date' => '2026-12-10',
            'event_template' => $template,
        ]);
        $this->assertSame(201, $pattern->status(), $pattern->getContent());

        return [$planId, $pattern->json('result.pattern.record_id')];
    }

    /** @return list<object> the generated rows, oldest first */
    private function generate(string $planId, string $patternId, int $limit): array
    {
        $response = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate", ['limit' => $limit]);
        $this->assertSame(200, $response->status(), 'generate: '.$response->getContent());
        $this->assertSame($limit, $response->json('result.generated_count'));

        return DB::table('events')->where('source_plugin', 'event-planning-meta-app')
            ->orderBy('start_date')->get()->all();
    }

    /**
     * A date column's value as the date: MySQL returns '2026-12-10'; on SQLite the date cast
     * stores '2026-12-10 00:00:00'. Any other time in it is a time written into the date.
     */
    private function day(mixed $value): string
    {
        $this->assertIsString($value);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}( 00:00:00)?$/', $value, 'a date column holds no time');

        return substr($value, 0, 10);
    }

    public function test_generated_events_carry_the_template_times_and_the_pattern_link(): void
    {
        [$planId, $patternId] = $this->planWithPattern([
            'title' => 'Standup {day}', 'start_time' => '09:00', 'end_time' => '10:30', 'location' => 'Room 1',
        ]);

        $rows = $this->generate($planId, $patternId, 2);

        $this->assertCount(2, $rows);
        foreach ([['2026-12-10', 'Standup Thursday'], ['2026-12-11', 'Standup Friday']] as $i => [$date, $title]) {
            $row = $rows[$i];
            $this->assertSame($title, $row->title);
            $this->assertSame($date, $this->day($row->start_date));
            $this->assertSame('09:00:00', $row->start_time);
            $this->assertSame($date, $this->day($row->end_date));
            $this->assertSame('10:30:00', $row->end_time);
            $this->assertSame('America/Chicago', $row->timezone, "the template's times are the plan's wall-clock times");
            $this->assertEquals(0, $row->is_all_day);
            $this->assertSame('planned', $row->status, 'an event status (planned, confirmed, cancelled, completed)');
            $this->assertSame('Room 1', $row->location);
            $this->assertSame($patternId, $row->source_pattern_id);
            $this->assertSame($planId, $row->source_record_id);
        }
        $this->assertSame(2, DB::table('event_plan_nodes')->where('event_plan_id', $planId)->where('entity_type', 'event')->count());
    }

    public function test_delete_generated_events_removes_the_patterns_events_and_their_nodes(): void
    {
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Standup', 'start_time' => '09:00', 'end_time' => '09:15']);
        [, $otherPatternId] = $this->planWithPattern(['title' => 'Other', 'start_time' => '12:00', 'end_time' => '13:00']);
        $this->generate($planId, $patternId, 3);
        // a second run's event goes too: from the 20th (generating the 10th again adds nothing
        // since 2026-11-30, test_generating_again_skips_the_dates_the_pattern_already_has)
        $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate", ['limit' => 1, 'start_from' => '2026-12-20'])
            ->assertOk()->assertJsonPath('result.generated_count', 1);
        $otherPlanId = RecurringEventPattern::findOrFail($otherPatternId)->event_plan_id;
        $this->as()->postJson("/api/event-plans/{$otherPlanId}/recurring-patterns/{$otherPatternId}/generate", ['limit' => 2])->assertOk();

        $deleted = app(EventInstanceGeneratorService::class)->deleteGeneratedEvents(RecurringEventPattern::findOrFail($patternId), null, $this->planner);

        $this->assertSame(4, $deleted);
        $this->assertSame(0, DB::table('events')->where('source_pattern_id', $patternId)->where('deleted', false)->count());
        $this->assertSame(0, DB::table('event_plan_nodes')->where('event_plan_id', $planId)->where('entity_type', 'event')->count());
        // another pattern's events stay
        $this->assertSame(2, DB::table('events')->where('source_pattern_id', $otherPatternId)->where('deleted', false)->count());
        $this->assertSame(2, DB::table('event_plan_nodes')->where('event_plan_id', $otherPlanId)->where('entity_type', 'event')->count());
        // and a second run finds nothing left to delete
        $this->assertSame(0, app(EventInstanceGeneratorService::class)->deleteGeneratedEvents(RecurringEventPattern::findOrFail($patternId), null, $this->planner));
    }

    /** @return list<string> the days of the pattern's live (not deleted) events, oldest first, with repeats */
    private function liveDays(string $patternId): array
    {
        return array_map(fn ($value) => $this->day($value), DB::table('events')->where('source_pattern_id', $patternId)
            ->where('deleted', false)->orderBy('start_date')->pluck('start_date')->all());
    }

    /**
     * Generating is idempotent (decided 2026-11-30): a date that already has a live event from
     * the pattern is skipped, so generating the same range again adds nothing and a wider one
     * adds only its new dates. Each run created every date again (generate twice: two events on
     * every day). An event deleted since (deleted = true) does not count, its date is generated
     * again; another pattern's events on the same dates do not count either.
     */
    public function test_generating_again_skips_the_dates_the_pattern_already_has(): void
    {
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Standup', 'start_time' => '09:00']);
        $url = "/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate";
        $this->generate($planId, $patternId, 3);

        $again = $this->as()->postJson($url, ['limit' => 3]);
        $this->assertSame(200, $again->status(), $again->getContent());
        $this->assertSame(0, $again->json('result.generated_count'));
        $this->assertSame([], $again->json('result.events'));
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12'], $this->liveDays($patternId));
        $this->assertSame(3, DB::table('event_plan_nodes')->where('event_plan_id', $planId)->where('entity_type', 'event')->count(), 'no canvas node for a skipped date');

        $wider = $this->as()->postJson($url, ['limit' => 5]);
        $this->assertSame(2, $wider->json('result.generated_count'), $wider->getContent());
        $this->assertSame(['2026-12-13', '2026-12-14'], array_map(fn ($e) => substr($e['start_date'], 0, 10), $wider->json('result.events')));
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'], $this->liveDays($patternId));

        DB::table('events')->where('source_pattern_id', $patternId)->whereDate('start_date', '2026-12-11')->update(['deleted' => true]);
        $this->assertSame(1, $this->as()->postJson($url, ['limit' => 5])->json('result.generated_count'), 'a deleted event does not count');
        $this->assertSame(['2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'], $this->liveDays($patternId));

        $lunch = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Lunch', 'recurrence_type' => 'daily', 'start_date' => '2026-12-10', 'event_template' => ['title' => 'Lunch'],
        ]);
        $lunchId = $lunch->json('result.pattern.record_id');
        $this->assertSame(3, $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns/{$lunchId}/generate", ['limit' => 3])
            ->json('result.generated_count'), "another pattern's events on those dates do not count");
    }

    public function test_a_template_without_times_generates_all_day_events(): void
    {
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Holiday']);

        $rows = $this->generate($planId, $patternId, 1);

        $this->assertSame('2026-12-10', $this->day($rows[0]->start_date));
        $this->assertSame('2026-12-10', $this->day($rows[0]->end_date), 'end_date is NOT NULL: the day itself');
        $this->assertNull($rows[0]->start_time);
        $this->assertNull($rows[0]->end_time);
        $this->assertEquals(1, $rows[0]->is_all_day);
    }

    public function test_a_duration_or_an_earlier_end_time_ends_the_event_on_the_next_day_when_it_crosses_midnight(): void
    {
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Night shift', 'start_time' => '22:00', 'duration_hours' => 3]);
        $row = $this->generate($planId, $patternId, 1)[0];
        $this->assertSame(['2026-12-10', '22:00:00', '2026-12-11', '01:00:00'], [$this->day($row->start_date), $row->start_time, $this->day($row->end_date), $row->end_time]);

        DB::table('events')->delete();
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Late show', 'start_time' => '23:00', 'end_time' => '00:30']);
        $row = $this->generate($planId, $patternId, 1)[0];
        $this->assertSame(['2026-12-10', '23:00:00', '2026-12-11', '00:30:00'], [$this->day($row->start_date), $row->start_time, $this->day($row->end_date), $row->end_time]);

        DB::table('events')->delete();
        [$planId, $patternId] = $this->planWithPattern(['title' => 'Workshop', 'start_time' => '09:00', 'duration_hours' => 1.5]);
        $row = $this->generate($planId, $patternId, 1)[0];
        $this->assertSame(['2026-12-10', '09:00:00', '2026-12-10', '10:30:00'], [$this->day($row->start_date), $row->start_time, $this->day($row->end_date), $row->end_time]);
    }
}
