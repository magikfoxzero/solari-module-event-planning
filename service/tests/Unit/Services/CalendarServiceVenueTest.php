<?php

namespace Tests\Unit\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Services\CalendarService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * A plan's calendar event carries its venue (metadata.venue, which the timeline and calendar
 * views show). 2026-11-29 review: event_plans got a venue column today, but the calendar event
 * still had only venue_place_id, so the views' metadata.venue was always empty.
 */
class CalendarServiceVenueTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_plans_calendar_event_carries_its_venue(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'calendar-venue-partition', 'name' => 'Calendar Venue']);
        $user = IdentityUser::create([
            'record_id' => 'calendar-venue-user',
            'partition_id' => $partition->record_id,
            'username' => 'calendarvenue',
            'email' => 'calendarvenue@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $plan = EventPlan::create([
            'partition_id' => $partition->record_id,
            'title' => 'Winter gala',
            'venue' => 'Grand Hall & Gardens',
            'start_date' => '2026-12-05',
            'start_time' => '19:00:00',
            'timezone' => 'UTC',
            'created_by' => $user->record_id,
        ]);
        $bare = EventPlan::create([
            'partition_id' => $partition->record_id,
            'title' => 'No venue yet',
            'start_date' => '2026-12-06',
            'timezone' => 'UTC',
            'created_by' => $user->record_id,
        ]);

        $events = [];
        foreach ((new CalendarService())->getMonthCalendarData($plan, 2026, 12)['weeks'] as $week) {
            foreach ($week as $day) {
                foreach ($day['events'] as $event) {
                    $events[$event['id']] = $event;
                }
            }
        }

        $this->assertArrayHasKey($plan->record_id, $events);
        $this->assertSame('Grand Hall & Gardens', $events[$plan->record_id]['metadata']['venue'] ?? null);
        $this->assertSame('2026-12-05 19:00:00', $events[$plan->record_id]['start_date']);

        $bareEvent = (new CalendarService())->getMonthCalendarData($bare, 2026, 12);
        foreach ($bareEvent['weeks'] as $week) {
            foreach ($week as $day) {
                foreach ($day['events'] as $event) {
                    if ($event['id'] === $bare->record_id) {
                        $this->assertNull($event['metadata']['venue'] ?? null);
                    }
                }
            }
        }
    }
}
