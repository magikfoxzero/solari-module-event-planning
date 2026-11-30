import { describe, it, expect, vi, beforeAll, afterAll, beforeEach, afterEach } from 'vitest';
import { render, screen } from '@/test/test-utils';
import { TimelineView } from '../TimelineView';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import type { CalendarEvent, CalendarDay } from '@/modules/event-planning/types';

// The calendar's days are calendar dates ('YYYY-MM-DD'). The suite runs in UTC, where
// new Date('2026-12-01') is midnight of that same day, so this runs in America/Chicago, where
// it is 18:00 on 30 November.
const originalTz = process.env.TZ;

const event = {
  id: 'plan-1',
  type: 'event_plan',
  title: 'Gala',
  start_date: '2026-12-01 19:00:00',
  end_date: null,
  all_day: false,
  is_recurring: false,
  color: '#3b82f6',
  entity_type: 'event_plan',
  metadata: {},
} as unknown as CalendarEvent;

const day = (date: string, events: CalendarEvent[] = []) => ({
  date,
  day: Number(date.slice(8, 10)),
  is_current_month: true,
  is_today: false,
  is_weekend: false,
  events,
}) as unknown as CalendarDay;

describe('TimelineView days in the viewer\'s timezone', () => {
  beforeAll(() => {
    process.env.TZ = 'America/Chicago';
  });

  afterAll(() => {
    if (originalTz === undefined) {
      delete process.env.TZ;
    } else {
      process.env.TZ = originalTz;
    }
  });

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-02T03:30:00Z')); // 1 December, 21:30 CST
    useEventPlanningStore.setState({
      calendarDate: new Date(2026, 11, 1),
      calendarLoading: false,
      fetchCalendarMonth: vi.fn(),
      calendarMonthData: {
        year: 2026,
        month: 12,
        month_name: 'December',
        weeks: [[day('2026-11-30'), day('2026-12-01', [event])]],
        total_events: 1,
      },
    } as unknown as Partial<ReturnType<typeof useEventPlanningStore.getState>>);
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('runs in America/Chicago', () => {
    // guards the test below: in UTC it would pass even with the bug
    expect(new Date('2026-11-29T21:00:00Z').getTimezoneOffset()).toBe(360);
    expect(new Date('2027-07-04T17:00:00Z').getTimezoneOffset()).toBe(300);
  });

  it('labels a day with its own date and weekday, and marks today', () => {
    render(<TimelineView eventPlanId="plan-1" />);

    const marker = screen.getByText('Tue').parentElement!; // 1 December 2026 is a Tuesday
    expect(marker).toHaveTextContent(/^1Tue$/);
    expect(marker.parentElement).toHaveClass('text-accent'); // today here
  });
});
