import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { CalendarView } from '../CalendarView';
import { useEventPlanningStore } from '../../../store';
import * as eventPlanningApi from '../../../api';
import { toast } from '@/store/toastStore';
import { defined } from '@/test/defined';
import {
  apiError,
  makeCalendarDay,
  makeCalendarEvent,
  makeCalendarMonth,
  makePattern,
} from '../../../__tests__/fixtures';

vi.mock('../../../api', () => ({
  getCalendarMonth: vi.fn(),
  getCalendarEvents: vi.fn(),
  listRecurringPatterns: vi.fn(),
  createRecurringPattern: vi.fn(),
  updateRecurringPattern: vi.fn(),
  deleteRecurringPattern: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

// A fortnightly series from 1 December until 1 March, 09:30-10:00; the calendar shows its
// occurrence of 15 December (all_day, no end, no interval: all an occurrence carries).
const pattern = makePattern({
  record_id: 'pattern-1',
  event_plan_id: 'plan-1',
  name: 'Standup',
  recurrence_type: 'weekly',
  interval_value: 2,
  start_date: '2026-12-01T00:00:00.000000Z',
  end_date: '2027-03-01T00:00:00.000000Z',
  event_template: { title: 'Standup', start_time: '09:30', end_time: '10:00', color: '#3b82f6' },
});
const occurrence = makeCalendarEvent({
  id: 'pattern-1_2026-12-15',
  title: 'Standup',
  start_date: '2026-12-15 00:00:00',
  pattern_id: 'pattern-1',
  entity_id: 'pattern-1',
  metadata: { recurrence_type: 'weekly', pattern_name: 'Standup' },
});
const month = makeCalendarMonth([[makeCalendarDay('2026-12-15', [occurrence])]]);

const renderCalendar = async () => {
  render(<CalendarView eventPlanId="plan-1" />);
  return screen.findByText('Standup');
};

/** Open the occurrence's dialog (view mode). */
const openOccurrence = async () => {
  fireEvent.click(await renderCalendar());
  return screen.findByRole('heading', { name: 'Event Details' });
};

const untilInput = () =>
  defined(screen.getByText('Until (optional)').parentElement?.querySelector('input'), 'the Until input');

describe('CalendarView failures', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useEventPlanningStore.setState({
      calendarViewType: 'month',
      calendarDate: new Date(2026, 11, 1),
      calendarMonthData: null,
      calendarLoading: false,
      calendarEvents: [],
      recurringPatterns: [],
      error: null,
    });
    vi.mocked(eventPlanningApi.getCalendarMonth).mockResolvedValue(month);
    vi.mocked(eventPlanningApi.listRecurringPatterns).mockResolvedValue([pattern]);
  });

  // The store swallowed the error and returned null: the dialog closed as if the event had been
  // created, with no word, and the event never appeared.
  it("keeps the Add Event dialog open and shows the server's reason when creating fails", async () => {
    vi.mocked(eventPlanningApi.createRecurringPattern).mockRejectedValue(
      apiError(422, { message: 'The given data was invalid.', errors: { end_date: ['End date must be on or after the start date'] } }),
    );
    await renderCalendar();

    fireEvent.click(screen.getByRole('button', { name: 'Add Event' }));
    fireEvent.change(screen.getByPlaceholderText('Event title'), { target: { value: 'Board meeting' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create Event' }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Create event failed', 'End date must be on or after the start date');
    });
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('heading', { name: 'Add Event' })).toBeInTheDocument();
    expect(screen.getByPlaceholderText('Event title')).toHaveValue('Board meeting');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Create Event' })).toBeEnabled());
  });

  it("keeps the Edit Event dialog open and shows the server's reason when saving fails", async () => {
    vi.mocked(eventPlanningApi.updateRecurringPattern).mockRejectedValue(
      apiError(422, { message: 'The given data was invalid.', errors: { start_date: ['Start date must be on or before end date.'] } }),
    );
    await openOccurrence();

    fireEvent.click(await screen.findByRole('button', { name: 'Edit' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Update event failed', 'Start date must be on or before end date.');
    });
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('heading', { name: 'Edit Event' })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save Changes' })).toBeEnabled());
  });

  it("keeps the dialog open and shows the server's reason when deleting fails", async () => {
    vi.mocked(eventPlanningApi.deleteRecurringPattern).mockRejectedValue(
      apiError(403, { value: false, result: 'Only the plan owner can delete events' }),
    );
    await openOccurrence();

    fireEvent.click(screen.getByTitle('Delete event'));
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Delete event failed', 'Only the plan owner can delete events');
    });
    expect(screen.getByRole('heading', { name: 'Event Details' })).toBeInTheDocument();
    expect(screen.getAllByText('Standup').length).toBeGreaterThan(0);
  });

  it("shows the server's reason when the month cannot be loaded", async () => {
    vi.mocked(eventPlanningApi.getCalendarMonth).mockRejectedValue(
      apiError(500, { value: false, result: 'Calendar service unavailable' }),
    );
    render(<CalendarView eventPlanId="plan-1" />);

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Load calendar failed', 'Calendar service unavailable');
    });
  });

  // The edit form started from the clicked occurrence, not the series: "Until" was always empty
  // (so it could not be cleared: `recurrenceEndDate || undefined` left the stored date), and saving
  // moved the series start to the occurrence, reset "every 2 weeks" to 1 and the times to 09:00.
  it('edits the series as stored and clears its end date when "Until" is emptied', async () => {
    vi.mocked(eventPlanningApi.updateRecurringPattern).mockResolvedValue({ ...pattern, end_date: null });
    await openOccurrence();

    fireEvent.click(await screen.findByRole('button', { name: 'Edit' }));
    expect(untilInput()).toHaveValue('2027-03-01');
    fireEvent.change(untilInput(), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

    await waitFor(() => {
      expect(eventPlanningApi.updateRecurringPattern).toHaveBeenCalledWith('plan-1', 'pattern-1', expect.objectContaining({
        recurrence_type: 'weekly',
        interval_value: 2,
        start_date: '2026-12-01',
        end_date: null,
        event_template: expect.objectContaining({ title: 'Standup', start_time: '09:30', end_time: '10:00' }),
      }));
    });
    await waitFor(() => expect(screen.queryByRole('heading', { name: 'Edit Event' })).not.toBeInTheDocument());
    expect(toast.error).not.toHaveBeenCalled();
  });

  it('leaves the end date alone when editing something else', async () => {
    vi.mocked(eventPlanningApi.updateRecurringPattern).mockResolvedValue(pattern);
    await openOccurrence();

    fireEvent.click(await screen.findByRole('button', { name: 'Edit' }));
    fireEvent.change(screen.getByPlaceholderText('Event title'), { target: { value: 'Daily sync' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

    await waitFor(() => {
      expect(eventPlanningApi.updateRecurringPattern).toHaveBeenCalledWith('plan-1', 'pattern-1', expect.objectContaining({
        name: 'Daily sync',
        end_date: '2027-03-01',
      }));
    });
  });
});
