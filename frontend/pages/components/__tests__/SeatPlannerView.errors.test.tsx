import { describe, it, expect, vi, beforeEach } from 'vitest';
import { act } from 'react';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { SeatPlannerView } from '../SeatPlannerView';
import { useEventPlanningStore } from '../../../store';
import * as eventPlanningApi from '../../../api';
import { toast } from '@/store/toastStore';
import { defined } from '@/test/defined';
import {
  apiError,
  makeAssignment,
  makeSeatPlan,
  makeSeatPlanStats,
  makeTable,
} from '../../../__tests__/fixtures';

vi.mock('../../../api', () => ({
  listSeatPlans: vi.fn(),
  getSeatPlan: vi.fn(),
  getSeatPlanStats: vi.fn(),
  createTable: vi.fn(),
  createAssignment: vi.fn(),
  batchUpdateTablePositions: vi.fn(),
  updateTableSeatPosition: vi.fn(),
  resetTableSeatPositions: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(true)),
}));

const table = makeTable({
  record_id: 'table-1',
  seat_plan_id: 'seat-plan-1',
  name: 'Head Table',
  capacity: 4,
  assigned_count: 1,
  available_seats: 3,
  custom_seat_positions: { '2': { x: 10, y: 10 } },
  assignments: [makeAssignment({ seat_table_id: 'table-1', seat_number: 1, display_name: 'Ada Lovelace' })],
});
const seatPlan = makeSeatPlan({ record_id: 'seat-plan-1', event_plan_id: 'plan-1', tables: [table] });

const renderPlanner = async () => {
  render(<SeatPlannerView eventPlanId="plan-1" />);
  // the toolbar's Add Table button: the plan has loaded
  return screen.findByRole('button', { name: 'Add Table' });
};

/** The dialog (heading + form) a modal heading belongs to. */
const dialogOf = (heading: string) =>
  defined(screen.getByRole('heading', { name: heading }).parentElement, `the ${heading} dialog`);

describe('SeatPlannerView failures', () => {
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
    vi.mocked(eventPlanningApi.getSeatPlanStats).mockResolvedValue(makeSeatPlanStats({ total_tables: 1 }));
  });

  // addTable swallowed the error (returned null) and the page closed the dialog anyway.
  it("keeps the Add Table dialog open and shows the server's reason when adding fails", async () => {
    vi.mocked(eventPlanningApi.createTable).mockRejectedValue(
      apiError(422, { message: 'The given data was invalid.', errors: { capacity: ['The capacity may not be greater than 50.'] } }),
    );
    fireEvent.click(await renderPlanner());

    fireEvent.change(screen.getByPlaceholderText('e.g., Table 1'), { target: { value: 'Table 9' } });
    fireEvent.submit(defined(screen.getByPlaceholderText('e.g., Table 1').closest('form'), 'the add-table form'));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Add table failed', 'The capacity may not be greater than 50.');
    });
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(dialogOf('Add Table')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('e.g., Table 1')).toHaveValue('Table 9');
  });

  // addAssignment swallowed the error and the dialog closed: the guest silently was not seated.
  it("keeps the Assign Guest dialog open and shows the server's reason when assigning fails", async () => {
    vi.mocked(eventPlanningApi.createAssignment).mockRejectedValue(
      apiError(422, { value: false, result: 'Seat 2 is already taken' }),
    );
    await renderPlanner();
    act(() => {
      useEventPlanningStore.getState().selectTable('table-1');
    });

    fireEvent.click(await screen.findByRole('button', { name: 'Assign Guest' }));
    fireEvent.change(screen.getByPlaceholderText('Enter guest name'), { target: { value: 'Grace Hopper' } });
    fireEvent.click(screen.getByRole('button', { name: 'Assign' }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Assign guest failed', 'Seat 2 is already taken');
    });
    expect(dialogOf('Assign Guest to Head Table')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Assign' })).toBeEnabled());
  });

  // resetTableSeatPositions rethrows, and the page's catch only logged it.
  it("shows the server's reason when resetting the seat positions fails", async () => {
    vi.mocked(eventPlanningApi.resetTableSeatPositions).mockRejectedValue(
      apiError(403, { value: false, result: 'You can only view this seat plan' }),
    );
    await renderPlanner();
    act(() => {
      useEventPlanningStore.getState().selectTable('table-1');
    });

    fireEvent.click(await screen.findByRole('button', { name: /reset seat positions/i }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Reset seat positions failed', 'You can only view this seat plan');
    });
  });

  // updateTablePositions swallowed the error: the table snapped back with no word.
  it("shows the server's reason when moving a table fails", async () => {
    vi.mocked(eventPlanningApi.batchUpdateTablePositions).mockRejectedValue(
      apiError(403, { value: false, result: 'You can only view this seat plan' }),
    );
    await renderPlanner();

    fireEvent.click(screen.getByTitle('Move mode - drag tables to reposition'));
    fireEvent.mouseDown(screen.getByText('Head Table'), { clientX: 0, clientY: 0 });
    fireEvent.mouseMove(document, { clientX: 40, clientY: 30 });
    fireEvent.mouseUp(document, { clientX: 40, clientY: 30 });

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Move table failed', 'You can only view this seat plan');
    });
    // rolled back to where it was
    expect(useEventPlanningStore.getState().currentSeatPlan?.tables).toEqual([table]);
  });
});
