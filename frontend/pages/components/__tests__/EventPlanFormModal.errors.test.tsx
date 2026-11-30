import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { EventPlanFormModal } from '../EventPlanFormModal';
import * as eventPlanningApi from '../../../api';
import { listBudgets } from '@/modules/budgets/api';
import { makeBudget } from '@/modules/budgets/__tests__/fixtures';
import { toast } from '@/store/toastStore';
import { defined } from '@/test/defined';
import { apiError, makeEventPlan } from '../../../__tests__/fixtures';

vi.mock('../../../api', () => ({
  createEventPlan: vi.fn(),
  updateEventPlan: vi.fn(),
}));

vi.mock('@/modules/budgets/api', () => ({
  listBudgets: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

const budget = makeBudget({ record_id: 'bud-1', name: 'Gala budget', currency: 'USD', total_estimated: 1000 });
const stored = makeEventPlan({
  record_id: 'plan-1',
  title: 'Winter gala',
  description: 'Black tie',
  venue: 'Grand Hall',
  expected_guests: 120,
  budget_id: 'bud-1',
});

const field = <T extends Element>(selector: string, what: string): T =>
  defined(document.querySelector<T>(selector), what);

const renderEdit = async (onSave = vi.fn<() => Promise<void>>()) => {
  render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={onSave} />);
  await screen.findByRole('option', { name: /Gala budget/ });
  await waitFor(() => expect(screen.getByPlaceholderText('Enter event venue')).toHaveValue('Grand Hall'));
  return onSave;
};

describe('EventPlanFormModal failures and clears', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(listBudgets).mockResolvedValue({
      budgets: [budget],
      pagination: { total: 1, per_page: 100, current_page: 1, last_page: 1, from: 1, to: 1 },
    });
  });

  // The catch showed a fixed 'Failed to save event plan. Please try again.' whatever the server said.
  it("shows the server's reason when saving fails, and stays open", async () => {
    vi.mocked(eventPlanningApi.updateEventPlan).mockRejectedValue(
      apiError(422, { message: 'The given data was invalid.', errors: { expected_guests: ['The expected guests field must be at least 0.'] } }),
    );
    const onSave = await renderEdit();

    fireEvent.click(screen.getByRole('button', { name: 'Update Event Plan' }));

    await waitFor(() => {
      expect(toast.error).toHaveBeenCalledWith('Failed to save event plan', 'The expected guests field must be at least 0.');
    });
    expect(toast.error).toHaveBeenCalledTimes(1);
    expect(toast.success).not.toHaveBeenCalled();
    expect(onSave).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Update Event Plan' })).toBeEnabled());
  });

  // `x || undefined`: axios drops undefined and the API keeps a missing field, so a cleared
  // description, venue, guest count or budget came back after saving.
  it('sends null for the description, venue, guest count and budget the user cleared', async () => {
    vi.mocked(eventPlanningApi.updateEventPlan).mockResolvedValue(
      makeEventPlan({ ...stored, description: null, venue: null, expected_guests: null, budget_id: null }),
    );
    const onSave = await renderEdit();

    fireEvent.change(screen.getByPlaceholderText('Enter event plan description'), { target: { value: '' } });
    fireEvent.change(screen.getByPlaceholderText('Enter event venue'), { target: { value: '' } });
    fireEvent.change(field<HTMLInputElement>('input[name="expected_guests"]', 'the guests input'), { target: { value: '' } });
    fireEvent.change(field<HTMLSelectElement>('select[name="budget_id"]', 'the budget select'), { target: { value: '' } });
    fireEvent.click(screen.getByRole('button', { name: 'Update Event Plan' }));

    await waitFor(() => {
      expect(eventPlanningApi.updateEventPlan).toHaveBeenCalledWith('plan-1', expect.objectContaining({
        description: null,
        venue: null,
        expected_guests: null,
        budget_id: null,
      }));
    });
    await waitFor(() => expect(onSave).toHaveBeenCalled());
  });

  it('keeps a guest count of 0', async () => {
    vi.mocked(eventPlanningApi.updateEventPlan).mockResolvedValue(makeEventPlan({ ...stored, expected_guests: 0 }));
    await renderEdit();

    fireEvent.change(field<HTMLInputElement>('input[name="expected_guests"]', 'the guests input'), { target: { value: '0' } });
    fireEvent.click(screen.getByRole('button', { name: 'Update Event Plan' }));

    await waitFor(() => {
      expect(eventPlanningApi.updateEventPlan).toHaveBeenCalledWith('plan-1', expect.objectContaining({ expected_guests: 0 }));
    });
  });

  it('leaves empty optional fields out of a new plan', async () => {
    vi.mocked(eventPlanningApi.createEventPlan).mockResolvedValue(makeEventPlan({ title: 'Picnic' }));
    render(<EventPlanFormModal eventPlan={null} onClose={vi.fn()} onSave={vi.fn<() => Promise<void>>()} />);
    await screen.findByRole('option', { name: /Gala budget/ });

    fireEvent.change(screen.getByPlaceholderText('Enter event plan title'), { target: { value: 'Picnic' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create Event Plan' }));

    await waitFor(() => expect(eventPlanningApi.createEventPlan).toHaveBeenCalled());
    const [payload] = defined(vi.mocked(eventPlanningApi.createEventPlan).mock.calls[0], 'the create call');
    expect(payload).toMatchObject({ title: 'Picnic' });
    expect(payload.description).toBeUndefined();
    expect(payload.venue).toBeUndefined();
    expect(payload.expected_guests).toBeUndefined();
    expect(payload.budget_id).toBeUndefined();
  });

  // The budget list's failure was only logged: the select read "No budget selected" as if there
  // were no budgets.
  it("shows why the budgets could not be loaded", async () => {
    vi.mocked(listBudgets).mockRejectedValue(apiError(403, { value: false, result: 'You cannot view budgets' }));
    render(<EventPlanFormModal eventPlan={stored} onClose={vi.fn()} onSave={vi.fn<() => Promise<void>>()} />);

    expect(await screen.findByText('You cannot view budgets')).toBeInTheDocument();
  });
});
