<?php

namespace Tests\Property;

// round one's base class (PBT_SEED / PBT_ITERATIONS): test-backend bind-mounts the local core
// (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyTestCase.php';
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyRunsOutsideTestTransaction.php';

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use Eris\Generator;
use Eris\Generators;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Tests\Property\Support\PropertyRunsOutsideTestTransaction;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;

/**
 * EventInstanceGeneratorService (generateFromPattern, deleteGeneratedEvents) over generated
 * daily patterns around every DST change of the plan's timezone (America/Chicago, Europe/Berlin,
 * Australia/Lord_Howe with its half-hour change, America/Havana's change at midnight, Pacific/Apia
 * 2011-2012 with DST on both sides of the dateline and its skipped 2011-12-30, Asia/Kathmandu's
 * 15-minute change of 1986), fixed zones (UTC, Etc/GMT-14, +05:30) and plan timezones PHP does not
 * know; app timezones UTC, the plan's own (also with the clock on the change's day), Chicago and
 * Lord_Howe. Templates: all day, a start only, an end_time (overnight when earlier), a
 * duration_hours (number or numeric text), at times on both sides of each change; a fifth of the
 * cases put the start inside a gap with a short end (15-60 min, 0.5 / 0.75 h), a fifth inside a
 * repeated hour.
 *
 * An event is wall-clock data: start_date / start_time / end_date / end_time in its `timezone`.
 * What instant such a wall clock names is RFC 5545 section 3.3.5's rule, the oracle below
 * (built from the zone's transitions, not from the service's code):
 *  - a wall clock the zone skips (a DST gap) is read with the offset before the gap: it is shown
 *    later by the gap's length (Chicago 2026-03-08 02:30 is 03:30 CDT; Lord_Howe 2026-10-04 02:15
 *    is 02:45; Apia 2011-12-30 10:00 is 2011-12-31 10:00 +14; Havana 2026-03-08 00:00 is 01:00);
 *  - a wall clock the zone shows twice (the repeated hour) is the first time it is shown, the
 *    daylight-saving one (Chicago 2026-11-01 01:30 is 01:30 CDT, 06:30Z).
 *
 * Properties:
 *  1. every generated event carries the template's wall clock: start_date = the occurrence day,
 *     start_time = the template's start_time (an all-day event: no times, end_date = start_date),
 *     in the plan's timezone (EventPlan::timezoneName(): an unknown one is the app's), whatever
 *     the app timezone; its end is end_time on that day (the next day when earlier), or
 *     duration_hours of wall-clock time later, or none;
 *  2. start <= end: read by the rule above, no event ends before it starts. Only a start in a gap
 *     can meet an end the gap's shift has passed (Chicago 02:30-03:00, read 03:30-03:00): such an
 *     end is the start (end_date / end_time = start_date / start_time);
 *  3. its local start (the instant's wall clock in the zone) is the template's time, except in a
 *     gap, where it is the template's time plus the gap's length (both reached by the generator);
 *  4. deleteGeneratedEvents($pattern, $from) deletes exactly the pattern's events whose start (an
 *     all-day one: midnight), read by the rule above, is at or after $from (to the microsecond, in
 *     whatever zone $from is), with their canvas nodes, recording who deleted them; another
 *     pattern's events and events made by hand stay; $from = null deletes all of the pattern's.
 *
 * Counterexamples found 2026-11-30 (fixed; kept as the plain tests below, each failed on the code
 * before): events labelled with a plan timezone PHP does not know; an end the gap's shift passed
 * (Chicago 02:30-03:00); a DST app timezone moving template times and counting duration_hours as
 * elapsed time; deletion judging wall clocks, not instants (microseconds, all-day at midnight,
 * gaps, the repeated hour).
 */
class RecurringEventGenerationPropertyTest extends PropertyTestCase
{
    // RefreshDatabase without the transaction around the test (the service's commits are real,
    // each iteration deletes its own rows, the next test migrates afresh) and without seeding:
    // inside that transaction the service's DB::transaction()s pile up, and the deep run's 15,000
    // iterations reached 1.9 GB and were killed after 1 h 30 min (2026-11-30). See the trait.
    use PropertyRunsOutsideTestTransaction;

    /** Zones that change their offset, with the years of their changes used as anchors. */
    private const CHANGING_ZONES = [
        'America/Chicago' => [2025, 2028],
        'Europe/Berlin' => [2025, 2028],
        'Australia/Lord_Howe' => [2025, 2028],
        'America/Havana' => [2025, 2028],
        'Pacific/Apia' => [2011, 2012], // DST both sides of the dateline, and the skipped 2011-12-30
        'Asia/Kathmandu' => [1985, 1987],
    ];

    private const FIXED_ZONES = ['UTC', 'Etc/GMT-14', '+05:30'];

    /** Plan timezones PHP does not know: the plan's times are then in the app's timezone. */
    private const UNKNOWN_ZONES = ['Not/AZone', ''];

    /** Plain instants (no change near them), for every zone. */
    private const PLAIN_ANCHORS = ['2026-07-01 12:00:00', '2026-12-31 10:00:00'];

    /** Minutes from the wall clock at a change (as shown just before it), for template times. */
    private const DELTAS = [0, 30, -30, 15, -15, 45, -45, 60, -60, 1, -1, 29, 31, 59, 61, 90, -90, 120, -120, 1439];

    private const TIMES = ['09:00', '00:00', '23:30', '12:00', '23:59', '00:30'];

    private const HOURS = [0.5, 1, 1.5, 2, 0.75, 3, 8, 23.5, 24, '1.5', '0.5'];

    private IdentityUser $planner;

    private string $partitionId = 'partition-ep-pbt-gen';

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => $this->partitionId, 'name' => 'PBT', 'is_active' => true]);
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-pbt-gen', 'partition_id' => $this->partitionId,
            'username' => 'eppbtgen', 'email' => 'eppbtgen@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->mayDeleteEvents($this->planner);
    }

    protected function tearDown(): void
    {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the oracle (RFC 5545 3.3.5)

    /** A wall clock 'Y-m-d H:i:s' as if it were UTC: its seconds, for arithmetic on wall clocks. */
    private static function naive(string $wall): int
    {
        return (new DateTimeImmutable($wall, new DateTimeZone('UTC')))->getTimestamp();
    }

    private static function wallOf(int $naive): string
    {
        return gmdate('Y-m-d H:i:s', $naive);
    }

    /** The wall clock $zone shows at instant $t. */
    private static function shownAt(int $t, string $zone): string
    {
        return (new DateTimeImmutable('@'.$t))->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
    }

    /**
     * What a wall clock in $zone names: [instant, kind, length] with kind 'plain', 'gap' (the zone
     * skips it; length = the gap's) or 'repeated' (the zone shows it twice; the instant is the
     * first time). From the zone's transitions, by arithmetic on their offsets.
     *
     * @return array{int, string, int}
     */
    private static function reading(string $wall, string $zone): array
    {
        $naive = self::naive($wall);
        $tz = new DateTimeZone($zone);
        $list = $tz->getTransitions($naive - 3 * 86400, $naive + 3 * 86400);
        if (! is_array($list) || $list === []) { // an offset zone ('+05:30'): no transitions
            return [$naive - $tz->getOffset(new DateTimeImmutable('@'.$naive)), 'plain', 0];
        }
        $count = count($list);
        for ($i = 1; $i < $count; $i++) {
            $at = $list[$i]['ts'];
            $before = $list[$i - 1]['offset'];
            $after = $list[$i]['offset'];
            if ($after > $before && $at + $before <= $naive && $naive < $at + $after) {
                return [$naive - $before, 'gap', $after - $before];
            }
            if ($after < $before && $at + $after <= $naive && $naive < $at + $before) {
                return [$naive - $before, 'repeated', $before - $after];
            }
        }
        // shown once: the segment of the zone's history whose offset puts the instant inside it
        for ($i = $count - 1; $i >= 0; $i--) {
            $t = $naive - $list[$i]['offset'];
            $from = $i === 0 ? PHP_INT_MIN : $list[$i]['ts'];
            $until = $i === $count - 1 ? PHP_INT_MAX : $list[$i + 1]['ts'];
            if ($t >= $from && $t < $until) {
                return [$t, 'plain', 0];
            }
        }
        throw new \LogicException("no reading of {$wall} in {$zone}");
    }

    private static function instant(string $wall, string $zone): int
    {
        return self::reading($wall, $zone)[0];
    }

    /** EventPlan::timezoneName() written out: the plan's zone, or the app's when PHP does not know it. */
    private static function planZone(string $planZone, string $appZone): string
    {
        if ($planZone !== '') {
            try {
                new DateTimeZone($planZone);

                return $planZone;
            } catch (\Exception) {
            }
        }

        return $appZone;
    }

    // ------------------------------------------------------------------------------ generators

    /**
     * [instant, offset before, offset after] of each change in the zone's anchor years, then the
     * plain anchors.
     *
     * @return list<array{int, int, int}>
     */
    private static function anchors(string $zone): array
    {
        static $cache = [];
        if (isset($cache[$zone])) {
            return $cache[$zone];
        }
        $tz = new DateTimeZone($zone);
        $anchors = [];
        if (isset(self::CHANGING_ZONES[$zone])) {
            [$first, $last] = self::CHANGING_ZONES[$zone];
            $list = $tz->getTransitions(gmmktime(0, 0, 0, 1, 1, $first), gmmktime(0, 0, 0, 1, 1, $last + 1));
            for ($i = 1; $i < count($list); $i++) {
                if ($list[$i]['offset'] !== $list[$i - 1]['offset']) {
                    $anchors[] = [$list[$i]['ts'], $list[$i - 1]['offset'], $list[$i]['offset']];
                }
            }
        }
        foreach (self::PLAIN_ANCHORS as $text) {
            $t = self::naive($text);
            $offset = $tz->getOffset(new DateTimeImmutable('@'.$t));
            $anchors[] = [$t, $offset, $offset];
        }

        return $cache[$zone] = $anchors;
    }

    /**
     * A plan + daily pattern case: plan zone, app zone (UTC, the plan's, the plan's with the
     * clock on the change's day, Chicago or Lord_Howe), the anchor (a change of the zone the
     * plan's times are in), the pattern's first day (0-3 days before the change's day), how many
     * occurrences (1-6) and the template. A fifth of the cases put the start inside a gap with a
     * short end (the ends the gap's shift can pass), a fifth inside a repeated hour.
     */
    private static function pattern(): Generator
    {
        $times = count(self::DELTAS) + count(self::TIMES);

        return Generators::map(static function (array $t): array {
            [$planZone, $appPick, $pick, $daysBefore, $count, $kind, $startPick, $endPick, $hours, $focus] = $t;
            $own = in_array($planZone, ['America/Chicago', 'Europe/Berlin', 'Australia/Lord_Howe'], true) ? $planZone : 'America/Chicago';
            $appZone = in_array($appPick, ['same', 'travel'], true) ? $own : $appPick;
            $zone = self::planZone($planZone, $appZone);
            $anchors = self::anchors($zone);
            $focused = array_values(array_filter($anchors, static fn (array $a): bool => $focus === 'gap' ? $a[2] > $a[1] : $a[2] < $a[1]));
            $focus = $focus !== 'none' && $focused !== [] ? $focus : 'none';
            [$at, $before, $after] = $focus !== 'none' ? $focused[$pick % count($focused)] : $anchors[$pick % count($anchors)];
            $shownBefore = $at + $before; // the wall clock at the change, as shown just before it
            $time = static fn (int $p): string => $p < count(self::DELTAS)
                ? gmdate('H:i', $shownBefore + self::DELTAS[$p] * 60)
                : self::TIMES[$p - count(self::DELTAS)];
            $template = ['title' => 'Occurrence {date}'];
            if ($focus !== 'none') {
                // gap: a start inside it (from its first minute on), and a short event: the ends
                // the gap's shift can pass; repeated: a start inside the repeated hour
                $minutes = intdiv(abs($after - $before), 60);
                $start = $focus === 'gap' ? $shownBefore + (1 + $startPick % ($minutes - 1)) * 60
                    : $at + $after + ($startPick % $minutes) * 60;
                $template['start_time'] = gmdate('H:i', $start);
                if ($kind === 'duration') {
                    $template['duration_hours'] = $endPick % 2 === 0 ? 0.5 : 0.75;
                } else {
                    $template['end_time'] = gmdate('H:i', $start + 15 * 60 * (1 + $endPick % 4));
                }
                $daysBefore = min($daysBefore, $count - 1); // the change's day is an occurrence
            } else {
                if ($kind !== 'allday') {
                    $template['start_time'] = $time($startPick);
                }
                if ($kind === 'end') {
                    $template['end_time'] = $time($endPick);
                }
                if ($kind === 'duration') {
                    $template['duration_hours'] = $hours;
                }
            }

            return [
                'plan_zone' => $planZone,
                'app_zone' => $appZone,
                'zone' => $zone,
                'anchor' => [$at, $before, $after],
                'start_date' => gmdate('Y-m-d', $shownBefore - $daysBefore * 86400),
                'count' => $count,
                'change_row' => $daysBefore, // the occurrence on the change's day (when < count)
                'now' => $appPick === 'travel' ? $at : null, // the clock: the change's instant
                'template' => $template,
            ];
        }, Generators::tuple(
            Generators::frequency(
                [8, Generators::elements(array_keys(self::CHANGING_ZONES))],
                [2, Generators::elements(self::FIXED_ZONES)],
                [1, Generators::elements(self::UNKNOWN_ZONES)],
            ),
            Generators::elements('UTC', 'UTC', 'UTC', 'same', 'same', 'travel', 'America/Chicago', 'Australia/Lord_Howe'),
            Generators::choose(0, 60),
            Generators::choose(0, 3),
            Generators::choose(1, 6),
            Generators::elements('end', 'duration', 'start', 'allday', 'end', 'duration'),
            Generators::choose(0, $times - 1),
            Generators::choose(0, $times - 1),
            Generators::elements(self::HOURS),
            Generators::elements('none', 'none', 'none', 'gap', 'repeated'),
        ));
    }

    /**
     * The $from of a delete: [kind, index, [days, minutes], [jitter (s), microseconds, zone of the
     * Carbon]]. 'change': the case's change + days + minutes; 'event': the start of the index-th
     * generated event; 'between': the start of the event on the change's day + half the change
     * (between the two times a repeated wall clock names; inside a gap's shift);
     * 'midnight': midnight of the index-th occurrence day; 'all': null.
     *
     * Few elements on purpose: Eris shrinks a tuple through the cartesian product of its
     * elements' shrinks (TupleGenerator::optionsFromTheseGenerators), 2^n options for n elements:
     * three wide tuples (24 elements) exhausted 4 GB.
     */
    private static function moment(): Generator
    {
        $shifts = [[0, 0]];
        foreach ([0, 0, 0, 1, -1, 2, 5] as $days) {
            foreach (self::DELTAS as $minutes) {
                $shifts[] = [$days, $minutes];
            }
        }

        return Generators::tuple(
            Generators::elements('change', 'event', 'between', 'change', 'event', 'between', 'midnight', 'all'),
            Generators::choose(0, 5),
            Generators::elements($shifts),
            Generators::elements([0, 0, 'UTC'], [0, 1, 'America/Chicago'], [-1, 0, 'Asia/Tokyo'], [1, 0, 'plan'],
                [0, 999999, 'UTC'], [-1, 500000, 'plan'], [0, 0, 'plan'], [1, 1, 'UTC']),
        );
    }

    /** Another pattern's template in the same plan (its events must stay). */
    private static function otherTemplate(): Generator
    {
        return Generators::elements(
            ['title' => 'Other', 'start_time' => '02:30', 'end_time' => '03:15'],
            ['title' => 'Other', 'start_time' => '01:30', 'duration_hours' => 1],
            ['title' => 'Other'],
        );
    }

    // ------------------------------------------------------------------------------- the code

    private function inAppZone(string $zone, callable $run): void
    {
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);
        try {
            $run();
        } finally {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');
            DB::table('event_plan_nodes')->delete();
            DB::table('events')->delete();
            DB::table('recurring_event_patterns')->delete();
            DB::table('event_plans')->delete();
        }
    }

    private function plan(string $zone): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId,
            'title' => 'Plan', 'status' => 'planning', 'timezone' => $zone,
            'is_public' => false, 'created_by' => $this->planner->record_id,
        ]);
    }

    /** @param  array<string, mixed>  $case */
    private function patternIn(EventPlan $plan, array $case, string $name): RecurringEventPattern
    {
        return RecurringEventPattern::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId,
            'event_plan_id' => $plan->record_id, 'name' => $name, 'recurrence_type' => 'daily',
            'interval_value' => 1, 'start_date' => $case['start_date'], 'event_template' => $case['template'],
        ]);
    }

    /** @return list<object> a pattern's event rows, oldest first */
    private static function rows(string $patternId): array
    {
        return DB::table('events')->where('source_pattern_id', $patternId)
            ->orderBy('start_date')->orderBy('start_time')->get()->all();
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10); // SQLite '2026-12-10 00:00:00', MySQL '2026-12-10'
    }

    /** A row's start as a wall clock (an all-day event: midnight). */
    private static function startWall(object $row): string
    {
        return self::day($row->start_date).' '.($row->start_time ?? '00:00:00');
    }

    /**
     * The event the template makes on $day (the spec in the class docblock):
     * [start_time, end_date, end_time, all_day].
     *
     * @param  array<string, mixed>  $template
     * @return array{?string, string, ?string, bool}
     */
    private static function expected(array $template, string $day, string $zone): array
    {
        if (! isset($template['start_time'])) {
            return [null, $day, null, true];
        }
        $start = $day.' '.$template['start_time'].':00';
        $end = null;
        if (isset($template['end_time'])) {
            $endDay = $template['end_time'] < $template['start_time'] ? gmdate('Y-m-d', self::naive($day) + 86400) : $day;
            $end = $endDay.' '.$template['end_time'].':00';
        } elseif (isset($template['duration_hours'])) {
            $end = self::wallOf(self::naive($start) + (int) round((float) $template['duration_hours'] * 60) * 60);
        }
        if ($end !== null && self::instant($end, $zone) < self::instant($start, $zone)) {
            $end = $start; // an end the gap's shift has passed is the start
        }

        return [substr($start, 11), $end === null ? $day : substr($end, 0, 10), $end === null ? null : substr($end, 11), false];
    }

    // ------------------------------------------------- the properties' counterexamples, kept

    /** One event of a daily pattern starting $day in a plan in $planZone; its row. */
    private function generateOne(string $planZone, string $day, array $template): object
    {
        $plan = $this->plan($planZone);
        $pattern = $this->patternIn($plan, ['start_date' => $day, 'template' => ['title' => 'Kept'] + $template], 'Kept');
        (new EventInstanceGeneratorService())->generateFromPattern($pattern, 1, null, true);

        return self::rows($pattern->record_id)[0];
    }

    /**
     * deleteGeneratedEvents($pattern, $from) on one event of a daily pattern starting $day in a
     * plan in $planZone; whether it was deleted.
     */
    private function deletesOne(string $planZone, string $day, array $template, Carbon $from): bool
    {
        $plan = $this->plan($planZone);
        $pattern = $this->patternIn($plan, ['start_date' => $day, 'template' => ['title' => 'Kept'] + $template], 'Kept');
        $service = new EventInstanceGeneratorService();
        $service->generateFromPattern($pattern, 1, null, true);

        $deleted = $service->deleteGeneratedEvents($pattern, $from, $this->planner);
        $this->assertSame($deleted, (int) DB::table('events')->where('source_pattern_id', $pattern->record_id)->value('deleted'));
        DB::table('events')->delete();
        DB::table('event_plan_nodes')->delete();

        return $deleted === 1;
    }

    /**
     * Found 2026-11-30: a plan timezone PHP does not know (the column takes any text) labelled
     * the generated events with it, while the plan's times are read in the app's timezone
     * (EventPlan::timezoneName()): an event in "Not/AZone" that no reader can place.
     */
    #[Test]
    public function an_unknown_plan_timezone_labels_the_events_with_the_zone_their_times_are_in(): void
    {
        foreach (['Not/AZone' => 'UTC', '' => 'UTC'] as $planZone => $zone) {
            $row = $this->generateOne($planZone, '2026-07-01', ['start_time' => '12:00', 'duration_hours' => 2]);
            $this->assertSame($zone, $row->timezone, 'plan timezone '.self::show($planZone));
        }
    }

    /**
     * Found 2026-11-30: a start in a DST gap is read later by the gap (RFC 5545 3.3.5: with the
     * offset before it), so an end shortly after the gap came before it: Chicago 2026-03-08
     * 02:30-03:00 is 03:30-03:00 CDT, 02:30 + 0.5 h too (03:00, read 08:00Z, before 08:30Z). Such
     * an end is the start now; an end after the shifted start is kept.
     */
    #[Test]
    public function an_end_the_gaps_shift_has_passed_is_the_start(): void
    {
        foreach ([['end_time' => '03:00'], ['duration_hours' => 0.5], ['end_time' => '03:15']] as $end) {
            $row = $this->generateOne('America/Chicago', '2026-03-08', ['start_time' => '02:30'] + $end);
            $this->assertSame(['2026-03-08', '02:30:00', '2026-03-08', '02:30:00'],
                [self::day($row->start_date), $row->start_time, self::day($row->end_date), $row->end_time], self::show($end));
        }
        $row = $this->generateOne('America/Chicago', '2026-03-08', ['start_time' => '02:30', 'end_time' => '03:45']);
        $this->assertSame('03:45:00', $row->end_time, 'after 03:30 CDT: kept');
        $row = $this->generateOne('Australia/Lord_Howe', '2026-10-04', ['start_time' => '02:15', 'end_time' => '02:40']);
        $this->assertSame('02:15:00', $row->end_time, 'Lord Howe 02:15 is 02:45 (+11): 02:40 is before it');
    }

    /**
     * Found 2026-11-30: in a DST app timezone (APP_TIMEZONE; core stores dates in any), the
     * occurrence days were midnights there, so setTime() moved a template time in the gap
     * (02:30 was stored as 03:30) and duration_hours counted elapsed time across a change
     * (00:30 + 2 h ended 01:30 on the fall-back night, not 02:30). The wall clock is computed in
     * UTC now, whatever the app timezone; the template's time is parsed in UTC too (parsed in the
     * app timezone on its change day, '02:30' is that day's 03:30, whatever day it is put on).
     */
    #[Test]
    public function the_app_timezone_does_not_change_the_wall_clock(): void
    {
        $this->inAppZone('America/Chicago', function (): void {
            $row = $this->generateOne('America/Chicago', '2026-03-08', ['start_time' => '02:30']);
            $this->assertSame('02:30:00', $row->start_time, "a template time in the app timezone's gap");
            $row = $this->generateOne('America/Chicago', '2026-11-01', ['start_time' => '00:30', 'duration_hours' => 2]);
            $this->assertSame('02:30:00', $row->end_time, 'duration_hours across the fall-back night: wall-clock hours');

            $this->travelTo(Carbon::parse('2026-03-08 12:00:00', 'UTC')); // today is the change day there
            $row = $this->generateOne('America/Chicago', '2026-07-01', ['start_time' => '02:30']);
            $this->assertSame('02:30:00', $row->start_time, "generated on the app timezone's change day");
            $this->travelBack();
        });
    }

    /**
     * Found 2026-11-30: deleteGeneratedEvents compared the events' wall clocks with $from's
     * (date and 'H:i:s'), which is not the order of the instants they name:
     *  - $from's microseconds were dropped: an event that started 1 µs before $from (now) was
     *    deleted as not started;
     *  - an all-day event (start_time null) was never "at" $from, also not at its midnight;
     *  - a start in a gap is read later by the gap: Chicago 2026-03-08 02:30 is 08:30Z, after
     *    $from 08:15Z (03:15 CDT), but '02:30:00' < '03:15:00' kept it;
     *  - a start in the repeated hour is its first time: Chicago 2026-11-01 01:30 is 06:30Z (CDT),
     *    before $from 07:15Z (01:15 CST), but '01:30:00' >= '01:15:00' deleted it; Berlin
     *    2026-10-25 02:30 is 00:30Z (CEST; PHP's parser reads it as CET, 01:30Z), before 01:15Z.
     * Each event's start is now read in the plan's timezone (RFC 5545 3.3.5) and compared with
     * $from as instants.
     */
    #[Test]
    public function an_event_is_deleted_exactly_when_its_start_is_at_or_after_from(): void
    {
        $at = static fn (string $text, string $zone = 'UTC'): Carbon => Carbon::parse($text, $zone);
        $this->assertFalse($this->deletesOne('UTC', '2026-07-01', ['start_time' => '10:00'], $at('2026-07-01 10:00:00.000001')), 'started 1 µs ago');
        $this->assertTrue($this->deletesOne('UTC', '2026-07-01', ['start_time' => '10:00'], $at('2026-07-01 10:00:00')), 'starts at $from');
        $this->assertTrue($this->deletesOne('America/Chicago', '2026-12-16', [], $at('2026-12-16 06:00:00')), 'an all-day event at its midnight (Chicago)');
        $this->assertFalse($this->deletesOne('America/Chicago', '2026-12-16', [], $at('2026-12-16 06:00:01')), 'an all-day event after its midnight');
        $this->assertTrue($this->deletesOne('America/Chicago', '2026-03-08', ['start_time' => '02:30'], $at('2026-03-08 08:15:00')), 'a start in the gap: 08:30Z');
        // a day the zone skipped: Apia's 2011-12-30 10:00 is 2011-12-31 10:00 (+14), after 09:00
        // that day (and on a wall-clock day before $from's: the query's days start two before it)
        $this->assertTrue($this->deletesOne('Pacific/Apia', '2011-12-30', ['start_time' => '10:00'], $at('2011-12-31 09:00:00', 'Pacific/Apia')), "Apia's skipped day");
        $this->assertFalse($this->deletesOne('America/Chicago', '2026-11-01', ['start_time' => '01:30'], $at('2026-11-01 07:15:00')), 'the repeated hour: 06:30Z');
        $this->assertTrue($this->deletesOne('America/Chicago', '2026-11-01', ['start_time' => '01:30'], $at('2026-11-01 06:15:00')), 'the repeated hour: 06:30Z, $from before it');
        $this->assertFalse($this->deletesOne('Europe/Berlin', '2026-10-25', ['start_time' => '02:30'], $at('2026-10-25 01:15:00')), 'Berlin, the repeated hour: 00:30Z');
    }

    // ----------------------------------------------------------------------------- properties

    #[Test]
    public function generated_events_keep_the_templates_wall_clock_and_never_end_before_they_start(): void
    {
        $seen = ['gap' => 0, 'repeated' => 0, 'clamped' => 0];
        $this->property(150)->forAll(self::pattern())->then(function (array $case) use (&$seen): void {
            $this->inAppZone($case['app_zone'], function () use ($case, &$seen): void {
                $zone = $case['zone'];
                $plan = $this->plan($case['plan_zone']);
                $pattern = $this->patternIn($plan, $case, 'Target');

                if ($case['now'] !== null) {
                    $this->travelTo(Carbon::createFromTimestamp($case['now'], 'UTC'));
                }
                try {
                    (new EventInstanceGeneratorService())->generateFromPattern($pattern, $case['count'], null, true);
                } finally {
                    $this->travelBack();
                }

                $rows = self::rows($pattern->record_id);
                $label = 'case '.self::show($case);
                $this->assertCount($case['count'], $rows, $label);
                $this->assertSame($case['count'], DB::table('event_plan_nodes')->where('event_plan_id', $plan->record_id)->count(), $label);
                foreach ($rows as $i => $row) {
                    $day = gmdate('Y-m-d', self::naive($case['start_date']) + $i * 86400);
                    [$startTime, $endDate, $endTime, $allDay] = self::expected($case['template'], $day, $zone);
                    $stored = [self::day($row->start_date), $row->start_time, self::day($row->end_date), $row->end_time, (bool) $row->is_all_day, $row->timezone];
                    $this->assertSame([$day, $startTime, $endDate, $endTime, $allDay, $zone], $stored, "event {$i} of {$label}");

                    // start <= end, read in the zone (an all-day event ends at the end of its day)
                    $start = self::instant(self::startWall($row), $zone);
                    $endWall = $row->end_time !== null ? self::day($row->end_date).' '.$row->end_time
                        : ($allDay ? self::day($row->end_date).' 23:59:59' : self::startWall($row));
                    $this->assertLessThanOrEqual(self::instant($endWall, $zone), $start, "event {$i} ends before it starts: {$label}");
                    if ($row->end_time !== null && $row->end_time === $row->start_time && self::day($row->end_date) === self::day($row->start_date)
                        && ($case['template']['end_time'] ?? null) !== ($case['template']['start_time'] ?? null)) {
                        $seen['clamped']++;
                    }

                    // the local start: the template's time, or later by the gap's length in a gap
                    if (! $allDay) {
                        [$t, $kind, $length] = self::reading(self::startWall($row), $zone);
                        $want = $kind === 'gap' ? self::wallOf(self::naive(self::startWall($row)) + $length) : self::startWall($row);
                        $this->assertSame($want, self::shownAt($t, $zone), "event {$i}'s local start ({$kind}): {$label}");
                        if ($kind !== 'plain') {
                            $seen[$kind]++;
                        }
                    }
                }
            });
        });
        $this->assertGreaterThan(0, $seen['gap'], 'the generator put no start in a gap');
        $this->assertGreaterThan(0, $seen['repeated'], 'the generator put no start in a repeated hour');
        $this->assertGreaterThan(0, $seen['clamped'], 'the generator made no end the gap had passed');
    }

    #[Test]
    public function deleting_from_an_instant_removes_exactly_the_events_that_start_at_or_after_it(): void
    {
        $seen = ['kept' => 0, 'deleted' => 0];
        $this->property(150)->forAll(self::pattern(), self::otherTemplate(), self::moment())
            ->then(function (array $case, array $otherTemplate, array $moment) use (&$seen): void {
                $this->inAppZone($case['app_zone'], function () use ($case, $otherTemplate, $moment, &$seen): void {
                    $zone = $case['zone'];
                    $plan = $this->plan($case['plan_zone']);
                    $pattern = $this->patternIn($plan, $case, 'Target');
                    $other = ['count' => 3, 'template' => $otherTemplate] + $case;
                    $otherPattern = $this->patternIn($plan, $other, 'Other');
                    $service = new EventInstanceGeneratorService();
                    $service->generateFromPattern($pattern, $case['count'], null, true);
                    $service->generateFromPattern($otherPattern, $other['count'], null, true);
                    $manual = (string) Str::uuid();
                    DB::table('events')->insert([
                        'record_id' => $manual, 'title' => 'By hand', 'start_date' => $case['start_date'], 'start_time' => '10:00:00',
                        'end_date' => $case['start_date'], 'end_time' => '11:00:00', 'timezone' => $zone,
                        'partition_id' => $this->partitionId, 'created_by' => $this->planner->record_id,
                        'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    EventPlanNode::create([
                        'record_id' => (string) Str::uuid(), 'partition_id' => $this->partitionId, 'event_plan_id' => $plan->record_id,
                        'entity_type' => 'event', 'entity_id' => $manual, 'x' => 0, 'y' => 0,
                    ]);

                    $rows = self::rows($pattern->record_id);
                    [$kind, $index, [$days, $delta], [$jitter, $micro, $fromZone]] = $moment;
                    $seconds = match ($kind) {
                        'change' => $case['anchor'][0] + $days * 86400 + $delta * 60 + $jitter,
                        'event' => self::instant(self::startWall($rows[$index % count($rows)]), $zone) + $jitter,
                        'between' => self::instant(self::startWall($rows[$case['change_row'] % count($rows)]), $zone)
                            + intdiv(abs($case['anchor'][2] - $case['anchor'][1]), 2) + $jitter,
                        'midnight' => self::instant(gmdate('Y-m-d', self::naive($case['start_date']) + ($index % $case['count']) * 86400).' 00:00:00', $zone) + $jitter,
                        'all' => null,
                    };
                    $from = $seconds === null ? null
                        : Carbon::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $micro))->setTimezone($fromZone === 'plan' ? $zone : $fromZone);
                    $label = 'case '.self::show($case).', from '.($from === null ? 'null' : $from->format('Y-m-d H:i:s.u P'));

                    $deleted = $service->deleteGeneratedEvents($pattern, $from, $this->planner);

                    $want = 0;
                    foreach ($rows as $row) {
                        $starts = self::instant(self::startWall($row), $zone);
                        $goes = $seconds === null || $starts > $seconds || ($starts === $seconds && $micro === 0);
                        $want += (int) $goes;
                        $seen[$goes ? 'deleted' : 'kept']++;
                        $now = DB::table('events')->where('record_id', $row->record_id)->first();
                        $this->assertSame($goes, (bool) $now->deleted, self::startWall($row).' read in '.$zone.' ('.self::reading(self::startWall($row), $zone)[1].') '
                            .($goes ? 'has not started: kept' : 'has started: deleted').'; '.$label);
                        $this->assertSame($goes ? $this->planner->record_id : null, $now->deleted_by, $label);
                        $this->assertSame($goes ? 0 : 1, DB::table('event_plan_nodes')->where('entity_id', $row->record_id)->count(), 'its canvas node: '.$label);
                    }
                    $this->assertSame($want, $deleted, 'the count returned: '.$label);
                    $this->assertSame(0, DB::table('events')->where('source_pattern_id', $otherPattern->record_id)->where('deleted', true)->count(), "another pattern's events stay: ".$label);
                    $this->assertSame($other['count'], DB::table('event_plan_nodes')->whereIn('entity_id', DB::table('events')->where('source_pattern_id', $otherPattern->record_id)->pluck('record_id'))->count(), $label);
                    $this->assertFalse((bool) DB::table('events')->where('record_id', $manual)->value('deleted'), 'an event made by hand stays: '.$label);
                    $this->assertSame(1, DB::table('event_plan_nodes')->where('entity_id', $manual)->count(), $label);
                });
            });
        $this->assertGreaterThan(0, $seen['kept'], 'the generator never kept an event');
        $this->assertGreaterThan(0, $seen['deleted'], 'the generator never deleted an event');
    }
}
