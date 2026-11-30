<?php

namespace NewSolari\EventPlanning\Requests;

use Carbon\Carbon;
use Illuminate\Validation\Validator;

/**
 * An event plan's (or a recurring pattern's) end must not be before its start, compared on the
 * values the record WILL have: the request's where it sends a field (null included), else the
 * stored one.
 *
 * `end_date => after_or_equal:start_date` compares only when the request carries start_date, and
 * the SPA sends only the fields that changed (EventPlanFormModal leaves untouched dates out), so
 * a PUT of only end_date / end_time stored an end before the start (reproduced 2026-11-29).
 *
 * Dates: end_date >= start_date when both are set. Times (event plans): only on a one-day plan
 * (start_date = end_date) with both times set, end_time >= start_time. A plan without a time on
 * either end (all day, or an open end) has nothing to compare, as before; an end_date without a
 * start_date neither. Equal values are allowed, like after_or_equal.
 *
 * Only a request that sends at least one of these fields is judged. One that changes something
 * else (a title, the status) leaves the dates as they are stored, so it passes even when they
 * are out of order: plans stored that way before this check (by the bug above) stay editable,
 * and the next change to their dates or times must put them in order. Judging the stored values
 * alone answered 422 "End date must be on or after start date." to a rename, on a field the
 * caller never sent (2026-11-29; DateOrderPropertyTest covers both kinds of request).
 */
final class DateOrder
{
    /**
     * Add the errors for $input over $stored to $validator (fields that already failed their
     * own rules are left to those).
     *
     * @param  array<string, mixed>  $input  the request's fields
     * @param  array<string, mixed>  $stored  the record's stored start_date/end_date[/start_time/end_time] ([] on create)
     */
    public static function check(Validator $validator, array $input, array $stored = [], bool $withTimes = true): void
    {
        $fields = $withTimes ? ['start_date', 'end_date', 'start_time', 'end_time'] : ['start_date', 'end_date'];
        if ($validator->errors()->hasAny($fields)) {
            return;
        }
        if (array_intersect($fields, array_keys($input)) === []) {
            return; // the request leaves the dates and times as stored
        }
        $value =fn (string $field) => array_key_exists($field, $input) ? $input[$field] : ($stored[$field] ?? null);
        $sent = fn (string $field) => array_key_exists($field, $input);

        $start = self::day($value('start_date'));
        $end = self::day($value('end_date'));
        if ($start === null || $end === null) {
            return;
        }

        if ($end < $start) {
            // the field the caller changed is the one to fix
            $sent('end_date') || ! $sent('start_date')
                ? $validator->errors()->add('end_date', 'End date must be on or after start date.')
                : $validator->errors()->add('start_date', 'Start date must be on or before end date.');

            return;
        }

        if (! $withTimes || $end !== $start) {
            return;
        }
        $startTime = self::time($value('start_time'));
        $endTime = self::time($value('end_time'));
        if ($startTime !== null && $endTime !== null && $endTime < $startTime) {
            $sent('end_time') || $sent('end_date') || ! $sent('start_time')
                ? $validator->errors()->add('end_time', 'End time must be on or after start time on a one-day event.')
                : $validator->errors()->add('start_time', 'Start time must be on or before end time on a one-day event.');
        }
    }

    /**
     * 'Y-m-d' of the date the record will store, or null for no date (a value the date rule
     * refused never gets here).
     *
     * A number is a UNIX timestamp: the model's date cast stores 20261210 / '20261210' as
     * 1970-08-23 (HasAttributes::asDateTime reads anything is_numeric() as a timestamp), while
     * the date rule and Carbon::parse() read the string as 2026-12-10. Judging the parsed date let
     * {"end_date": 20261211} through against a stored start of 2026-12-12 and stored an end in
     * 1970 (an int was not judged at all). Found by DateOrderPropertyTest.
     */
    private static function day(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            try {
                return Carbon::createFromTimestamp($value, date_default_timezone_get())->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /** 'HH:MM' from 'HH:MM' (request) or 'HH:MM:SS' (MySQL time column), else null. */
    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{2}):(\d{2})/', $value, $m) ? "{$m[1]}:{$m[2]}" : null;
    }
}
