<?php

namespace NewSolari\EventPlanning\Services;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Deletion\RecentlyDeleted;
use NewSolari\Core\Entity\RecordGoneException;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Support\WallClock;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Requests\StoreRecurringPatternRequest;
use NewSolari\Events\Models\Event;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The event template (RecurringEventPattern::$event_template, StoreRecurringPatternRequest::
 * EVENT_TEMPLATE_RULES) is our stored data: it is read with ArrayShape (DataOrigin::Internal), so
 * a malformed one is a logged 500, never a TypeError.
 *
 * @phpstan-type EventInstance array{preview: bool, date: string, title: string, description: string|null, start_time: string|null, end_time: string|null, pattern_id: string, pattern_name: string}
 */
class EventInstanceGeneratorService
{
    /** events.source_plugin of every generated event: this plugin's id. */
    private const SOURCE_PLUGIN = 'event-planning-meta-app';

    /**
     * Preview instances that would be generated from a pattern
     *
     * @param RecurringEventPattern $pattern
     * @param int $limit Maximum instances to preview
     * @param Carbon|null $startFrom Start date for preview
     * @return list<EventInstance>
     */
    public function previewInstances(
        RecurringEventPattern $pattern,
        int $limit = 10,
        ?Carbon $startFrom = null
    ): array {
        $occurrences = $pattern->getNextOccurrences($limit, $startFrom);
        $instances = [];

        foreach ($occurrences as $occurrence) {
            $instances[] = $this->buildEventInstance($pattern, $occurrence, true);
        }

        return $instances;
    }

    /**
     * Generate event records from a recurring pattern: one for each of its next $limit
     * occurrences from $startFrom that does not have one yet.
     *
     * Idempotent (decided 2026-11-30): an occurrence whose date already has a live (not deleted)
     * event generated from this pattern is skipped, so generating the same range again creates
     * nothing and a wider one creates only its new dates. Each run created every date again
     * (generate twice: two events on every day). A deleted event does not count, so its date is
     * generated again; another pattern's events do not count either. Calls for the same pattern
     * run one at a time (the pattern row is locked), so two at once create each date once.
     *
     * @param RecurringEventPattern $pattern
     * @param int $limit Maximum events to generate
     * @param Carbon|null $startFrom Start date
     * @param bool $addToCanvas Whether to add generated events to the canvas
     * @return list<Event> the events this call created (none for a date that had one)
     *
     * @throws RecordGoneException the pattern is deleted (or purged): nothing created or written
     */
    public function generateFromPattern(
        RecurringEventPattern $pattern,
        int $limit = 10,
        ?Carbon $startFrom = null,
        bool $addToCanvas = true
    ): array {
        $eventPlan = $pattern->eventPlan;
        if ($eventPlan === null) {
            throw new \RuntimeException("Recurring pattern {$pattern->record_id} has no event plan");
        }

        // DB::transaction() rolls back on any Throwable: the catch (\Exception) + rollBack() it
        // replaces left the transaction open on an \Error
        return DB::transaction(function () use ($limit, $startFrom, $pattern, $eventPlan, $addToCanvas): array {
            // one generate at a time per pattern (decided 2026-11-30): the pattern row FOR UPDATE,
            // first in the transaction, so a second call waits here until this one commits, and
            // its read below (its first plain read: its snapshot) sees this one's events. Two
            // calls both read none and both created every date (found 2026-11-30, on MySQL,
            // RecurringPatternGenerateConcurrencyMySqlTest). On SQLite lockIfLive() takes the
            // database's write lock first. A pattern deleted since the caller read it (on its own
            // or with its plan) is refused and nothing is created or written: its events were
            // generated and its last_generated_date written into the deleted row (D8C-R,
            // DECISIONS-8C). The dates and the events are the locked row's.
            $locked = $pattern->lockIfLive() ?? throw new RecordGoneException('Recurring pattern not found');
            $occurrences = $locked->getNextOccurrences($limit, $startFrom);
            $taken = $this->generatedDays($locked, $eventPlan);
            $generatedEvents = [];
            foreach ($occurrences as $occurrence) {
                if (isset($taken[$occurrence->toDateString()])) {
                    continue; // the pattern has a live event on that date
                }
                $event = $this->createEventFromPattern($locked, $occurrence, $eventPlan);
                $generatedEvents[] = $event;

                // Add to canvas if requested
                if ($addToCanvas) {
                    $this->addEventToCanvas($event, $eventPlan);
                }
            }

            // Update last generated date
            $locked->update([
                'last_generated_date' => Carbon::now(),
            ]);
            // the caller's instance holds the row as stored, as when this wrote that instance (the route answers it)
            $pattern->setRawAttributes($locked->getAttributes(), true);

            return $generatedEvents;
        });
    }

    /**
     * The dates ('Y-m-d', as keys) that have a live (not deleted) event generated from $pattern,
     * in its plan's partition (where createEventFromPattern() puts them).
     *
     * @return array<string, true>
     */
    private function generatedDays(RecurringEventPattern $pattern, EventPlan $eventPlan): array
    {
        $days = [];
        $events = Event::query()
            ->where('source_plugin', self::SOURCE_PLUGIN)
            ->where('source_pattern_id', $pattern->record_id)
            ->where('partition_id', $eventPlan->partition_id)
            ->where('deleted', false)
            ->get(['record_id', 'start_date']);
        foreach ($events as $event) {
            $days[$event->start_date->format('Y-m-d')] = true;
        }

        return $days;
    }

    /**
     * Build an event instance object (preview mode)
     *
     * @return EventInstance
     */
    protected function buildEventInstance(
        RecurringEventPattern $pattern,
        Carbon $date,
        bool $preview = false
    ): array {
        $template = $pattern->event_template ?? [];

        return [
            'preview' => $preview,
            'date' => $date->toDateString(),
            'title' => $this->title($pattern, $template, $date),
            'description' => ArrayShape::stringOrNull($template, 'description'),
            'start_time' => $this->templateText($template, 'start_time'),
            'end_time' => $this->templateText($template, 'end_time'),
            'pattern_id' => $pattern->record_id,
            'pattern_name' => $pattern->name,
        ];
    }

    /**
     * Create an actual event record from the pattern, in its plan's partition.
     *
     * Only columns the events table has (its 0001_01_01_0009 and 2026_11_29_000000 migrations):
     * this wrote all_day, tags and source_pattern_id, which Event's $fillable dropped, and put
     * the template's times into start_date, a date column, so every generated event lost its
     * times, and a template without an end left end_date (NOT NULL) null, a 500. Now:
     *  - no start_time: an all-day event on the occurrence's date (start_date = end_date);
     *  - start_time: start_time on that date, ending at end_time (on the next day when it is
     *    earlier than the start: 22:00-01:00), else after duration_hours, else without an end
     *    time; the times are the plan's wall-clock times, so the event gets the plan's timezone;
     *  - the template's tags are not written: events have no tags.
     *
     * The wall clock is computed in UTC, which has no DST, whatever the app timezone: the
     * occurrences are midnights in the app timezone, and in a DST one setTime() moved a time in
     * its gap (02:30 was stored as 03:30) and duration_hours counted elapsed time across a change
     * (found 2026-11-30, RecurringEventGenerationPropertyTest). So duration_hours are wall-clock
     * hours, and a start in the plan's DST gap is stored as the template says (RFC 5545 3.3.5
     * reads it with the offset before the gap: later by the gap's length).
     *
     * Read in the plan's timezone (core WallClock::instant(), which the events module reads its
     * events with too), no event ends before it starts: only a start in a gap can meet an end
     * the gap's shift has passed (Chicago 2026-03-08 02:30-03:00 is 03:30-03:00 CDT); such an
     * end is the start. The event's timezone is the plan's as
     * EventPlan::timezoneName() reads it: a zone PHP does not know labelled the events with it.
     */
    protected function createEventFromPattern(
        RecurringEventPattern $pattern,
        Carbon $date,
        EventPlan $eventPlan
    ): Event {
        $template = $pattern->event_template ?? [];
        $zone = $eventPlan->timezoneName();
        $day = Carbon::parse($date->toDateString(), 'UTC');

        $startTime = null;
        $endTime = null;
        $endDate = $day->toDateString();
        $startText = $this->templateText($template, 'start_time');
        if ($startText !== null) {
            $start = $this->atTime($day, $startText);
            $end = $this->endOf($template, $day, $start);
            if ($end !== null && WallClock::instant($end->format('Y-m-d H:i:s'), $zone) < WallClock::instant($start->format('Y-m-d H:i:s'), $zone)) {
                $end = $start->copy();
            }
            $startTime = $start->format('H:i:s');
            $endTime = $end?->format('H:i:s');
            $endDate = ($end ?? $start)->toDateString();
        }

        $event = new Event([
            'record_id' => Str::uuid()->toString(),
            'partition_id' => $eventPlan->partition_id,
            'title' => $this->title($pattern, $template, $date),
            'description' => ArrayShape::stringOrNull($template, 'description'),
            'event_type' => $this->templateText($template, 'event_type') ?? 'other',
            'start_date' => $day->toDateString(),
            'start_time' => $startTime,
            'end_date' => $endDate,
            'end_time' => $endTime,
            'timezone' => $zone,
            'is_all_day' => $startText === null,
            // an event status (core ValidationRules::STATUS_EVENT); 'scheduled' is none
            'status' => 'planned',
            'location' => ArrayShape::stringOrNull($template, 'location'),
            'notes' => "Generated from recurring pattern: {$pattern->name}",
            'source_plugin' => self::SOURCE_PLUGIN,
            'source_record_id' => $eventPlan->record_id,
            'created_by' => $eventPlan->created_by,
        ]);
        // the link deleteGeneratedEvents() follows; not fillable, so no request can set it
        $event->forceFill(['source_pattern_id' => $pattern->record_id]);
        $event->save();

        return $event;
    }

    /**
     * The occurrence's title: the template's (or the pattern's name) with {date} and {day}
     * filled in.
     *
     * @param  array<array-key, mixed>  $template
     */
    private function title(RecurringEventPattern $pattern, array $template, Carbon $date): string
    {
        $title = $this->templateText($template, 'title') ?? $pattern->name;

        return str_replace(['{date}', '{day}'], [$date->format('M j, Y'), $date->format('l')], $title);
    }

    /**
     * A text field of the template; null when it is missing or empty.
     *
     * @param  array<array-key, mixed>  $template
     */
    private function templateText(array $template, string $key): ?string
    {
        $value = ArrayShape::stringOrNull($template, $key);

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * $day at a template time ('H:i'; older templates may hold any time Carbon reads). Parsed in
     * UTC: in a DST app timezone, on its change day, '02:30' is today's 03:30.
     */
    private function atTime(Carbon $day, string $time): Carbon
    {
        $parsed = Carbon::parse($time, 'UTC');

        return $day->copy()->setTime($parsed->hour, $parsed->minute);
    }

    /**
     * When a timed occurrence starting at $start ends: at end_time (the next day when that is
     * earlier than the start), else after duration_hours, else null (no end time). A stored duration
     * outside the request's range (StoreRecurringPatternRequest::DURATION_HOURS_MIN/MAX) is malformed.
     *
     * @param  array<array-key, mixed>  $template
     */
    private function endOf(array $template, Carbon $day, Carbon $start): ?Carbon
    {
        $endText = $this->templateText($template, 'end_time');
        if ($endText !== null) {
            $end = $this->atTime($day, $endText);

            return $end->lt($start) ? $end->addDay() : $end;
        }

        $duration = $template['duration_hours'] ?? null;
        // the rule is 'numeric', so a form-encoded request stored "1.5" as text
        $hours = is_string($duration) && is_numeric($duration)
            ? (float) $duration
            : ArrayShape::numberOrNull($template, 'duration_hours');

        if ($hours === null) {
            return null;
        }
        // the range the request allows: other code wrote anything else, and past it the minutes are no
        // length at all (3.07e17 hours wrapped to 4096 minutes under an (int); 153722867280912930 hours
        // ended a minute before the start; '1e400' is infinite), so nothing is generated from it
        if ($hours < StoreRecurringPatternRequest::DURATION_HOURS_MIN || $hours > StoreRecurringPatternRequest::DURATION_HOURS_MAX) {
            throw new MalformedDataException(DataOrigin::Internal, 'duration_hours',
                'a number of hours from '.StoreRecurringPatternRequest::DURATION_HOURS_MIN.' to '.StoreRecurringPatternRequest::DURATION_HOURS_MAX,
                var_export($duration, true));
        }

        return $start->copy()->addMinutes(round($hours * 60));
    }

    /**
     * Add an event to the canvas as a node
     */
    protected function addEventToCanvas(Event $event, EventPlan $eventPlan): EventPlanNode
    {
        // Calculate position (spread events on the canvas)
        $existingCount = $eventPlan->nodes()->count();
        $row = floor($existingCount / 4);
        $col = $existingCount % 4;

        $x = 100 + ($col * 250);
        $y = 100 + ($row * 150);

        return EventPlanNode::create([
            'record_id' => Str::uuid()->toString(),
            'partition_id' => $eventPlan->partition_id,
            'event_plan_id' => $eventPlan->record_id,
            'entity_type' => 'event',
            'entity_id' => $event->record_id,
            'x' => $x,
            'y' => $y,
            'width' => 200,
            'height' => 100,
            'z_index' => $existingCount,
            'is_pinned' => false,
            'is_collapsed' => false,
        ]);
    }

    /**
     * Delete the events generated from a pattern that $user may delete (and their canvas nodes); returns
     * how many.
     *
     * May delete: as the events module has it (its DELETE route's permission, on an app that is open to
     * them, and the event's own access rule), asked of the event's locked row. The others stay as they
     * are, and are not told of: whoever may change a plan need not be able to read its events, and they
     * were deleted with it and then named to the caller in Recently deleted (2026-12-25). They keep
     * source_pattern_id, as the events that have started always did: the pattern is deleted softly, so its
     * row is still there, and a pattern that is restored does not generate them a second time.
     *
     * By events.source_pattern_id, which createEventFromPattern() sets. It looked them up by that
     * column before it existed (the value was never stored), so it never found any.
     *
     * $from: only the events that start at or after that instant; null: all of them. An event's
     * start is its start_date at its start_time, or midnight for an all-day one (so today's
     * all-day event has started), read in the plan's timezone: they are the plan's wall-clock
     * date and time (createEventFromPattern()). destroyRecurringPattern() passes now, so a
     * deleted pattern's events that have not started go with it and the ones that have, which
     * may carry attendance or history, stay (decided 2026-11-29).
     *
     * The starts are compared with $from as instants (WallClock::instant(), to the microsecond). Comparing
     * the wall clocks (date, then 'H:i:s') is not the same order (found 2026-11-30,
     * RecurringEventGenerationPropertyTest): $from's microseconds were dropped (an event that
     * started 1 µs before now was deleted), an all-day event was never at its midnight, and a
     * start in a DST gap or in the repeated hour was judged by the wall clock, not the instant it
     * names (Chicago 2026-03-08 02:30 is 08:30Z, kept for $from 08:15Z = 03:15; 2026-11-01 01:30
     * is 06:30Z, deleted for $from 07:15Z = 01:15 CST). The query takes the days from two before
     * $from's day in the plan's timezone (a change moves a wall clock by at most a day, Apia's of
     * 2011-12-30: one day before is enough, two is a margin), the comparison picks among them.
     *
     * Deleted as the events module deletes an event (MiniAppBase::deleteDataItem():
     * deleteWithValidation(), a soft delete whose deleting hooks also soft-delete its
     * relationships and shares, and whose cascade its participants), which records $user as
     * deleted_by (Event's $fillable lists it; until 2026-11-29 it did not, and this set it by
     * forceFill()).
     *
     * @throws \RuntimeException when $from is given and the pattern has no event plan (no timezone)
     */
    public function deleteGeneratedEvents(RecurringEventPattern $pattern, ?Carbon $from, IdentityUserContract $user): int
    {
        $query = Event::query()
            ->where('source_plugin', self::SOURCE_PLUGIN)
            ->where('source_pattern_id', $pattern->record_id)
            ->where('partition_id', $pattern->partition_id);
        $zone = 'UTC'; // read only with a $from
        if ($from !== null) {
            $eventPlan = $pattern->eventPlan;
            if ($eventPlan === null) {
                throw new \RuntimeException("Recurring pattern {$pattern->record_id} has no event plan");
            }
            $zone = $eventPlan->timezoneName();
            // two days before $from's day there, counted on the calendar (in UTC: in the zone,
            // 2011-12-31 09:00 less a day is a wall clock Apia skipped, read back as the 31st)
            $since = Carbon::parse($from->copy()->setTimezone($zone)->toDateString(), 'UTC')->subDays(2)->toDateString();
            // whereDate(): SQLite stores the date cast as '2026-12-10 00:00:00', MySQL as '2026-12-10'
            $query->whereDate('start_date', '>=', $since);
        }

        // DB::transaction() rolls back on any Throwable (an \Error left the manual one open)
        return \NewSolari\Core\Database\WriteLock::transaction(EventPlanNode::class, function () use ($query, $pattern, $user, $from, $zone): int {
            $deletedCount = 0;
            $events = RecentlyDeleted::types()['events'];

            foreach ($query->get() as $found) {
                $event = $found->lockIfLive();
                if ($event === null || ! RecentlyDeleted::opensTo($events, $user, $event->partition_id)
                    || ! $events->plugin->checkDataAccess($event, $user, 'delete')) {
                    continue; // gone meanwhile, or not theirs to delete
                }
                // an all-day event (start_time null) starts at midnight
                $start = $event->start_date->format('Y-m-d').' '.($event->start_time ?? '00:00:00');
                if ($from !== null && WallClock::instant($start, $zone) < $from) {
                    continue; // it has started
                }
                // Off this plan's canvas first (a hard delete: the connections' foreign keys cascade). On
                // another plan the node stays, as that of a deleted record, with what is written there: it
                // is that plan's, and a restored event is shown there again (all plans', until 2026-12-25)
                EventPlanNode::where('event_plan_id', $pattern->event_plan_id)
                    ->where('entity_type', 'event')
                    ->where('entity_id', $event->record_id)
                    ->delete();

                // Delete the event, and its participants (its guests) with it: the events
                // package's Event cascades its soft delete to them with the same deleted_by
                // (Event::$cascadeOnDelete, FIXUP-2's EVT-06, 2026-12-02). They stayed live under
                // the deleted event until 2026-12-02 (EVENTPLAN); the raw update of
                // event_participants made here then matched no row after the cascade and was
                // removed (FIXUP-4), with the deleted_at it set, which core's soft delete does
                // not use (deleted and deleted_by say it).
                $event->deleteWithValidation($user->getRecordId());
                $deletedCount++;
            }

            return $deletedCount;
        });
    }
}
