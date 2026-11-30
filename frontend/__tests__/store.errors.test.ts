import { describe, it, expect, vi, beforeEach } from 'vitest';
import { useEventPlanningStore } from '../store';
import * as eventPlanningApi from '../api';
import { toast } from '@/store/toastStore';
import { apiError, makeConnection, makeNode, makeSeatPlan, makeTable } from './fixtures';

vi.mock('../api', () => ({
  listEventPlans: vi.fn(),
  getEventPlan: vi.fn(),
  createEventPlan: vi.fn(),
  getGraphData: vi.fn(),
  createNode: vi.fn(),
  updateNode: vi.fn(),
  deleteConnection: vi.fn(),
  deleteTable: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

// Nothing in the module renders the store's `error`: an action that swallowed its failure (set
// `error`, returned null / nothing) left the user with no word, and its callers had nothing to
// check, so dialogs closed as if the change had been made.
describe('eventPlanningStore failures', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useEventPlanningStore.setState({
      eventPlans: [],
      loading: false,
      error: null,
      currentEventPlan: null,
      currentEventPlanLoading: false,
      nodes: [],
      connections: [],
      selectedConnectionId: null,
      canvasLoading: false,
      currentSeatPlan: null,
      selectedTableId: null,
    });
  });

  it("shows the server's reason when the event plan list cannot be loaded", async () => {
    vi.mocked(eventPlanningApi.listEventPlans).mockRejectedValue(
      apiError(500, { value: false, result: 'Event plans are unavailable' }),
    );

    await useEventPlanningStore.getState().fetchEventPlans();

    expect(toast.error).toHaveBeenCalledWith('Load event plans failed', 'Event plans are unavailable');
    expect(useEventPlanningStore.getState()).toMatchObject({ loading: false, error: 'Event plans are unavailable' });
  });

  it("shows the server's reason when an event plan cannot be loaded", async () => {
    vi.mocked(eventPlanningApi.getEventPlan).mockRejectedValue(
      apiError(403, { value: false, result: 'You do not have access to this event plan' }),
    );

    await expect(useEventPlanningStore.getState().fetchEventPlan('ep-1')).resolves.toBeNull();

    expect(toast.error).toHaveBeenCalledWith('Load event plan failed', 'You do not have access to this event plan');
  });

  it("shows the server's reason when the canvas cannot be loaded", async () => {
    vi.mocked(eventPlanningApi.getGraphData).mockRejectedValue(
      apiError(500, { value: false, result: 'Graph unavailable' }),
    );

    await useEventPlanningStore.getState().fetchGraphData('ep-1');

    expect(toast.error).toHaveBeenCalledWith('Load canvas failed', 'Graph unavailable');
    expect(useEventPlanningStore.getState().canvasLoading).toBe(false);
  });

  it("shows the server's reason when adding a node fails", async () => {
    vi.mocked(eventPlanningApi.createNode).mockRejectedValue(
      apiError(422, { value: false, result: 'This person is already on the canvas' }),
    );

    const node = await useEventPlanningStore.getState().addNode('ep-1', { entity_type: 'person', entity_id: 'person-1' });

    expect(node).toBeNull();
    expect(toast.error).toHaveBeenCalledWith('Add node failed', 'This person is already on the canvas');
  });

  it('reports a failed node update: false, the node rolled back, the reason shown', async () => {
    const original = makeNode({ record_id: 'node-1', x: 100, y: 100 });
    useEventPlanningStore.setState({ nodes: [original] });
    vi.mocked(eventPlanningApi.updateNode).mockRejectedValue(
      apiError(403, { value: false, result: 'You can only view this event plan' }),
    );

    const ok = await useEventPlanningStore.getState().updateNode('ep-1', 'node-1', { x: 300 });

    expect(ok).toBe(false);
    expect(useEventPlanningStore.getState().nodes).toEqual([original]);
    expect(toast.error).toHaveBeenCalledWith('Update node failed', 'You can only view this event plan');
  });

  it('reports a failed connection delete: false, the connection back, the reason shown', async () => {
    const connection = makeConnection({ record_id: 'conn-1' });
    useEventPlanningStore.setState({ connections: [connection], selectedConnectionId: 'conn-1' });
    vi.mocked(eventPlanningApi.deleteConnection).mockRejectedValue(
      apiError(404, { value: false, result: 'Connection not found' }),
    );

    const ok = await useEventPlanningStore.getState().deleteConnection('ep-1', 'conn-1');

    expect(ok).toBe(false);
    expect(useEventPlanningStore.getState()).toMatchObject({ connections: [connection], selectedConnectionId: 'conn-1' });
    expect(toast.error).toHaveBeenCalledWith('Delete connection failed', 'Connection not found');
  });

  it('reports a failed table delete: false, the table back, the reason shown', async () => {
    const table = makeTable({ record_id: 'table-1' });
    useEventPlanningStore.setState({ currentSeatPlan: makeSeatPlan({ record_id: 'seat-plan-1', tables: [table] }), selectedTableId: 'table-1' });
    vi.mocked(eventPlanningApi.deleteTable).mockRejectedValue(
      apiError(403, { value: false, result: 'You can only view this seat plan' }),
    );

    const ok = await useEventPlanningStore.getState().deleteTable('ep-1', 'seat-plan-1', 'table-1');

    expect(ok).toBe(false);
    expect(useEventPlanningStore.getState().currentSeatPlan?.tables).toEqual([table]);
    expect(useEventPlanningStore.getState().selectedTableId).toBe('table-1');
    expect(toast.error).toHaveBeenCalledWith('Delete table failed', 'You can only view this seat plan');
  });

  // These rethrow: their callers show the failure, so the store must not toast it as well.
  it('leaves an action that rethrows to its caller (no second toast)', async () => {
    const failure = apiError(422, { value: false, result: 'An event plan title is required.' });
    vi.mocked(eventPlanningApi.createEventPlan).mockRejectedValue(failure);

    await expect(useEventPlanningStore.getState().createEventPlan({ title: '' })).rejects.toBe(failure);

    expect(toast.error).not.toHaveBeenCalled();
    expect(useEventPlanningStore.getState().error).toBe('An event plan title is required.');
  });
});
