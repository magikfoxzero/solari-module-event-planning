<?php

namespace NewSolari\EventPlanning\Models;

use NewSolari\Core\Entity\BaseEntity;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringEventPattern extends BaseEntity
{
    protected $table = 'recurring_event_patterns';
    protected $primaryKey = 'record_id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'record_id',
        'partition_id',
        'event_plan_id',
        'name',
        'recurrence_type',
        'interval_value',
        'days_of_week',
        'day_of_month',
        'week_of_month',
        'month_of_year',
        'start_date',
        'end_date',
        'max_occurrences',
        'event_template',
        'last_generated_date',
    ];

    protected $casts = [
        'interval_value' => 'integer',
        'days_of_week' => 'array',
        'day_of_month' => 'integer',
        'week_of_month' => 'integer',
        'month_of_year' => 'integer',
        'max_occurrences' => 'integer',
        'event_template' => 'array',
        'start_date' => 'date',
        'end_date' => 'date',
        'last_generated_date' => 'date',
    ];

    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'event_plan_id' => 'required|string|max:36|exists:event_plans,record_id',
        'name' => 'required|string|max:255',
        'recurrence_type' => 'required|string|in:none,daily,weekly,monthly,yearly,custom',
        'interval_value' => 'nullable|integer|min:1',
        'days_of_week' => 'nullable|array',
        'day_of_month' => self::DAY_OF_MONTH_RULE,
        'week_of_month' => self::WEEK_OF_MONTH_RULE,
        'month_of_year' => 'nullable|integer|min:1|max:12',
        'start_date' => 'required|date',
        'end_date' => 'nullable|date|after_or_equal:start_date',
        'max_occurrences' => 'nullable|integer|min:1',
        'event_template' => 'nullable|array',
        'last_generated_date' => 'nullable|date',
    ];

    /**
     * week_of_month's values (the model's, store's and update's rule): RFC 5545's BYDAY ordinal,
     * the 1st to 5th weekday of the month, or -1 for the last (decided 2026-11-30; the rules took
     * 1-5, so "the last Friday" could not be asked for).
     */
    public const WEEK_OF_MONTH_RULE = 'nullable|integer|in:-1,1,2,3,4,5';

    /**
     * day_of_month's rule (the model's, store's and update's): 1-31, and never with a
     * week_of_month (decided 2026-11-30): a monthly pattern is "the 15th" or "the 2nd Tuesday".
     * With both, day_of_month silently won (RFC 5545 would intersect them: the 2nd Tuesday that
     * is the 15th); neither is what anyone means, and the SPA never sends both. Update checks
     * the pattern it would leave (EventPlanningController::updateRecurringPattern()).
     */
    public const DAY_OF_MONTH_RULE = 'nullable|integer|min:1|max:31|prohibits:week_of_month';

    /** The message DAY_OF_MONTH_RULE's prohibits gives on store and update. */
    public const DAY_AND_WEEK_OF_MONTH_MESSAGE = 'A monthly pattern uses either a day of the month or a weekday of the month, not both.';

    /**
     * Recurrence types
     */
    public const RECURRENCE_TYPES = [
        'none' => 'One-time',
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'yearly' => 'Yearly',
        'custom' => 'Custom',
    ];

    /**
     * event_template is optional — the requests and $validations say nullable, and every reader
     * (EventInstanceGeneratorService, CalendarService) reads a missing one as "no overrides":
     * occurrences named after the pattern, all day, type 'other' — but the column is NOT NULL, so
     * a pattern created without one (or updated to null) was a 500. Null is stored as the empty
     * template, which means exactly that.
     */
    protected static function booted(): void
    {
        static::saving(function (self $pattern) {
            // False positive: Larastan types the attribute from the NOT NULL column (array), but
            // before this hook runs it is whatever was assigned, and the 'array' cast returns a
            // null as null (RecurringPatternTemplateTest saves patterns without a template).
            // @phpstan-ignore identical.alwaysFalse
            if ($pattern->event_template === null) {
                $pattern->event_template = [];
            }
        });
    }

    /**
     * Get the parent event plan
     *
     * @return BelongsTo<EventPlan, $this>
     */
    public function eventPlan(): BelongsTo
    {
        return $this->belongsTo(EventPlan::class, 'event_plan_id', 'record_id');
    }

    /**
     * The periods (days, weeks, months, years) getNextOccurrences() looks through at most: a
     * pattern that can never match (day 31 every 12 months from April) ends there with none.
     */
    private const MAX_PERIODS = 1000;

    /**
     * The pattern's first $limit occurrences on or after $startFrom's day (its date in its own
     * zone; none: the pattern's start), as midnights in the app's timezone. $startFrom is only
     * read, never changed (this advanced it in place: the caller's Carbon moved with it).
     *
     * The occurrences are the days on or after start_date (and on or before end_date) that match
     * the pattern; start_date is the first day and the interval's anchor, an occurrence only when
     * it matches. RecurrenceOccurrencesPropertyTest states the rule and checks it against a
     * day-by-day oracle; in short:
     *  - daily: every interval-th day from the start;
     *  - weekly: the days_of_week (0 = Sunday ... 6; none: the start's weekday) of every
     *    interval-th week, weeks Monday to Sunday (RFC 5545's default WKST) from the start's;
     *  - monthly: day_of_month (none: the start's day) of every interval-th month; or a
     *    week_of_month, RFC 5545's ordinal BYDAY: the nth (1-5; -1: the last) of each
     *    days_of_week weekday (none: the start's) in the month, none in a month without a 5th one
     *    (decided 2026-11-30; it was Carbon's weekOfMonth, the calendar row). Never both
     *    (DAY_OF_MONTH_RULE refuses it); a row with both anyway is read by its day_of_month;
     *  - yearly: month_of_year / day_of_month (none: the start's) of every interval-th year;
     *  - custom: every day; none: the start date alone;
     *  - a day a month does not have is skipped, not moved (RFC 5545 BYMONTHDAY): the 31st is in
     *    7 months, Feb 29 in leap years;
     *  - max_occurrences counts from the start (RFC 5545 COUNT), not from $startFrom.
     * Until 2026-11-30 it stepped from $startFrom (or the start) by the interval and tested each
     * step, so a weekly pattern saw only one weekday, a monthly day_of_month other than the
     * start's never matched, the 29th-31st drifted (Carbon's Jan 31 + 1 month is Mar 3), the
     * interval and max_occurrences were counted from $startFrom, and a $startFrom before the
     * start gave days before it.
     *
     * @return list<Carbon>
     */
    public function getNextOccurrences(int $limit = 10, ?Carbon $startFrom = null): array
    {
        $start = self::calendarDay($this->start_date->format('Y-m-d'));
        $from = $startFrom === null ? $start : self::calendarDay($startFrom->toDateString());
        $end = $this->end_date === null ? null : self::calendarDay($this->end_date->format('Y-m-d'));
        if ($limit <= 0) {
            return [];
        }

        if ($this->recurrence_type === 'none') {
            // one-time: the start date, when it is on or after $startFrom's day and the end
            return $start->greaterThanOrEqualTo($from) && ($end === null || $start->lessThanOrEqualTo($end))
                ? [self::inAppTimezone($start)] : [];
        }

        $max = $this->max_occurrences !== null && $this->max_occurrences > 0 ? $this->max_occurrences : null;
        $occurrences = [];
        $counted = 0;
        // with max_occurrences, the occurrences before $startFrom count too: look from the start
        foreach ($this->matchingDays($start, $max === null ? $from : $start) as $day) {
            if (($end !== null && $day->greaterThan($end)) || ($max !== null && $counted >= $max)) {
                break;
            }
            $counted++;
            if ($day->lessThan($from)) {
                continue;
            }
            $occurrences[] = self::inAppTimezone($day);
            if (count($occurrences) >= $limit) {
                break;
            }
        }

        return $occurrences;
    }

    /**
     * The days on or after $start that match the pattern, in order, from the interval's period
     * that holds $since (or the next one) on: at most MAX_PERIODS periods, none past 9999.
     * Calendar arithmetic in UTC, which has no DST: a day is a day.
     *
     * @return \Generator<int, CarbonImmutable>
     */
    private function matchingDays(CarbonImmutable $start, CarbonImmutable $since): \Generator
    {
        $unit = match ($this->recurrence_type) {
            'daily' => 'day',
            'weekly' => 'week',
            'monthly' => 'month',
            'yearly' => 'year',
            default => 'custom', // every day
        };
        $interval = $unit === 'custom' ? 1 : max(1, $this->interval_value ?? 1);
        $first = match ($unit) {
            'week' => $start->startOfWeek(CarbonInterface::MONDAY),
            'month' => $start->startOfMonth(),
            'year' => $start->startOfYear(),
            default => $start,
        };
        $since = $since->greaterThan($start) ? $since : $start;
        $index = match ($unit) {
            'week' => intdiv($since->startOfWeek(CarbonInterface::MONDAY)->getTimestamp() - $first->getTimestamp(), 7 * 86400),
            'month' => ($since->year - $first->year) * 12 + $since->month - $first->month,
            'year' => $since->year - $first->year,
            default => intdiv($since->getTimestamp() - $first->getTimestamp(), 86400),
        };
        $index = intdiv($index + $interval - 1, $interval) * $interval; // the interval's next period

        for ($looked = 0; $looked < self::MAX_PERIODS; $looked++, $index += $interval) {
            $period = match ($unit) {
                'week' => $first->addWeeks($index),
                'month' => $first->addMonths($index), // from a 1st: no overflow
                'year' => $first->addYears($index),
                default => $first->addDays($index),
            };
            if ($period->year > 9999) {
                return;
            }
            foreach ($this->daysIn($unit, $period, $start) as $day) {
                if ($day->greaterThanOrEqualTo($start)) {
                    yield $day;
                }
            }
        }
    }

    /**
     * The days of the period starting $period that the pattern takes, in order.
     *
     * @return list<CarbonImmutable>
     */
    private function daysIn(string $unit, CarbonImmutable $period, CarbonImmutable $start): array
    {
        $dayOfMonth = $this->day_of_month !== null && $this->day_of_month > 0 ? $this->day_of_month : null;
        switch ($unit) {
            case 'week':
                $weekdays = $this->weekdays();
                $weekdays = $weekdays === [] ? [$start->dayOfWeek] : $weekdays;
                $days = [];
                for ($i = 0; $i < 7; $i++) {
                    $day = $period->addDays($i);
                    if (in_array($day->dayOfWeek, $weekdays, true)) {
                        $days[] = $day;
                    }
                }

                return $days;

            case 'month':
                $week = $this->week_of_month;
                if ($dayOfMonth === null && $week !== null && ($week === -1 || ($week >= 1 && $week <= 5))) {
                    // RFC 5545 BYDAY with an ordinal: the nth (-1: the last) of each weekday; a
                    // month without a 5th one has none (it was Carbon's weekOfMonth, the row)
                    $weekdays = $this->weekdays();
                    $days = [];
                    foreach ($weekdays === [] ? [$start->dayOfWeek] : $weekdays as $weekday) {
                        $first = 1 + ($weekday - $period->dayOfWeek + 7) % 7; // the month's first one
                        $nth = $week === -1 ? $first + 7 * intdiv($period->daysInMonth - $first, 7) : $first + 7 * ($week - 1);
                        array_push($days, ...self::dayOfMonth($period, $nth));
                    }
                    usort($days, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a->getTimestamp() <=> $b->getTimestamp());

                    return $days;
                }

                return self::dayOfMonth($period, $dayOfMonth ?? $start->day);

            case 'year':
                $month = $this->month_of_year !== null && $this->month_of_year > 0 ? $this->month_of_year : $start->month;

                return $month > 12 ? [] : self::dayOfMonth($period->addMonths($month - 1), $dayOfMonth ?? $start->day);

            default: // a day
                return [$period];
        }
    }

    /**
     * Day $day of the month starting $monthStart; none when the month has no such day (RFC 5545
     * BYMONTHDAY: skipped, not moved).
     *
     * @return list<CarbonImmutable>
     */
    private static function dayOfMonth(CarbonImmutable $monthStart, int $day): array
    {
        return $day <= $monthStart->daysInMonth ? [$monthStart->addDays($day - 1)] : [];
    }

    /**
     * days_of_week as weekday numbers 0-6, each once, in order. The rule is 'integer|min:0|max:6'
     * per item, so a stored item may be a number or its text ("1"); anything else is no weekday.
     *
     * @return list<int>
     */
    private function weekdays(): array
    {
        $values = $this->days_of_week;
        if (! is_array($values)) {
            return [];
        }
        $weekdays = [];
        foreach ($values as $value) {
            $weekday = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 6]]);
            if ($weekday !== false && ! in_array($weekday, $weekdays, true)) {
                $weekdays[] = $weekday;
            }
        }
        sort($weekdays);

        return $weekdays;
    }

    /** A calendar date ('Y-m-d') as midnight UTC, for arithmetic on days. */
    private static function calendarDay(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC');
    }

    /** A calendar day as an occurrence: midnight in the app's timezone, as start_date's date cast reads it. */
    private static function inAppTimezone(CarbonImmutable $day): Carbon
    {
        return Carbon::parse($day->format('Y-m-d'));
    }
}
