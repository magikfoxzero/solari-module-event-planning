<?php

namespace NewSolari\EventPlanning\Services;

use NewSolari\Core\Support\ArrayShape;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * @phpstan-type CalendarEvent array{id: string, type: string, title: mixed, description: mixed, start_date: string, end_date: mixed, all_day: bool, color: string, entity_type: string, entity_id: string, is_recurring: bool, metadata: array<string, mixed>, node_id?: string, pattern_id?: string}
 */
class CalendarService
{
    /**
     * @param  (\Closure(object $entity, EventPlanNode $node): bool)|null  $canReadLinked  whether the
     *         viewer may read a node's linked record; an unreadable one is left off the calendar
     *         (its title, description, dates and status were shown to anyone who could read the
     *         plan). Null: every linked record is shown.
     */
    public function __construct(private ?\Closure $canReadLinked = null)
    {
    }

    /**
     * Get all calendar events for a date range: whole days, from $startDate's date to $endDate's
     * (each the date in its own timezone; the calendar endpoint gives the plan's). The days are
     * read as midnight to 23:59:59 in the app's timezone, as every view's range and the dates
     * compared with it are (date casts). The bounds were used as given, so a start with a time of
     * day dropped that day's occurrences (found 2026-11-30, CalendarRangeByDateTest).
     *
     * @param EventPlan $eventPlan
     * @param Carbon $startDate
     * @param Carbon $endDate
     * @param list<string> $entityTypes Filter by entity types
     * @return list<CalendarEvent>
     */
    public function getEventsForDateRange(
        EventPlan $eventPlan,
        Carbon $startDate,
        Carbon $endDate,
        array $entityTypes = []
    ): array {
        $events = [];
        $startDate = Carbon::parse($startDate->toDateString())->startOfDay();
        $endDate = Carbon::parse($endDate->toDateString())->endOfDay();

        // 1. Get the event plan itself if it falls within range
        // (event_plans has start_date/end_date/start_time/end_time; event_date never existed, so plans never showed)
        $planStart = $eventPlan->start_date;
        if ($planStart !== null) {
            $eventDate = Carbon::parse($planStart);
            if ($eventDate->between($startDate, $endDate)) {
                $events[] = $this->formatEventPlanEvent($eventPlan, $planStart);
            }
        }

        // 2. Get linked events from nodes
        $linkedEvents = $this->getLinkedEventsFromNodes($eventPlan, $startDate, $endDate, $entityTypes);
        $events = array_merge($events, $linkedEvents);

        // 3. Get recurring event instances
        $recurringEvents = $this->getRecurringEventInstances($eventPlan, $startDate, $endDate);
        $events = array_merge($events, $recurringEvents);

        // Sort by date
        usort($events, function ($a, $b) {
            return strcmp($a['start_date'], $b['start_date']);
        });

        return $events;
    }

    /**
     * Get events for a specific day
     *
     * @return list<CalendarEvent>
     */
    public function getDayEvents(EventPlan $eventPlan, Carbon $date): array
    {
        return $this->getEventsForDateRange(
            $eventPlan,
            $date->copy()->startOfDay(),
            $date->copy()->endOfDay()
        );
    }

    /**
     * Get events for a week
     *
     * @return list<CalendarEvent>
     */
    public function getWeekEvents(EventPlan $eventPlan, Carbon $date): array
    {
        return $this->getEventsForDateRange(
            $eventPlan,
            $date->copy()->startOfWeek(),
            $date->copy()->endOfWeek()
        );
    }

    /**
     * Get events for a month
     *
     * @return list<CalendarEvent>
     */
    public function getMonthEvents(EventPlan $eventPlan, int $year, int $month): array
    {
        $startDate = $this->monthStart($year, $month);
        $endDate = $startDate->copy()->endOfMonth()->endOfDay();

        return $this->getEventsForDateRange($eventPlan, $startDate, $endDate);
    }

    /**
     * Get calendar month data with days and events
     *
     * @return array{year: int, month: int, month_name: string, weeks: list<list<array{date: string, day: int, is_current_month: bool, is_today: bool, is_weekend: bool, events: list<CalendarEvent>}>>, total_events: int}
     */
    public function getMonthCalendarData(EventPlan $eventPlan, int $year, int $month): array
    {
        $startDate = $this->monthStart($year, $month);
        $endDate = $startDate->copy()->endOfMonth();

        // Get all events for the month
        $events = $this->getMonthEvents($eventPlan, $year, $month);

        // Group events by date
        $eventsByDate = [];
        foreach ($events as $event) {
            $dateKey = Carbon::parse($event['start_date'])->format('Y-m-d');
            if (!isset($eventsByDate[$dateKey])) {
                $eventsByDate[$dateKey] = [];
            }
            $eventsByDate[$dateKey][] = $event;
        }

        // Build calendar grid (include days from prev/next month to fill weeks)
        // Use Sunday (0) as start of week to match frontend expectations
        $calendarStartDate = $startDate->copy()->startOfWeek(Carbon::SUNDAY);
        $calendarEndDate = $endDate->copy()->endOfWeek(Carbon::SATURDAY);

        $days = [];
        // today in the plan's timezone, the zone its dates and times are in (isToday() was the
        // server's UTC today: tomorrow every evening in the Americas)
        $today = Carbon::now($this->planTimezone($eventPlan))->toDateString();

        // every day from the first to the last, as CarbonPeriod::create() gave them (its
        // iterator is untyped)
        for ($date = $calendarStartDate->copy(); $date->lte($calendarEndDate); $date->addDay()) {
            $dateKey = $date->format('Y-m-d');
            $days[] = [
                'date' => $dateKey,
                'day' => $date->day,
                'is_current_month' => $date->month === $month,
                'is_today' => $dateKey === $today,
                'is_weekend' => $date->isWeekend(),
                'events' => $eventsByDate[$dateKey] ?? [],
            ];
        }

        // Group into weeks
        $weeks = array_chunk($days, 7);

        return [
            'year' => $year,
            'month' => $month,
            'month_name' => $startDate->format('F'),
            'weeks' => $weeks,
            'total_events' => count($events),
        ];
    }

    /**
     * Midnight on the first of $year-$month (Carbon::create() is typed nullable: it returns null
     * where it cannot build the date instead of throwing).
     */
    private function monthStart(int $year, int $month): Carbon
    {
        $start = Carbon::create($year, $month, 1);
        if ($start === null) {
            throw new \InvalidArgumentException("Not a month: {$year}-{$month}");
        }

        return $start->startOfDay();
    }

    /**
     * The plan's timezone, or the app's when it has none or PHP doesn't know it
     * (EventPlan::timezoneName(), which this was).
     */
    protected function planTimezone(EventPlan $eventPlan): string
    {
        return $eventPlan->timezoneName();
    }

    /**
     * Get linked events from canvas nodes
     *
     * @param list<string> $entityTypes
     * @return list<CalendarEvent>
     */
    protected function getLinkedEventsFromNodes(
        EventPlan $eventPlan,
        Carbon $startDate,
        Carbon $endDate,
        array $entityTypes = []
    ): array {
        $events = [];

        // Get nodes with event-like entities
        $query = $eventPlan->nodes();

        if (!empty($entityTypes)) {
            $query->whereIn('entity_type', $entityTypes);
        } else {
            // Default: look for events and tasks which have dates
            $query->whereIn('entity_type', ['event', 'task']);
        }

        $nodes = $query->get();

        foreach ($nodes as $node) {
            $entity = $node->resolveEntity();
            if (!$entity) {
                continue;
            }
            if ($this->canReadLinked && ! ($this->canReadLinked)($entity, $node)) {
                continue;
            }

            // Check if entity has a date field (a date cast: a Carbon; else the stored text)
            $dateField = $this->getEntityDateField($node->entity_type);
            $value = $dateField ? $entity->getAttribute($dateField) : null;
            if ($value instanceof \DateTimeInterface) {
                $entityDate = Carbon::instance($value);
            } elseif (is_string($value) && $value !== '') {
                $entityDate = Carbon::parse($value);
            } else {
                continue;
            }

            if (!$entityDate->between($startDate, $endDate)) {
                continue;
            }

            $events[] = $this->formatNodeEvent($node, $entity, $entityDate);
        }

        return $events;
    }

    /**
     * Get the date field name for an entity type
     */
    protected function getEntityDateField(string $entityType): ?string
    {
        return match ($entityType) {
            'event' => 'start_date',
            'task' => 'due_date',
            'invoice' => 'due_date',
            default => null,
        };
    }

    /**
     * Get recurring event instances in date range
     *
     * @return list<CalendarEvent>
     */
    protected function getRecurringEventInstances(
        EventPlan $eventPlan,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $events = [];

        $patterns = RecurringEventPattern::where('event_plan_id', $eventPlan->record_id)->get();

        foreach ($patterns as $pattern) {
            $occurrences = $this->getPatternOccurrencesInRange($pattern, $startDate, $endDate);
            foreach ($occurrences as $occurrence) {
                $events[] = $this->formatRecurringEvent($pattern, $occurrence);
            }
        }

        return $events;
    }

    /**
     * Get pattern occurrences within a date range
     *
     * @return list<Carbon>
     */
    protected function getPatternOccurrencesInRange(
        RecurringEventPattern $pattern,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $occurrences = [];

        $patternStart = Carbon::parse($pattern->start_date);

        // From the range's start (or the pattern's, when later): getNextOccurrences() keeps the
        // pattern's own weekdays, days, interval and max_occurrences from any day. It did not,
        // and calculateSearchStart() moved the search to a guessed first occurrence instead,
        // which lost some (found 2026-11-30, CalendarServiceRecurringTest): a weekly [Wed, Mon]
        // pattern searched from the range's first Wednesday, past its Monday; a monthly one from
        // "next month, that day" with Carbon's overflowing addMonth() (Jan 31 + 1 month is Mar 2
        // in 2028, past Feb 2); and max_occurrences counted again in every range.
        $searchStart = $patternStart->isAfter($startDate) ? $patternStart : $startDate->copy();

        // If the search start is already past the end date, no occurrences
        if ($searchStart->isAfter($endDate)) {
            return $occurrences;
        }

        // Use the model's getNextOccurrences with a larger limit
        $allOccurrences = $pattern->getNextOccurrences(365, $searchStart);

        foreach ($allOccurrences as $occurrence) {
            if ($occurrence->isAfter($endDate)) {
                break;
            }
            if ($occurrence->between($startDate, $endDate)) {
                $occurrences[] = $occurrence;
            }
        }

        return $occurrences;
    }

    /**
     * Format the main event plan as a calendar event
     *
     * @return CalendarEvent
     */
    protected function formatEventPlanEvent(EventPlan $eventPlan, \Carbon\CarbonInterface $startDate): array
    {
        return [
            'id' => $eventPlan->record_id,
            'type' => 'event_plan',
            'title' => $eventPlan->title,
            'description' => $eventPlan->description,
            // Real columns: start_date/end_date (date casts) plus optional start_time/end_time.
            // $startDate is the plan's start_date (only a plan that has one is on the calendar).
            'start_date' => trim($startDate->format('Y-m-d').' '.$eventPlan->start_time),
            'end_date' => $eventPlan->end_date ? trim($eventPlan->end_date->format('Y-m-d').' '.$eventPlan->end_time) : null,
            'all_day' => empty($eventPlan->start_time),
            'color' => $this->getEventTypeColor($eventPlan->event_type ?? ''), // event_type is nullable; null would TypeError
            'entity_type' => 'event_plan',
            'entity_id' => $eventPlan->record_id,
            'is_recurring' => false,
            'metadata' => [
                'event_type' => $eventPlan->event_type,
                // the venue column (added 2026-11-29): the timeline and calendar views show
                // metadata.venue, which was never set while only venue_place_id existed
                'venue' => $eventPlan->venue,
                'venue_place_id' => $eventPlan->venue_place_id,
                'status' => $eventPlan->status,
            ],
        ];
    }

    /**
     * Format a linked node entity as a calendar event
     *
     * @param object $entity the node's linked record (EventPlanNode::resolveEntity())
     * @return CalendarEvent
     */
    protected function formatNodeEvent(EventPlanNode $node, $entity, Carbon $date): array
    {
        $endDate = null;
        if (isset($entity->end_date)) {
            $endDate = $entity->end_date;
        }

        return [
            'id' => $node->record_id,
            'type' => 'linked_entity',
            'title' => $node->display_label ?? $entity->name ?? $entity->title ?? 'Untitled',
            'description' => $entity->description ?? null,
            'start_date' => $date->toDateTimeString(),
            'end_date' => $endDate,
            'all_day' => true,
            'color' => $this->getEntityTypeColor($node->entity_type),
            'entity_type' => $node->entity_type,
            'entity_id' => $node->entity_id,
            'node_id' => $node->record_id,
            'is_recurring' => false,
            'metadata' => [
                'status' => $entity->status ?? null,
            ],
        ];
    }

    /**
     * Format a recurring pattern occurrence as a calendar event
     *
     * @return CalendarEvent
     */
    protected function formatRecurringEvent(RecurringEventPattern $pattern, Carbon $date): array
    {
        $template = $pattern->event_template ?? [];

        return [
            'id' => $pattern->record_id . '_' . $date->format('Y-m-d'),
            'type' => 'recurring',
            'title' => $template['title'] ?? $pattern->name,
            'description' => $template['description'] ?? null,
            'start_date' => $date->toDateTimeString(),
            'end_date' => null,
            'all_day' => true,
            'color' => ArrayShape::stringOrNull($template, 'color') ?? '#8b5cf6',
            'entity_type' => 'recurring_event',
            'entity_id' => $pattern->record_id,
            'pattern_id' => $pattern->record_id,
            'is_recurring' => true,
            'metadata' => [
                'recurrence_type' => $pattern->recurrence_type,
                'pattern_name' => $pattern->name,
            ],
        ];
    }

    /**
     * Get color for event type
     */
    protected function getEventTypeColor(string $eventType): string
    {
        return match ($eventType) {
            'wedding' => '#ec4899',
            'conference' => '#6366f1',
            'party' => '#f59e0b',
            'corporate' => '#64748b',
            'meeting' => '#06b6d4',
            'social' => '#22c55e',
            'fundraiser' => '#a855f7',
            default => '#3b82f6',
        };
    }

    /**
     * Get color for entity type
     */
    protected function getEntityTypeColor(string $entityType): string
    {
        return match ($entityType) {
            'event' => '#f59e0b',
            'task' => '#ef4444',
            'person' => '#3b82f6',
            'place' => '#22c55e',
            'invoice' => '#a855f7',
            'budget' => '#14b8a6',
            default => '#6b7280',
        };
    }
}
