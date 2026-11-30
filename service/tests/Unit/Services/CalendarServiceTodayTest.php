<?php

namespace Tests\Unit\Services;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Services\CalendarService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * The month grid's is_today is today in the plan's timezone (the zone its dates and times are
 * in). It was Carbon's isToday() in the server's UTC: tomorrow every evening in the Americas.
 */
class CalendarServiceTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plan(string $timezone): EventPlan
    {
        $partition = IdentityPartition::firstOrCreate(
            ['record_id' => 'calendar-today-partition'],
            ['name' => 'Calendar Today Partition']
        );
        $user = IdentityUser::firstOrCreate(['record_id' => 'calendar-today-user'], [
            'partition_id' => $partition->record_id,
            'username' => 'calendartoday',
            'email' => 'calendartoday@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);

        return EventPlan::create([
            'partition_id' => $partition->record_id,
            'title' => 'Winter gala ('.$timezone.')',
            'timezone' => $timezone,
            'created_by' => $user->record_id,
        ]);
    }

    /** @return array<string, bool> date => is_today */
    private function todayFlags(EventPlan $plan): array
    {
        $grid = (new CalendarService())->getMonthCalendarData($plan, 2026, 12);
        $flags = [];
        foreach ($grid['weeks'] as $week) {
            foreach ($week as $day) {
                $flags[$day['date']] = $day['is_today'];
            }
        }

        return $flags;
    }

    public function test_today_is_the_plans_today(): void
    {
        Carbon::setTestNow('2026-12-02 03:30:00'); // 21:30 on 1 December in Chicago

        $flags = $this->todayFlags($this->plan('America/Chicago'));

        $this->assertTrue($flags['2026-12-01']);
        $this->assertFalse($flags['2026-12-02']);
        $this->assertSame(1, count(array_filter($flags)));
    }

    public function test_a_utc_plan_keeps_utcs_today(): void
    {
        Carbon::setTestNow('2026-12-02 03:30:00');

        $flags = $this->todayFlags($this->plan('UTC'));

        $this->assertTrue($flags['2026-12-02']);
        $this->assertFalse($flags['2026-12-01']);
    }

    public function test_an_unknown_timezone_falls_back_to_the_apps(): void
    {
        Carbon::setTestNow('2026-12-02 03:30:00');

        $flags = $this->todayFlags($this->plan('Mars/Olympus_Mons'));

        $this->assertTrue($flags['2026-12-02']);
    }
}
