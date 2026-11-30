import { describe, it, expect, vi, beforeEach } from 'vitest';
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { EventPlanningPage } from '../EventPlanningPage';
import { useEventPlanningStore } from '../../store';
import * as eventPlanningApi from '../../api';
import { toast } from '@/store/toastStore';
import type { EventPlan } from '../../types';

vi.mock('../../api', () => ({
  listEventPlans: vi.fn(),
  getEventPlanStats: vi.fn(),
  deleteEventPlan: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(true)),
}));

const apiError = (status: number, data: unknown) => {
  const config: InternalAxiosRequestConfig = { headers: new AxiosHeaders() };
  const response: AxiosResponse = { status, statusText: '', headers: {}, config, data };
  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, {}, response);
};

const plan: EventPlan = {
  record_id: 'plan-1',
  partition_id: 'part-1',
  title: 'Spring Gala',
  description: null,
  event_type: 'party',
  status: 'planning',
  start_date: null,
  start_time: null,
  end_date: null,
  end_time: null,
  timezone: null,
  venue: null,
  venue_place_id: null,
  expected_guests: null,
  budget_id: null,
  canvas_state: null,
  default_view: 'canvas',
  is_recurring: false,
  recurring_pattern_id: null,
  notes: null,
  created_by: 'user-1',
  updated_by: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  deleted_at: null,
};

describe('EventPlanningPage delete', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useEventPlanningStore.setState({ eventPlans: [], loading: false, error: null, stats: null });
    vi.mocked(eventPlanningApi.listEventPlans).mockResolvedValue({
      data: [plan],
      total: 1,
      per_page: 20,
      current_page: 1,
      last_page: 1,
    });
    vi.mocked(eventPlanningApi.getEventPlanStats).mockResolvedValue({
      total: 1,
      by_status: { planning: 1 },
      by_type: { party: 1 },
      total_nodes: 0,
      upcoming: 0,
    });
  });

  // handleDeleteEventPlan had try/finally only: the store rethrows, so a refused delete was an
  // unhandled rejection and the row silently came back with no message.
  it("shows the server's reason when deleting a plan fails", async () => {
    vi.mocked(eventPlanningApi.deleteEventPlan).mockRejectedValue(
      apiError(403, { value: false, result: 'Only the owner can delete this event plan' }),
    );
    render(<EventPlanningPage />);
    expect(await screen.findByText('Spring Gala')).toBeInTheDocument();

    fireEvent.click(screen.getByTitle('Delete Event Plan'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Delete failed', 'Only the owner can delete this event plan');
    });
    expect(screen.getByText('Spring Gala')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getByTitle('Delete Event Plan')).toBeEnabled();
    });
  });
});
