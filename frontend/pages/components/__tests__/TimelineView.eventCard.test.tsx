import { describe, it, expect, vi, beforeAll, afterAll, beforeEach, afterEach } from 'vitest';
import { render, screen } from '@/test/test-utils';
import { TimelineView } from '../TimelineView';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import type { CalendarEvent, CalendarDay } from '@/modules/event-planning/types';

// 2026-11-29 review: a plan's calendar event starts at its wall-clock "YYYY-MM-DD HH:MM:SS"
// (start_date + start_time). The card showed it with new Date(value), which is Invalid Date in
// older Safari and iOS WebViews (only the ISO "T" form is required to parse); and it showed
// metadata.venue, which the calendar event now carries from the plan's venue column.
const RealDate = Date;

/** Date as older Safari parses strings: a date-time with a space instead of "T" is invalid. */
class SafariDate extends RealDate {
  constructor(...args: unknown[]) {
    if (args.length === 1 && typeof args[0] === 'string' && /^\d{4}-\d{2}-\d{2} \d/.test(args[0])) {
      super(NaN);
      return;
    }
    super(...(args as ConstructorParameters<DateConstructor>));
  }
}

const originalTz = process.env.TZ;

const planEvent = {
  id: 'plan-1',
  type: 'event_plan',
  title: 'Gala',
  description: null,
  start_date: '2026-12-01 19:00:00',
  end_date: null,
  all_day: false,
  is_recurring: false,
  color: '#3b82f6',
  entity_type: 'event_plan',
  entity_id: 'plan-1',
  metadata: { status: 'planning', venue: 'Grand Hall' },
} as unknown as CalendarEvent;

const day = (date: string, events: CalendarEvent[] = []) => ({
  date,
  day: Number(date.slice(8, 10)),
  is_current_month: true,
  is_today: false,
  is_weekend: false,
  events,
}) as unknown as CalendarDay;

describe('TimelineView event card', () => {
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
    useEventPlanningStore.setState({
      calendarDate: new RealDate(2026, 11, 1),
      calendarLoading: false,
      fetchCalendarMonth: vi.fn(),
      calendarMonthData: {
        year: 2026,
        month: 12,
        month_name: 'December',
        weeks: [[day('2026-12-01', [planEvent])]],
        total_events: 1,
      },
    } as unknown as Partial<ReturnType<typeof useEventPlanningStore.getState>>);
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('shows the start time where the browser cannot parse "YYYY-MM-DD HH:MM:SS"', () => {
    vi.stubGlobal('Date', SafariDate);
    expect(Number.isNaN(new Date('2026-12-01 19:00:00').getTime())).toBe(true); // the emulation holds

    render(<TimelineView eventPlanId="plan-1" />);

    expect(screen.getByText('7:00 PM')).toBeInTheDocument(); // the plan's wall-clock time
    expect(screen.queryByText(/Invalid Date/)).not.toBeInTheDocument();
  });

  it('shows the wall-clock time as written, not shifted by the viewer\'s timezone', () => {
    render(<TimelineView eventPlanId="plan-1" />);

    expect(screen.getByText('7:00 PM')).toBeInTheDocument();
  });

  it('shows the venue', () => {
    render(<TimelineView eventPlanId="plan-1" />);

    expect(screen.getByText('Grand Hall')).toBeInTheDocument();
  });
});
