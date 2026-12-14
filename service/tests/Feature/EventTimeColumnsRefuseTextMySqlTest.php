<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The TIME columns that equivalent mutants rest on refuse text that is not a time. Those mutants
 * join a date and a time in another order or without the space (verification/mutation/equivalent/
 * events.json, Event::startsAt() and endsAt(); event-planning.json,
 * EventInstanceGeneratorService::deleteGeneratedEvents()), and PHP's date parser reads them alike
 * unless the time starts with a day's suffix (st, nd, rd, th). This app's MySQL connection is
 * strict (config/database.php, 'strict' => true), so a raw insert of 'th' fails with "Incorrect
 * time value" and no row holds it. The same row with a time is accepted, so the refusal is the
 * column's. SQLite keeps any text in a TIME column (a test engine's gap, not a state production
 * can reach), so the test runs on MySQL only: `docker/bin/solari test-backend <app> --db=mysql`.
 * This file is the same in the events and event-planning suites: each runs on its own app's
 * connection, and both read events.start_time (events migration 0001_01_01_0009).
 */
class EventTimeColumnsRefuseTextMySqlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string}>
     */
    public static function columns(): array
    {
        return [
            'start_time' => ['start_time'], // Event::startsAt(), EventInstanceGeneratorService::deleteGeneratedEvents()
            'end_time' => ['end_time'],     // Event::endsAt()
        ];
    }

    #[DataProvider('columns')]
    public function test_text_that_is_not_a_time_is_refused(string $column): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite keeps any text in a TIME column: run `docker/bin/solari test-backend <app> --db=mysql`');
        }
        $this->assertTrue(DB::connection()->getConfig('strict'), "this app's MySQL connection is not strict");

        DB::table('events')->insert($this->event('evt-time-ok', [$column => '10:00:00']));

        $refused = null;
        try {
            DB::table('events')->insert($this->event('evt-time-th', [$column => 'th']));
        } catch (QueryException $e) {
            $refused = $e->getMessage();
        }

        $this->assertNotNull($refused, "events.$column took 'th'");
        $this->assertStringContainsString("Incorrect time value: 'th' for column '$column'", $refused);
        $this->assertSame(['10:00:00'], DB::table('events')->pluck($column)->all());
    }

    /**
     * An events row with every column that has neither a default nor NULL filled, and $set.
     *
     * @param  array<string, string>  $set
     * @return array<string, string>
     */
    private function event(string $id, array $set): array
    {
        return array_merge([
            'record_id' => $id,
            'title' => 'A time column',
            'start_date' => '2026-12-12',
            'end_date' => '2026-12-12',
            'partition_id' => 'partition-time-column',
            'created_by' => 'user-time-column',
        ], $set);
    }
}
