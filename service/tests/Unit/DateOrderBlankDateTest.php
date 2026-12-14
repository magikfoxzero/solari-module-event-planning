<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Validator;
use NewSolari\EventPlanning\Requests\DateOrder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DateOrder::check() leaves a blank date unjudged, whatever its caller's middleware did: a date
 * of white space only is no date (it is not "now", as Carbon::parse('  ') would read it), so it
 * is never ordered against the other date. Over HTTP the global TrimStrings and
 * ConvertEmptyStringsToNull turn it into null first; this checks DateOrder's own handling.
 */
class DateOrderBlankDateTest extends TestCase
{
    /** @param array<string, mixed> $input @param array<string, mixed> $stored @return array<string, list<string>> */
    private function errorsFor(array $input, array $stored): array
    {
        $validator = Validator::make($input, []);
        DateOrder::check($validator, $input, $stored);

        return $validator->errors()->toArray();
    }

    #[Test]
    public function test_a_blank_end_date_is_not_ordered_against_a_later_stored_start(): void
    {
        foreach (['  ', "\t", " \n "] as $blank) {
            $this->assertSame([], $this->errorsFor(['end_date' => $blank], ['start_date' => '2099-01-01', 'end_date' => '2099-01-02']), json_encode($blank));
        }
    }

    #[Test]
    public function test_a_blank_start_date_is_not_ordered_against_an_earlier_stored_end(): void
    {
        foreach (['  ', "\t", " \n "] as $blank) {
            $this->assertSame([], $this->errorsFor(['start_date' => $blank], ['start_date' => '1999-01-01', 'end_date' => '1999-01-02']), json_encode($blank));
        }
    }

    #[Test]
    public function test_a_real_end_date_before_the_stored_start_is_still_refused(): void
    {
        $this->assertSame(['end_date' => ['End date must be on or after start date.']], $this->errorsFor(['end_date' => '2098-12-31'], ['start_date' => '2099-01-01', 'end_date' => '2099-01-02']));
    }
}
