<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Validator;
use NewSolari\EventPlanning\Requests\DateOrder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DateOrder::check() called directly with values its callers' rules (date_format) never let
 * through: it reads a date as the model's date cast would store it (a number is a UNIX timestamp,
 * as HasAttributes::asDateTime reads anything is_numeric()), and a time only from a value that
 * starts with HH:MM.
 */
class DateOrderDirectInputTest extends TestCase
{
    /** @param array<string, mixed> $input @param array<string, mixed> $stored @return array<string, list<string>> */
    private function errorsFor(array $input, array $stored): array
    {
        $validator = Validator::make($input, []);
        DateOrder::check($validator, $input, $stored);

        return $validator->errors()->toArray();
    }

    #[Test]
    public function test_an_integer_or_float_date_is_a_timestamp(): void
    {
        $stored = ['start_date' => '2026-12-12', 'end_date' => '2026-12-13'];
        $late = ['end_date' => ['End date must be on or after start date.']];
        // 20261211 seconds after 1970-01-01 is 1970-08-23, before the stored start
        $this->assertSame($late, $this->errorsFor(['end_date' => 20261211], $stored), 'int');
        $this->assertSame($late, $this->errorsFor(['end_date' => 20261211.0], $stored), 'float');
    }

    #[Test]
    public function test_a_numeric_string_date_is_a_timestamp_not_a_calendar_date(): void
    {
        // as a timestamp 1970-08-23 (before 1971); parsed as Ymd it would be 2026-12-11 (after)
        $this->assertSame(
            ['end_date' => ['End date must be on or after start date.']],
            $this->errorsFor(['end_date' => '20261211'], ['start_date' => '1971-01-01', 'end_date' => '1971-01-02'])
        );
    }

    #[Test]
    public function test_a_number_too_large_for_a_timestamp_is_no_date(): void
    {
        // createFromTimestamp() throws on it; Carbon::parse() would read it as 9999-12-12
        $huge = str_repeat('9', 40);
        $this->assertSame([], $this->errorsFor(['start_date' => $huge], ['start_date' => '2026-12-12', 'end_date' => '2026-12-12']));
    }

    #[Test]
    public function test_a_time_must_start_with_hh_mm(): void
    {
        $oneDay = ['start_date' => '2026-12-10', 'end_date' => '2026-12-10'];
        // 'x11:00' is no time, so the times are not ordered
        $this->assertSame([], $this->errorsFor(['start_time' => 'x11:00', 'end_time' => '10:30'], $oneDay));
        $this->assertSame(
            ['end_time' => ['End time must be on or after start time on a one-day event.']],
            $this->errorsFor(['start_time' => '11:00', 'end_time' => '10:30'], $oneDay)
        );
    }
}
