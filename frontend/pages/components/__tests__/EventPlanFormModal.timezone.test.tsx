import { describe, it, expect, vi, beforeAll, afterAll, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import '@testing-library/jest-dom';
import { EventPlanFormModal } from '../EventPlanFormModal';
import type { EventPlan, EventPlanCreateInput } from '@/modules/event-planning/types';
import { defined } from '@/test/defined';

const m = vi.hoisted(() => ({
  createEventPlan: vi.fn<(data: EventPlanCreateInput) => Promise<EventPlan>>(),
  updateEventPlan: vi.fn<(id: string, data: Partial<EventPlanCreateInput>) => Promise<EventPlan>>(),
}));

vi.mock('@/modules/event-planning/store', () => ({
  useEventPlanningStore: () => ({
    createEventPlan: m.createEventPlan,
    updateEventPlan: m.updateEventPlan,
  }),
}));

vi.mock('@/modules/budgets/api', () => ({
  listBudgets: () => Promise.resolve({ budgets: [] }),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

// An event plan is stored as start_date + start_time (+ end_date/end_time) in the plan's own
// timezone: a wall-clock event ("15:00 at the venue"). The form sent event_date/event_end_date,
// which the API has never had (dropped), and filled the inputs from them (always empty) through
// toISOString().slice(0, 16), which shows UTC as local time. The suite runs in UTC, where the
// timezone part is invisible, so these tests run in America/Chicago.
const originalTz = process.env.TZ;

const stored: EventPlan = {
  record_id: 'plan-tz',
  partition_id: 'part-1',
  title: 'Winter gala',
  description: null,
  event_type: 'party',
  status: 'planning',
  // date casts are sent as the calendar date (new Date() of it is the evening before in Chicago)
  start_date: '2026-12-01',
  start_time: '15:00:00',
  // the shape the API used to send (midnight UTC) still reads as the same day
  end_date: '2026-12-02T00:00:00.000000Z',
  end_time: '09:30:00',
  timezone: 'America/Chicago',
  venue: null,
  venue_place_id: null,
  expected_guests: 120,
  budget_id: null,
  canvas_state: null,
  default_view: 'canvas',
  is_recurring: false,
  recurring_pattern_id: null,
  notes: null,
  created_by: 'admin-1',
  updated_by: null,
  created_at: '2026-11-01T09:00:00Z',
  updated_at: '2026-11-01T09:00:00Z',
  deleted_at: null,
};

const dateInputs = () =>
  Array.from(document.querySelectorAll<HTMLInputElement>('input[type="datetime-local"]'));
const startInput = () => defined(dateInputs()[0], 'the start date input');
/** The (id, payload) of the first updateEventPlan call. */
const firstUpdate = () => defined(m.updateEventPlan.mock.calls[0], 'the updateEventPlan call');

describe('EventPlanFormModal dates', () => {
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
    vi.clearAllMocks();
    m.createEventPlan.mockResolvedValue(stored);
    m.updateEventPlan.mockResolvedValue(stored);
  });

  it('runs in America/Chicago', () => {
    // guards the tests below: in UTC they would pass even with the bug
    expect(new Date('2026-12-01T00:00:00Z').getTimezoneOffset()).toBe(360);
    expect(Intl.DateTimeFormat().resolvedOptions().timeZone).toBe('America/Chicago');
  });

  it('shows the stored date and time as written, not shifted to the previous day', async () => {
    render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={vi.fn()} />);

    await waitFor(() => {
      expect(dateInputs().map((i) => i.value)).toEqual(['2026-12-01T15:00', '2026-12-02T09:30']);
    });
  });

  it('creates a plan with the date, time and timezone the API stores', async () => {
    render(<EventPlanFormModal eventPlan={null} onClose={vi.fn()} onSave={vi.fn()} />);

    fireEvent.change(screen.getByPlaceholderText('Enter event plan title'), { target: { value: 'Gala' } });
    const [start, end] = dateInputs();
    fireEvent.change(defined(start, 'the start date input'), { target: { value: '2026-12-01T15:00' } });
    fireEvent.change(defined(end, 'the end date input'), { target: { value: '2026-12-01T23:30' } });
    fireEvent.click(screen.getByRole('button', { name: /create event plan/i }));

    await waitFor(() => {
      expect(m.createEventPlan).toHaveBeenCalledWith(expect.objectContaining({
        start_date: '2026-12-01',
        start_time: '15:00',
        end_date: '2026-12-01',
        end_time: '23:30',
        timezone: 'America/Chicago',
      }));
    });
  });

  it('leaves the stored dates alone when editing something else', async () => {
    render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={vi.fn()} />);

    await waitFor(() => expect(startInput().value).toBe('2026-12-01T15:00'));
    fireEvent.change(screen.getByPlaceholderText('Enter event plan title'), { target: { value: 'Renamed' } });
    fireEvent.click(screen.getByRole('button', { name: /update event plan/i }));

    await waitFor(() => expect(m.updateEventPlan).toHaveBeenCalled());
    const [id, payload] = firstUpdate();
    expect(id).toBe('plan-tz');
    expect(payload.title).toBe('Renamed');
    const dateKeys: (keyof EventPlanCreateInput)[] = ['start_date', 'start_time', 'end_date', 'end_time', 'timezone'];
    for (const key of dateKeys) {
      expect(payload[key], key).toBeUndefined();
    }
  });

  it('sends a changed date and time as written, in the plan\'s timezone', async () => {
    render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={vi.fn()} />);

    await waitFor(() => expect(startInput().value).toBe('2026-12-01T15:00'));
    fireEvent.change(startInput(), { target: { value: '2026-12-03T10:00' } });
    fireEvent.click(screen.getByRole('button', { name: /update event plan/i }));

    await waitFor(() => {
      expect(m.updateEventPlan).toHaveBeenCalledWith('plan-tz', expect.objectContaining({
        start_date: '2026-12-03',
        start_time: '10:00',
      }));
    });
    expect(firstUpdate()[1].timezone).toBeUndefined();
  });

  // The API's field is expected_guests; the form read and sent expected_attendees (dropped).
  it('shows and sends the expected guest count the API stores', async () => {
    render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={vi.fn()} />);

    const guests = defined(document.querySelector<HTMLInputElement>('input[type="number"]'), 'the expected guests input');
    await waitFor(() => expect(guests.value).toBe('120'));
    fireEvent.change(guests, { target: { value: '150' } });
    fireEvent.click(screen.getByRole('button', { name: /update event plan/i }));

    await waitFor(() => expect(m.updateEventPlan).toHaveBeenCalled());
    const [, payload] = firstUpdate();
    expect(payload.expected_guests).toBe(150);
    expect(payload).not.toHaveProperty('expected_attendees');
  });
});
