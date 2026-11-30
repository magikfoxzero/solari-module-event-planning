<?php

namespace Tests\Unit;

use Carbon\Carbon;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use Tests\TestCase;

/**
 * RecurringEventPattern::getNextOccurrences(), the counterexamples found 2026-11-30 (each failed
 * on the code before; RecurrenceOccurrencesPropertyTest states the whole rule and checks it
 * against a day-by-day oracle):
 *  - it changed the caller's $startFrom (a mutable Carbon it advanced in place);
 *  - a weekly pattern with several weekdays matched only one of them: it stepped a week at a time
 *    from the start date, so only the start's weekday was ever looked at;
 *  - a monthly day_of_month other than the start date's day never matched (it stepped a month at
 *    a time from the start date), and a start on the 29th-31st drifted (Jan 31 + 1 month is
 *    Mar 3 in Carbon); the same for a yearly month_of_year / day_of_month and a Feb 29 start;
 *  - with a $startFrom, the interval was counted from $startFrom, not from the pattern's start
 *    (every other day from the 1st, asked from the 2nd, gave the 2nd, 4th...), and
 *    max_occurrences counted only the occurrences from $startFrom on, so the calendar showed a
 *    pattern of 3 occurrences 3 times in every month.
 */
class RecurringEventPatternOccurrencesTest extends TestCase
{
    /** @param  array<string, mixed>  $attributes */
    private static function pattern(array $attributes): RecurringEventPattern
    {
        return new RecurringEventPattern($attributes + ['name' => 'P', 'interval_value' => 1, 'event_template' => []]);
    }

    /** @return list<string> */
    private static function days(RecurringEventPattern $pattern, int $limit, ?Carbon $from = null): array
    {
        return array_map(static fn (Carbon $day): string => $day->toDateString(), $pattern->getNextOccurrences($limit, $from));
    }

    public function test_the_callers_start_from_is_not_changed(): void
    {
        foreach (['daily', 'weekly', 'monthly', 'yearly', 'none'] as $type) {
            $from = Carbon::parse('2026-01-05 15:30:00', 'America/Chicago');
            self::pattern(['recurrence_type' => $type, 'start_date' => '2026-01-01'])->getNextOccurrences(3, $from);
            $this->assertSame('2026-01-05 15:30:00.000000 America/Chicago', $from->format('Y-m-d H:i:s.u e'), $type);
        }
    }

    public function test_a_weekly_pattern_matches_each_of_its_weekdays(): void
    {
        // Mon, Wed, Fri from Monday 2026-06-01
        $this->assertSame(['2026-06-01', '2026-06-03', '2026-06-05', '2026-06-08', '2026-06-10', '2026-06-12'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '2026-06-01', 'days_of_week' => [1, 3, 5]]), 6));
        // in any order, Sunday (0) included, as text ("1" passes the 'integer' rule), duplicates
        $this->assertSame(['2026-06-05', '2026-06-07', '2026-06-12', '2026-06-14'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '2026-06-03', 'days_of_week' => ['5', 0, 5]]), 4));
        // every 2 weeks: weeks run Monday to Sunday (RFC 5545's default WKST=MO) from the start's;
        // Monday 06-01 is before the start (Wednesday 06-03), 06-08's week is skipped
        $this->assertSame(['2026-06-05', '2026-06-15', '2026-06-19', '2026-06-29'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'interval_value' => 2, 'start_date' => '2026-06-03', 'days_of_week' => [1, 5]]), 4));
        $this->assertSame(['2026-06-03', '2026-06-07', '2026-06-17', '2026-06-21'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'interval_value' => 2, 'start_date' => '2026-06-03', 'days_of_week' => [0, 3]]), 4),
            'Sunday ends the start\'s week');
        // no weekdays: the start's
        $this->assertSame(['2026-06-03', '2026-06-10'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '2026-06-03', 'days_of_week' => []]), 2));
    }

    public function test_a_monthly_day_of_month_other_than_the_starts_matches(): void
    {
        $this->assertSame(['2026-01-15', '2026-02-15', '2026-03-15'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2026-01-01', 'day_of_month' => 15]), 3));
        // before the start's day in its month: from the next month
        $this->assertSame(['2026-02-05', '2026-03-05'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2026-01-20', 'day_of_month' => 5]), 2));
    }

    /**
     * RFC 5545 BYMONTHDAY: a day the month does not have is skipped, not moved to the month's
     * last day or into the next month.
     */
    public function test_a_day_the_month_does_not_have_is_skipped(): void
    {
        $monthly = fn (string $start, ?int $day, int $limit, int $interval = 1): array => self::days(self::pattern([
            'recurrence_type' => 'monthly', 'start_date' => $start, 'day_of_month' => $day, 'interval_value' => $interval,
        ]), $limit);

        $this->assertSame(['2026-01-31', '2026-03-31', '2026-05-31', '2026-07-31', '2026-08-31', '2026-10-31'], $monthly('2026-01-01', 31, 6));
        $this->assertSame(['2026-01-30', '2026-03-30', '2026-04-30'], $monthly('2026-01-01', 30, 3), 'February has no 30th');
        $this->assertSame(['2026-01-29', '2026-03-29'], $monthly('2026-01-01', 29, 2), 'nor a 29th in 2026');
        $this->assertSame(['2028-01-29', '2028-02-29', '2028-03-29'], $monthly('2028-01-01', 29, 3), 'a leap year has');
        // the start's day (no day_of_month): Jan 31 is every 31st, not Mar 3, Apr 3... (Carbon's overflow)
        $this->assertSame(['2026-01-31', '2026-03-31', '2026-05-31'], $monthly('2026-01-31', null, 3));
        // every 2 months: the months are counted from the start's, the 30-day ones skipped
        $this->assertSame(['2026-01-31', '2026-03-31', '2026-05-31', '2026-07-31', '2027-01-31'], $monthly('2026-01-10', 31, 5, 2));
        // every 12 months in a 30-day month: never; an empty list, not a hang
        $this->assertSame([], $monthly('2026-04-10', 31, 3, 12));
    }

    public function test_a_yearly_month_and_day_other_than_the_starts_match(): void
    {
        $this->assertSame(['2026-06-10', '2027-06-10'],
            self::days(self::pattern(['recurrence_type' => 'yearly', 'start_date' => '2026-01-10', 'month_of_year' => 6]), 2));
        $this->assertSame(['2026-03-20', '2027-03-20'],
            self::days(self::pattern(['recurrence_type' => 'yearly', 'start_date' => '2026-03-01', 'day_of_month' => 20]), 2));
        // Feb 29: the leap years only (Carbon's addYears() made it Mar 1 2029, 2030...)
        $this->assertSame(['2028-02-29', '2032-02-29', '2036-02-29'],
            self::days(self::pattern(['recurrence_type' => 'yearly', 'start_date' => '2028-02-29']), 3));
    }

    /**
     * Monthly week_of_month is RFC 5545's BYDAY with an ordinal (decided 2026-11-30): the nth of
     * each days_of_week weekday (none: the start's weekday) in the month, 1-5, or -1 for the
     * last. It was Carbon's weekOfMonth, the calendar row the day is in, which no one means. A
     * month without a 5th such weekday is skipped, as a day the month does not have is.
     */
    public function test_week_of_month_is_the_nth_weekday(): void
    {
        $nth = fn (string $start, int $week, ?array $weekdays, int $limit, int $interval = 1): array => self::days(self::pattern([
            'recurrence_type' => 'monthly', 'start_date' => $start, 'week_of_month' => $week,
            'days_of_week' => $weekdays, 'interval_value' => $interval,
        ]), $limit);

        $this->assertSame(['2026-01-13', '2026-02-10', '2026-03-10'], $nth('2026-01-01', 2, [2], 3), 'the 2nd Tuesday');
        $this->assertSame(['2026-01-30', '2026-02-27', '2026-03-27'], $nth('2026-01-01', -1, [5], 3), 'the last Friday');
        $this->assertSame(['2026-03-30', '2026-06-29', '2026-08-31'], $nth('2026-01-01', 5, [1], 3), 'the 5th Monday: months without one skipped');
        $this->assertSame(['2026-07-01', '2026-07-06', '2026-08-03', '2026-08-05'], $nth('2026-06-04', 1, [3, 1], 4), 'the 1st Monday and Wednesday, in date order');
        $this->assertSame(['2026-01-13', '2026-02-10'], $nth('2026-01-13', 2, null, 2), "no weekdays: the start's (a Tuesday)");
        $this->assertSame(['2026-01-31', '2026-03-28'], $nth('2026-01-01', -1, [6], 2, 2), 'the last Saturday every 2 months');
        // a day_of_month with it is refused (RecurringEventPattern::DAY_OF_MONTH_RULE,
        // RecurringPatternWeekOfMonthTest), so no pattern has both
    }

    public function test_the_interval_and_max_occurrences_count_from_the_patterns_start(): void
    {
        $everyOther = self::pattern(['recurrence_type' => 'daily', 'interval_value' => 2, 'start_date' => '2026-01-01']);
        $this->assertSame(['2026-01-03', '2026-01-05'], self::days($everyOther, 2, Carbon::parse('2026-01-02')));

        $fortnightly = self::pattern(['recurrence_type' => 'weekly', 'interval_value' => 2, 'start_date' => '2026-06-01']);
        $this->assertSame(['2026-06-15', '2026-06-29'], self::days($fortnightly, 2, Carbon::parse('2026-06-08')));

        $quarterly = self::pattern(['recurrence_type' => 'monthly', 'interval_value' => 3, 'start_date' => '2026-01-15']);
        $this->assertSame(['2026-04-15', '2026-07-15'], self::days($quarterly, 2, Carbon::parse('2026-02-01')));

        $five = self::pattern(['recurrence_type' => 'daily', 'start_date' => '2026-01-01', 'max_occurrences' => 5]);
        $this->assertSame(['2026-01-03', '2026-01-04', '2026-01-05'], self::days($five, 10, Carbon::parse('2026-01-03')));
        $this->assertSame([], self::days($five, 10, Carbon::parse('2026-02-01')), 'all five were in January');
    }

    public function test_the_end_date_and_a_start_from_before_the_start(): void
    {
        $pattern = self::pattern(['recurrence_type' => 'daily', 'start_date' => '2026-01-01', 'end_date' => '2026-01-03']);
        $this->assertSame(['2026-01-01', '2026-01-02', '2026-01-03'], self::days($pattern, 10, Carbon::parse('2025-06-01')));
        $this->assertSame([], self::days($pattern, 0));

        // occurrences are midnights in the app's timezone; $startFrom's day is its own zone's
        $tokyo = Carbon::parse('2026-01-02 08:00:00', 'Asia/Tokyo'); // 2026-01-01 23:00Z
        $got = $pattern->getNextOccurrences(1, $tokyo);
        $this->assertSame('2026-01-02 00:00:00 UTC', $got[0]->format('Y-m-d H:i:s e'));
    }
}
