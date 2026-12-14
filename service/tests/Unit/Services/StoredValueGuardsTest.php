<?php

namespace Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\EventPlanning\Services\SeatPlanLayoutService;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stored values no request rule has checked, reaching the services directly (MUT8-INV, 2026-12-12:
 * accounted as unreachable because the request rules refuse them; a pattern or table written by other
 * code reaches them):
 *
 * - a pattern's stored duration_hours that is text but no number is malformed data, not a zero-length
 *   event (the rule is `numeric`; "1.5" stored as text from a form is still read as 1.5, "1.5 hours" is
 *   malformed);
 * - a rectangular table whose capacity is not positive has no preset seats;
 * - a stored duration outside the request's own range (0.5 to 24 hours, StoreRecurringPatternRequest)
 *   is malformed data and generates nothing: past PHP's int range its minutes wrapped round to some
 *   other length or ended before the start (OTHER-B, 2026-12-12; the range: review T6c1, 2026-12-13).
 */
class StoredValueGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-stored-guards';

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P, 'name' => 'Stored', 'description' => 't']);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-stored-guards', 'partition_id' => self::P, 'username' => 'epstoredguards',
            'email' => 'epstoredguards@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->plan = EventPlan::create([
            'record_id' => 'ep-stored-guards', 'partition_id' => self::P, 'title' => 'Stored', 'status' => 'planning',
            'timezone' => 'UTC', 'created_by' => $user->record_id,
        ]);
    }

    private function pattern(string $id, array $template): RecurringEventPattern
    {
        return RecurringEventPattern::create([
            'record_id' => $id, 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
            'name' => "Pattern {$id}", 'recurrence_type' => 'daily', 'interval_value' => 1,
            'start_date' => '2099-01-01', 'event_template' => $template,
        ]);
    }

    #[Test]
    public function test_a_stored_duration_that_is_text_but_no_number_is_malformed(): void
    {
        $service = new EventInstanceGeneratorService;
        // the control: a number stored as text is read as that number
        $text = $service->generateFromPattern($this->pattern('pat-stored-text', ['start_time' => '10:00', 'duration_hours' => '1.5']), 1, null, false);
        $this->assertSame(['10:00:00', '11:30:00'], [$text[0]->start_time, $text[0]->end_time]);

        try {
            $service->generateFromPattern($this->pattern('pat-stored-word', ['start_time' => '10:00', 'duration_hours' => 'two']), 1, null, false);
            $this->fail('a duration of "two" hours was taken');
        } catch (MalformedDataException $e) {
            $this->assertSame('duration_hours', $e->path);
        }
        // text that only starts with a number is no number either: (float) would read it as 1.5
        try {
            $service->generateFromPattern($this->pattern('pat-stored-lead', ['start_time' => '10:00', 'duration_hours' => '1.5 hours']), 1, null, false);
            $this->fail('a duration of "1.5 hours" was taken');
        } catch (MalformedDataException $e) {
            $this->assertSame('duration_hours', $e->path);
        }
        $this->assertSame(1, Event::count(), 'nothing was generated from the malformed patterns');
    }

    /** @return array<string, array{0: int|float|string}> stored durations no request could write (numeric, 0.5 to 24) */
    public static function durationsOutsideTheRequestsRange(): array
    {
        return [
            '3.07e17 hours: cast to an int its minutes wrapped round to 4096' => [3.074457345618259e17],
            '153722867280912930 hours: it ended a minute before the start' => [153722867280912930],
            '"1e400": numeric text, infinite as a float' => ['1e400'],
            '1.6e14 hours: past any date' => [1.6e14],
            'a little over a day' => [24.01],
            'a little under half an hour' => [0.49],
            'no length' => [0],
            'a negative length, as text' => ['-1'],
        ];
    }

    #[Test]
    #[DataProvider('durationsOutsideTheRequestsRange')]
    public function test_a_stored_duration_outside_the_requests_range_is_malformed_and_nothing_is_generated(int|float|string $hours): void
    {
        $service = new EventInstanceGeneratorService;
        $pattern = $this->pattern('pat-stored-range', ['start_time' => '10:00', 'duration_hours' => $hours]);

        try {
            $service->generateFromPattern($pattern, 1, null, false);
            $this->fail('a duration of '.var_export($hours, true).' hours was taken');
        } catch (MalformedDataException $e) {
            $this->assertSame('duration_hours', $e->path);
            // the logged message names the range the request allows
            $this->assertSame('a number of hours from 0.5 to 24', $e->expected);
        }
        $this->assertSame(0, Event::count(), 'nothing was generated');
    }

    /** @return array<string, array{0: int|float|string, 1: string, 2: int}> a duration at a bound, the end time of a 10:00 start, the days it ends after its start's */
    public static function durationsAtTheRequestsBounds(): array
    {
        return [
            'half an hour, the least' => [0.5, '10:30:00', 0],
            'a day, the most: the same time on the next day' => [24, '10:00:00', 1],
            '"24" as text, as a form-encoded request stores it' => ['24', '10:00:00', 1],
        ];
    }

    #[Test]
    #[DataProvider('durationsAtTheRequestsBounds')]
    public function test_a_stored_duration_at_the_requests_bounds_still_ends_the_occurrence(int|float|string $hours, string $endTime, int $days): void
    {
        $events = (new EventInstanceGeneratorService)->generateFromPattern(
            $this->pattern('pat-stored-bound', ['start_time' => '10:00', 'duration_hours' => $hours]), 1, null, false);

        $this->assertCount(1, $events);
        $this->assertSame(['10:00:00', $endTime], [$events[0]->start_time, $events[0]->end_time]);
        $this->assertSame($events[0]->start_date->copy()->addDays($days)->format('Y-m-d'), $events[0]->end_date->format('Y-m-d'));
    }

    #[Test]
    public function test_a_rectangular_table_without_a_positive_capacity_has_no_preset_seats(): void
    {
        $service = new SeatPlanLayoutService;
        foreach ([0, -1] as $capacity) {
            $table = new SeatTable(['table_type' => 'rectangular', 'capacity' => $capacity, 'width' => 200, 'height' => 80]);
            $this->assertSame([], $service->calculatePresetSeatPositions($table), "capacity {$capacity}");
        }
        // the control: a capacity of 3 is two seats on top, one below
        $three = new SeatTable(['table_type' => 'rectangular', 'capacity' => 3, 'width' => 200, 'height' => 80]);
        $this->assertSame([1, 2, 3], array_column($service->calculatePresetSeatPositions($three), 'seat_number'));
    }
}
