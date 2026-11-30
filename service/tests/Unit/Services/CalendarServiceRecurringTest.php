<?php

namespace Tests\Unit\Services;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\CalendarService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * The calendar's recurring occurrences in a range (found 2026-11-30, with
 * RecurrenceOccurrencesPropertyTest). CalendarService::calculateSearchStart() worked around
 * getNextOccurrences() counting from whatever day it was given: it moved the search to the
 * pattern's first weekday or its day of the month in the range, and asked from there. Now that
 * getNextOccurrences() keeps the pattern's own rule for any $startFrom, that guess only lost
 * occurrences:
 *  - a weekly pattern on Wednesday and Monday ([3, 1]) searched from the range's first
 *    Wednesday, so the Monday before it was not shown;
 *  - a monthly one searched from "next month, that day" with Carbon's overflowing addMonth():
 *    from Monday 2028-01-31, Jan 31 + 1 month is Mar 2, so Feb 2 was not in its week;
 *  - max_occurrences counted from the range's start: a pattern of 3 occurrences showed 3 in
 *    every month, and an interval from it: every other day from June 2 showed July 1, 3, 5...
 * The search starts at the range's start now.
 */
class CalendarServiceRecurringTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'calendar-recurring-partition', 'name' => 'Calendar Recurring']);
        $this->user = IdentityUser::create([
            'record_id' => 'calendar-recurring-user', 'partition_id' => $partition->record_id,
            'username' => 'calendarrecurring', 'email' => 'calendarrecurring@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
    }

    /**
     * A plan (UTC) with one pattern.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function planWith(array $attributes): EventPlan
    {
        $plan = EventPlan::create([
            'partition_id' => $this->user->partition_id, 'title' => 'Plan', 'timezone' => 'UTC', 'created_by' => $this->user->record_id,
        ]);
        RecurringEventPattern::create($attributes + [
            'partition_id' => $plan->partition_id, 'event_plan_id' => $plan->record_id,
            'name' => 'P', 'interval_value' => 1, 'event_template' => [],
        ]);

        return $plan;
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<string> the recurring occurrences' days
     */
    private static function days(array $events): array
    {
        $days = [];
        foreach ($events as $event) {
            if ($event['type'] === 'recurring') {
                $days[] = substr($event['start_date'], 0, 10);
            }
        }

        return $days;
    }

    public function test_a_weekly_pattern_shows_each_weekday_in_the_range(): void
    {
        $plan = $this->planWith(['recurrence_type' => 'weekly', 'start_date' => '2026-05-04', 'days_of_week' => [3, 1]]);

        $week = (new CalendarService())->getWeekEvents($plan, Carbon::parse('2026-06-03')); // Mon Jun 1 - Sun Jun 7

        $this->assertSame(['2026-06-01', '2026-06-03'], self::days($week));
    }

    public function test_a_monthly_pattern_is_in_a_week_that_starts_late_in_the_month_before(): void
    {
        $plan = $this->planWith(['recurrence_type' => 'monthly', 'start_date' => '2027-12-02', 'day_of_month' => 2]);

        $week = (new CalendarService())->getWeekEvents($plan, Carbon::parse('2028-02-02')); // Mon Jan 31 - Sun Feb 6

        $this->assertSame(['2028-02-02'], self::days($week));
    }

    public function test_max_occurrences_and_the_interval_count_from_the_patterns_start(): void
    {
        $calendar = new CalendarService();

        $plan = $this->planWith(['recurrence_type' => 'daily', 'start_date' => '2026-06-01', 'max_occurrences' => 3]);
        $this->assertSame(['2026-06-01', '2026-06-02', '2026-06-03'], self::days($calendar->getMonthEvents($plan, 2026, 6)));
        $this->assertSame([], self::days($calendar->getMonthEvents($plan, 2026, 7)), 'all three were in June');

        $plan = $this->planWith(['recurrence_type' => 'daily', 'interval_value' => 2, 'start_date' => '2026-06-02']);
        $this->assertSame(['2026-07-02', '2026-07-04', '2026-07-06'], array_slice(self::days($calendar->getMonthEvents($plan, 2026, 7)), 0, 3));
    }
}
