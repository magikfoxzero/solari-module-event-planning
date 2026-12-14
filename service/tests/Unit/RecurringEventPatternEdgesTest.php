<?php

namespace Tests\Unit;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * RecurringEventPattern::getNextOccurrences() at the edges its doc block states, each case with
 * the exact days (RecurrenceOccurrencesPropertyTest checks the rule against an oracle for
 * ordinary patterns; these are the values around it):
 *  - a one-time pattern is its start date alone, when that is on or after the day asked from and
 *    not after the end;
 *  - ten occurrences when no limit is given; max_occurrences 0 is no limit;
 *  - a custom pattern is every day, whatever its interval; an interval of none or 0 is 1;
 *  - the occurrences asked from far past the start (decades, centuries, sixteen centuries) are
 *    the days of that period on, exactly; at most 1000 periods are looked at, from the period
 *    that holds the day asked from; nothing past 9999;
 *  - day_of_month and month_of_year 0 are "none" (the start's); with both a day_of_month and a
 *    week_of_month, the day_of_month; a week_of_month outside -1, 1-5 is none; a weekday outside
 *    0-6 is no weekday (the start's).
 */
class RecurringEventPatternEdgesTest extends TestCase
{
    /** @param  array<string, mixed>  $attributes */
    private static function pattern(array $attributes): RecurringEventPattern
    {
        return new RecurringEventPattern($attributes + ['name' => 'P', 'interval_value' => 1, 'event_template' => []]);
    }

    /** @return list<string> */
    private static function days(RecurringEventPattern $pattern, int $limit, ?string $from = null): array
    {
        return array_map(static fn (Carbon $day): string => $day->toDateString(),
            $pattern->getNextOccurrences($limit, $from === null ? null : Carbon::parse($from)));
    }

    private static function plus(string $day, int $days): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDays($days)->toDateString();
    }

    #[Test]
    public function test_a_one_time_pattern_is_its_start_date_within_the_day_asked_from_and_the_end(): void
    {
        // in the future, so a comparison with no end (Carbon reads a null as now) would be false
        $once = ['recurrence_type' => 'none', 'start_date' => '2099-03-10'];
        $this->assertSame(['2099-03-10'], self::days(self::pattern($once), 5));
        $this->assertSame(['2099-03-10'], self::days(self::pattern($once + ['end_date' => '2099-03-20']), 5));
        $this->assertSame(['2099-03-10'], self::days(self::pattern($once + ['end_date' => '2099-03-10']), 5, '2099-03-10'));
        $this->assertSame([], self::days(self::pattern($once + ['end_date' => '2099-03-01']), 5), 'the end before the start');
        $this->assertSame([], self::days(self::pattern($once), 5, '2099-03-11'), 'asked from the day after');
    }

    #[Test]
    public function test_ten_occurrences_without_a_limit_and_max_occurrences_zero_is_no_limit(): void
    {
        $daily = ['recurrence_type' => 'daily', 'start_date' => '2099-01-01'];
        $occurrences = self::pattern($daily)->getNextOccurrences();
        $this->assertCount(10, $occurrences);
        $this->assertSame('2099-01-10', $occurrences[9]->toDateString());

        $this->assertSame(['2099-01-01', '2099-01-02', '2099-01-03'], self::days(self::pattern($daily + ['max_occurrences' => 0]), 3));
        $this->assertSame(['2099-01-01', '2099-01-02'], self::days(self::pattern($daily + ['max_occurrences' => 2]), 3));
    }

    #[Test]
    public function test_custom_is_every_day_and_an_interval_of_none_or_zero_is_one(): void
    {
        $every = ['2099-01-01', '2099-01-02', '2099-01-03'];
        $this->assertSame($every, self::days(self::pattern(['recurrence_type' => 'custom', 'interval_value' => 3, 'start_date' => '2099-01-01']), 3));
        foreach ([null, 0] as $interval) {
            $this->assertSame($every, self::days(self::pattern(['recurrence_type' => 'daily', 'interval_value' => $interval, 'start_date' => '2099-01-01']), 3), var_export($interval, true));
        }
    }

    #[Test]
    public function test_occurrences_asked_from_far_past_the_start_begin_with_that_days_period(): void
    {
        // six years of days: more than the 1000 periods looked at, counted from the day asked from
        $this->assertSame(['2026-01-01', '2026-01-02', '2026-01-03'],
            self::days(self::pattern(['recurrence_type' => 'daily', 'start_date' => '2020-01-01']), 3, '2026-01-01'));
        // three centuries of days, sixteen of weeks (2026-01-07 is a Wednesday), ten of months
        $this->assertSame(['2026-01-01', '2026-01-02'],
            self::days(self::pattern(['recurrence_type' => 'daily', 'start_date' => '1700-01-01']), 2, '2026-01-01'));
        $this->assertSame(['2026-01-07', '2026-01-08'],
            self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '0200-01-01', 'days_of_week' => [0, 1, 2, 3, 4, 5, 6]]), 2, '2026-01-07'));
        $this->assertSame(['2026-06-15', '2026-07-15'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '1000-01-15']), 2, '2026-06-01'));
    }

    #[Test]
    public function test_at_most_1000_periods_from_the_one_that_holds_the_day_asked_from(): void
    {
        $daily = self::days(self::pattern(['recurrence_type' => 'daily', 'start_date' => '2099-01-01']), 2000, '2099-01-11');
        $this->assertCount(1000, $daily);
        $this->assertSame(['2099-01-11', self::plus('2099-01-11', 999)], [$daily[0], $daily[999]]);

        // every day of 1000 weeks, from Monday 2099-01-19, two weeks after the start's (2099-01-05)
        $weekly = self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '2099-01-05', 'days_of_week' => [0, 1, 2, 3, 4, 5, 6]]), 8000, '2099-01-19');
        $this->assertCount(7000, $weekly);
        $this->assertSame(['2099-01-19', self::plus('2099-01-19', 6999)], [$weekly[0], $weekly[6999]]);

        // the 1st of 1000 months, from the 7th month of the start's year
        $monthly = self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2099-01-01']), 2000, '2099-07-01');
        $this->assertCount(1000, $monthly);
        $this->assertSame(['2099-07-01', '2182-10-01'], [$monthly[0], $monthly[999]]);
    }

    #[Test]
    public function test_nothing_past_the_year_9999(): void
    {
        $this->assertSame(['9999-12-30', '9999-12-31'],
            self::days(self::pattern(['recurrence_type' => 'daily', 'start_date' => '9999-12-30']), 5));
    }

    #[Test]
    public function test_values_outside_their_range_are_none_and_a_day_of_month_wins_over_a_week_of_month(): void
    {
        $this->assertSame(['2099-01-20', '2099-02-20'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2099-01-20', 'day_of_month' => 0]), 2), 'day_of_month 0');
        $this->assertSame(['2099-01-20', '2099-02-20'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2099-01-20', 'week_of_month' => 6]), 2), 'week_of_month 6');
        $this->assertSame(['2099-03-15', '2100-03-15'],
            self::days(self::pattern(['recurrence_type' => 'yearly', 'start_date' => '2099-03-15', 'month_of_year' => 0]), 2), 'month_of_year 0');
        $this->assertSame(['2099-01-10', '2099-02-10'],
            self::days(self::pattern(['recurrence_type' => 'monthly', 'start_date' => '2099-01-01', 'day_of_month' => 10, 'week_of_month' => 2, 'days_of_week' => [2]]), 2), 'both');
        foreach ([-1, 7] as $weekday) {
            // 2099-01-05 is a Monday
            $this->assertSame(['2099-01-05', '2099-01-12'],
                self::days(self::pattern(['recurrence_type' => 'weekly', 'start_date' => '2099-01-05', 'days_of_week' => [$weekday]]), 2), "weekday {$weekday}");
        }
    }
}
