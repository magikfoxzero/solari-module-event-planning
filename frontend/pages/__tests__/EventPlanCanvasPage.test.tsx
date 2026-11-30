import { describe, it, expect, vi, beforeEach } from 'vitest';
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { Routes, Route } from 'react-router-dom';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { EventPlanCanvasPage } from '../EventPlanCanvasPage';
import { useEventPlanningStore } from '../../store';
import * as eventPlanningApi from '../../api';
import { toast } from '@/store/toastStore';
import type { EventPlan } from '../../types';

vi.mock('../../api', () => ({
  getEventPlan: vi.fn(),
  deleteEventPlan: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(true)),
}));

const mockNavigate = vi.fn();
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => mockNavigate };
});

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

const renderCanvas = () =>
  render(
    <Routes>
      <Route path="/apps/event-planning/:id/canvas" element={<EventPlanCanvasPage />} />
    </Routes>,
    { initialEntries: ['/apps/event-planning/plan-1/canvas'] },
  );

describe('EventPlanCanvasPage delete', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useEventPlanningStore.setState({ eventPlans: [], currentEventPlan: null, error: null });
    vi.mocked(eventPlanningApi.getEventPlan).mockResolvedValue(plan);
  });

  // handleDeleteEventPlan had try/finally only: the store rethrows, so a refused delete was an
  // unhandled rejection and the plan silently came back with no message.
  it("shows the server's reason and stays on the plan when deleting fails", async () => {
    vi.mocked(eventPlanningApi.deleteEventPlan).mockRejectedValue(
      apiError(403, { value: false, result: 'Only the owner can delete this event plan' }),
    );
    renderCanvas();
    expect(await screen.findByText('Spring Gala')).toBeInTheDocument();

    fireEvent.click(screen.getByTitle('Delete Event Plan'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Delete failed', 'Only the owner can delete this event plan');
    });
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(await screen.findByText('Spring Gala')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getByTitle('Delete Event Plan')).toBeEnabled();
    });
  });
});
