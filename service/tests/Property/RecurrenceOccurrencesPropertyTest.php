<?php

namespace Tests\Property;

// round one's base class (PBT_SEED / PBT_ITERATIONS): test-backend bind-mounts the local core
// (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyTestCase.php';

use Carbon\Carbon;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use PHPUnit\Framework\Attributes\Test;

/**
 * RecurringEventPattern::getNextOccurrences($limit, $startFrom) against a brute-force oracle that
 * walks the calendar one day at a time from the pattern's start (integer day numbers and
 * gmdate(), no Carbon, nothing from the model), over generated daily, weekly (any set of
 * weekdays, in any order, as numbers or text, with duplicates), monthly (a day_of_month, the
 * start's day, or the nth / last of a set of weekdays) and yearly (a month_of_year and/or
 * day_of_month, or the start's) patterns, with
 * intervals 1-4 and 12, an end date or not, max_occurrences or not, a $startFrom before, on or
 * after the start (at various times of day, in zones from -11 to +14) or none, limits 0-12,
 * starts around month, February and year ends (2024/2028 leap, 2100 not) and
 * app timezones UTC, Chicago, Tokyo and Lord Howe.
 *
 * The rule (the oracle; RFC 5545 where it says, the app's choices where it does not):
 *  - the pattern's occurrences are the days on or after start_date (and on or before end_date)
 *    that match it; start_date is the first day and the interval's anchor, and is an occurrence
 *    only when it matches (RFC 5545 counts DTSTART as the first occurrence even then; a weekly
 *    Monday pattern starting on a Wednesday has no Wednesday here);
 *  - daily: every interval-th day from the start;
 *  - weekly: the days whose weekday is in days_of_week (0 = Sunday ... 6 = Saturday; none: the
 *    start's weekday), in every interval-th week from the start's; weeks run Monday to Sunday
 *    (RFC 5545's default WKST=MO): every 2 weeks on Wednesday and Sunday from a Wednesday has
 *    that Sunday, 4 days later;
 *  - monthly: day_of_month (none: the start's day) of every interval-th month from the start's;
 *    without a day_of_month, a week_of_month is RFC 5545's ordinal BYDAY (decided 2026-11-30):
 *    the nth (1-5; -1: the last) of each days_of_week weekday (none: the start's) in the month,
 *    and a month without a 5th one is skipped; week_of_month means nothing to the other types;
 *  - a pattern with both a day_of_month and a week_of_month is refused (decided 2026-11-30,
 *    RecurringEventPattern::DAY_OF_MONTH_RULE): for such a case the property checks that the
 *    rules refuse it (and that they take every other case) and asks for no occurrences;
 *  - yearly: month_of_year / day_of_month (none: the start's) of every interval-th year;
 *  - a day the month does not have is skipped, not moved (RFC 5545 BYMONTHDAY): day 31 is in the
 *    7 months that have one, never in a 30-day month or February (and never moved to the 30th or
 *    the 1st of the next month); day 30 is in every month but February; day 29 is in February
 *    only in leap years (2028, not 2100); yearly Feb 29 is the leap years only; a start on the
 *    31st with no day_of_month is every month that has a 31st (Carbon's addMonth() made Jan 31
 *    Mar 3, Apr 3...);
 *  - max_occurrences counts from the start (RFC 5545 COUNT), not from $startFrom;
 *  - getNextOccurrences() gives the first $limit occurrences on or after $startFrom's day (its
 *    date in its own zone; none: the start), as midnights in the app's timezone, and leaves
 *    $startFrom as it was.
 * A pattern that can never match (day 31 every 12 months from April) gives no occurrences; the
 * model stops after 1000 periods, the oracle after 150 years.
 *
 * Counterexamples found 2026-11-30 (fixed; kept as RecurringEventPatternOccurrencesTest and
 * CalendarServiceRecurringTest, each failed on the code before): $startFrom changed; weekly
 * matched one weekday; monthly day_of_month other than the start's never matched, and a start on
 * the 29th-31st drifted; yearly the same; the interval and max_occurrences counted from
 * $startFrom; a $startFrom before the start gave days before it.
 */
class RecurrenceOccurrencesPropertyTest extends PropertyTestCase
{
    /** The oracle's horizon past the later of the start and $startFrom's day. */
    private const HORIZON_DAYS = 150 * 366;

    /** Start dates are one of these plus -40 to 400 days. */
    private const BASES = ['2024-02-26', '2026-01-29', '2027-12-27', '2099-12-20', '2028-02-27', '2026-06-01', '1999-12-30'];

    /** $startFrom's time of day and zone. */
    private const FROM_CLOCKS = [
        ['00:00:00', 'UTC'],
        ['23:59:59.999999', 'UTC'],
        ['12:00:00', 'America/Chicago'],
        ['02:30:00', 'America/Chicago'],
        ['00:00:00', 'Pacific/Kiritimati'],
        ['23:30:00', 'Pacific/Pago_Pago'],
        ['08:00:00', 'Asia/Tokyo'],
    ];

    protected function tearDown(): void
    {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    // -------------------------------------------------------------------------------- the oracle

    private static function dayNumber(string $date): int
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));

        return intdiv(gmmktime(0, 0, 0, $m, $d, $y), 86400);
    }

    private static function dateOf(int $day): string
    {
        return gmdate('Y-m-d', $day * 86400);
    }

    /** @return array{int, int, int, int} year, month, day, weekday (0 = Sunday) */
    private static function civil(int $day): array
    {
        [$y, $m, $d, $w] = array_map('intval', explode('-', gmdate('Y-n-j-w', $day * 86400)));

        return [$y, $m, $d, $w];
    }

    /** The Monday of the week (Monday to Sunday) $day is in. */
    private static function monday(int $day): int
    {
        return $day - ((self::civil($day)[3] + 6) % 7);
    }

    /**
     * The first $limit occurrences on or after the case's $startFrom day, walking day by day from
     * the start; and whether max_occurrences ended the walk.
     *
     * @param  array<string, mixed>  $c
     * @return array{list<string>, bool}
     */
    private static function oracle(array $c): array
    {
        $start = self::dayNumber($c['start_date']);
        $from = $c['from'] === null ? $start : self::dayNumber($c['from'][0]);
        $last = min($c['end_date'] === null ? PHP_INT_MAX : self::dayNumber($c['end_date']), max($start, $from) + self::HORIZON_DAYS);
        [$y0, $m0, $d0, $w0] = self::civil($start);
        $weekdays = $c['weekdays'] === [] ? [$w0] : $c['weekdays'];
        $n = $c['interval'];
        $out = [];
        $seen = 0;
        for ($day = $start; $day <= $last && count($out) < $c['limit']; $day++) {
            [$y, $m, $d, $w] = self::civil($day);
            $match = match ($c['type']) {
                'daily' => ($day - $start) % $n === 0,
                'weekly' => in_array($w, $weekdays, true) && intdiv(self::monday($day) - self::monday($start), 7) % $n === 0,
                'monthly' => (($y - $y0) * 12 + $m - $m0) % $n === 0 && ($c['week_of_month'] !== null // never with a day_of_month
                    // the nth such weekday is in days 7(n-1)+1 .. 7n; the last in the month's last 7
                    ? in_array($w, $weekdays, true) && ($c['week_of_month'] === -1
                        ? $d + 7 > (int) gmdate('t', $day * 86400)
                        : intdiv($d - 1, 7) + 1 === $c['week_of_month'])
                    : $d === ($c['day_of_month'] ?? $d0)),
                'yearly' => ($y - $y0) % $n === 0 && $m === ($c['month_of_year'] ?? $m0) && $d === ($c['day_of_month'] ?? $d0),
            };
            if (! $match) {
                continue;
            }
            $seen++;
            if ($c['max'] !== null && $seen > $c['max']) {
                return [$out, true];
            }
            if ($day >= $from) {
                $out[] = self::dateOf($day);
            }
        }

        return [$out, false];
    }

    // ------------------------------------------------------------------------------ generators

    /**
     * A pattern + query case. weekdays: the set the oracle reads; days_of_week: how the model is
     * given it (numbers, text, reversed, with duplicates; [] or null for none).
     */
    private static function cases(): Generator
    {
        return Generators::map(static function (array $t): array {
            [$type, $base, $offset, $interval, $mask, $dayOfMonth, $monthOfYear, $end, $max, $from, $limit, $app, $weekOfMonth] = $t;
            $start = gmdate('Y-m-d', (self::dayNumber($base) + $offset) * 86400);
            $weekdays = [];
            for ($w = 0; $w < 7; $w++) {
                if ($mask & (1 << $w)) {
                    $weekdays[] = $w;
                }
            }
            $daysOfWeek = match (intdiv($mask, 128)) {
                0 => $weekdays,
                1 => array_map('strval', $weekdays),
                2 => array_reverse($weekdays),
                default => [...$weekdays, ...$weekdays],
            };
            if ($weekdays === [] && $mask % 2 === 0) {
                $daysOfWeek = null;
            }
            $fromCase = null;
            if ($from !== null) {
                [$fromOffset, $clock] = $from;
                $fromCase = [gmdate('Y-m-d', (self::dayNumber($start) + $fromOffset) * 86400), ...self::FROM_CLOCKS[$clock]];
            }

            // monthly with a week_of_month: 3 times in 4 without a day_of_month (with one: refused)
            $nth = $type === 'monthly' && $weekOfMonth !== null;

            return [
                'type' => $type,
                'start_date' => $start,
                'interval' => $interval,
                'weekdays' => in_array($type, ['weekly', 'monthly'], true) ? $weekdays : [],
                'days_of_week' => in_array($type, ['weekly', 'monthly'], true) ? $daysOfWeek : null,
                'day_of_month' => $type === 'yearly' || ($type === 'monthly' && ! ($nth && $offset % 4 !== 0)) ? $dayOfMonth : null,
                'week_of_month' => $weekOfMonth, // read by monthly only
                'month_of_year' => $type === 'yearly' ? $monthOfYear : null,
                'end_date' => $end === null ? null : gmdate('Y-m-d', (self::dayNumber($start) + $end) * 86400),
                'max' => $max,
                'from' => $fromCase,
                'limit' => $limit,
                'app' => $app,
            ];
        }, Generators::tuple(
            Generators::elements('daily', 'weekly', 'weekly', 'monthly', 'monthly', 'yearly'),
            Generators::elements(self::BASES),
            Generators::choose(-40, 400),
            Generators::elements(1, 1, 1, 2, 3, 4, 12),
            Generators::choose(0, 511), // weekday bits 0-6, representation bits 7-8
            Generators::frequency([3, Generators::constant(null)], [3, Generators::elements(28, 29, 30, 31)], [3, Generators::choose(1, 31)]),
            Generators::frequency([2, Generators::constant(null)], [1, Generators::choose(1, 12)]),
            Generators::frequency([3, Generators::constant(null)], [2, Generators::choose(0, 1200)]),
            Generators::frequency([3, Generators::constant(null)], [2, Generators::choose(1, 20)]),
            Generators::frequency([2, Generators::constant(null)], [5, Generators::tuple(
                Generators::frequency([3, Generators::choose(-60, 60)], [3, Generators::choose(0, 400)], [1, Generators::choose(400, 1500)]),
                Generators::choose(0, count(self::FROM_CLOCKS) - 1),
            )]),
            Generators::frequency([1, Generators::constant(0)], [9, Generators::choose(1, 12)]),
            Generators::elements('UTC', 'UTC', 'America/Chicago', 'Asia/Tokyo', 'Australia/Lord_Howe'),
            // week_of_month: 5 and -1 weighted up (the months without a 5th one, the last)
            Generators::frequency([3, Generators::constant(null)], [2, Generators::choose(1, 4)], [2, Generators::constant(5)], [2, Generators::constant(-1)]),
        ));
    }

    // ----------------------------------------------------------------------------- the property

    #[Test]
    public function next_occurrences_are_the_day_by_day_oracles(): void
    {
        $seen = ['weekly several' => 0, 'monthly other day' => 0, 'month skipped' => 0, 'yearly' => 0,
            'max reached' => 0, 'from after start' => 0, 'from before start' => 0, 'end reached' => 0, 'none' => 0,
            'nth weekday' => 0, 'last weekday' => 0, 'nth weekday several' => 0, 'fifth skipped' => 0, 'both refused' => 0];
        $rules = ['day_of_month' => RecurringEventPattern::DAY_OF_MONTH_RULE, 'week_of_month' => RecurringEventPattern::WEEK_OF_MONTH_RULE];
        $this->property(200)->forAll(self::cases())->then(function (array $case) use (&$seen, $rules): void {
            // a day_of_month and a week_of_month together: refused, never generated from
            $both = $case['day_of_month'] !== null && $case['week_of_month'] !== null;
            $refused = Validator::make(['day_of_month' => $case['day_of_month'], 'week_of_month' => $case['week_of_month']], $rules)->fails();
            $this->assertSame($both, $refused, ($both ? 'both taken: ' : 'refused: ').self::show($case));
            if ($both) {
                $seen['both refused']++;

                return;
            }
            config(['app.timezone' => $case['app']]);
            date_default_timezone_set($case['app']);
            try {
                $pattern = new RecurringEventPattern([
                    'name' => 'P', 'recurrence_type' => $case['type'], 'interval_value' => $case['interval'],
                    'days_of_week' => $case['days_of_week'], 'day_of_month' => $case['day_of_month'],
                    'week_of_month' => $case['week_of_month'],
                    'month_of_year' => $case['month_of_year'], 'start_date' => $case['start_date'],
                    'end_date' => $case['end_date'], 'max_occurrences' => $case['max'], 'event_template' => [],
                ]);
                $from = null;
                if ($case['from'] !== null) {
                    [$day, $time, $zone] = $case['from'];
                    $from = Carbon::parse("{$day} {$time}", $zone);
                }
                $before = $from?->format('Y-m-d H:i:s.u e');

                $got = $pattern->getNextOccurrences($case['limit'], $from);

                $label = 'case '.self::show($case);
                [$want, $maxReached] = self::oracle($case);
                $this->assertSame($want, array_map(static fn (Carbon $day): string => $day->toDateString(), $got), $label);
                foreach ($got as $occurrence) {
                    $this->assertSame('00:00:00 '.$case['app'], $occurrence->format('H:i:s e'), 'a midnight in the app timezone: '.$label);
                }
                $this->assertSame($before, $from?->format('Y-m-d H:i:s.u e'), '$startFrom unchanged: '.$label);

                $seen['none'] += (int) ($want === [] && $case['limit'] > 0);
                $seen['max reached'] += (int) $maxReached;
                $seen['yearly'] += (int) ($case['type'] === 'yearly' && $want !== []);
                $seen['end reached'] += (int) ($case['end_date'] !== null && $want !== [] && count($want) < $case['limit'] && ! $maxReached);
                if ($case['from'] !== null && $want !== []) {
                    $seen[$case['from'][0] > $case['start_date'] ? 'from after start' : 'from before start']++;
                }
                if ($case['type'] === 'weekly') {
                    $weekdays = array_unique(array_map(static fn (string $d): string => gmdate('w', self::dayNumber($d) * 86400), $want));
                    $seen['weekly several'] += (int) (count($weekdays) >= 2);
                }
                if ($case['type'] === 'monthly' && $want !== []) {
                    $nth = $case['day_of_month'] === null && $case['week_of_month'] !== null;
                    $seen['monthly other day'] += (int) ($case['day_of_month'] !== null && $case['day_of_month'] !== (int) substr($case['start_date'], 8, 2));
                    $seen['nth weekday'] += (int) $nth;
                    $seen['last weekday'] += (int) ($nth && $case['week_of_month'] === -1);
                    $seen['nth weekday several'] += (int) ($nth && count(array_unique(array_map(static fn (string $d): string => gmdate('w', self::dayNumber($d) * 86400), $want))) >= 2);
                    for ($i = 1; $i < count($want); $i++) {
                        [$ya, $ma] = self::civil(self::dayNumber($want[$i - 1]));
                        [$yb, $mb] = self::civil(self::dayNumber($want[$i]));
                        $skipped = ($yb - $ya) * 12 + $mb - $ma > $case['interval'];
                        $seen['month skipped'] += (int) $skipped;
                        $seen['fifth skipped'] += (int) ($skipped && $nth && $case['week_of_month'] === 5);
                    }
                }
            } finally {
                config(['app.timezone' => 'UTC']);
                date_default_timezone_set('UTC');
            }
        });
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "the generator never reached: {$what}");
        }
    }
}
