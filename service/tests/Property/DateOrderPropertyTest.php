<?php

namespace Tests\Property;

// round one's base class (PBT_SEED / PBT_ITERATIONS): test-backend bind-mounts the local core
// (webos/packages/core, tests included) over vendor/newsolari/core
require_once __DIR__.'/../../vendor/newsolari/core/tests/Property/Support/PropertyTestCase.php';

use Eris\Generator;
use Eris\Generators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use NewSolari\Core\Tests\Property\Support\PropertyTestCase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Requests\DateOrder;
use PHPUnit\Framework\Attributes\Test;

/**
 * DateOrder (an event plan's / recurring pattern's end must not be before its start) over
 * generated stored rows and partial updates, with the routes' own date rules in front of it.
 *
 * The oracle is the record the request would leave: the stored row hydrated into the model, the
 * sent fields set on it the way update($validated) / create sets them, and the dates read back
 * through the model's 'date' casts — the values that would be saved. The plan is accepted iff
 * the rules pass and, on those values: end_date >= start_date when both are set; on a one-day
 * plan with both times set, end_time >= start_time (to the minute, as documented); a plan with
 * no time on either end, or no date on either end, has nothing to compare. A request that sends
 * none of the compared fields (a rename) is not judged: it passes whatever the stored order.
 *
 * Request values go through what the global middleware does first (TrimStrings,
 * ConvertEmptyStringsToNull), so '' arrives as null, as it does in the service.
 */
class DateOrderPropertyTest extends PropertyTestCase
{
    /** A week, so that one-day plans (start = end) are common. */
    private const DAYS = ['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'];

    private const TIMES = ['00:00', '09:00', '09:30', '15:00', '18:00', '23:59'];

    /**
     * EventPlanningController::update's date/time rules. date_format:Y-m-d since 2026-11-29: the
     * date rule alone took a number, which the model stored as a 1970 timestamp (the
     * counterexample below); numbers and datetimes are now refused by the rules, before DateOrder.
     */
    private const PLAN_UPDATE_RULES = [
        'start_date' => 'nullable|date|date_format:Y-m-d',
        'end_date' => 'nullable|date|date_format:Y-m-d',
        'start_time' => 'nullable|date_format:H:i',
        'end_time' => 'nullable|date_format:H:i',
    ];

    /** StoreEventPlanRequest's date/time rules */
    private const PLAN_STORE_RULES = [
        'start_date' => 'nullable|date|date_format:Y-m-d',
        'end_date' => 'nullable|date|date_format:Y-m-d|after_or_equal:start_date',
        'start_time' => 'nullable|date_format:H:i',
        'end_time' => 'nullable|date_format:H:i',
    ];

    /** EventPlanningController::updateRecurringPattern's date rules */
    private const PATTERN_UPDATE_RULES = [
        'start_date' => 'sometimes|date|date_format:Y-m-d',
        'end_date' => 'nullable|date|date_format:Y-m-d',
    ];

    /** A stored date as the database returns it (a date column; or datetime text). */
    private static function storedDate(): Generator
    {
        return Generators::frequency(
            [1, Generators::constant(null)],
            [4, Generators::elements(self::DAYS)],
            [1, Generators::map(fn ($d) => $d.' 00:00:00', Generators::elements(self::DAYS))],
        );
    }

    /** A stored time as the database returns it (MySQL TIME: HH:MM:SS). */
    private static function storedTime(): Generator
    {
        return Generators::frequency(
            [1, Generators::constant(null)],
            [3, Generators::map(fn ($t) => $t.':00', Generators::elements(self::TIMES))],
            [1, Generators::elements(self::TIMES)],
        );
    }

    /** A date a client may send: the SPA's 'YYYY-MM-DD' mostly, and other things the date rule takes or refuses. */
    private static function sentDate(): Generator
    {
        return Generators::frequency(
            [6, Generators::elements(self::DAYS)],
            [2, Generators::constant(null)],
            [1, Generators::constant('')],
            [3, Generators::map(
                static fn (array $t): mixed => match ($t[1]) {
                    'datetime' => $t[0].' 19:00:00',
                    'zulu' => $t[0].'T23:30:00Z',
                    'west' => $t[0].'T23:30:00-10:00',
                    'east' => $t[0].'T00:30:00+14:00',
                    'padded' => ' '.$t[0].' ',
                    'numeric' => str_replace('-', '', $t[0]),        // '20261210': the date rule takes it
                    'int' => (int) str_replace('-', '', $t[0]),      // 20261210 in a JSON body
                    'relative' => $t[0].' +1 day',
                    'invalid' => '2026-02-30',
                    'junk' => 'not a date',
                },
                Generators::tuple(Generators::elements(self::DAYS), Generators::elements(
                    'datetime', 'zulu', 'west', 'east', 'padded', 'numeric', 'int', 'relative', 'invalid', 'junk',
                )),
            )],
        );
    }

    /** A time a client may send: 'HH:MM' mostly. */
    private static function sentTime(): Generator
    {
        return Generators::frequency(
            [6, Generators::elements(self::TIMES)],
            [2, Generators::constant(null)],
            [1, Generators::elements(['', '9:30', '24:00', '15:00:00', 'noon'])],
        );
    }

    /**
     * [stored DB row, request input]. Sometimes a rename: the title alone, none of the compared
     * fields (the stored row is then often out of order, as the bug DateOrder fixes left some).
     */
    private static function update(bool $withTimes): Generator
    {
        $keys = $withTimes ? ['start_date', 'end_date', 'start_time', 'end_time'] : ['start_date', 'end_date'];

        return Generators::map(
            static function (array $t) use ($keys): array {
                [$stored, $sent, $values, $oneDay, $rename] = $t;
                if ($oneDay && $stored[0] !== null) {
                    $stored[1] = $stored[0]; // a stored one-day plan: its times are compared
                }
                $row = array_combine($keys, array_slice($stored, 0, count($keys)));
                $input = $rename ? ['title' => 'Renamed'] : [];
                foreach ($keys as $i => $key) {
                    if ($sent[$i] && ! $rename) {
                        $input[$key] = $values[$i];
                    }
                }

                return [$row, $input];
            },
            Generators::tuple(
                Generators::tuple(self::storedDate(), self::storedDate(), self::storedTime(), self::storedTime()),
                Generators::tuple(Generators::bool(), Generators::bool(), Generators::bool(), Generators::bool()),
                Generators::tuple(self::sentDate(), self::sentDate(), self::sentTime(), self::sentTime()),
                Generators::frequency([2, Generators::constant(false)], [1, Generators::constant(true)]),
                Generators::frequency([5, Generators::constant(false)], [1, Generators::constant(true)]),
            ),
        );
    }

    /** Does the request send any field DateOrder compares? */
    private static function touchesDates(array $input, bool $withTimes): bool
    {
        $fields = $withTimes ? ['start_date', 'end_date', 'start_time', 'end_time'] : ['start_date', 'end_date'];

        return array_intersect(array_keys($input), $fields) !== [];
    }

    /** What TrimStrings + ConvertEmptyStringsToNull leave of the request. */
    private static function middleware(array $input): array
    {
        return array_map(static function ($v) {
            if (! is_string($v)) {
                return $v;
            }
            $v = trim($v);

            return $v === '' ? null : $v;
        }, $input);
    }

    /**
     * The record the request leaves: the stored row hydrated, then the validated fields set
     * (update($validated) / create), read back through the casts. [start, end, start_time, end_time].
     *
     * @param  class-string<Model>  $class
     */
    private static function resulting(string $class, array $row, array $validated): array
    {
        $model = (new $class)->newFromBuilder($row);
        $model->forceFill($validated);

        return [
            $model->start_date?->format('Y-m-d'),
            $model->end_date?->format('Y-m-d'),
            $model->getAttribute('start_time'),
            $model->getAttribute('end_time'),
        ];
    }

    private static function minutes(?string $time): ?int
    {
        return $time !== null && preg_match('/^(\d{2}):(\d{2})/', $time, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }

    /** The documented order rule on the values the record will have. */
    private static function inOrder(array $record, bool $withTimes): bool
    {
        [$start, $end, $startTime, $endTime] = $record;
        if ($start === null || $end === null) {
            return true;
        }
        if ($end < $start) {
            return false;
        }
        if (! $withTimes || $end !== $start) {
            return true;
        }
        $st = self::minutes($startTime);
        $et = self::minutes($endTime);

        return $st === null || $et === null || $et >= $st;
    }

    /**
     * Runs one case; returns the validator's errors (DateOrder's only) for the placement checks.
     *
     * @param  class-string<Model>  $class
     */
    private function judge(string $class, array $rules, array $row, array $rawInput, bool $withTimes, bool $create): void
    {
        $input = self::middleware($rawInput);
        $stored = $create ? [] : (new $class)->newFromBuilder($row)->only(array_keys($rules));

        $rulesOnly = Validator::make($input, $rules);
        $rulesPass = $rulesOnly->passes();
        $validator = Validator::make($input, $rules)
            ->after(fn ($v) => DateOrder::check($v, $input, $stored, $withTimes));
        $accepted = $validator->passes();

        $record = $rulesPass ? self::resulting($class, $create ? [] : $row, $rulesOnly->validated()) : null;
        $expected = $rulesPass && (! self::touchesDates($input, $withTimes) || self::inOrder($record, $withTimes));
        $case = ($create ? 'create ' : 'stored '.self::show($row).', update ').self::show($rawInput)
            .($record ? ' -> record '.self::show($record) : ' (refused by the rules)');
        $this->assertSame($expected, $accepted, ($expected ? 'refused' : 'accepted').': '.$case
            .($accepted ? '' : ' errors '.self::show($validator->errors()->toArray())));

        if (! $rulesPass || $accepted) {
            return;
        }
        // the field the caller changed is the one to fix
        $errors = array_keys($validator->errors()->toArray());
        $this->assertCount(1, $errors, 'one order error: '.$case);
        $sent = array_keys($input);
        $dates = array_values(array_intersect($sent, ['start_date', 'end_date']));
        if (in_array($errors[0], ['start_date', 'end_date'], true) && count($dates) === 1) {
            $this->assertSame($dates[0], $errors[0], 'the date error is on the date the caller did not send: '.$case);
        }
        if (in_array($errors[0], ['start_time', 'end_time'], true)) {
            if (in_array('end_time', $sent, true) && ! in_array('start_time', $sent, true)) {
                $this->assertSame('end_time', $errors[0], 'only end_time was sent: '.$case);
            }
            if ($sent === ['start_time']) {
                $this->assertSame('start_time', $errors[0], 'only start_time was sent: '.$case);
            }
        }
    }

    /**
     * The property's counterexample (2026-11-29), kept: the date rule takes a number
     * (strtotime('20261212')), the model's date cast stores it as a UNIX timestamp (1970-08-23),
     * and DateOrder judged the parsed date (a string) or nothing (an int).
     */
    #[Test]
    public function a_numeric_end_date_is_judged_as_the_timestamp_the_model_stores(): void
    {
        $row = ['start_date' => '2026-12-12', 'end_date' => null, 'start_time' => null, 'end_time' => null];
        $stored = (new EventPlan)->newFromBuilder($row)->only(array_keys(self::PLAN_UPDATE_RULES));
        foreach ([20261212, '20261212'] as $end) {
            $record = self::resulting(EventPlan::class, $row, ['end_date' => $end]);
            $this->assertSame('1970-08-23', $record[1], 'what the model stores for '.self::show($end));
            $validator = Validator::make(['end_date' => $end], self::PLAN_UPDATE_RULES)
                ->after(fn ($v) => DateOrder::check($v, ['end_date' => $end], $stored));
            $this->assertFalse($validator->passes(), 'an end stored in 1970 before a start in 2026 was accepted: '.self::show($end));
            $this->assertSame(['end_date'], array_keys($validator->errors()->toArray()));
        }

        // create: after_or_equal compares strtotime() values, so it passes too
        $input = ['start_date' => '2026-12-10', 'end_date' => '20270101'];
        $validator = Validator::make($input, self::PLAN_STORE_RULES)->after(fn ($v) => DateOrder::check($v, $input));
        $this->assertFalse($validator->passes(), 'create with a numeric end_date');

        // a pattern's end_date the same way
        $row = ['start_date' => '2026-12-12', 'end_date' => null];
        $stored = (new RecurringEventPattern)->newFromBuilder($row)->only(['start_date', 'end_date']);
        $validator = Validator::make(['end_date' => 20261212], self::PATTERN_UPDATE_RULES)
            ->after(fn ($v) => DateOrder::check($v, ['end_date' => 20261212], $stored, withTimes: false));
        $this->assertFalse($validator->passes(), 'pattern update with a numeric end_date');
    }

    /**
     * Kept (2026-11-29): DateOrder judged the stored values even when the request sent none of
     * them, so a plan stored out of order (by the bug DateOrder fixes) answered 422 on end_date to
     * a rename. A request that touches a date or time is still judged on the values the record
     * will have.
     */
    #[Test]
    public function an_edit_that_sends_no_date_or_time_is_not_judged(): void
    {
        $plans = [
            ['start_date' => '2026-12-12', 'end_date' => '2026-12-10', 'start_time' => null, 'end_time' => null],
            ['start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'start_time' => '18:00:00', 'end_time' => '09:00:00'],
        ];
        foreach ($plans as $row) {
            $stored = (new EventPlan)->newFromBuilder($row)->only(array_keys(self::PLAN_UPDATE_RULES));
            $passes = fn (array $input): bool => Validator::make($input, self::PLAN_UPDATE_RULES)
                ->after(fn ($v) => DateOrder::check($v, $input, $stored))->passes();
            $this->assertTrue($passes(['title' => 'Renamed']), 'a rename of the stored '.self::show($row));
            $this->assertTrue($passes([]), 'an empty update of the stored '.self::show($row));
            $this->assertFalse($passes(['end_time' => '08:00']), 'a time change leaving '.self::show($row).' out of order');
        }

        $row = ['start_date' => '2026-12-12', 'end_date' => '2026-12-10'];
        $stored = (new RecurringEventPattern)->newFromBuilder($row)->only(['start_date', 'end_date']);
        $passes = fn (array $input): bool => Validator::make($input, self::PATTERN_UPDATE_RULES)
            ->after(fn ($v) => DateOrder::check($v, $input, $stored, withTimes: false))->passes();
        $this->assertTrue($passes(['name' => 'Renamed']), 'a pattern rename');
        $this->assertFalse($passes(['end_date' => '2026-12-11']), 'a pattern end still before its start');
    }

    #[Test]
    public function a_plan_update_is_accepted_iff_the_resulting_plan_is_in_order(): void
    {
        $outOfOrderRenames = 0;
        $this->property(300)->forAll(self::update(true))->then(function (array $case) use (&$outOfOrderRenames): void {
            [$row, $input] = $case;
            if (! self::touchesDates($input, true) && ! self::inOrder(self::resulting(EventPlan::class, $row, []), true)) {
                $outOfOrderRenames++;
            }
            $this->judge(EventPlan::class, self::PLAN_UPDATE_RULES, $row, $input, true, false);
        });
        $this->assertGreaterThan(0, $outOfOrderRenames, 'the generator made no rename of a plan stored out of order');
    }

    #[Test]
    public function a_plan_create_is_accepted_iff_the_new_plan_is_in_order(): void
    {
        $this->property(200)->forAll(self::update(true))->then(function (array $case): void {
            $this->judge(EventPlan::class, self::PLAN_STORE_RULES, [], $case[1], true, true);
        });
    }

    #[Test]
    public function a_pattern_update_is_accepted_iff_the_resulting_pattern_is_in_order(): void
    {
        $this->property(200)->forAll(self::update(false))->then(function (array $case): void {
            [$row, $input] = $case;
            $this->judge(RecurringEventPattern::class, self::PATTERN_UPDATE_RULES, $row, $input, false, false);
        });
    }
}
