import { describe, it, expect, vi, beforeEach } from 'vitest';
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { act } from 'react';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { SeatPlannerView } from '../SeatPlannerView';
import { useEventPlanningStore } from '../../../store';
import * as eventPlanningApi from '../../../api';
import { toast } from '@/store/toastStore';
import type { SeatPlan, SeatPlanStats, SeatTable, SeatAssignment } from '../../../types';

vi.mock('../../../api', () => ({
  listSeatPlans: vi.fn(),
  getSeatPlan: vi.fn(),
  getSeatPlanStats: vi.fn(),
  autoArrangeTables: vi.fn(),
  checkInGuest: vi.fn(),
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

const assignment: SeatAssignment = {
  record_id: 'assign-1',
  partition_id: 'part-1',
  seat_table_id: 'table-1',
  person_id: null,
  guest_name: 'Ada Lovelace',
  guest_email: null,
  seat_number: 1,
  seat_x: null,
  seat_y: null,
  custom_position: false,
  dietary_requirements: null,
  accessibility_needs: null,
  notes: null,
  rsvp_status: 'confirmed',
  checked_in: false,
  checked_in_at: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  display_name: 'Ada Lovelace',
};

const table: SeatTable = {
  record_id: 'table-1',
  partition_id: 'part-1',
  seat_plan_id: 'seat-plan-1',
  name: 'Head Table',
  table_number: 1,
  table_type: 'round',
  capacity: 4,
  x: 100,
  y: 100,
  rotation: 0,
  width: 100,
  height: 100,
  color: '#8B4513',
  custom_seat_positions: null,
  notes: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  assigned_count: 1,
  available_seats: 3,
  assignments: [assignment],
};

const seatPlan: SeatPlan = {
  record_id: 'seat-plan-1',
  partition_id: 'part-1',
  event_plan_id: 'plan-1',
  name: 'Main Floor',
  description: null,
  layout_type: 'banquet',
  canvas_state: null,
  floor_plan_image_id: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  total_capacity: 4,
  assigned_count: 1,
  table_count: 1,
  tables: [table],
};

const stats: SeatPlanStats = {
  total_tables: 1,
  total_capacity: 4,
  total_assigned: 1,
  total_available: 3,
  total_checked_in: 0,
  occupancy_rate: 25,
  check_in_rate: 0,
  rsvp_counts: { pending: 0, confirmed: 1, declined: 0, tentative: 0 },
  tables: [],
};

describe('SeatPlannerView store actions that rethrow', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useEventPlanningStore.setState({
      seatPlans: [],
      currentSeatPlan: null,
      seatPlanLoading: false,
      seatPlanStats: null,
      selectedTableId: null,
      error: null,
    });
    vi.mocked(eventPlanningApi.listSeatPlans).mockResolvedValue([seatPlan]);
    vi.mocked(eventPlanningApi.getSeatPlan).mockResolvedValue(seatPlan);
    vi.mocked(eventPlanningApi.getSeatPlanStats).mockResolvedValue(stats);
  });

  // autoArrangeTables rethrows: the click was an unhandled rejection with no message.
  it("shows the server's reason when auto-arrange fails", async () => {
    vi.mocked(eventPlanningApi.autoArrangeTables).mockRejectedValue(
      apiError(422, { value: false, result: 'This layout cannot be auto-arranged' }),
    );
    render(<SeatPlannerView eventPlanId="plan-1" />);
    fireEvent.click(await screen.findByRole('button', { name: /auto arrange/i }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Auto arrange failed', 'This layout cannot be auto-arranged');
    });
  });

  // checkInGuest rethrows: the click was an unhandled rejection with no message.
  it("shows the server's reason when checking a guest in fails", async () => {
    vi.mocked(eventPlanningApi.checkInGuest).mockRejectedValue(
      apiError(422, { value: false, result: 'Check-in has not opened yet' }),
    );
    render(<SeatPlannerView eventPlanId="plan-1" />);
    await screen.findByRole('button', { name: /auto arrange/i });
    act(() => {
      useEventPlanningStore.getState().selectTable('table-1');
    });

    fireEvent.click(await screen.findByRole('button', { name: /check in/i }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Check-in failed', 'Check-in has not opened yet');
    });
  });
});
